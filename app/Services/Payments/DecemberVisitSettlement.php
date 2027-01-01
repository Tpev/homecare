<?php

namespace App\Services\Payments;

use App\Models\CareBooking;
use App\Models\CareBookingChangeRequest;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use App\Models\CareHourAllocation;
use App\Models\CareHourLedgerEntry;
use App\Models\CareHourLot;
use App\Models\PaymentRecoveryLink;
use App\Models\User;
use App\Services\Booking\BookingTrustService;
use App\Services\CareHours\PrepaidBookingSettlementService;
use App\Support\MarketplacePricing;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** One-off, operator-reviewed December 2026 settlement. Never enrolled in a scheduler. */
class DecemberVisitSettlement
{
    private const CLAIM = 'december_2026_settlement_claimed';

    public const VISITS = [
        399 => [
            'label' => 'Dec 2 Gary Villano / Madison', 'account' => 3, 'family' => 335, 'caregiver' => 34,
            'start' => '2026-12-02 09:09:07', 'end' => '2026-12-02 17:10:22', 'minutes' => 481,
            'charge' => 24852, 'gross' => 21645, 'reference' => 'SHIFT-01M86WXZ87JK7Z7A9S70QTKR84',
            'payment' => 263, 'hold' => 29760, 'intent' => 'pi_3UfK3O6ewFB76RHF1YYD0rlw',
            'customer' => 'cus_UzbLWUlGKpPlYP', 'destination' => 'acct_1TuIj08FlYQsmYLO',
        ],
        555 => [
            'label' => 'Dec 18 Larry Larson / Madison', 'account' => 85, 'family' => 674, 'caregiver' => 34,
            'start' => '2026-12-18 14:02:58', 'end' => '2026-12-18 17:30:02', 'minutes' => 207,
            'charge' => 10695, 'gross' => 9315, 'reference' => 'SHIFT-01M9ZYNQGKJ5WTRKGPY8VNZRGG',
            'payment' => 317, 'hold' => 11160, 'intent' => 'pi_3UnNQt6ewFB76RHF07hv4LSb', 'plan' => 15,
            'customer' => 'cus_VlhULLY7GWt2ZH', 'destination' => 'acct_1TuIj08FlYQsmYLO',
        ],
        518 => [
            'label' => 'Dec 21 Phillip Collins / Margaleine', 'account' => 82, 'family' => 663, 'caregiver' => 349,
            'start' => '2026-12-21 17:14:58', 'end' => '2026-12-21 18:34:40', 'minutes' => 79,
            'charge' => 4082, 'gross' => 3555, 'reference' => 'SHIFT-01M98M19BZJ2Z55QJJED6C906M',
            'payment' => 324, 'hold' => 6510, 'intent' => 'pi_3UoVfj6ewFB76RHF0fT9Wwve', 'plan' => 14,
            'customer' => 'cus_Vgta44cOixARsg', 'destination' => 'acct_1UIUxkGE0jQOqi7z',
        ],
        597 => [
            'label' => 'Dec 30 Jim Zemanek / Marisol', 'account' => 106, 'family' => 798, 'caregiver' => 497,
            'start' => '2026-12-30 12:16:24', 'end' => '2026-12-30 12:58:49', 'minutes' => 42,
            'charge' => 0, 'gross' => 1680, 'reference' => 'SHIFT-01MAM7FVF7GG7KPBZN5H50Q26J',
            'destination' => 'acct_1UqDDV500PM8zomS',
        ],
    ];

    public function __construct(
        private readonly BookingPaymentService $payments,
        private readonly BookingPaymentV2Service $ledger,
        private readonly StripeClient $stripe,
        private readonly DecemberStripeReview $review,
        private readonly BookingTrustService $trust,
    ) {}

    private function require(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }

    public function preview(int $id): array
    {
        $booking = CareBooking::findOrFail($id);
        $visit = self::VISITS[$id];
        if ($booking->events()->where('event_type', self::CLAIM)->exists()
            || $booking->payoutItem || $booking->careHourSettlement || $booking->payment?->amount_captured_cents) {
            return $this->receipt($booking);
        }
        $this->checkVisit($booking, $visit);
        $this->review->check($booking, $visit);

        return ['status' => 'ready'];
    }

    private function checkVisit(CareBooking $b, array $v, ?string $renewed = null): void
    {
        $this->require($b->financial_reference === $v['reference'] && $b->family_account_id === $v['account']
            && $b->family_user_id === $v['family'] && $b->caregiver_user_id === $v['caregiver']
            && $b->familyAccount?->status === 'active' && $b->careRequest && ! $b->careRequest->staff_archived_at
            && $b->status === 'completed' && ! $b->family_confirmed_at && ! $b->auto_approval_enrolled_at
            && ! $b->auto_approval_attempted_at && ! $b->dispute_opened_at && $b->dispute_status === 'none'
            && ! $b->cancelled_at && ! $b->no_show_flag && ! $b->late_cancel_flag && ! $b->replacement_released_at
            && $b->timesheet_submitted_at?->toDateTimeString() === $v['end'] && $b->timesheet_submitted_at->lte(now()->subDay())
            && $b->started_at?->toDateTimeString() === $v['start'] && $b->completed_at?->toDateTimeString() === $v['end']
            && (int) $b->worked_minutes === $v['minutes'] && ! $b->timeCorrections()->exists() && ! $b->corrections()->exists(),
            'Visit, approval, dispute or hours changed.');
        foreach (['checked_in_by_caregiver' => 'start', 'checked_out_by_caregiver' => 'end'] as $type => $field) {
            $events = $b->events()->where('event_type', $type)->get();
            $this->require($events->count() === 1 && $events->first()->actor_user_id === $v['caregiver']
                && $events->first()->happened_at->toDateTimeString() === $v[$field], 'Original clock history changed.');
        }
        $blocked = config('services.stripe.manual_invoice_only_customers', []);
        $this->require(! in_array($b->familyAccount->stripe_customer_id, $blocked, true)
            && ! in_array($b->family?->stripe_customer_id, $blocked, true)
            && ! in_array($b->payment?->stripe_customer_id, $blocked, true), 'Invoice-only account.');
        $profile = $b->caregiver?->caregiverProfile;
        $this->require($profile?->stripe_connect_account_id === $v['destination'] && $profile->stripeConnectIsReady(),
            'Caregiver payout account changed or incomplete.');
        $this->require(! $b->payoutItem && ! $b->careHourSettlement
            && ! $b->paymentOperations()->whereNotIn('type', [Operation::TYPE_AUTHORIZATION, Operation::TYPE_AUTHORIZATION_RELEASE])->exists()
            && ! PaymentRecoveryLink::where('care_booking_id', $b->id)->whereNull('revoked_at')
                ->whereNull('completed_at')->where('expires_at', '>', now())->exists()
            && ! CareBooking::whereKeyNot($b->id)->where('family_account_id', $v['account'])
                ->where('caregiver_user_id', $v['caregiver'])->whereNull('cancelled_at')
                ->where('started_at', '<', $b->completed_at)->where('completed_at', '>', $b->started_at)->exists(),
            'Prior payment activity, active recovery link or overlapping visit.');

        $this->require($b->pricing_version === '2026-08-v2' && (int) $b->family_care_rate_cents === 3000
            && (int) $b->family_processing_fee_rate_cents === 100
            && (int) $b->caregiver_gross_rate_cents === ($b->id === 597 ? 2400 : 2700)
            && $b->caregiver_fee_policy === 'successful_charge_balance_transaction'
            && ! app(MarketplacePricing::class)->hasUnappliedAgreement($b), 'Pricing changed.');
        if ($b->id === 597) {
            $this->checkPrepaid($b);

            return;
        }

        // Two staff-managed occurrences do not carry individual family acceptance timestamps.
        // Require the specific accepted plan plus the operator's explicit off-session attestation.
        if (isset($v['plan'])) {
            $plan = $b->carePlan;
            $this->require($b->careRequest->staff_managed && $plan?->id === $v['plan'] && $plan->accepted_at
                && $plan->family_account_id === $v['account'] && $plan->family_user_id === $v['family']
                && $plan->caregiver_user_id === $v['caregiver'] && $plan->status === 'active', 'Recurring agreement changed.');
        } else {
            $this->require((bool) $b->family_terms_accepted_at, 'Missing family agreement.');
        }
        $p = $b->payment;
        $this->require(! $b->careHourFunding && ! $b->changeRequests()->where('status', 'pending')->exists()
            && $p?->id === $v['payment'] && $p->currency === 'usd' && $p->pricing_version === $b->pricing_version
            && $p->financial_reference === $v['reference'] && $p->family_account_id === $v['account']
            && $p->family_user_id === $v['family'] && $p->caregiver_user_id === $v['caregiver']
            && $p->stripe_customer_id === $v['customer'] && $b->familyAccount->stripe_customer_id === $v['customer']
            && $p->stripe_payment_method_id && ! $p->amount_captured_cents && ! $p->captured_at
            && ! $p->amount_refunded_cents && ! $p->stripe_transfer_id && ! $p->transferred_at
            && ! $p->stripe_primary_charge_id && ! $p->stripe_overage_charge_id && ! $p->stripe_overage_payment_intent_id
            && ! $p->overage_pending_cents && ! $p->amount_overage_cents && ! $p->hasPrepaidVisitHold(),
            'Card identity or payment history changed.');
        if ($renewed !== null) {
            $this->require($p->stripe_payment_intent_id === $renewed && $p->status === 'authorized'
                && data_get($p->metadata, 'authorization_purpose') === 'expired_hold'
                && (int) $p->amount_authorized_cents === $v['charge']
                && $p->attempts()->where('is_active', true)->sole()->stripe_payment_intent_id === $renewed,
                'Replacement authorization changed. Check the saved receipt.');
        } else {
            $this->require($p->status === 'cancelled' && $p->stripe_payment_intent_id === $v['intent']
                && (int) $p->amount_authorized_cents === $v['hold']
                && ! $p->attempts()->where(fn ($q) => $q->whereNotNull('captured_at')->orWhere('is_active', true)
                    ->orWhere('stripe_payment_intent_id', '!=', $v['intent'])->orWhere('status', '!=', 'cancelled'))->exists()
                && $this->payments->expiredHoldReview($b) !== null, 'Original cancelled hold or payment history changed.');
        }
        $offer = app(PaymentRecoveryService::class)->offer($b);
        $quote = $this->payments->quoteForWorkedMinutes($b, $v['minutes']);
        $this->require($offer['purpose'] === 'payment' && $offer['amount'] === $v['charge']
            && $quote['total_charge_cents'] === $v['charge'] && $quote['caregiver_gross_amount_cents'] === $v['gross'],
            'Charge or caregiver quote changed.');
    }

    private function checkPrepaid(CareBooking $b): void
    {
        $f = $b->careHourFunding;
        $this->require(! $b->payment && $b->family_terms_accepted_at && $f?->id === 48 && $f->committed_at
            && $f->status === 'ready' && $f->currency === 'usd' && $f->care_hour_account_id === 7
            && $f->account?->family_account_id === 106 && $f->account->active
            && $f->planned_minutes === 60 && $f->reserved_minutes === 60 && ! $f->shortfall_minutes
            && ! $f->shortfall_cents && ! $f->operations()->exists() && ! $b->paymentOperations()->exists(),
            'Jim’s prepaid funding changed or has additional activity.');
        $lot = CareHourLot::findOrFail(4);
        $credit = DB::table('care_hour_manual_credits')->where('care_hour_lot_id', 4)->sole();
        $this->require($lot->care_hour_account_id === 7 && ! $lot->care_hour_purchase_id
            && $lot->status === 'available' && $lot->total_minutes === 300 && $lot->paid_minutes === 300
            && $lot->processing_fee_cents === 15020 && $credit->id === 4 && $credit->family_account_id === 106
            && $credit->amount_cents === 15500 && $credit->minutes === 300
            && strtolower($credit->reference) === strtolower(DecemberStripeReview::PACKAGE),
            'Manual credit or original fee changed.');
        $active = CareHourAllocation::whereIn('status', ['used', 'reserved'])
            ->where(fn ($q) => $q->where('care_hour_lot_id', 4)->orWhere('care_booking_id', 597))->get();
        $a = $active->first();
        $this->require($active->count() === 1 && $a->care_hour_lot_id === 4 && $a->care_booking_id === 597
            && $a->care_hour_account_id === 7 && $a->status === 'reserved' && $a->start_minute === 0 && $a->minutes === 60,
            'The 60-minute reservation changed or someone else used this lot.');
        $pending = $b->changeRequests()->where('status', 'pending')->get();
        $change = $pending->first();
        $this->require($pending->count() === 1 && $change->id === 33 && $change->requester_user_id === 798
            && $change->type === 'reschedule' && $change->proposed_start_at?->toDateTimeString() === '2026-12-30 13:00:00'
            && $change->proposed_end_at?->toDateTimeString() === '2026-12-30 16:00:00'
            && $b->scheduled_start_at?->toDateTimeString() === '2026-12-30 13:00:00'
            && $b->scheduled_end_at?->toDateTimeString() === '2026-12-30 14:00:00'
            && $b->events()->where('event_type', 'staff_rescheduled_visit')->exists(),
            'Reschedule request #33 or schedule changed.');
        $quote = $this->payments->quoteForWorkedMinutes($b, 42);
        $this->require($quote['total_charge_cents'] === 0 && ($quote['care_hours']['restore_minutes'] ?? null) === 18
            && $quote['caregiver_amount_cents'] === 1680, 'Prepaid quote changed.');
    }

    private function locked(int $id): CareBooking
    {
        $b = CareBooking::lockForUpdate()->findOrFail($id);
        $b->setRelation('payment', $b->payment()->lockForUpdate()->first());
        $b->setRelation('familyAccount', $b->familyAccount()->lockForUpdate()->firstOrFail());
        $b->caregiver->setRelation('caregiverProfile', $b->caregiver->caregiverProfile()->lockForUpdate()->firstOrFail());
        if ($id === 597) {
            $b->setRelation('careHourFunding', $b->careHourFunding()->lockForUpdate()->firstOrFail());
            $b->careHourFunding->account()->lockForUpdate()->firstOrFail();
            CareHourLot::lockForUpdate()->findOrFail(4);
            $b->changeRequests()->lockForUpdate()->get();
        }

        return $b;
    }

    public function apply(int $id, User $admin): array
    {
        $this->require(isset(self::VISITS[$id]) && app()->runningInConsole() && $admin->fresh()?->isAdministrator()
            && (DB::transactionLevel() === 0 || (app()->runningUnitTests() && DB::transactionLevel() === 1)),
            'Requires a standalone administrator command.');
        $v = self::VISITS[$id];
        // Recheck after the interactive prompt. Commit an irreversible single-use claim BEFORE
        // asking for a new hold. A crash or uncertain provider response blocks all future sends.
        $checked = CareBooking::findOrFail($id);
        $this->require(! $checked->events()->where('event_type', self::CLAIM)->exists(), 'Already attempted. Check receipts.');
        $this->checkVisit($checked, $v);
        $this->review->check($checked, $v);
        $method = $checked->payment?->stripe_payment_method_id;
        DB::transaction(function () use ($id, $v, $admin, $method) {
            $b = $this->locked($id);
            $this->require(! $b->events()->where('event_type', self::CLAIM)->exists(), 'Already claimed.');
            $this->checkVisit($b, $v);
            $this->require($b->payment?->stripe_payment_method_id === $method, 'Card changed during review.');
            $this->trust->recordEvent($b, $admin->id, 'admin', self::CLAIM, [
                'original_intent' => $v['intent'] ?? null, 'minutes' => $v['minutes'],
                'charge_cents' => $v['charge'], 'gross_cents' => $v['gross'],
                'operator_confirmed_hours_and_no_outside_payment' => true,
                'operator_confirmed_saved_card_permission' => $id !== 597,
            ]);
        });

        if ($id === 597) {
            $this->settlePrepaid($admin);
        } else {
            $this->settleCard($id, $v, $admin, $method);
        }

        return $this->receipt(CareBooking::findOrFail($id));
    }

    private function settleCard(int $id, array $v, User $admin, string $method): void
    {
        // Keep the family's checkout and terms untouched. Use the same reviewed hold key,
        // Stripe invoice-only guard, immutable attempt and V2 capture/transfer ledger.
        $newId = DB::transaction(function () use ($id, $v, $admin, $method) {
            $b = $this->locked($id);
            $this->checkVisit($b, $v);
            $p = $b->payment;
            $this->require($p->stripe_payment_method_id === $method, 'Card changed after review.');
            $revision = 'expired-hold:'.$this->payments->expiredHoldReview($b);
            $key = hash('sha256', implode('|', [$id, $revision, $v['charge'], 'usd', $method]));
            $intent = $this->stripe->createManualAuthorization(
                $b, $v['customer'], $method, $v['charge'], 'usd', 'booking-renew-'.$key
            );
            $new = $intent['payment_intent_id'] ?? '';
            $this->require(str_starts_with($new, 'pi_') && $new !== $v['intent'] && ($intent['amount'] ?? null) === $v['charge'],
                'Unverified replacement hold. Check Stripe before any further action.');
            $ready = ($intent['status'] ?? null) === 'requires_capture';
            $status = $ready ? CareBookingPayment::STATUS_AUTHORIZED : CareBookingPayment::STATUS_AUTHORIZATION_REQUIRED;
            $p->attempts()->create([
                'care_booking_id' => $id, 'family_account_id' => $v['account'], 'purpose' => 'expired_hold',
                'revision_key' => $revision, 'authorization_key' => $key, 'stripe_payment_intent_id' => $new,
                'stripe_payment_method_id' => $method, 'amount_cents' => $v['charge'], 'currency' => 'usd',
                'client_secret' => $intent['client_secret'] ?? null, 'status' => $status, 'is_active' => true,
                'authorized_at' => $ready ? now() : null, 'metadata' => ['stripe_status' => $intent['status'] ?? null],
            ]);
            $p->forceFill($this->ledger->paymentSnapshotAttributes($b) + [
                'status' => $status, 'initiated_by_user_id' => $admin->id, 'stripe_payment_intent_id' => $new,
                'stripe_payment_intent_client_secret' => $intent['client_secret'] ?? null,
                'amount_authorized_cents' => $ready ? $v['charge'] : null, 'authorization_expires_at' => $intent['authorization_expires_at'] ?? null,
                'authorized_at' => $ready ? now() : null, 'reauthorized_at' => $ready ? now() : null,
                'failed_at' => $ready ? null : now(), 'last_error' => $ready ? null : 'Card needs family action.',
                'metadata' => array_merge($p->metadata ?? [], ['authorization_purpose' => 'expired_hold',
                    'authorization_revision_key' => $revision, 'previous_payment_intent_id' => $v['intent']]),
            ])->save();
            $this->ledger->recordAuthorization($p);

            return $ready ? $new : null;
        });
        $this->require($newId !== null, 'Card requires family action. No capture requested.');

        // Persist the replacement intent before capture. Keep any ledger receipts even if
        // Stripe reports a later transfer error. Never approve a merely authorized visit.
        $failure = DB::transaction(function () use ($id, $v, $admin, $newId, $method) {
            $b = $this->locked($id);
            $this->checkVisit($b, $v, $newId);
            $this->require($b->payment->stripe_payment_method_id === $method, 'Card changed after renewal.');
            try {
                $result = $this->payments->captureForBooking($b, notify: false, automatic: true);
            } catch (\App\Exceptions\Payments\PaymentException $failure) {
                return $failure;
            }
            if ($result instanceof CareBookingPayment && $result->captured_at && (int) $result->amount_captured_cents === $v['charge']
                && (int) $result->caregiver_gross_amount_cents === $v['gross'] && ! $result->overage_pending_cents) {
                $this->approve($b, $admin);
            }

            return null;
        });
        if ($failure) {
            throw $failure;
        }
    }

    private function settlePrepaid(User $admin): void
    {
        DB::transaction(function () use ($admin) {
            $b = $this->locked(597);
            $this->checkVisit($b, self::VISITS[597]);
            CareHourLot::findOrFail(4)->update(['processing_fee_cents' => 480]);
            CareHourLedgerEntry::create([
                'care_hour_account_id' => 7, 'care_hour_lot_id' => 4, 'care_booking_id' => 597,
                'actor_user_id' => $admin->id, 'type' => 'processing_fee', 'minutes' => 0,
                'description' => 'Correct prepaid fee using the original Stripe balance transaction',
                'idempotency_key' => 'december-2026:lot-4:fee',
                'metadata' => ['previous_fee_cents' => 15020, 'fee_cents' => 480, 'charge' => DecemberStripeReview::PACKAGE],
            ]);
            $b->changeRequests()->findOrFail(33)->update([
                'status' => CareBookingChangeRequest::STATUS_REJECTED, 'resolved_by_user_id' => $admin->id,
                'resolved_at' => now(), 'resolution_note' => 'Superseded by staff rescheduling. Visit completed. No further schedule change.',
            ]);
            // Provider work is deferred by the native settlement until this transaction commits.
            $s = app(PrepaidBookingSettlementService::class)->settle($b);
            $this->require($s->prepaid_minutes === 42 && $s->card_minutes === 0 && $s->package_fee_cents === 67
                && $s->caregiver_gross_cents === 1680 && ! CareHourAllocation::where('care_booking_id', 597)
                    ->where('status', 'reserved')->exists(), 'Unexpected split. Rolled back before transfer.');
            $this->approve($b, $admin);
        });
    }

    private function approve(CareBooking $b, User $admin): void
    {
        $b->forceFill(['family_confirmed_at' => now(), 'family_confirmed_by_user_id' => $admin->id])->save();
        $this->trust->recordEvent($b, $admin->id, 'admin', 'december_2026_timesheet_approved', [
            'minutes' => $b->worked_minutes, 'payment_intent' => $b->payment?->stripe_payment_intent_id,
        ]);
    }

    private function receipt(CareBooking $b): array
    {
        $v = self::VISITS[$b->id];
        $s = $b->careHourSettlement;
        $p = $b->payment;
        $item = $b->payoutItem;
        $net = $b->id === 597 ? 1613 : $v['gross'] - (int) $p?->stripe_processing_fee_cents;
        $paid = $b->id === 597
            ? $s?->status === 'paid' && $s->paid_cents === 1613 && $s->card_minutes === 0 && $s->prepaid_minutes === 42
                && $s->package_fee_cents === 67 && ! $p
            : $p?->status === 'transferred' && $p->captured_at && $p->transferred_at && ! $p->amount_refunded_cents
                && $p->fee_finalization_status === 'finalized' && (int) $p->amount_captured_cents === $v['charge']
                && (int) $p->caregiver_gross_amount_cents === $v['gross'] && (int) $p->caregiver_amount_cents === $net;
        $complete = $paid && $b->family_confirmed_at && $b->financial_reference === $v['reference']
            && $b->family_account_id === $v['account'] && $b->caregiver_user_id === $v['caregiver']
            && $item?->status === 'paid' && $item->caregiver_user_id === $v['caregiver']
            && (int) round($item->amount * 100) === $net && $net > 0 && ! empty($item->stripe_transfer_ids);

        return ['status' => $complete ? 'paid' : 'review_required',
            'captured_cents' => (int) $p?->amount_captured_cents, 'payment_intent' => $p?->stripe_payment_intent_id,
            'app_status' => $s?->status ?? $p?->status, 'paid_cents' => $complete ? $net : null,
            'transfer_ids' => $item?->stripe_transfer_ids ?? []];
    }
}
