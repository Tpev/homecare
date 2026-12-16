<?php

namespace App\Services\CustomerCare;

use App\Models\CareBooking;
use App\Models\CareHourAllocation;
use App\Models\CarePlan;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Collection;

final class PastVisitReview
{
    /** Never treat a missing check-in as proof that no service was provided. */
    public function inspect(Collection $bookings, CleanupReview $review, bool $lock = false): void
    {
        if ($bookings->isEmpty()) {
            return;
        }

        $relations = ['payment', 'paymentOperations', 'careHourFunding', 'careHourSettlement', 'payoutItem',
            'timeCorrections', 'changeRequests', 'corrections', 'incidents', 'taskChecks', 'reviews'];
        $bookings->load(['caregiver:id,name', 'family:id,name', 'careRequest:id,status,family_account_id,staff_archived_at',
            'carePlan:id,status,source_care_request_id,source_care_booking_id,next_booking_id,family_account_id',
            ...array_fill_keys($relations, fn ($q) => $q->when($lock, fn ($q) => $q->lockForUpdate()))]);

        $ids = $bookings->modelKeys();
        $allocations = CareHourAllocation::whereIn('care_booking_id', $ids)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $tickets = SupportTicket::whereIn('care_booking_id', $ids)->whereNotIn('status', ['resolved', 'closed'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $sources = CarePlan::whereIn('source_care_booking_id', $ids)->orWhereIn('next_booking_id', $ids)
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        foreach ([$bookings, $allocations, $tickets, $sources] as $records) {
            $review->watch($records);
        }

        foreach ($bookings as $b) {
            foreach ($relations as $relation) {
                $related = $b->{$relation};
                if ($related) {
                    $review->watch($related instanceof Collection ? $related : [$related]);
                }
            }

            $issues = [];
            $cancel = $b->status === 'scheduled';
            $money = $b->payment ? 'Card #'.$b->payment->id.' · '.$b->payment->status : 'No card record';
            $reserved = $allocations->where('care_booking_id', $b->id)->where('status', 'reserved')->sum('minutes');
            if ($b->careHourFunding || $b->careHourSettlement || $reserved) {
                $money .= ' · Prepaid '.($b->careHourSettlement?->status ?? $b->careHourFunding?->status).' · '.$reserved.' min reserved';
            }
            if ($cancel) {
                $issues = $this->protection($b);
                if ($allocations->contains('care_booking_id', $b->id)) {
                    $issues[] = 'Prepaid allocation';
                }
                foreach ($sources as $plan) {
                    if (in_array($b->id, [$plan->source_care_booking_id, $plan->next_booking_id])
                        && ! in_array($plan->status, ['ended', 'cancelled', 'expired', 'declined'])) {
                        $issues[] = 'Source or next visit of plan #'.$plan->id;
                    }
                }
            } elseif (! $review->root || ! in_array($b->status, ['completed', 'reviewed', 'cancelled'])) {
                $issues[] = 'Live or unresolved visit';
            } elseif ($b->status !== 'cancelled' && ! $b->family_confirmed_at) {
                $issues[] = 'Hours awaiting approval';
            }
            if (! $b->careRequest || $b->family_account_id != $b->careRequest->family_account_id
                || ($b->care_plan_id && $b->carePlan?->family_account_id != $b->family_account_id)) {
                $issues[] = 'Check household links';
            }
            if ($b->dispute_status === 'open' || $b->timeCorrections->whereIn('status', \App\Models\CareBookingTimeCorrection::activeStatuses())->isNotEmpty()
                || $b->changeRequests->contains('status', 'pending') || $b->corrections->whereIn('status', ['pending', 'processing', 'requires_action'])->isNotEmpty()) {
                $issues[] = 'Pending change, dispute or correction';
            }
            foreach ($tickets->where('care_booking_id', $b->id) as $ticket) {
                $issues[] = 'Open ticket #'.$ticket->id;
            }
            $review->visits[$b->id] = [
                'id' => $b->id, 'request' => $b->care_request_id, 'plan' => $b->care_plan_id,
                'family' => $b->family?->name, 'caregiver' => $b->caregiver?->name,
                'start' => $b->scheduled_start_at?->format('M j, Y H:i'), 'end' => $b->scheduled_end_at?->format('M j H:i'),
                'status' => $b->status, 'money' => $money, 'issues' => $issues,
                'action' => $issues ? 'Review' : ($cancel ? 'Cancel' : 'Keep'),
            ];
            if ($issues) {
                $review->blocked[] = 'Visit #'.$b->id.' · '.implode(', ', $issues);
            } elseif ($cancel) {
                $review->change($b, 'Visit', 'cancelled', 'Past schedule only. No no-show or late cancellation penalty.');
            }
        }
    }

    private function protection(CareBooking $b): array
    {
        $issues = [];
        if (! $b->scheduled_start_at || ! $b->scheduled_end_at || $b->scheduled_end_at->gte(today())
            || $b->scheduled_start_at->gte($b->scheduled_end_at)) {
            $issues[] = 'Only visits that ended before today';
        }
        if ($b->started_at || $b->paused_at || $b->total_paused_seconds || $b->completed_at || $b->worked_minutes
            || $b->family_confirmed_at || $b->timesheet_submitted_at || $b->reviewed_at || $b->check_in_override_at || $b->check_in_note
            || $b->check_in_source || $b->check_out_source || $b->check_in_lat !== null || $b->check_out_lat !== null
            || $b->check_in_lng !== null || $b->check_out_lng !== null
            || $b->check_out_note || $b->taskChecks->contains(fn ($task) => $task->completed_at || $task->is_completed || $task->notes)
            || $b->incidents->isNotEmpty() || $b->reviews->isNotEmpty() || $b->timeCorrections->isNotEmpty() || $b->corrections->isNotEmpty()) {
            $issues[] = 'Care or hours evidence';
        }
        if ($b->cancelled_at || $b->replacement_released_at || $b->dispute_opened_at || $b->late_cancel_flag || $b->no_show_flag) {
            $issues[] = 'Prior cancellation, replacement or dispute';
        }
        $payment = $b->payment;
        if ($payment && ($payment->status !== 'cancelled' || $payment->amount_captured_cents || $payment->captured_at
            || $payment->stripe_transfer_id || $payment->transferred_at || $payment->amount_refunded_cents)) {
            $issues[] = 'Card review';
        }
        if ($b->paymentOperations->contains(fn ($op) => $op->status === 'pending'
            || ($op->status === 'succeeded' && ! in_array($op->type, ['authorization', 'authorization_release'])))
            || $b->payoutItem || $b->careHourSettlement || $b->careHourFunding) {
            $issues[] = 'Payment, payout or prepaid record';
        }

        return $issues;
    }
}
