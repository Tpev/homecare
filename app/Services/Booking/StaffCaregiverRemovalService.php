<?php

namespace App\Services\Booking;

use App\Models\CareArrangement;
use App\Models\CareArrangementNeed;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CarePlan;
use App\Models\CarePlanEvent;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\User;
use App\Services\CareHours\PrepaidBookingFundingService;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Services\Payments\BookingPaymentService;
use App\Services\RegularCare\CarePlanHealthService;
use App\Services\RegularCare\SharedCareService;
use App\Support\MarketplaceEvent;
use App\Support\StaffAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StaffCaregiverRemovalService
{
    public const EVENT = 'staff_removed_caregiver';

    public function bookingsForRequest(CareRequest $request): Builder
    {
        return CareBooking::query()->where('family_account_id', $request->family_account_id)
            ->where(fn (Builder $bookings) => $bookings->where('care_request_id', $request->id)
                ->orWhereHas('carePlan', fn (Builder $plans) => $plans->forSourceRequest($request)));
    }

    public function remove(User $actor, CareRequest $context, int $bookingId, string $scope, string $reason, bool $endActive = false): CareRequest
    {
        $actor = $actor->fresh();
        abort_unless($actor?->canAccessCareRequests() && StaffAccess::allowsUser($actor), 403);
        $reason = trim($reason) ?: 'Caregiver removed by the care team.';
        Validator::make(['removalScope' => $scope, 'removalReason' => $reason], [
            'removalScope' => ['required', 'in:visit,upcoming'],
            'removalReason' => ['required', 'string', 'max:1000'],
        ])->validate();

        return DB::transaction(function () use ($actor, $context, $bookingId, $scope, $reason, $endActive) {
            // Match the request lock used by hiring before locking bookings.
            $context = CareRequest::lockForUpdate()->findOrFail($context->id);
            $visit = $this->bookingsForRequest($context)->findOrFail($bookingId);
            $request = CareRequest::lockForUpdate()->findOrFail($visit->care_request_id);
            $plan = $visit->care_plan_id ? CarePlan::lockForUpdate()->findOrFail($visit->care_plan_id) : null;
            $visit = CareBooking::lockForUpdate()->findOrFail($visit->id);
            $endingActive = $endActive && in_array($visit->status, ['in_progress', 'paused'], true);
            $previous = $visit->events()->where('event_type', self::EVENT)->first();
            if ($previous) {
                return CareRequest::findOrFail($previous->payload['replacement_care_request_id']);
            }
            $this->ensure(! $context->staff_archived_at && ! $request->staff_archived_at, 'Restore this request before removing its caregiver.');
            $this->ensure($scope === 'visit' || $plan !== null, 'Only recurring care has an all-upcoming-visits option.');
            $this->ensure(! $plan || $plan->isLive(), 'This recurring agreement has already ended. Refresh the page.');
            $this->ensure(! $visit->replacement_released_at, 'This caregiver has already been removed. Refresh the page.');

            $bookings = $scope === 'upcoming'
                ? $plan->generatedBookings()->where('status', CareBooking::STATUS_SCHEDULED)
                    ->where('scheduled_start_at', '>', now())->orderBy('id')->lockForUpdate()->get()
                : collect([$visit]);
            if ($scope === 'upcoming' && $endingActive) {
                $bookings->prepend($visit);
            }
            if ($scope === 'upcoming') {
                $this->ensure(! $plan->generatedBookings()->whereIn('status', ['in_progress', 'paused'])->when($endingActive, fn ($q) => $q->whereKeyNot($visit->id))->exists(),
                    'A visit is in progress. Finish or resolve it before removing the caregiver from all upcoming visits.');
                $this->ensure(! CareRequest::whereIn('replacement_for_booking_id', $plan->generatedBookings()->select('id'))
                    ->where('request_type', CareRequest::TYPE_ONE_TIME)->whereIn('status', ['open', 'filled'])
                    ->where('requested_end_at', '>', now())->exists(),
                    'This schedule already has an open or booked single-visit replacement. Resolve that replacement before reopening the entire schedule.');
                $this->ensure($bookings->contains('id', $visit->id), 'Select an upcoming scheduled visit.');
            }
            // Validate the entire selection before releasing any payment authorizations.
            foreach ($bookings as $booking) {
                $this->ensure((int) $booking->family_account_id === (int) $context->family_account_id
                    && (! $plan || (int) $booking->caregiver_user_id === (int) $plan->caregiver_user_id),
                    'This booking assignment needs support review before the caregiver can be removed.');
                if ($endingActive && $booking->id === $visit->id) {
                    $this->ensure($booking->started_at && $booking->started_at->lt(now()) && $booking->scheduled_end_at->gt(now()->addMinute())
                        && ! $booking->completed_at && ! $booking->family_confirmed_at && ! $booking->replacement_released_at,
                        'This visit has no remaining scheduled time. Record its completion in Visit tools.');
                } else {
                    $this->validateVisit($booking);
                }
            }

            if (! $plan) {
                $replacement = $endingActive ? $this->replacementRequest($request, $visit, null, 'visit', $actor) : $request;
                $this->ensure($request->request_type === CareRequest::TYPE_ONE_TIME
                    && $request->status === CareRequest::STATUS_FILLED
                    && (int) $request->booking?->id === (int) $visit->id, 'This booking changed. Refresh the page.');
                // A rescheduled booking must reopen at its current agreed times.
                $replacement->forceFill(['requested_start_at' => $endingActive ? now()->addMinute() : $visit->scheduled_start_at, 'requested_end_at' => $visit->scheduled_end_at]);
            } elseif ($scope === 'upcoming' && $plan->care_arrangement_id) {
                $arrangement = CareArrangement::lockForUpdate()->findOrFail($plan->care_arrangement_id);
                $this->ensure($arrangement->status === 'active', 'This recurring arrangement is no longer active.');
                $replacement = $arrangement->sourceRequest;
            } else {
                // A new source preserves the old agreement and permits a fresh hire.
                $replacement = $this->replacementRequest($request, $visit, $plan, $scope, $actor);
                if ($endingActive && $scope === 'visit') {
                    $replacement->forceFill(['requested_start_at' => now()->addMinute()]);
                }
            }
            $this->ensure(! $replacement->staff_archived_at, 'Restore the source request before reopening care.');

            $remainingCare = null;
            if ($endingActive && $scope === 'upcoming') {
                // The unique visit replacement link belongs to today's remainder;
                // the recurring replacement is linked by the removal event.
                if ($replacement->replacement_for_booking_id === $visit->id) {
                    $replacement->forceFill(['replacement_for_booking_id' => null])->saveQuietly();
                }
                $remainingCare = $this->replacementRequest($request, $visit, $plan, 'visit', $actor);
                $remainingCare->forceFill(['requested_start_at' => now()->addMinute(),
                    'time_expectations' => now()->addMinute()->format('M j, Y g:i A').' to '.$visit->scheduled_end_at->format('g:i A T')])->saveQuietly();
            }
            if ($replacement->request_type === CareRequest::TYPE_ONE_TIME) {
                $replacement->time_expectations = $replacement->requested_start_at->format('M j, Y g:i A').' to '.$replacement->requested_end_at->format('g:i A T');
            }

            foreach ($bookings as $booking) {
                if ($endingActive && $booking->id === $visit->id) {
                    $pausedSeconds = (int) $booking->total_paused_seconds + ($booking->paused_at ? max(0, (int) $booking->paused_at->diffInSeconds(now())) : 0);
                    $booking->update(['status' => CareBooking::STATUS_COMPLETED, 'completed_at' => now(), 'paused_at' => null,
                        'total_paused_seconds' => $pausedSeconds, 'worked_minutes' => max(0, (int) floor(($booking->started_at->diffInSeconds(now()) - $pausedSeconds) / 60)),
                        'timesheet_submitted_at' => now(), 'replacement_released_at' => now()]);
                    // Existing funding stays attached to the worked visit for normal hours approval.
                } else {
                    $this->releaseVisit($booking, $actor, $reason);
                }
                if (! $plan || $scope === 'upcoming' || $booking->careRequest->is_system_generated) {
                    $booking->application?->update(['status' => CareRequestApplication::STATUS_WITHDRAWN]);
                }
                if ($plan?->care_arrangement_id) {
                    app(SharedCareService::class)->linkBooking($booking);
                    if ($booking->care_arrangement_need_id) {
                        $need = CareArrangementNeed::lockForUpdate()->findOrFail($booking->care_arrangement_need_id);
                        $need->update(['suppressed_plan_ids' => array_values(array_unique([...($need->suppressed_plan_ids ?? []), $plan->id]))]);
                    }
                }
                $booking->changeRequests()->where('status', 'pending')->get()->each(fn ($change) => $change->update([
                    'status' => 'withdrawn', 'resolved_at' => now(), 'resolved_by_user_id' => $actor->id,
                    'resolution_note' => 'The care team removed the caregiver and reopened the care for replacement.',
                ]));
                app(BookingTrustService::class)->recordEvent($booking, $actor->id, $actor->role, self::EVENT, [
                    'scope' => $scope, 'reason' => $reason, 'replacement_care_request_id' => $replacement->id,
                    'remaining_care_request_id' => $remainingCare?->id,
                ]);
            }

            if ($scope === 'upcoming') {
                $plan->forceFill(['status' => CarePlan::STATUS_ENDED, 'ended_at' => now(),
                    'ends_on' => now($plan->timezone ?: config('app.timezone'))->subDay()->toDateString(), 'next_booking_id' => null])->save();
                $plan->scheduleChanges()->where('status', 'pending')->get()->each(fn ($change) => $change->update([
                    'status' => 'withdrawn', 'responded_at' => now(), 'responded_by_user_id' => $actor->id,
                ]));
                if ($applicationId = data_get($plan->metadata, 'shared_application_id')) {
                    $replacement->applications()->whereKey($applicationId)->get()
                        ->each(fn ($application) => $application->update(['status' => CareRequestApplication::STATUS_WITHDRAWN]));
                }
                CarePlanEvent::create(['care_plan_id' => $plan->id, 'actor_user_id' => $actor->id,
                    'event_type' => self::EVENT, 'reason' => $reason,
                    'payload' => ['replacement_care_request_id' => $replacement->id, 'booking_ids' => $bookings->modelKeys()]]);
            }
            $replacement->applications()->where('status', CareRequestApplication::STATUS_NOT_SELECTED)->get()
                ->each(fn ($application) => $application->update(['status' => CareRequestApplication::STATUS_APPLIED]));
            $replacement->forceFill(['status' => CareRequest::STATUS_OPEN])->saveQuietly();
            app(\App\Services\Ops\ManagedCareOpsRecorder::class)->record($replacement, false);
            if ($plan) {
                app(CarePlanHealthService::class)->reconcile($plan->fresh());
            }
            DB::afterCommit(fn () => $this->notify($visit, $replacement, $scope));

            return $replacement->fresh();
        });
    }

    private function validateVisit(CareBooking $booking): void
    {
        $this->ensure($booking->status === CareBooking::STATUS_SCHEDULED && ! $booking->replacement_released_at
            && $booking->scheduled_start_at?->isFuture() && $booking->scheduled_end_at?->gt($booking->scheduled_start_at)
            && ! $booking->started_at && ! $booking->paused_at && ! $booking->completed_at
            && ! $booking->worked_minutes && ! $booking->total_paused_seconds && ! $booking->timesheet_submitted_at
            && ! $booking->family_confirmed_at && ! $booking->dispute_opened_at,
            'Only upcoming visits without recorded care can be reopened. Resolve started or completed care through support.');
        $this->ensure(! $booking->timeCorrections()->active()->exists(), 'Resolve the open time correction before removing this caregiver.');
        $payment = $booking->payment()->lockForUpdate()->first();
        if ($payment) {
            $this->ensure((int) $payment->family_account_id === (int) $booking->family_account_id
                && (int) $payment->caregiver_user_id === (int) $booking->caregiver_user_id
                && ! $payment->amount_captured_cents && ! $payment->amount_refunded_cents
                && ! $payment->captured_at && ! $payment->transferred_at && ! $payment->stripe_transfer_id
                && ! $payment->stripe_overage_payment_intent_id
                && in_array($payment->status, ['draft', 'authorized', 'authorization_required', 'reauth_required', 'failed', 'cancelled'], true),
                'This visit has a payment that requires support review before the caregiver can be removed.');
        }
    }

    private function releaseVisit(CareBooking $booking, User $actor, string $reason): void
    {
        $funding = app(PrepaidBookingFundingService::class);
        if ($funding->isPrepaid($booking)) {
            $funding->release($booking);
        } elseif ($payment = $booking->payment) {
            if ($payment->status === CareBookingPayment::STATUS_DRAFT && ! $payment->stripe_payment_intent_id) {
                $payment->update(['status' => CareBookingPayment::STATUS_CANCELLED]);
            } else {
                app(BookingPaymentService::class)->cancelForBooking($booking);
            }
            $this->ensure($payment->fresh()->status === CareBookingPayment::STATUS_CANCELLED,
                'The card authorization could not be released. Nothing has been reopened; please retry.');
        }
        $booking->forceFill(['status' => CareBooking::STATUS_CANCELLED, 'cancelled_at' => now(),
            'cancelled_by_user_id' => $actor->id, 'cancellation_reason' => 'Customer Success: caregiver removed. '.$reason,
            'replacement_released_at' => now()])->save();
    }

    private function replacementRequest(CareRequest $request, CareBooking $visit, ?CarePlan $plan, string $scope, User $actor): CareRequest
    {
        $source = $plan?->care_arrangement_id ? CareArrangement::findOrFail($plan->care_arrangement_id)->sourceRequest : ($plan?->sourceCareRequest ?? $request);
        $replacement = $request->replicate(['care_plan_id', 'care_arrangement_id', 'staff_request_key',
            'replacement_for_booking_id', 'first_hire_at', 'first_shortlist_at', 'first_applicant_at',
            'ai_support_ticket_id', 'ai_support_action_evidence_id']);
        $replacement->setRelations([]);
        if ($scope === 'upcoming') {
            // Keep the advertised series rate, without promoting a dated visit's incentive.
            $replacement->forceFill(['caregiver_pay_override_cents' => null, 'caregiver_pay_revision' => 0, 'caregiver_pay_key' => null]);
            if ($source->isRecurring()) {
                app(\App\Support\CaregiverCompensation::class)->copyShiftTerms($source, $replacement);
            }
        }
        $replacement->forceFill(['replacement_for_booking_id' => $visit->id, 'created_by_user_id' => $actor->id,
            'staff_managed' => (bool) ($source?->staff_managed ?? $request->staff_managed),
            'is_private' => (bool) ($source?->is_private ?? $request->is_private),
            'is_system_generated' => false, 'origin' => 'staff_caregiver_replacement', 'status' => CareRequest::STATUS_OPEN,
            'title' => ($scope === 'visit' ? 'Replacement visit: ' : 'Recurring care: ').($plan?->recipientName() ?? $request->recipient?->full_name ?? $request->title),
            'request_type' => $scope === 'visit' ? CareRequest::TYPE_ONE_TIME : CareRequest::TYPE_RECURRING,
            'requested_start_at' => $scope === 'visit' ? $visit->scheduled_start_at : null,
            'requested_end_at' => $scope === 'visit' ? $visit->scheduled_end_at : null,
            'time_expectations' => $scope === 'visit'
                ? $visit->scheduled_start_at->format('M j, Y g:i A').' to '.$visit->scheduled_end_at->format('g:i A T') : null,
            'recurring_schedule' => $scope === 'upcoming' ? $plan->weeklyScheduleSlots() : null,
            'recurring_days' => $scope === 'upcoming' ? $plan->schedule_days : null,
            'recurring_start_time' => $scope === 'upcoming' ? $plan->schedule_start_time : null,
            'recurring_end_time' => $scope === 'upcoming' ? $plan->schedule_end_time : null,
            'recurring_starts_on' => $scope === 'upcoming' ? now($plan->timezone ?: config('app.timezone'))->toDateString() : null,
            'recurring_ends_on' => $scope === 'upcoming' ? $plan->ends_on : null])->saveQuietly();
        if ($request->recipient) {
            $recipient = $request->recipient->replicate();
            $recipient->care_request_id = $replacement->id;
            $recipient->save();
        }
        if ($request->thirdPartyContact) {
            $contact = $request->thirdPartyContact->replicate();
            $contact->care_request_id = $replacement->id;
            $contact->save();
        }
        $replacement->tasks()->sync($request->tasks->mapWithKeys(fn ($task) => [$task->id => ['task_note' => $task->pivot->task_note]])->all());

        return $replacement;
    }

    /** Called inside the hiring transaction so shared care cannot be double-booked. */
    public function linkReplacementBooking(CareBooking $booking, CareRequest $request): void
    {
        if (! $request->replacement_for_booking_id || $request->isRecurring()) {
            return;
        }
        $original = CareBooking::findOrFail($request->replacement_for_booking_id);
        if ($original->care_arrangement_need_id) {
            $need = CareArrangementNeed::lockForUpdate()->findOrFail($original->care_arrangement_need_id);
            if ($original->status === CareBooking::STATUS_COMPLETED && $original->replacement_released_at) {
                $need = CareArrangementNeed::firstOrCreate(['care_arrangement_id' => $need->care_arrangement_id, 'need_key' => 'replacement:'.$original->id],
                    ['starts_at' => $request->requested_start_at, 'ends_at' => $request->requested_end_at, 'status' => 'needed']);
            }
            $this->ensure(! $need->bookings()->where('status', '!=', CareBooking::STATUS_CANCELLED)->exists(),
                'This visit already has a replacement caregiver. Refresh the request.');
            $booking->forceFill(['care_arrangement_need_id' => $need->id])->save();
        }
    }

    private function notify(CareBooking $visit, CareRequest $replacement, string $scope): void
    {
        $description = $scope === 'upcoming' ? 'the upcoming visits in this recurring agreement' : 'the visit on '.$visit->scheduled_start_at->format('M j, Y g:i A');
        foreach ([$visit->caregiver, $visit->family] as $recipient) {
            if (! $recipient) {
                continue;
            }
            app(MarketplaceNotificationService::class)->notify(
                recipients: $recipient, eventKey: MarketplaceEvent::SHIFT_CANCELLED,
                title: 'Caregiver assignment updated', body: 'The LoLo care team removed the caregiver from '.$description.'. The care is open for a replacement.',
                url: $recipient->role === 'caregiver' ? route('caregiver.shifts.index') : route('family.requests.show', $replacement),
                payload: ['care_booking_id' => $visit->id, 'care_request_id' => $replacement->id], subject: $visit,
                dedupeKey: self::EVENT.':'.$visit->id.':'.$recipient->id,
            );
        }
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['caregiverRemoval' => $message]);
        }
    }
}
