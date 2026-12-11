<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingEvent;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use App\Models\CareBookingTimeCorrection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** One reviewed invoice replaces collection for two completed visits. */
class JosefInvoiceSettlement
{
    public const INVOICE = 'in_1UlaIQ6ewFB76RHFQGaQympo';

    public const CUSTOMER = 'cus_VZxOOKGlxyrVBW';

    public const PLATFORM = 'acct_1TdVro6ewFB76RHF';

    public const TOTAL = 12710;

    public const VISITS = [
        359 => ['payment' => 220, 'minutes' => 104, 'care' => 5200, 'fee' => 173, 'amount' => 5373],
        360 => ['payment' => 223, 'minutes' => 142, 'care' => 7100, 'fee' => 237, 'amount' => 7337],
    ];

    public const OLD_INTENTS = [
        'pi_3UYoMY6ewFB76RHF1WPPh7KG' => 359,
        'pi_3UZAkh6ewFB76RHF0WA638Wg' => 359,
        'pi_3UZDuX6ewFB76RHF1OZ8qtnM' => 360,
    ];

    public function __construct(private readonly JosefInvoiceGateway $gateway) {}

    public static function guarded(int $bookingId): bool
    {
        return isset(self::VISITS[$bookingId]);
    }

    public static function assertBookingAllowed(int $bookingId): void
    {
        if (self::guarded($bookingId)) {
            throw new PaymentException('This visit is settled through Joseph Jones’s manual invoice. Separate visit charges and payouts are held for reconciliation.');
        }
    }

    public static function assertIntentAllowed(string $intentId, array $metadata = []): void
    {
        if (isset(self::OLD_INTENTS[$intentId])) {
            self::assertBookingAllowed(self::OLD_INTENTS[$intentId]);
        }
        self::assertBookingAllowed((int) ($metadata['care_booking_id'] ?? 0));
    }

    public static function assertTransferAllowed(array $metadata, ?string $group = null): void
    {
        self::assertBookingAllowed((int) ($metadata['care_booking_id'] ?? 0));
        if (in_array($group, ['LOLO_SHIFT-01M6RN14S33R6BZBX1F3WXPKQZ', 'LOLO_SHIFT-01M6VJP63DDZFYZ5CF0Z3MC9FV'], true)) {
            throw new PaymentException('Joseph’s invoice settlement requires a separate caregiver payout review.');
        }
    }

    /** Cancel only the audited, never-paid authorizations; safe to resume after a lost response. */
    public function activate(): array
    {
        $provider = $this->gateway->inspect();
        $this->validateProvider($provider, false);
        DB::transaction(fn () => $this->lockedPayments());
        foreach ($provider['old_intents'] as $intent) {
            if ($intent['status'] !== 'canceled') {
                $this->gateway->cancel($intent['id']);
            }
        }

        return $this->reconcile(true);
    }

    /** Read Stripe again: never trust the event payload as proof of payment. No Stripe writes. */
    public function reconcile(bool $apply = false): array
    {
        $provider = $this->gateway->inspect();
        $paid = $this->validateProvider($provider, $apply);

        return DB::transaction(function () use ($provider, $paid, $apply): array {
            $payments = $this->lockedPayments();
            $alreadyPaid = $payments->every(fn ($p) => data_get($p->metadata, 'josef_invoice.state') === 'paid');
            if ($alreadyPaid && ! $paid) {
                throw new RuntimeException('Invoice state changed after settlement. Keep collection blocked and review Stripe.');
            }
            if ($apply) {
                foreach ($payments as $payment) {
                    $id = (int) $payment->care_booking_id;
                    $visit = self::VISITS[$id];
                    $receipt = ['invoice_id' => self::INVOICE, 'state' => $paid ? 'paid' : 'awaiting_payment',
                        'allocated_cents' => $visit['amount'], 'collection_blocked' => true,
                        'caregiver_payout_requires_review' => true,
                        'verified_at' => now()->toIso8601String()];
                    if ($paid) {
                        $receipt['charge_id'] = $provider['charge']['id'];
                        $receipt['payment_intent_id'] = $provider['invoice_payment']['payment']['payment_intent'];
                    }
                    $changes = ['metadata' => array_merge($payment->metadata ?? [], ['josef_invoice' => $receipt]),
                        'status' => $paid ? CareBookingPayment::STATUS_CAPTURED : CareBookingPayment::STATUS_DRAFT,
                        'worked_minutes' => $visit['minutes'], 'family_care_amount_cents' => $visit['care'],
                        'family_processing_fee_cents' => $visit['fee'], 'amount_authorized_cents' => 0,
                        'stripe_payment_intent_id' => null, 'stripe_payment_intent_client_secret' => null,
                        'failed_at' => null, 'last_error' => null];
                    if ($paid) {
                        $changes['amount_captured_cents'] = $visit['amount'];
                        $changes['captured_at'] = $payment->captured_at ?: now();
                        // One provider charge funds two visits. Record allocations without
                        // misrepresenting the charge as two independent Stripe charges.
                        $payment->operations()->firstOrCreate(
                            ['idempotency_key' => 'josef-invoice:'.self::INVOICE.':'.$id],
                            ['care_booking_id' => $id, 'family_account_id' => 68,
                                'financial_reference' => $payment->financial_reference,
                                'type' => Operation::TYPE_CHARGE, 'status' => Operation::STATUS_SUCCEEDED,
                                'amount_cents' => $visit['amount'], 'currency' => 'usd',
                                'stripe_parent_object_id' => self::INVOICE, 'metadata' => $receipt,
                                'occurred_at' => now(), 'processed_at' => now()]
                        );
                    }
                    $firstLink = data_get($payment->metadata, 'josef_invoice.invoice_id') === null;
                    $firstPayment = $paid && data_get($payment->metadata, 'josef_invoice.state') !== 'paid';
                    $payment->forceFill($changes)->save();
                    $payment->attempts()->update(['is_active' => false, 'status' => 'cancelled',
                        'client_secret' => null, 'canceled_at' => now(), 'superseded_at' => now()]);
                    if ($firstLink || $firstPayment) {
                        CareBookingEvent::create(['care_booking_id' => $id, 'actor_role' => 'system',
                            'event_type' => $paid ? 'manual_invoice_payment_reconciled' : 'manual_invoice_collection_linked',
                            'payload' => $receipt, 'happened_at' => now()]);
                    }
                }
                // Preserve the approved times and audit. The old correction must no longer retry collection.
                CareBookingTimeCorrection::where('id', 31)->where('care_booking_id', 359)
                    ->update(['status' => CareBookingTimeCorrection::STATUS_APPROVED_ADMIN_REQUIRED,
                        'last_error' => $paid
                            ? 'Family invoice paid. Caregiver payout requires separate reconciliation.'
                            : 'Family balance is collected through invoice '.self::INVOICE.'. Do not retry the old charge.']);
            }

            return ['status' => $paid ? ($apply ? 'paid_and_reconciled' : 'paid_not_applied') : 'awaiting_invoice_payment',
                'invoice_id' => self::INVOICE, 'invoice_status' => $provider['invoice']['status'],
                'total_cents' => self::TOTAL, 'paid_cents' => $paid ? self::TOTAL : 0,
                'bookings' => [359 => 5373, 360 => 7337], 'records_updated' => $apply,
                'old_attempts_canceled' => collect($provider['old_intents'])->every(fn ($p) => $p['status'] === 'canceled'),
                'automatic_visit_collection_blocked' => true, 'caregiver_payout_requires_review' => true,
                'money_sent_or_charged_by_command' => 0];
        });
    }

    public function handle(string $type, array $object, bool $live, ?string $account): bool
    {
        if (! str_starts_with($type, 'invoice.') || ($object['id'] ?? '') !== self::INVOICE) {
            return false;
        }
        if (! $live || ($account && $account !== self::PLATFORM)) {
            throw new RuntimeException('Unexpected Stripe account or mode for Joseph’s invoice.');
        }
        if ($type === 'invoice.paid' || $type === 'invoice.payment_succeeded') {
            $this->reconcile(true);
        }

        return true;
    }

    private function lockedPayments(): \Illuminate\Support\Collection
    {
        $bookings = CareBooking::whereIn('id', array_keys(self::VISITS))->orderBy('id')->lockForUpdate()->get();
        $payments = CareBookingPayment::whereIn('care_booking_id', array_keys(self::VISITS))->orderBy('care_booking_id')->lockForUpdate()->get();
        if ($bookings->count() !== 2 || $payments->count() !== 2) {
            throw new RuntimeException('Both reviewed visits and payments must exist.');
        }
        foreach ($payments as $payment) {
            $id = (int) $payment->care_booking_id;
            $visit = self::VISITS[$id];
            $booking = $bookings->firstWhere('id', $id);
            $receipt = data_get($payment->metadata, 'josef_invoice');
            if ((int) $payment->id !== $visit['payment'] || (int) $booking->family_account_id !== 68
                || (int) $booking->family_user_id !== 609 || (int) $booking->caregiver_user_id !== 569
                || (int) $payment->family_account_id !== 68 || (int) $payment->family_user_id !== 609
                || (int) $payment->caregiver_user_id !== 569 || $payment->stripe_customer_id !== self::CUSTOMER
                || $payment->currency !== 'usd' || (int) $booking->worked_minutes !== $visit['minutes']
                || (int) $booking->family_care_rate_cents !== 3000 || (int) $booking->family_processing_fee_rate_cents !== 100
                || ! in_array($booking->status, ['completed', 'reviewed'], true)
                || $booking->cancelled_at || $booking->dispute_opened_at
                || (int) $payment->amount_refunded_cents !== 0 || (int) $payment->amount_overage_cents !== 0
                || $payment->stripe_overage_payment_intent_id
                || ($receipt && ($receipt['invoice_id'] ?? '') !== self::INVOICE)
                || (int) $payment->amount_captured_cents !== (($receipt['state'] ?? '') === 'paid' ? $visit['amount'] : 0)) {
                throw new RuntimeException('Joseph’s reviewed visit or payment changed. Stop and review before collecting.');
            }
            $charges = $payment->operations()->where('type', Operation::TYPE_CHARGE)->get();
            if ($charges->count() !== (($receipt['state'] ?? '') === 'paid' ? 1 : 0)
                || $charges->contains(fn ($op) => $op->idempotency_key !== 'josef-invoice:'.self::INVOICE.':'.$id
                    || (int) $op->amount_cents !== $visit['amount'] || $op->status !== 'succeeded')) {
                throw new RuntimeException('A conflicting charge receipt exists. Do not collect again.');
            }
        }

        return $payments;
    }

    private function validateProvider(array $p, bool $requireCanceled): bool
    {
        $invoice = $p['invoice'];
        $lines = collect(data_get($invoice, 'lines.data', []));
        if (($p['platform'] ?? '') !== self::PLATFORM || ($invoice['livemode'] ?? false) !== true
            || ($invoice['id'] ?? '') !== self::INVOICE || ($invoice['customer'] ?? '') !== self::CUSTOMER
            || ($invoice['currency'] ?? '') !== 'usd' || ($invoice['collection_method'] ?? '') !== 'send_invoice'
            || (int) ($invoice['total'] ?? 0) !== self::TOTAL || (int) ($invoice['amount_due'] ?? 0) !== self::TOTAL
            || ! in_array($invoice['status'] ?? '', ['draft', 'open', 'paid'], true)
            || data_get($invoice, 'lines.has_more', true) || $lines->count() !== 2
            || (int) $lines->where('metadata.care_booking_id', '359')->sum('amount') !== 5373
            || (int) $lines->where('metadata.care_booking_id', '360')->sum('amount') !== 7337) {
            throw new RuntimeException('Invoice identity, line items or total do not match the reviewed $127.10.');
        }
        if (count($p['old_intents']) !== 3) {
            throw new RuntimeException('Incomplete old-payment verification.');
        }
        foreach ($p['old_intents'] as $intent) {
            if (! isset(self::OLD_INTENTS[$intent['id']]) || ($intent['customer'] ?? '') !== self::CUSTOMER
                || (int) data_get($intent, 'metadata.care_booking_id') !== self::OLD_INTENTS[$intent['id']]
                || (int) ($intent['amount_received'] ?? 0) !== 0 || (int) ($intent['amount_capturable'] ?? 0) !== 0
                || ! in_array($intent['status'], $requireCanceled ? ['canceled'] : ['requires_payment_method', 'canceled'], true)) {
                throw new RuntimeException('An old payment changed or is still payable. Run --apply before sending the invoice.');
            }
        }
        if ($invoice['status'] !== 'paid') {
            if ((int) ($invoice['amount_paid'] ?? 0) !== 0) {
                throw new RuntimeException('Partial invoice payment requires review; collection remains blocked.');
            }

            return false;
        }
        $payment = $p['invoice_payment'] ?? [];
        $charge = $p['charge'] ?? [];
        if ((int) ($invoice['amount_paid'] ?? 0) !== self::TOTAL || (int) ($invoice['amount_remaining'] ?? -1) !== 0
            || ($payment['invoice'] ?? '') !== self::INVOICE || ($payment['status'] ?? '') !== 'paid'
            || (int) ($payment['amount_paid'] ?? 0) !== self::TOTAL || ($payment['currency'] ?? '') !== 'usd'
            || data_get($payment, 'payment.type') !== 'payment_intent'
            || ($charge['payment_intent'] ?? '') !== data_get($payment, 'payment.payment_intent')
            || ($charge['customer'] ?? '') !== self::CUSTOMER || ($charge['livemode'] ?? false) !== true
            || ($charge['currency'] ?? '') !== 'usd' || ($charge['paid'] ?? false) !== true
            || ($charge['captured'] ?? false) !== true || (int) ($charge['amount'] ?? 0) !== self::TOTAL
            || (int) ($charge['amount_refunded'] ?? 0) !== 0 || ($charge['disputed'] ?? false)) {
            throw new RuntimeException('Stripe has not verified one unreversed $127.10 payment for this invoice.');
        }

        return true;
    }
}
