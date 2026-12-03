<?php

namespace App\Services\CustomerCare;

use App\Jobs\ReleaseRemovedRequestPayment;
use App\Models\CareArrangement;
use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CarePlanEvent;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\Booking\BookingTrustService;
use App\Services\CareHours\PrepaidBookingFundingService;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Support\MarketplaceEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ManagedCareRequestRemovalService
{
    public function remove(User $actor, CareRequest $request, string $reason = ''): void
    {
        CustomerCareAccess::authorize($actor);
        abort_unless($actor->fresh()->canAccessCareRequests(), 403);
        $reason = trim($reason) ?: 'The care team ended care and removed this request.';
        Validator::make(['reason' => $reason], ['reason' => ['string', 'max:2000']])->validate();

        DB::transaction(function () use ($actor, $request, $reason): void {
            $request = CareRequest::lockForUpdate()->findOrFail($request->id);
            abort_unless($request->staff_managed, 403);
            if ($request->staff_archived_at) {
                return;
            }
            $arrangements = CareArrangement::where('source_care_request_id', $request->id)
                ->where('family_account_id', $request->family_account_id)->lockForUpdate()->get();
            $plans = CarePlan::forSourceRequest($request)->where('family_account_id', $request->family_account_id)
                ->orderBy('id')->lockForUpdate()->get();
            $bookings = CareBooking::where('family_account_id', $request->family_account_id)
                ->where(fn ($query) => $query->where('care_request_id', $request->id)->orWhereIn('care_plan_id', $plans->modelKeys()))
                ->orderBy('id')->lockForUpdate()->get();

            $caregiverIds = collect();
            foreach ($arrangements as $arrangement) {
                $arrangement->update(['status' => 'ended']);
                $arrangement->needs()->where('ends_at', '>', now())->get()->each(function ($need) use ($actor): void {
                    $need->update(['status' => 'waived']);
                    $need->offers()->where('status', 'pending')->get()->each(fn ($offer) => $offer->update([
                        'status' => 'cancelled', 'responded_at' => now(), 'responded_by_user_id' => $actor->id,
                    ]));
                });
            }
            foreach ($plans as $plan) {
                if (! in_array($plan->status, ['ended', 'cancelled', 'declined', 'expired'], true)) {
                    $previousStatus = $plan->status;
                    $plan->update(['status' => CarePlan::STATUS_ENDED, 'ended_at' => now(), 'resumes_on' => null]);
                    CarePlanEvent::create(['care_plan_id' => $plan->id, 'actor_user_id' => $actor->id,
                        'event_type' => 'staff_request_removed', 'reason' => $reason,
                        'payload' => ['previous_status' => $previousStatus, 'care_request_id' => $request->id]]);
                    $caregiverIds->push($plan->caregiver_user_id);
                }
                $plan->scheduleChanges()->where('status', 'pending')->get()->each(fn ($change) => $change->update([
                    'status' => 'cancelled', 'responded_at' => now(), 'responded_by_user_id' => $actor->id,
                ]));
            }

            $cancelled = [];
            $stopped = [];
            $funding = app(PrepaidBookingFundingService::class);
            foreach ($bookings as $booking) {
                $previousStatus = $booking->status;
                if (in_array($booking->status, ['scheduled', 'in_progress', 'paused'], true)) {
                    $hasRecordedCare = in_array($booking->status, ['in_progress', 'paused'], true)
                        || $booking->started_at || $booking->paused_at || $booking->total_paused_seconds
                        || $booking->completed_at || $booking->worked_minutes
                        || $booking->timesheet_submitted_at || $booking->family_confirmed_at;
                    if ($hasRecordedCare) {
                        $pausedSeconds = (int) $booking->total_paused_seconds
                            + ($booking->paused_at ? max(0, (int) $booking->paused_at->diffInSeconds(now())) : 0);
                        $completedAt = $booking->completed_at ?: now();
                        $booking->update([
                            'status' => $booking->dispute_status === 'open' ? 'disputed' : 'completed',
                            'completed_at' => $completedAt, 'paused_at' => null, 'total_paused_seconds' => $pausedSeconds,
                            'worked_minutes' => $booking->worked_minutes ?? ($booking->started_at
                                ? max(0, (int) floor(($booking->started_at->diffInSeconds($completedAt) - $pausedSeconds) / 60)) : null),
                            'timesheet_submitted_at' => $booking->timesheet_submitted_at ?: now(),
                        ]);
                        $stopped[] = $booking->id;
                    } else {
                        $booking->update(['status' => CareBooking::STATUS_CANCELLED, 'cancelled_at' => now(),
                            'cancelled_by_user_id' => $actor->id, 'cancellation_reason' => $reason]);
                        $cancelled[] = $booking->id;
                        if ($booking->dispute_status === 'open' || $booking->timeCorrections()->active()->exists()) {
                            // Keep funding attached while claimed hours or payment are under review.
                        } elseif ($funding->isPrepaid($booking)) {
                            // Only unused reservations are returned; no worked hours are approved here.
                            $funding->release($booking);
                        } else {
                            ReleaseRemovedRequestPayment::dispatch($booking->id);
                        }
                    }
                    $caregiverIds->push($booking->caregiver_user_id);
                    app(BookingTrustService::class)->recordEvent($booking, $actor->id, $actor->role, 'staff_request_removed', [
                        'care_request_id' => $request->id, 'previous_status' => $previousStatus, 'reason' => $reason,
                    ]);
                }
                $booking->changeRequests()->where('status', 'pending')->get()->each(fn ($change) => $change->update([
                    'status' => 'withdrawn', 'resolved_at' => now(), 'resolved_by_user_id' => $actor->id,
                    'resolution_note' => 'Care ended and the request was removed. '.$reason,
                ]));
            }

            // Close the root posting and its generated visit/assignment postings together.
            $requestIds = collect([$request->id])->merge($plans->pluck('source_care_request_id'))
                ->merge($bookings->pluck('care_request_id'))->filter()->unique();
            foreach (CareRequest::where('family_account_id', $request->family_account_id)->whereIn('id', $requestIds)->orderBy('id')->lockForUpdate()->get() as $posting) {
                foreach ($posting->applications()->whereIn('status', ['applied', 'shortlisted'])->get() as $application) {
                    $caregiverIds->push($application->caregiver_user_id);
                    $application->update(['status' => 'not_selected']);
                }
                foreach ($posting->invitations()->where('status', 'pending')->get() as $invitation) {
                    $caregiverIds->push($invitation->caregiver_user_id);
                    $invitation->update(['status' => 'cancelled', 'expires_at' => now()]);
                }
                $posting->update(['status' => CareRequest::STATUS_CANCELLED, 'staff_archived_at' => now()]);
            }
            app(ManagedCareService::class)->audit($actor, $request, 'request_removed_with_care', $reason, [
                'request_ids' => $requestIds->values()->all(), 'plan_ids' => $plans->modelKeys(),
                'cancelled_booking_ids' => $cancelled, 'stopped_booking_ids' => $stopped,
                'preserved_booking_ids' => $bookings->modelKeys(),
            ]);
            $ids = $caregiverIds->filter()->unique()->values()->all();
            DB::afterCommit(function () use ($request, $ids): void {
                $caregivers = User::whereIn('id', $ids)->get();
                if ($caregivers->isNotEmpty()) {
                    app(MarketplaceNotificationService::class)->notify(
                        recipients: $caregivers, eventKey: MarketplaceEvent::CARE_REQUEST_WITHDRAWN,
                        title: 'Care request closed by the care team',
                        body: 'The care team ended this request and cancelled its remaining visits. Recorded care and payment history remain available for review.',
                        url: route('caregiver.work-inbox.index'), payload: ['care_request_id' => $request->id], subject: $request,
                        dedupeKey: 'staff-request-removed:'.$request->id,
                    );
                }
            });
        }, 3);
    }
}
