<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use App\Models\CaregiverPayoutItem;
use App\Models\PaymentRecoveryLink;
use App\Models\User;
use App\Services\CareHours\PrepaidBookingFundingService;
use App\Support\MarketplacePricing;
use Illuminate\Support\Facades\DB;

/** One family-only hour promised by SMS #2575. Never edit the time clock or the recurring plan. */
final class LynVisitCredit
{
    public const BOOKING = 584;
    public const REFERENCE = 'SHIFT-01MAEZAM45C7WJJAMF8FVJ26G0';
    public const EVENT = 'complimentary_hour_applied';
    public const INTENT = 'pi_3UrgLH6ewFB76RHF0LJlxPMn';
    public const CHARGE = 'ch_3UrgLH6ewFB76RHF0JZRRBWi';
    public const CUSTOMER = 'cus_VqtorNXAqrt8xv';
    public const DESTINATION = 'acct_1UT05s99aCd1hStf';
    public const TOTAL = 4547;
    public const GROSS = 5920;
    public const MINUTES = 148;
    private const TERMS = [
        'care_booking_payment_id' => 344, 'sms_id' => 2575, 'worked_minutes' => self::MINUTES,
        'complimentary_minutes' => 60, 'credit_cents' => 3100, 'family_charge_cents' => self::TOTAL,
        'caregiver_gross_cents' => self::GROSS, 'currency' => 'usd',
    ];

    public static function receipt(CareBooking $booking): ?int
    {
        if ((int) $booking->id !== self::BOOKING) {
            return null;
        }
        $events = $booking->events()->where('event_type', self::EVENT)->get();
        if ($events->isEmpty()) {
            return null;
        }
        $event = $events->first();
        if ($events->count() !== 1 || $event->actor_role !== 'admin' || $event->payload != self::TERMS) {
            throw new PaymentException('Conflicting credit records. Review booking #584 before continuing.');
        }

        return $event->id;
    }

    /** Block automatic approval, replacement holds, balance collection and other unreviewed payment paths. */
    public static function requireReview(CareBooking $booking): void
    {
        if ((int) $booking->id === self::BOOKING) {
            throw new PaymentException('This visit requires the complimentary hour and explicit approval of $45.47.');
        }
    }

    public function prepare(User $admin, bool $apply): array
    {
        if ($admin->role !== 'admin') {
            throw new PaymentException('Select an existing administrator.');
        }

        return DB::transaction(function () use ($admin, $apply) {
            $booking = CareBooking::query()->lockForUpdate()->findOrFail(self::BOOKING);
            $payment = $booking->payment()->lockForUpdate()->firstOrFail();
            $receipt = self::receipt($booking);
            $summary = ['booking_id' => self::BOOKING, 'money_moved_cents' => 0] + self::TERMS;
            if ($receipt) {
                self::assertVisit($booking, $payment);
                if ($payment->captured_at) {
                    self::assertLedger($payment);
                }

                return ['status' => 'already_applied', 'payment_status' => $payment->status, 'event_id' => $receipt] + $summary;
            }
            self::assertVisit($booking, $payment);
            self::assertUnpaid($booking, $payment);
            $quote = app(MarketplacePricing::class)->quoteForCurrentBooking($booking, self::MINUTES);
            if ($quote['total_charge_cents'] !== 7647 || $quote['caregiver_gross_amount_cents'] !== self::GROSS) {
                throw new PaymentException('The original quote changed. No credit applied.');
            }
            app(LynVisitStripeReview::class)->unpaidHold($payment);
            if (! $apply) {
                return ['status' => 'preview'] + $summary;
            }

            $event = $booking->events()->create([
                'actor_user_id' => $admin->id, 'actor_role' => 'admin', 'happened_at' => now(),
                'event_type' => self::EVENT, 'payload' => self::TERMS,
            ]);
            self::assertQuote(app(MarketplacePricing::class)->quoteForCurrentBooking($booking, self::MINUTES));

            return ['status' => 'applied_awaiting_approval', 'event_id' => $event->id] + $summary;
        });
    }

    public static function assertVisit(CareBooking $b, CareBookingPayment $p): void
    {
        $profile = $b->caregiver?->caregiverProfile;
        if ($b->id !== self::BOOKING || $b->care_request_id !== 630 || $b->family_account_id !== 103
            || $b->family_user_id !== 782 || $b->caregiver_user_id !== 554
            || $b->financial_reference !== self::REFERENCE || $b->pricing_version !== '2026-08-v2'
            || $b->family_care_rate_cents !== 3000 || $b->family_processing_fee_rate_cents !== 100
            || $b->caregiver_gross_rate_cents !== 2400 || $b->caregiver_fee_policy !== 'successful_charge_balance_transaction'
            || (int) $b->caregiver_pay_revision !== (int) $p->caregiver_pay_revision
            || $b->started_at?->toDateTimeString() !== '2026-12-30 10:59:39'
            || $b->completed_at?->toDateTimeString() !== '2026-12-30 13:27:57'
            || $b->timesheet_submitted_at?->ne($b->completed_at) !== false || $b->worked_minutes !== self::MINUTES
            || $b->paused_at || $b->total_paused_seconds || $b->cancelled_at || $b->dispute_opened_at
            || ! in_array($b->status, ['completed', 'reviewed'], true)
            || $b->timeCorrections()->exists() || CareBookingCorrection::where('care_booking_id', $b->id)->exists()
            || $b->careHourSettlement()->exists() || app(PrepaidBookingFundingService::class)->isPrepaid($b)
            || $p->hasPrepaidVisitHold() || $p->id !== 344 || $p->care_booking_id !== self::BOOKING
            || $p->family_account_id !== 103 || $p->family_user_id !== 782 || $p->caregiver_user_id !== 554
            || $p->financial_reference !== self::REFERENCE || $p->pricing_version !== $b->pricing_version
            || $p->stripe_transfer_group !== 'LOLO_'.self::REFERENCE || $p->stripe_customer_id !== self::CUSTOMER
            || $b->familyAccount?->stripe_customer_id !== self::CUSTOMER || $p->stripe_payment_intent_id !== self::INTENT
            || $p->currency !== 'usd' || $p->stripe_overage_payment_intent_id || $p->overage_pending_cents
            || $p->amount_overage_cents || (int) $p->amount_authorized_cents !== 14880
            || $profile?->stripe_connect_account_id !== self::DESTINATION || ! $profile->stripeConnectIsReady()) {
            throw new PaymentException('Booking #584, time, pricing, payment or payout details changed. Review before continuing.');
        }
    }

    public static function assertUnpaid(CareBooking $b, CareBookingPayment $p): void
    {
        $operations = $b->paymentOperations()->lockForUpdate()->get();
        $auth = $operations->first();
        if ($b->family_confirmed_at || $b->status !== 'completed' || $p->status !== 'authorized'
            || $p->captured_at || $p->transferred_at || $p->amount_captured_cents || $p->amount_refunded_cents
            || $p->stripe_transfer_id || $p->stripe_primary_charge_id || $p->stripe_overage_charge_id
            || $p->attempts()->where(fn ($q) => $q->whereNull('stripe_payment_intent_id')
                ->orWhere('stripe_payment_intent_id', '!=', self::INTENT))->exists()
            || $operations->count() !== 1 || $auth->type !== Operation::TYPE_AUTHORIZATION
            || $auth->stripe_object_id !== self::INTENT || $auth->care_booking_payment_id !== $p->id
            || $auth->status !== 'succeeded' || (int) $auth->amount_cents !== 14880
            || PaymentRecoveryLink::where('care_booking_id', $b->id)->whereNull('revoked_at')->exists()
            || CaregiverPayoutItem::where('care_booking_id', $b->id)->where(fn ($q) => $q
                ->whereNotNull('paid_at')->orWhere('status', 'paid'))->exists()) {
            throw new PaymentException('Existing activity on #584. Reconcile the original payment before continuing.');
        }
    }

    public static function assertQuote(array $quote): void
    {
        if ($quote['worked_minutes'] !== self::MINUTES || $quote['total_charge_cents'] !== self::TOTAL
            || $quote['caregiver_gross_amount_cents'] !== self::GROSS || $quote['family_care_amount_cents'] !== 4400
            || $quote['family_processing_fee_cents'] !== 147) {
            throw new PaymentException('The reviewed complimentary-hour quote changed. Stop and review #584.');
        }
    }

    public static function assertLedger(CareBookingPayment $payment): void
    {
        $charges = $payment->operations()->where('type', Operation::TYPE_CHARGE)->get();
        $charge = $charges->first();
        if (! self::receipt($payment->booking) || $charges->count() !== 1 || $charge->status !== 'succeeded'
            || $charge->stripe_object_id !== self::CHARGE || $charge->stripe_parent_object_id !== self::INTENT
            || (int) $charge->amount_cents !== self::TOTAL || $charge->currency !== 'usd') {
            throw new PaymentException('Unexpected charge ledger for #584. Review before continuing.');
        }
    }

    public static function assertCaptured(array $result): void
    {
        if (($result['id'] ?? null) !== self::INTENT || ($result['latest_charge_id'] ?? null) !== self::CHARGE
            || ($result['amount_received'] ?? null) !== self::TOTAL || ($result['status'] ?? null) !== 'succeeded') {
            throw new PaymentException('Unconfirmed Stripe receipt for #584. Reconcile before trying again.');
        }
    }
}
