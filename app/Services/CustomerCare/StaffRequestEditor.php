<?php

namespace App\Services\CustomerCare;

use App\Models\CareArrangement;
use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\Booking\BookingTrustService;
use App\Services\Booking\StaffCaregiverRemovalService;
use App\Services\CareHours\PrepaidBookingFundingService;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Services\RegularCare\CarePlanOccurrenceService;
use App\Services\RegularCare\SharedCareService;
use App\Support\MarketplaceEvent;
use App\Support\WeeklySchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Staff corrections preserve ownership, notification policy and completed care. */
class StaffRequestEditor
{
    public const DETAILS = ['title', 'scope_of_work', 'home_access_notes', 'address_line1', 'address_line2', 'city', 'state', 'zip'];

    public function authorize(User $actor, CareRequest $request): void
    {
        CustomerCareAccess::authorize($actor);
        abort_unless($actor->fresh()?->canAccessCareRequests(), 403);
        abort_if($request->staff_archived_at, 409);
    }

    public function form(CareRequest $request): array
    {
        $request->load('recipient', 'tasks');

        return $request->only(self::DETAILS) + [
            'recipient_name' => $request->recipient?->full_name ?? $request->family->name,
            'care_notes' => $request->recipient?->care_notes ?? '',
            'tasks' => $request->tasks->modelKeys(),
            'request_type' => $request->request_type,
            'start' => ($request->booking?->scheduled_start_at ?? $request->requested_start_at)?->format('Y-m-d\TH:i'),
            'end' => ($request->booking?->scheduled_end_at ?? $request->requested_end_at)?->format('Y-m-d\TH:i'),
            'slots' => $request->recurringScheduleSlots(),
            'starts_on' => $request->recurring_starts_on?->toDateString(),
            'ends_on' => $request->recurring_ends_on?->toDateString(),
        ];
    }

    public function version(CareRequest $request): string
    {
        return hash('sha256', json_encode([$this->form($request), $request->status,
            $request->booking?->only(['id', 'status', 'caregiver_user_id']),
            CarePlan::forSourceRequest($request)->get()->map->only(['id', 'status', 'schedule_slots', 'starts_on', 'ends_on', 'schedule_version']),
        ], JSON_THROW_ON_ERROR));
    }

    public function save(User $actor, CareRequest $request, array $input, string $version): CareRequest
    {
        $this->authorize($actor, $request->fresh());
        $data = Validator::make($input, [
            'title' => 'required|string|max:180', 'scope_of_work' => 'required|string|max:5000',
            'home_access_notes' => 'nullable|string|max:2000', 'recipient_name' => 'required|string|max:160',
            'care_notes' => 'nullable|string|max:5000', 'address_line1' => 'required|string|max:255',
            'address_line2' => 'nullable|string|max:255', 'city' => 'required|string|max:120',
            'state' => 'required|string|size:2', 'zip' => ['required', 'regex:/^\d{5}(-\d{4})?$/'],
            'tasks' => 'required|array|min:1', 'tasks.*' => ['integer', 'distinct', Rule::exists('care_tasks', 'id')],
            'request_type' => ['required', Rule::in(['one_time', 'recurring'])],
        ])->validate();

        return DB::transaction(function () use ($actor, $request, $input, $data, $version) {
            $request = CareRequest::lockForUpdate()->findOrFail($request->id);
            $this->authorize($actor, $request);
            $this->ensure(hash_equals($this->version($request), $version), 'This request changed while you were editing. Reopen Edit request to load the latest version.');
            $before = $this->form($request);
            $plans = CarePlan::forSourceRequest($request)->whereIn('status', ['active', 'payment_attention', 'paused'])->lockForUpdate()->get();
            $this->ensure($data['request_type'] === $request->request_type || ($plans->isEmpty() && ! $request->booking),
                'Remove the current assignment before switching between one-time and recurring care.');
            $request->fill(array_intersect_key($data, array_flip(self::DETAILS)));
            if ($request->isDirty(['address_line1', 'address_line2', 'city', 'state', 'zip'])) {
                $request->fill(['lat' => null, 'lng' => null]);
            }
            $request->save();
            $recipient = $request->recipient()->firstOrNew([], ['relationship_to_family' => 'Other']);
            $recipient->fill(['full_name' => $data['recipient_name'], 'care_notes' => $data['care_notes'] ?? null])->save();
            // sync keeps notes on retained tasks.
            $request->tasks()->sync($data['tasks']);
            $request->load('recipient', 'tasks');
            foreach ($plans as $plan) {
                $plan->update(['title' => $request->title, 'care_notes' => $data['care_notes'] ?: $request->scope_of_work,
                    'metadata' => array_replace($plan->metadata ?? [], ['home_access_notes' => $request->home_access_notes, 'staff_scope_of_work' => $request->scope_of_work]),
                    'recipient_snapshot' => array_replace($plan->recipient_snapshot ?? [], ['full_name' => $data['recipient_name'], 'care_notes' => $data['care_notes'] ?? null]),
                    'address_snapshot' => $request->only(['address_line1', 'address_line2', 'city', 'state', 'zip', 'lat', 'lng']),
                    'task_snapshot' => $request->tasks->map(fn ($task) => ['id' => $task->id, 'name' => $task->name, 'task_note' => $task->pivot->task_note])->all()]);
            }
            if ($data['request_type'] === 'recurring') {
                $schedule = $this->schedule($input);
                $changed = $before['request_type'] !== 'recurring' || $schedule['slots'] !== WeeklySchedule::normalize($before['slots'])
                    || $schedule['starts_on'] !== $before['starts_on'] || $schedule['ends_on'] !== $before['ends_on'];
                if ($changed) {
                    foreach ($plans as $plan) {
                        $slots = $plan->care_arrangement_id
                            ? array_values(array_filter($schedule['slots'], fn ($slot) => in_array($slot['day'], $plan->schedule_days))) : $schedule['slots'];
                        $this->updatePlan($actor, $plan, $schedule, $slots);
                    }
                    $first = WeeklySchedule::first($schedule['slots']);
                    $request->update(['request_type' => 'recurring', 'recurring_schedule' => $schedule['slots'],
                        'recurring_days' => WeeklySchedule::days($schedule['slots']), 'recurring_start_time' => $first['start_time'],
                        'recurring_end_time' => $first['end_time'], 'recurring_starts_on' => $schedule['starts_on'], 'recurring_ends_on' => $schedule['ends_on']]);
                    if ($arrangement = $request->careArrangement) {
                        $arrangement->update(['schedule_slots' => $schedule['slots'], 'starts_on' => $schedule['starts_on'], 'ends_on' => $schedule['ends_on']]);
                        app(SharedCareService::class)->syncNeeds($arrangement->fresh(), now(), now()->addWeeks(6));
                        app(SharedCareService::class)->refreshRecruitment($arrangement->fresh());
                    }
                }
            } elseif ($before['request_type'] !== 'one_time' || ($input['start'] ?? '') !== $before['start'] || ($input['end'] ?? '') !== $before['end']) {
                [$start, $end] = $this->times($input);
                if ($booking = $request->booking) {
                    $this->moveVisit($actor, $booking, $start, $end);
                }
                $request->update(['request_type' => 'one_time', 'requested_start_at' => $start, 'requested_end_at' => $end]);
            }
            $visits = app(StaffCaregiverRemovalService::class)->bookingsForRequest($request)
                ->whereIn('status', ['scheduled', 'in_progress', 'paused'])->with('careRequest')->get();
            foreach ($visits as $visit) {
                if ($visit->care_request_id !== $request->id) {
                    $visit->careRequest->update($request->only(self::DETAILS) + ['requested_start_at' => $visit->scheduled_start_at, 'requested_end_at' => $visit->scheduled_end_at]);
                    $recipient = $visit->careRequest->recipient()->firstOrNew([], ['relationship_to_family' => $request->recipient->relationship_to_family]);
                    $recipient->fill(['full_name' => $data['recipient_name'], 'care_notes' => $data['care_notes'] ?? null])->save();
                    $visit->careRequest->tasks()->sync($data['tasks']);
                }
                if ($visit->application) {
                    $snapshot = app(BookingTrustService::class)->buildAgreementSnapshot($visit->careRequest->fresh(['tasks', 'recipient']), $visit->application);
                    $visit->update(['agreement_snapshot' => array_replace($visit->agreement_snapshot ?? [], array_intersect_key($snapshot,
                        array_flip(['title', 'scope_of_work', 'home_access_notes', 'address', 'services', 'recipient'])))]);
                    app(BookingTrustService::class)->seedTaskChecks($visit, $visit->careRequest->fresh('tasks'));
                    $visit->taskChecks()->whereNotIn('care_task_id', $data['tasks'])->whereNull('completed_at')->delete();
                }
            }
            $after = $this->form($request->fresh());
            $id = app(ManagedCareService::class)->audit($actor, $request, 'request_updated', metadata: ['before' => $before, 'after' => $after]);
            app(\App\Services\Ops\ManagedCareOpsRecorder::class)->detailsSaved($request, $actor, $id);
            foreach ($visits->unique('caregiver_user_id') as $visit) {
                DB::afterCommit(fn () => $this->notify($visit, 'Care details updated'));
            }

            return $request->fresh();
        });
    }

    public function reschedule(User $actor, CareRequest $request, int $bookingId, string $scope, array $input): void
    {
        $this->authorize($actor, $request->fresh());
        $this->ensure(in_array($scope, ['visit', 'upcoming'], true), 'Choose this visit or all upcoming visits.');
        DB::transaction(function () use ($actor, $request, $bookingId, $scope, $input) {
            $request = CareRequest::lockForUpdate()->findOrFail($request->id);
            $this->authorize($actor, $request);
            $booking = app(StaffCaregiverRemovalService::class)->bookingsForRequest($request)->lockForUpdate()->findOrFail($bookingId);
            if ($scope === 'upcoming') {
                $this->ensure($booking->care_plan_id !== null, 'Only recurring care has an upcoming schedule.');
                $plan = CarePlan::lockForUpdate()->findOrFail($booking->care_plan_id);
                $previousDays = $plan->schedule_days;
                $schedule = $this->schedule($input);
                $this->updatePlan($actor, $plan, $schedule, $schedule['slots']);
                $arrangement = $plan->care_arrangement_id ? CareArrangement::findOrFail($plan->care_arrangement_id) : null;
                $source = $arrangement?->sourceRequest ?? $plan->sourceCareRequest;
                if ($source) {
                    $slots = $plan->care_arrangement_id
                        ? array_values(array_merge(array_filter($source->recurringScheduleSlots(), fn ($slot) => ! in_array($slot['day'], $previousDays)), $schedule['slots']))
                        : $schedule['slots'];
                    $slots = WeeklySchedule::normalize($slots);
                    $first = WeeklySchedule::first($slots);
                    $source->update(['recurring_schedule' => $slots, 'recurring_days' => WeeklySchedule::days($slots),
                        'recurring_start_time' => $first['start_time'], 'recurring_end_time' => $first['end_time'],
                        ...($plan->care_arrangement_id ? [] : ['recurring_starts_on' => $schedule['starts_on'], 'recurring_ends_on' => $schedule['ends_on']])]);
                    if ($plan->care_arrangement_id) {
                        $arrangement->update(['schedule_slots' => $slots]);
                        app(SharedCareService::class)->refreshRecruitment($arrangement->fresh());
                    }
                }
            } else {
                [$start, $end] = $this->times($input);
                $this->moveVisit($actor, $booking, $start, $end);
            }
            app(ManagedCareService::class)->audit($actor, $request, 'visit_rescheduled', metadata: ['booking_id' => $bookingId, 'scope' => $scope]);
            DB::afterCommit(fn () => $this->notify($booking, 'Care schedule updated'));
        });
    }

    private function moveVisit(User $actor, CareBooking $booking, Carbon $start, Carbon $end): void
    {
        $this->ensure($booking->status === 'scheduled' && ! $booking->started_at && ! $booking->replacement_released_at, 'Only an unstarted visit can be rescheduled.');
        User::lockForUpdate()->findOrFail($booking->caregiver_user_id);
        $arrangementId = $booking->carePlan?->care_arrangement_id;
        $recipientId = $booking->carePlan?->care_recipient_profile_id;
        $this->ensure(! CareBooking::where(fn ($q) => $q->where('caregiver_user_id', $booking->caregiver_user_id)
            ->when($arrangementId, fn ($q) => $q->orWhereHas('carePlan', fn ($plan) => $plan->where('care_arrangement_id', $arrangementId)))
            ->when($recipientId, fn ($q) => $q->orWhereHas('carePlan', fn ($plan) => $plan->where('care_recipient_profile_id', $recipientId))))->whereKeyNot($booking->id)
            ->whereIn('status', ['scheduled', 'in_progress', 'paused'])->where('scheduled_start_at', '<', $end)->where('scheduled_end_at', '>', $start)->exists(),
            'This caregiver already has a visit at those times.');
        foreach (CarePlan::whereIn('status', ['active', 'payment_attention', 'paused'])->where(fn ($q) => $q->where('caregiver_user_id', $booking->caregiver_user_id)
            ->when($arrangementId, fn ($q) => $q->orWhere('care_arrangement_id', $arrangementId))
            ->when($recipientId, fn ($q) => $q->orWhere('care_recipient_profile_id', $recipientId)))->get() as $commitment) {
            if ($commitment->id === $booking->care_plan_id && $start->copy()->setTimezone($commitment->timezone)->toDateString() === $booking->scheduled_start_at->copy()->setTimezone($commitment->timezone)->toDateString()) {
                continue;
            }
            $this->ensure(! app(CarePlanOccurrenceService::class)->overlapsScheduledRegularOccurrence($commitment, $start, $end), 'These times overlap the caregiver’s recurring schedule.');
        }
        $before = $booking->only(['scheduled_start_at', 'scheduled_end_at']);
        $booking->update(['scheduled_start_at' => $start, 'scheduled_end_at' => $end, 'expected_minutes' => (int) $start->diffInMinutes($end),
            'last_rescheduled_at' => now(), 'last_reschedule_reason' => 'Customer Success: schedule updated.']);
        app(PrepaidBookingFundingService::class)->protectScheduleChange($booking);
        if ($booking->care_arrangement_need_id) {
            \App\Models\CareArrangementNeed::whereKey($booking->care_arrangement_need_id)->update(['starts_at' => $start, 'ends_at' => $end]);
        }
        if (! $booking->careRequest->isRecurring()) {
            $booking->careRequest->update(['requested_start_at' => $start, 'requested_end_at' => $end]);
        }
        app(BookingTrustService::class)->recordEvent($booking, $actor->id, $actor->role, 'staff_rescheduled_visit', ['before' => $before]);
    }

    private function updatePlan(User $actor, CarePlan $plan, array $schedule, array $slots): void
    {
        $this->ensure($plan->isLive(), 'This recurring agreement has ended.');
        if ($slots === $plan->weeklyScheduleSlots() && $schedule['starts_on'] === $plan->starts_on?->toDateString() && $schedule['ends_on'] === $plan->ends_on?->toDateString()) {
            return;
        }
        User::lockForUpdate()->findOrFail($plan->caregiver_user_id);
        if ($slots) {
            app(SharedCareService::class)->assertScheduleAvailable($plan->caregiver_user_id, $plan->care_recipient_profile_id,
                $slots, max($schedule['starts_on'], now($plan->timezone)->toDateString()), $schedule['ends_on'], $plan->timezone, $plan->id, $plan->care_arrangement_id);
            foreach ($plan->generatedBookings()->whereIn('status', ['in_progress', 'paused'])->get() as $active) {
                $local = $active->scheduled_start_at->copy()->setTimezone($plan->timezone);
                $slot = WeeklySchedule::forDay($slots, $local->dayOfWeek);
                if ($slot && $local->toDateString() >= $schedule['starts_on'] && (! $schedule['ends_on'] || $local->toDateString() <= $schedule['ends_on'])) {
                    $start = $local->copy()->setTimeFromTimeString($slot['start_time']);
                    $end = $local->copy()->setTimeFromTimeString($slot['end_time']);
                    $this->ensure(! ($start->isFuture() && $start->lt($active->scheduled_end_at) && $end->gt($active->scheduled_start_at)), 'The new schedule overlaps the visit already in progress.');
                }
            }
        }
        $before = $plan->only(['schedule_slots', 'schedule_days', 'starts_on', 'ends_on']);
        $bookings = $plan->generatedBookings()->where('status', 'scheduled')->where('scheduled_start_at', '>', now())
            ->where(fn ($q) => $q->whereNull('plan_visit_kind')->orWhere('plan_visit_kind', 'regular'))->lockForUpdate()->get();
        foreach ($bookings as $booking) {
            $this->ensure(! $booking->started_at, 'A visit has already started. Refresh before changing its schedule.');
            $payment = $booking->payment;
            $this->ensure(! $payment || (! $payment->amount_captured_cents && ! $payment->transferred_at), 'A visit has recorded payment. Keep that visit and edit the remaining schedule after its review.');
            app(\App\Services\Payments\BookingPaymentService::class)->cancelForBooking($booking);
            $this->ensure(! $payment || ($payment->status === 'draft' && ! $payment->stripe_payment_intent_id) || $payment->fresh()->status === 'cancelled',
                'The previous authorization could not be released. Retry the schedule change.');
            $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by_user_id' => $actor->id,
                'cancellation_reason' => 'Schedule changed by the care team.']);
            if ($booking->care_arrangement_need_id) {
                $need = \App\Models\CareArrangementNeed::lockForUpdate()->findOrFail($booking->care_arrangement_need_id);
                $local = $booking->scheduled_start_at->copy()->setTimezone($plan->timezone);
                $slot = WeeklySchedule::forDay($slots, $local->dayOfWeek);
                $retained = $slot && $local->format('H:i') === $slot['start_time'] && $local->toDateString() >= $schedule['starts_on']
                    && (! $schedule['ends_on'] || $local->toDateString() <= $schedule['ends_on']);
                $need->update(['status' => $retained ? 'needed' : 'waived',
                    ...($retained ? ['ends_at' => $local->copy()->setTimeFromTimeString($slot['end_time'])->setTimezone(config('app.timezone'))] : [])]);
            }
        }
        $first = WeeklySchedule::first($slots);
        $plan->update(['schedule_slots' => $slots, 'schedule_days' => WeeklySchedule::days($slots),
            'schedule_start_time' => $first['start_time'] ?? $plan->schedule_start_time,
            'schedule_end_time' => $first['end_time'] ?? $plan->schedule_end_time,
            'starts_on' => $schedule['starts_on'], 'ends_on' => $schedule['ends_on'], 'schedule_version' => $plan->schedule_version + 1,
            ...($slots ? [] : ['status' => 'ended', 'ended_at' => now()])]);
        $plan->scheduleChanges()->where('status', 'pending')->get()->each(fn ($change) => $change->update([
            'status' => 'withdrawn', 'responded_at' => now(), 'responded_by_user_id' => $actor->id]));
        // A later edit can restore a slot removed by an earlier staff schedule edit.
        // Explicit skips and caregiver replacements retain their separate suppression.
        foreach ($plan->generatedBookings()->where('status', 'cancelled')->where('cancellation_reason', 'Schedule changed by the care team.')
            ->where('scheduled_start_at', '>', now())->whereNotNull('care_arrangement_need_id')->get() as $previous) {
            $local = $previous->scheduled_start_at->copy()->setTimezone($plan->timezone);
            $slot = WeeklySchedule::forDay($slots, $local->dayOfWeek);
            if ($slot && $local->format('H:i') === $slot['start_time'] && $local->toDateString() >= $schedule['starts_on']
                && (! $schedule['ends_on'] || $local->toDateString() <= $schedule['ends_on'])) {
                \App\Models\CareArrangementNeed::whereKey($previous->care_arrangement_need_id)->update(['status' => 'needed',
                    'ends_at' => $local->copy()->setTimeFromTimeString($slot['end_time'])->setTimezone(config('app.timezone'))]);
            }
        }
        app(CarePlanOccurrenceService::class)->materialize($plan->fresh());
        app(\App\Services\RegularCare\CarePlanPaymentWindowService::class)->preparePlan($plan->fresh());
        \App\Models\CarePlanEvent::create(['care_plan_id' => $plan->id, 'actor_user_id' => $actor->id,
            'event_type' => 'staff_schedule_updated', 'payload' => ['before' => $before, 'after' => $schedule]]);
    }

    private function schedule(array $input): array
    {
        $data = Validator::make($input, ['slots' => 'required|array|min:1|max:7', 'slots.*.day' => 'required|integer|between:0,6|distinct',
            'slots.*.start_time' => 'required|date_format:H:i', 'slots.*.end_time' => 'required|date_format:H:i',
            'starts_on' => 'required|date', 'ends_on' => 'nullable|date|after_or_equal:starts_on'])->validate();
        $slots = WeeklySchedule::normalize($data['slots']);
        $this->ensure(count($slots) === count($data['slots']), 'Each care day needs an end time after its start time.');

        return ['slots' => $slots, 'starts_on' => $data['starts_on'], 'ends_on' => ($data['ends_on'] ?? null) ?: null];
    }

    private function times(array $input): array
    {
        $data = Validator::make($input, ['start' => 'required|date|after:now', 'end' => 'required|date|after:start'])->validate();

        return [Carbon::parse($data['start']), Carbon::parse($data['end'])];
    }

    private function notify(CareBooking $booking, string $title): void
    {
        app(MarketplaceNotificationService::class)->notify(recipients: $booking->caregiver, eventKey: MarketplaceEvent::BOOKING_CHANGE_ACCEPTED,
            title: $title, body: 'The care team updated your care assignment. Open the care details to review the changes.',
            url: route('care-requests.apply', $booking->care_request_id), subject: $booking, payload: ['care_booking_id' => $booking->id]);
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['edit' => $message]);
        }
    }
}
