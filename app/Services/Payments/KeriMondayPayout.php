<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CareBookingEvent;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use App\Models\CaregiverPayout;
use App\Models\CaregiverPayoutItem;
use App\Models\CareHourBookingFunding;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** One reviewed payment, permanently guarded by its durable correction receipt. */
class KeriMondayPayout
{
    public const RECEIPT = '698e4657-032b-452f-beb2-33706a62175f';

    public const ACTION = 'keri_dec7_manual_payout';

    public const PLATFORM = 'acct_1TdVro6ewFB76RHF';

    public const DESTINATION = 'acct_1UDPGT4eyZiydiV6';

    public const CUSTOMER = 'cus_VhgDd2sPk6u5ct';

    public const REFERENCE = 'SHIFT-01M8Y5PFS9WT501KPBC5WAAH0J';

    public const INVOICE = 'in_1Ukjdk6ewFB76RHFQoG3BAdp';

    public const INVOICE_CHARGE = 'ch_3Ukje76ewFB76RHF0mlEAN67';

    public const NET = 27040;

    public const REFUNDED_CHARGES = ['ch_3UjKRc6ewFB76RHF1xXzBZrU' => 38594, 'ch_3UklPi6ewFB76RHF0czLoeEp' => 13386];

    public const PREVIOUS_TRANSFERS = ['tr_3UMZeW6ewFB76RHF08bdOKsz' => 15631, 'tr_3UCFkG6ewFB76RHF1cmvxE5R' => 20851];

    public function __construct(private readonly KeriMondayPayoutGateway $gateway) {}

    public static function guarded(int $bookingId): bool
    {
        return $bookingId === 477 && CareBookingCorrection::where('care_booking_id', 477)->where('action', self::ACTION)->exists();
    }

    public static function assertAutomaticTransferAllowed(array $metadata, string $group = '', ?string $transferId = null): void
    {
        $target = (int) ($metadata['care_booking_id'] ?? 0) === 477
            || ($metadata['financial_reference'] ?? '') === self::REFERENCE || $group === 'LOLO_'.self::REFERENCE
            || $group === 'care-hours-booking-477';
        if (($target && self::guarded(477)) || ($transferId && CareBookingCorrection::where('care_booking_id', 477)
            ->where('action', self::ACTION)->where('provider_payload->transfer_id', $transferId)->exists())) {
            throw new PaymentException('Keri’s December 7 payout is managed by its manual receipt. Use payments:pay-keri-monday --reconcile; automatic transfers and reversals are blocked.');
        }
    }

    public function preview(User $admin): array
    {
        $this->require($admin->role === 'admin', 'Select an existing administrator.');
        $provider = $this->gateway->inspect();
        $this->validateProvider($provider);
        $transfer = $this->auditTransfers($provider['transfers']);
        $receipt = $this->receipt();
        if (! $receipt) {
            $this->validateContext();
            $this->validateRefundLedger($provider);
            $this->require(! $transfer, 'A transfer exists without an app receipt. Do not send again.');
        }

        return ['booking_id' => 477, 'caregiver' => 'Keri Battles #347', 'shift_date' => '2026-12-07',
            'hours' => 14, 'gross_cents' => 28000, 'stripe_fee_deduction_cents' => 960, 'pay_cents' => self::NET,
            'fee_basis' => '14/16 of the $10.97 fee on paid invoice UNU4ERUI-0003, rounded to $9.60',
            'refunded_charge_fees_borne_by_lolo_cents' => 1567, 'customer_refunds_confirmed_cents' => 51980,
            'available_usd_cents' => $provider['available_usd_cents'], 'expected_state' => $this->fingerprint(),
            'receipt_status' => $receipt?->status, 'existing_transfer_id' => $transfer['id'] ?? null,
            'notes' => ['Correct payable worked minutes to 840; preserve original check-in/out in the audit record.',
                'Record the two existing refunds; do not charge or refund Timothy again.',
                'Pay from platform balance, mark the payout paid, and permanently block automatic repayment/reversal.',
                'Prepaid wallet credits and usage are not changed; record this invoice fee allocation in the receipt.',
                'Once a receipt exists, all reruns are recovery-only and cannot send another transfer.']];
    }

    public function apply(User $admin, string $expectedState): array
    {
        $this->require($admin->role === 'admin', 'Select an existing administrator.');

        return Cache::lock('keri-monday-manual-payout', 900)->block(5, function () use ($admin, $expectedState) {
            if ($this->receipt()) {
                return $this->recoverLocked();
            }
            $provider = $this->gateway->inspect();
            $this->validateProvider($provider);
            $this->require($this->auditTransfers($provider['transfers']) === null, 'A transfer already exists. Nothing sent.');
            $this->require($provider['available_usd_cents'] >= self::NET, 'Available USD balance is below $270.40. Nothing changed.');
            $this->require(data_get($provider, 'recipient.configuration.recipient.capabilities.stripe_balance.stripe_transfers.status') === 'active', 'Keri cannot currently receive transfers.');

            DB::transaction(function () use ($admin, $expectedState, $provider) {
                $booking = CareBooking::lockForUpdate()->findOrFail(477);
                $payment = $booking->payment()->lockForUpdate()->findOrFail(285);
                $this->validateContext();
                $this->validateRefundLedger($provider);
                $this->require(hash_equals($expectedState, $this->fingerprint()), 'Shift or payment records changed after preview. Run the preview again; nothing sent.');
                // Normal workers hold this same booking row during Stripe I/O. Audit again after acquiring it.
                $this->require($this->auditTransfers($this->gateway->transfers()) === null, 'A transfer appeared after preview. Nothing sent.');
                CareBookingCorrection::create(['client_request_id' => self::RECEIPT, 'care_booking_id' => 477,
                    'actor_admin_user_id' => $admin->id, 'source' => 'manual_payout_reconciliation', 'action' => self::ACTION,
                    'status' => 'manual_reserved', 'previous_charge_cents' => 51980, 'target_charge_cents' => 32200,
                    'caregiver_delta_cents' => self::NET,
                    'reason' => 'Owner approved December 7 at 14 hours x $20, less $9.60 allocated from paid prepaid invoice 0003. Pay $270.40; LoLo bears erroneous-charge fees. Customer card charges already refunded.',
                    'before_snapshot' => $this->state(), 'requested_changes' => ['worked_minutes' => 840, 'gross_cents' => 28000,
                        'fee_cents' => 960, 'net_cents' => self::NET, 'invoice_id' => self::INVOICE, 'invoice_hours_allocated_for_fee' => 14],
                    'preview' => ['expected_state' => $expectedState, 'confirmed_refund_ids' => array_column($provider['refunds'], 'id')],
                    'provider_payload' => ['refunds' => $provider['refunds']],
                    'internal_note_client_id' => (string) Str::uuid(), 'public_reply_client_id' => (string) Str::uuid()]);
                // Existing deployed recovery guards also fail closed if an older worker sees this record.
                $payment->update(['metadata' => array_replace_recursive((array) $payment->metadata, [
                    'prepaid_visit_recovery' => ['state' => 'held', 'reason' => self::ACTION],
                    'manual_payout' => ['receipt' => self::RECEIPT, 'automatic_payments_blocked' => true],
                ])]);
            });
            // Commit the attempt BEFORE provider I/O. A crash or expired idempotency key never permits a resend.
            $this->receipt()->update(['status' => 'manual_submitted', 'attempt_count' => 1]);
            try {
                $transfer = $this->gateway->send();
                $receipt = $this->receipt();
                $receipt->update(['provider_payload' => array_merge($receipt->provider_payload ?? [], ['transfer_id' => $transfer['id'] ?? null])]);
                $this->validateTransfer($transfer);

                return $this->recoverLocked();
            } catch (Throwable $error) {
                $this->receipt()->update(['last_error' => 'Provider outcome requires read-only reconciliation. No resend permitted.']);
                throw new RuntimeException('Payment outcome needs verification. Run --reconcile; it cannot send money. Do not make a separate payment.', 0, $error);
            }
        });
    }

    public function recover(User $admin): array
    {
        $this->require($admin->role === 'admin', 'Select an existing administrator.');

        return Cache::lock('keri-monday-manual-payout', 900)->block(5, fn () => $this->recoverLocked());
    }

    private function recoverLocked(): array
    {
        $receipt = $this->receipt();
        $this->require($receipt !== null, 'No receipt exists. Run the read-only preview first.');
        $provider = $this->gateway->inspect();
        $this->validateProvider($provider);
        $transfer = $this->auditTransfers($provider['transfers']);
        $this->require($transfer !== null, 'No confirmed $270.40 transfer found. Automatic payments remain blocked; recovery never sends money.');
        $savedId = data_get($receipt->provider_payload, 'transfer_id');
        $this->require(! $savedId || $savedId === $transfer['id'], 'Stripe transfer differs from the saved receipt. Review required; no resend.');

        return DB::transaction(function () use ($provider, $transfer) {
            $booking = CareBooking::lockForUpdate()->findOrFail(477);
            $payment = $booking->payment()->lockForUpdate()->findOrFail(285);
            $receipt = $this->receipt();
            if ($receipt->status === 'manual_paid') {
                $this->require($booking->worked_minutes === 840 && $payment->caregiver_amount_cents === self::NET
                    && $payment->stripe_transfer_id === $transfer['id'] && $payment->amount_refunded_cents === 51980
                    && CaregiverPayoutItem::where('care_booking_id', 477)->where('status', 'paid')->where('amount', 270.40)->exists(),
                    'Paid app records changed. Review the saved receipt; no resend.');

                return $this->result('already_paid', $transfer['id']);
            }
            $this->require(hash_equals((string) data_get($receipt->preview, 'expected_state'), $this->fingerprint()),
                'Records changed after payment reservation. Do not pay again; reconcile the saved receipt.');
            foreach ($provider['refunds'] as $refund) {
                $charge = $payment->operations()->where('type', Operation::TYPE_CHARGE)->where('stripe_object_id', $refund['charge'])->firstOrFail();
                $operation = $payment->operations()->where('type', Operation::TYPE_REFUND)->where('stripe_object_id', $refund['id'])->first();
                $operation ??= $payment->operations()->make(['idempotency_key' => 'keri-refund-receipt:'.$refund['id']]);
                $operation->fill($this->operationBase() + ['type' => Operation::TYPE_REFUND, 'status' => Operation::STATUS_SUCCEEDED,
                    'amount_cents' => $refund['amount'], 'parent_operation_id' => $charge->id, 'stripe_object_id' => $refund['id'],
                    'stripe_parent_object_id' => $refund['charge'], 'processed_at' => now(),
                    'metadata' => ['classification' => 'customer_refund', 'stripe_status' => 'succeeded',
                        'balance_transaction_id' => $refund['balance_transaction'] ?? null, 'caregiver_reversal_cents' => 0,
                        'reversal_policy' => 'exact', 'manual_payout_receipt' => self::RECEIPT]])->save();
            }
            $payment->operations()->where('type', Operation::TYPE_EARNING)->where('status', Operation::STATUS_SUCCEEDED)
                ->update(['status' => Operation::STATUS_REVERSED]);
            $payment->operations()->create($this->operationBase() + ['type' => Operation::TYPE_EARNING,
                'status' => Operation::STATUS_SUCCEEDED, 'amount_cents' => 28000, 'processed_at' => now(),
                'idempotency_key' => 'keri-earning:'.self::RECEIPT, 'metadata' => ['net_earnings_cents' => self::NET,
                    'processing_fee_cents' => 960, 'fee_invoice_id' => self::INVOICE, 'manual_payout_receipt' => self::RECEIPT]]);
            $payment->operations()->create($this->operationBase() + ['type' => Operation::TYPE_TRANSFER,
                'status' => Operation::STATUS_SUCCEEDED, 'amount_cents' => self::NET, 'stripe_object_id' => $transfer['id'],
                'idempotency_key' => 'keri-transfer:'.self::RECEIPT, 'processed_at' => now(),
                'metadata' => ['manual_payout_receipt' => self::RECEIPT, 'funding_source' => 'platform', 'destination' => self::DESTINATION]]);
            $booking->update(['worked_minutes' => 840]);
            $payment->update(['worked_minutes' => 840, 'family_care_amount_cents' => 32200,
                'caregiver_gross_amount_cents' => 28000, 'caregiver_amount_cents' => self::NET,
                // $42 regular margin less the $15.67 fees lost on the erroneous, refunded charges.
                'platform_fee_cents' => 4200, 'platform_margin_cents' => 2633, 'platform_contribution_cents' => 0,
                'amount_refunded_cents' => 51980, 'overage_pending_cents' => 0, 'status' => CareBookingPayment::STATUS_REFUNDED,
                'stripe_transfer_id' => $transfer['id'], 'transferred_at' => now(), 'last_error' => null]);
            $this->markPayoutPaid($transfer['id']);
            $receipt->update(['status' => 'manual_paid', 'provider_payload' => ['transfer_id' => $transfer['id'],
                'refunds' => $provider['refunds']], 'after_snapshot' => $this->state(), 'booking_applied_at' => now(),
                'payout_applied_at' => now(), 'applied_at' => now(), 'last_error' => null]);
            CareBookingEvent::create(['care_booking_id' => 477, 'actor_user_id' => $receipt->actor_admin_user_id,
                'actor_role' => 'admin', 'event_type' => 'manual_payout_reconciled', 'happened_at' => now(),
                'payload' => ['receipt' => self::RECEIPT, 'transfer_id' => $transfer['id'], 'worked_minutes' => 840,
                    'gross_cents' => 28000, 'fee_cents' => 960, 'net_cents' => self::NET, 'refunds_cents' => 51980]]);

            return $this->result('paid_and_reconciled', $transfer['id']);
        });
    }

    private function markPayoutPaid(string $transferId): void
    {
        $item = CaregiverPayoutItem::where('care_booking_id', 477)->first();
        $payout = $item?->payout ?: CaregiverPayout::create(['caregiver_user_id' => 347, 'period_start_on' => '2026-12-07',
            'period_end_on' => '2026-12-07', 'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'usd',
            'gross_amount' => 0, 'adjustments_amount' => 0, 'net_amount' => 0]);
        CaregiverPayoutItem::updateOrCreate(['care_booking_id' => 477], ['caregiver_payout_id' => $payout->id,
            'caregiver_user_id' => 347, 'care_booking_payment_id' => 285, 'financial_reference' => self::REFERENCE,
            'status' => 'paid', 'currency' => 'usd', 'gross_amount' => 280, 'processing_fee_amount' => 9.60,
            'amount' => 270.40, 'stripe_transfer_ids' => [$transferId], 'included_at' => now(), 'paid_at' => now(),
            'notes' => '14 hours; $9.60 allocated from paid invoice 0003. Manual receipt '.self::RECEIPT.'. Automatic repayment blocked.']);
        $items = $payout->items()->get();
        $paid = $items->every(fn ($row) => $row->status === 'paid');
        $payout->update(['gross_amount' => $items->sum('gross_amount'), 'net_amount' => $items->sum('amount'),
            'adjustments_amount' => $items->sum('amount') - $items->sum('gross_amount'),
            'status' => $paid ? 'paid' : 'processing', 'paid_at' => $paid ? now() : null]);
    }

    private function validateContext(): void
    {
        $booking = CareBooking::findOrFail(477);
        $payment = $booking->payment()->findOrFail(285);
        $this->require((int) $booking->caregiver_user_id === 347 && (int) $booking->family_account_id === 66
            && (int) $booking->family_user_id === 597 && (int) $booking->care_request_id === 512
            && $booking->scheduled_start_at->toDateString() === '2026-12-07'
            && $booking->status === 'completed' && $booking->dispute_status === 'none'
            && in_array((int) $booking->worked_minutes, [1356, 840], true)
            && (int) $booking->caregiver_gross_rate_cents === 2000 && (int) $booking->family_care_rate_cents === 2300
            && (int) $booking->family_processing_fee_rate_cents === 0 && ! $booking->caregiver_pay_key
            && $booking->caregiver?->caregiverProfile?->stripe_connect_account_id === self::DESTINATION,
            'The reviewed shift, pay agreement or caregiver destination changed. Nothing sent.');
        $this->require($payment->currency === 'usd' && (int) $payment->caregiver_user_id === 347
            && $payment->stripe_customer_id === self::CUSTOMER && $payment->financial_reference === self::REFERENCE
            && in_array($payment->status, ['transfer_failed', 'captured', 'refunded', 'partially_refunded'], true)
            && (int) $payment->amount_captured_cents === 51980 && ! $payment->stripe_transfer_id && ! $payment->transferred_at
            && ! $payment->hasPrepaidVisitHold() && ! $payment->operations()->whereIn('type', [Operation::TYPE_TRANSFER, Operation::TYPE_TRANSFER_REVERSAL])->exists()
            && ! CaregiverPayoutItem::where('care_booking_id', 477)->where(fn ($q) => $q->whereNotNull('paid_at')->orWhere('status', 'paid'))->exists()
            && ! CareHourBookingFunding::where('care_booking_id', 477)->exists()
            && ! CareBookingCorrection::where('care_booking_id', 477)->exists(),
            'An existing payment, correction or funding record needs review. Nothing sent.');
        $charges = $payment->operations()->where('type', Operation::TYPE_CHARGE)->where('status', Operation::STATUS_SUCCEEDED)
            ->pluck('amount_cents', 'stripe_object_id')->all();
        $this->require(count($charges) === 2 && $charges == self::REFUNDED_CHARGES, 'The captured-charge ledger differs from the reviewed charges.');
    }

    private function validateRefundLedger(array $provider): void
    {
        $refunds = collect($provider['refunds'])->keyBy('id');
        foreach (Operation::where('care_booking_payment_id', 285)->where('type', Operation::TYPE_REFUND)->get() as $row) {
            $refund = $refunds->get($row->stripe_object_id);
            $this->require($refund !== null && (int) $row->amount_cents === (int) $refund['amount']
                && $row->stripe_parent_object_id === $refund['charge'], 'An app refund differs from Stripe. Review required before paying.');
        }
    }

    private function validateProvider(array $p): void
    {
        $this->require($p['platform'] === self::PLATFORM && $p['livemode'] === true
            && data_get($p, 'recipient.id') === self::DESTINATION && data_get($p, 'recipient.livemode') === true
            && ! data_get($p, 'recipient.closed'), 'Stripe platform, mode or recipient differs from this case.');
        $invoice = $p['invoice'];
        $charge = $p['invoice_charge'];
        $this->require($invoice['id'] === self::INVOICE && $invoice['customer'] === self::CUSTOMER
            && $invoice['status'] === 'paid' && (int) $invoice['amount_paid'] === 36800
            && $charge['id'] === self::INVOICE_CHARGE && $charge['customer'] === self::CUSTOMER
            && $charge['livemode'] === true && $charge['paid'] === true && $charge['captured'] === true
            && (int) $charge['amount'] === 36800 && (int) $charge['amount_refunded'] === 0 && ! $charge['disputed']
            && (int) data_get($charge, 'balance_transaction.fee') === 1097,
            'The paid prepaid invoice or its actual Stripe fee changed. Review the $9.60 deduction.');
        $this->require(count($p['charges']) === 2, 'The two refunded charges must be verified.');
        foreach ($p['charges'] as $refunded) {
            $expected = self::REFUNDED_CHARGES[$refunded['id']] ?? -1;
            $refunds = collect($p['refunds'])->where('charge', $refunded['id']);
            $this->require($refunded['customer'] === self::CUSTOMER && $refunded['livemode'] === true
                && $refunded['currency'] === 'usd' && ! $refunded['disputed']
                && (int) $refunded['amount'] === $expected && (int) $refunded['amount_refunded'] === $expected
                && $refunds->isNotEmpty() && $refunds->every(fn ($r) => $r['status'] === 'succeeded' && $r['currency'] === 'usd')
                && (int) $refunds->sum('amount') === $expected, 'Both erroneous charges must already be fully refunded. Nothing sent.');
        }
        $this->require((int) collect($p['charges'])->sum(fn ($c) => data_get($c, 'balance_transaction.fee')) === 1567,
            'The refunded-charge fees changed. Review the receipt before continuing.');
    }

    private function auditTransfers(array $transfers): ?array
    {
        $this->require(array_diff(array_keys(self::PREVIOUS_TRANSFERS), array_column($transfers, 'id')) === [],
            'The full previously reviewed transfer history was not returned. Nothing sent.');
        $found = null;
        foreach ($transfers as $transfer) {
            if (isset(self::PREVIOUS_TRANSFERS[$transfer['id']])) {
                $this->require((int) $transfer['amount'] === self::PREVIOUS_TRANSFERS[$transfer['id']]
                    && $transfer['destination'] === self::DESTINATION && $transfer['currency'] === 'usd'
                    && ! $transfer['reversed'] && (int) $transfer['amount_reversed'] === 0, 'An older Keri transfer changed. Review required.');

                continue;
            }
            $this->require(data_get($transfer, 'metadata.manual_payout_receipt') === self::RECEIPT,
                'A new or unrecognized Keri transfer exists. Review it before paying; nothing sent.');
            $this->validateTransfer($transfer);
            $this->require($found === null, 'More than one settlement transfer exists. Stop: possible duplicate payment.');
            $found = $transfer;
        }

        return $found;
    }

    private function validateTransfer(array $t): void
    {
        $this->require(! empty($t['id']) && (int) $t['amount'] === self::NET && $t['currency'] === 'usd'
            && $t['destination'] === self::DESTINATION && $t['livemode'] === true
            && ! $t['reversed'] && (int) $t['amount_reversed'] === 0 && empty($t['source_transaction'])
            && data_get($t, 'metadata.manual_payout_receipt') === self::RECEIPT
            && (int) data_get($t, 'metadata.care_booking_id') === 477,
            'The Stripe transfer does not match the authorized $270.40 settlement. Do not resend.');
    }

    private function state(): array
    {
        $booking = CareBooking::findOrFail(477);
        $payment = $booking->payment()->findOrFail(285);

        return ['booking' => $booking->only(['id', 'care_request_id', 'caregiver_user_id', 'family_account_id', 'family_user_id',
            'status', 'dispute_status', 'worked_minutes', 'started_at', 'completed_at', 'scheduled_start_at',
            'caregiver_gross_rate_cents', 'family_care_rate_cents', 'caregiver_fee_policy', 'caregiver_pay_key']),
            'payment' => $payment->only(['id', 'status', 'currency', 'worked_minutes', 'amount_captured_cents', 'amount_refunded_cents',
                'caregiver_amount_cents', 'stripe_transfer_id', 'stripe_customer_id', 'financial_reference']),
            // Routine fee-refresh timestamps do not change the business state.
            'operations' => $payment->operations()->orderBy('id')->get()->map->only([
                'id', 'type', 'status', 'amount_cents', 'stripe_object_id', 'parent_operation_id'])->all(),
            'payout' => CaregiverPayoutItem::where('care_booking_id', 477)->first()?->only(['id', 'status', 'amount', 'stripe_transfer_ids', 'paid_at'])];
    }

    private function fingerprint(): string
    {
        return hash('sha256', json_encode($this->state(), JSON_THROW_ON_ERROR));
    }

    private function receipt(): ?CareBookingCorrection
    {
        $receipt = CareBookingCorrection::where('client_request_id', self::RECEIPT)->first();
        $this->require(! $receipt || ((int) $receipt->care_booking_id === 477 && $receipt->action === self::ACTION),
            'The receipt identifier belongs to another operation. Nothing sent.');

        return $receipt;
    }

    private function operationBase(): array
    {
        return ['care_booking_id' => 477, 'family_account_id' => 66, 'financial_reference' => self::REFERENCE,
            'currency' => 'usd', 'occurred_at' => now()];
    }

    private function result(string $status, string $transfer): array
    {
        return ['status' => $status, 'booking_id' => 477, 'worked_hours' => 14, 'paid_cents' => self::NET,
            'transfer_id' => $transfer, 'automatic_repayments_blocked' => true, 'customer_money_sent_or_refunded' => 0];
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
