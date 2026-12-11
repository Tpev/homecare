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
use App\Models\CaregiverProfile;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** One reviewed settlement. A committed receipt permanently makes reruns recovery-only. */
class KeriAdrianPayout
{
    public const RECEIPT = '69595009-f065-4977-b7b0-1f30f03dc56c';

    public const ACTION = 'keri_adrian_dec9_payout';

    public const PLATFORM = 'acct_1TdVro6ewFB76RHF';

    public const DESTINATION = 'acct_1UDPGT4eyZiydiV6';

    public const CUSTOMER = 'cus_VjtUhLYbBfE026';

    public const REFERENCE = 'SHIFT-01M99TV6M98PF8PMNKQBJ2YE5X';

    public const INTENT = 'pi_3UkF086ewFB76RHF0gNeCaB5';

    public const CHARGE = 'ch_3UkF086ewFB76RHF0uitqJDB';

    public const NET = 5190;

    public const PREVIOUS_TRANSFERS = ['tr_1UlUEg6ewFB76RHFYWrftUgP' => 27040,
        'tr_3UMZeW6ewFB76RHF08bdOKsz' => 15631, 'tr_3UCFkG6ewFB76RHF1cmvxE5R' => 20851];

    public function __construct(private readonly KeriAdrianPayoutGateway $gateway) {}

    public static function guarded(int $bookingId): bool
    {
        return $bookingId === 528 && CareBookingCorrection::where('care_booking_id', 528)->where('action', self::ACTION)->exists();
    }

    public static function assertAutomaticTransferAllowed(array $metadata, string $group = '', ?string $transferId = null): void
    {
        $target = (int) ($metadata['care_booking_id'] ?? 0) === 528
            || ($metadata['financial_reference'] ?? '') === self::REFERENCE || $group === 'LOLO_'.self::REFERENCE
            || $group === 'care-hours-booking-528';
        if (($target && self::guarded(528)) || ($transferId && CareBookingCorrection::where('care_booking_id', 528)
            ->where('action', self::ACTION)->where('provider_payload->transfer_id', $transferId)->exists())) {
            throw new PaymentException('Keri’s Adrian settlement is managed by its receipt. Use payments:pay-keri-adrian --reconcile; automatic transfers and reversals are blocked.');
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
            $this->require(! $transfer, 'A transfer exists without this receipt. Do not send again; review the existing payment.');
        }

        return ['booking_id' => 528, 'caregiver' => 'Keri Battles #347', 'family' => 'Adrian Wilson #502',
            'shift_date' => '2026-12-09', 'hours' => 2, 'family_already_paid_cents' => 6200,
            'gross_cents' => 5400, 'stripe_fee_deduction_cents' => 210, 'pay_cents' => self::NET,
            'stripe_account_ready' => true, 'app_account_ready' => CaregiverProfile::findOrFail(313)->stripeConnectIsReady(),
            'available_usd_cents' => $provider['available_usd_cents'], 'expected_state' => $this->fingerprint(),
            'receipt_status' => $receipt?->status, 'existing_transfer_id' => $transfer['id'] ?? null,
            'customer_money_sent_or_refunded' => 0];
    }

    public function apply(User $admin, string $expectedState): array
    {
        $this->require($admin->role === 'admin', 'Select an existing administrator.');

        return Cache::lock('keri-adrian-payout', 900)->block(5, function () use ($admin, $expectedState) {
            if ($this->receipt()) {
                return $this->recoverLocked();
            }
            DB::transaction(function () use ($admin, $expectedState) {
                // Match normal payment workers' lock order; inspect Stripe after acquiring both rows.
                $booking = CareBooking::lockForUpdate()->findOrFail(528);
                $payment = $booking->payment()->lockForUpdate()->findOrFail(294);
                $this->require(! $this->receipt(), 'Another run reserved this payment. Use --reconcile.');
                $this->validateContext();
                $this->require(hash_equals($expectedState, $this->fingerprint()), 'Shift or payment changed after preview. Run the preview again; nothing sent.');
                $provider = $this->gateway->inspect();
                $this->validateProvider($provider);
                $this->require(! $this->auditTransfers($provider['transfers']), 'An existing transfer requires reconciliation. Nothing sent.');
                $this->require($provider['available_usd_cents'] >= self::NET, 'Insufficient available USD balance. Nothing sent.');
                CareBookingCorrection::create(['client_request_id' => self::RECEIPT, 'care_booking_id' => 528,
                    'actor_admin_user_id' => $admin->id, 'source' => 'manual_payout_reconciliation', 'action' => self::ACTION,
                    'status' => 'manual_submitted', 'attempt_count' => 1, 'previous_charge_cents' => 6200,
                    'target_charge_cents' => 6200, 'payment_delta_cents' => 0, 'caregiver_delta_cents' => self::NET,
                    'reason' => 'Owner authorized $51.90 for Adrian December 9: $54 gross less $2.10 actual Stripe fee. Refresh Keri Stripe status; no customer charge or refund.',
                    'before_snapshot' => $this->state() + ['stripe_profile' => CaregiverProfile::findOrFail(313)->only([
                        'stripe_charges_enabled', 'stripe_payouts_enabled', 'stripe_connect_onboarding_completed_at', 'stripe_connect_last_synced_at'])],
                    'requested_changes' => ['net_cents' => self::NET, 'refresh_connect_status' => true],
                    'preview' => ['expected_state' => $expectedState],
                    'internal_note_client_id' => (string) Str::uuid(), 'public_reply_client_id' => (string) Str::uuid()]);
                // Existing deployed workers also honor this hold if an older job survives deployment.
                $payment->update(['metadata' => array_replace_recursive((array) $payment->metadata, [
                    'prepaid_visit_recovery' => ['state' => 'held', 'reason' => self::ACTION],
                    'manual_payout' => ['receipt' => self::RECEIPT, 'automatic_payments_blocked' => true]])]);
                $this->syncProfile($provider);
            });
            // The durable attempt is committed BEFORE Stripe I/O. Never dispatch again, even after 24 hours.
            try {
                $transfer = $this->gateway->send();
                $this->receipt()->update(['provider_payload' => ['transfer_id' => $transfer['id'] ?? null]]);
                $this->validateTransfer($transfer);

                return $this->recoverLocked();
            } catch (Throwable $error) {
                throw new RuntimeException('Payment outcome needs verification. Run --reconcile; it cannot send money. Do not send a separate payment.', 0, $error);
            }
        });
    }

    public function recover(User $admin): array
    {
        $this->require($admin->role === 'admin', 'Select an existing administrator.');

        return Cache::lock('keri-adrian-payout', 900)->block(5, fn () => $this->recoverLocked());
    }

    private function recoverLocked(): array
    {
        $receipt = $this->receipt();
        $this->require($receipt !== null, 'No receipt exists. Run the preview first.');
        $provider = $this->gateway->inspect();
        $this->validateProvider($provider, requireReady: false);
        $transfer = $this->auditTransfers($provider['transfers']);
        $this->require($transfer !== null, 'No confirmed $51.90 transfer found. Payment remains held; recovery never sends money.');
        $savedId = data_get($receipt->provider_payload, 'transfer_id');
        $this->require(! $savedId || $savedId === $transfer['id'], 'Stripe differs from the saved receipt. Review required; do not resend.');

        return DB::transaction(function () use ($provider, $transfer) {
            $booking = CareBooking::lockForUpdate()->findOrFail(528);
            $payment = $booking->payment()->lockForUpdate()->findOrFail(294);
            $receipt = $this->receipt();
            if ($receipt->status === 'manual_paid') {
                $operations = $payment->operations()->where('type', Operation::TYPE_TRANSFER)->get();
                $item = CaregiverPayoutItem::where('care_booking_id', 528)->first();
                $this->require($payment->status === 'transferred' && $payment->stripe_transfer_id === $transfer['id']
                    && (int) $payment->caregiver_amount_cents === self::NET
                    && $operations->count() === 1 && $operations[0]->status === 'succeeded'
                    && $operations[0]->stripe_object_id === $transfer['id'] && (int) $operations[0]->amount_cents === self::NET
                    && $item?->status === 'paid' && (float) $item->amount === 51.90 && $item->stripe_transfer_ids === [$transfer['id']],
                    'Paid app records changed. Review the saved receipt; no resend.');
                $this->syncProfile($provider);

                return $this->result('already_paid', $transfer['id']);
            }
            $this->require(hash_equals((string) data_get($receipt->preview, 'expected_state'), $this->fingerprint()),
                'App records changed after reservation. Review the saved transfer; do not pay again.');
            $charge = $payment->operations()->where('type', Operation::TYPE_CHARGE)->where('stripe_object_id', self::CHARGE)->firstOrFail();
            $payment->operations()->create(['care_booking_id' => 528, 'family_account_id' => 52,
                'financial_reference' => self::REFERENCE, 'currency' => 'usd', 'type' => Operation::TYPE_TRANSFER,
                'status' => Operation::STATUS_SUCCEEDED, 'amount_cents' => self::NET, 'parent_operation_id' => $charge->id,
                'stripe_object_id' => $transfer['id'], 'stripe_parent_object_id' => self::CHARGE,
                'idempotency_key' => 'keri-adrian-transfer:'.self::RECEIPT, 'occurred_at' => now(), 'processed_at' => now(),
                'metadata' => ['manual_payout_receipt' => self::RECEIPT, 'funding_source' => 'platform', 'destination' => self::DESTINATION]]);
            $payment->update(['status' => CareBookingPayment::STATUS_TRANSFERRED, 'stripe_transfer_id' => $transfer['id'],
                'transferred_at' => now(), 'last_error' => null]);
            $this->markPayoutPaid($transfer['id']);
            $this->syncProfile($provider);
            $receipt->update(['status' => 'manual_paid', 'provider_payload' => ['transfer_id' => $transfer['id']],
                'after_snapshot' => $this->state(), 'booking_applied_at' => now(), 'payout_applied_at' => now(), 'applied_at' => now()]);
            CareBookingEvent::create(['care_booking_id' => 528, 'actor_user_id' => $receipt->actor_admin_user_id,
                'actor_role' => 'admin', 'event_type' => 'manual_payout_reconciled', 'happened_at' => now(),
                'payload' => ['receipt' => self::RECEIPT, 'transfer_id' => $transfer['id'], 'gross_cents' => 5400,
                    'fee_cents' => 210, 'net_cents' => self::NET, 'connect_status_refreshed' => true]]);

            return $this->result('paid_and_reconciled', $transfer['id']);
        });
    }

    private function syncProfile(array $provider): void
    {
        $profile = CaregiverProfile::lockForUpdate()->findOrFail(313);
        $this->require((int) $profile->user_id === 347 && $profile->stripe_connect_account_id === self::DESTINATION, 'Keri’s destination changed. Review required.');
        $ready = $provider['account']['charges_enabled'] && $provider['account']['payouts_enabled'];
        $profile->update(['stripe_charges_enabled' => $provider['account']['charges_enabled'],
            'stripe_payouts_enabled' => $provider['account']['payouts_enabled'],
            'stripe_connect_onboarding_completed_at' => $ready ? ($profile->stripe_connect_onboarding_completed_at ?: now()) : null,
            'stripe_connect_last_synced_at' => now()]);
    }

    private function markPayoutPaid(string $transferId): void
    {
        $item = CaregiverPayoutItem::where('care_booking_id', 528)->first();
        $payout = $item?->payout ?: CaregiverPayout::create(['caregiver_user_id' => 347, 'period_start_on' => '2026-12-09',
            'period_end_on' => '2026-12-09', 'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'USD',
            'gross_amount' => 0, 'adjustments_amount' => 0, 'net_amount' => 0]);
        CaregiverPayoutItem::updateOrCreate(['care_booking_id' => 528], ['caregiver_payout_id' => $payout->id,
            'caregiver_user_id' => 347, 'care_booking_payment_id' => 294, 'financial_reference' => self::REFERENCE,
            'status' => 'paid', 'currency' => 'USD', 'gross_amount' => 54, 'processing_fee_amount' => 2.10,
            'amount' => 51.90, 'stripe_transfer_ids' => [$transferId], 'included_at' => now(), 'paid_at' => now(),
            'notes' => 'Adrian December 9: $54 less $2.10 Stripe fee. Manual receipt '.self::RECEIPT]);
        $items = $payout->items()->get();
        $paid = $items->every(fn ($row) => $row->status === 'paid');
        $payout->update(['gross_amount' => $items->sum('gross_amount'), 'net_amount' => $items->sum('amount'),
            'adjustments_amount' => $items->sum('amount') - $items->sum('gross_amount'),
            'status' => $paid ? 'paid' : 'processing', 'paid_at' => $paid ? now() : null]);
    }

    private function validateContext(): void
    {
        $booking = CareBooking::findOrFail(528);
        $payment = $booking->payment()->findOrFail(294);
        $this->require((int) $booking->caregiver_user_id === 347 && (int) $booking->family_account_id === 52
            && (int) $booking->family_user_id === 502 && (int) $booking->care_request_id === 507
            && $booking->scheduled_start_at->toDateString() === '2026-12-09'
            && $booking->status === 'reviewed' && $booking->dispute_status === 'none' && (int) $booking->worked_minutes === 120
            && (int) $booking->caregiver_gross_rate_cents === 2700 && (int) $booking->family_care_rate_cents === 3000
            && (int) $booking->family_processing_fee_rate_cents === 100 && ! $booking->caregiver_pay_key
            && $booking->financial_reference === self::REFERENCE
            && $booking->caregiver?->caregiverProfile?->stripe_connect_account_id === self::DESTINATION,
            'The reviewed shift or caregiver destination changed. Nothing sent.');
        $this->require($payment->currency === 'usd' && (int) $payment->caregiver_user_id === 347
            && (int) $payment->family_account_id === 52 && (int) $payment->family_user_id === 502
            && $payment->stripe_customer_id === self::CUSTOMER && $payment->financial_reference === self::REFERENCE
            && $payment->stripe_payment_intent_id === self::INTENT && $payment->stripe_primary_charge_id === self::CHARGE
            && $payment->pricing_version === '2026-08-v2' && (int) $payment->worked_minutes === 120
            && in_array($payment->status, ['transfer_failed', 'captured'], true)
            && (int) $payment->amount_captured_cents === 6200 && (int) $payment->amount_refunded_cents === 0
            && (int) $payment->caregiver_gross_amount_cents === 5400 && (int) $payment->stripe_processing_fee_cents === 210
            && (int) $payment->caregiver_amount_cents === self::NET && (int) $payment->overage_pending_cents === 0
            && ! $payment->stripe_transfer_id && ! $payment->transferred_at && ! $payment->hasPrepaidVisitHold()
            && ! $payment->operations()->whereIn('type', [Operation::TYPE_TRANSFER, Operation::TYPE_TRANSFER_REVERSAL, Operation::TYPE_REFUND, Operation::TYPE_DISPUTE])->exists()
            && ! CaregiverPayoutItem::where('care_booking_id', 528)->where(fn ($q) => $q->whereNotNull('paid_at')->orWhere('status', 'paid'))->exists(),
            'The payment differs from the reviewed unpaid $51.90. Nothing sent.');
        $charges = $payment->operations()->where('type', Operation::TYPE_CHARGE)->get();
        $payout = CaregiverPayoutItem::where('care_booking_id', 528)->first();
        $this->require(! $payout || (! $payout->stripe_transfer_ids && ! $payout->paid_at
            && ! $payout->payout?->paid_at && ! $payout->payout?->provider_reference),
            'The payout record contains a prior settlement reference. Review it before paying.');
        $this->require($charges->count() === 1 && $charges[0]->status === 'succeeded'
            && $charges[0]->stripe_object_id === self::CHARGE && (int) $charges[0]->amount_cents === 6200,
            'The captured-charge ledger changed. Nothing sent.');
    }

    private function validateProvider(array $p, bool $requireReady = true): void
    {
        $this->require($p['platform'] === self::PLATFORM && $p['livemode'] === true
            && data_get($p, 'recipient.id') === self::DESTINATION && data_get($p, 'recipient.livemode') === true
            && data_get($p, 'account.id') === self::DESTINATION, 'Stripe platform, mode or recipient differs from this case.');
        if ($requireReady) {
            $this->require(! data_get($p, 'recipient.closed')
                && data_get($p, 'recipient.configuration.recipient.capabilities.stripe_balance.stripe_transfers.status') === 'active'
                && data_get($p, 'account.charges_enabled') === true && data_get($p, 'account.payouts_enabled') === true,
                'Stripe has not enabled Keri’s account. Nothing sent.');
        }
        $pi = $p['intent'];
        $charge = $p['charge'];
        $this->require($pi['id'] === self::INTENT && $pi['livemode'] === true && $pi['customer'] === self::CUSTOMER
            && $pi['currency'] === 'usd' && $pi['status'] === 'succeeded' && (int) $pi['amount_received'] === 6200
            && $pi['latest_charge'] === self::CHARGE && $charge['id'] === self::CHARGE && $charge['customer'] === self::CUSTOMER
            && $charge['livemode'] === true && $charge['currency'] === 'usd' && $charge['paid'] === true && $charge['captured'] === true
            && (int) $charge['amount_refunded'] === 0 && ! $charge['disputed']
            && (int) data_get($charge, 'balance_transaction.amount') === 6200 && (int) data_get($charge, 'balance_transaction.fee') === 210,
            'Adrian’s captured $62 payment or its $2.10 fee changed. Review required.');
    }

    private function auditTransfers(array $transfers): ?array
    {
        $this->require(array_diff(array_keys(self::PREVIOUS_TRANSFERS), array_column($transfers, 'id')) === [], 'Incomplete previously reviewed transfer history. Nothing sent.');
        $found = null;
        foreach ($transfers as $transfer) {
            if (isset(self::PREVIOUS_TRANSFERS[$transfer['id']])) {
                $this->require((int) $transfer['amount'] === self::PREVIOUS_TRANSFERS[$transfer['id']]
                    && $transfer['destination'] === self::DESTINATION && $transfer['currency'] === 'usd'
                    && ! $transfer['reversed'] && (int) $transfer['amount_reversed'] === 0, 'An older Keri transfer changed. Review required.');

                continue;
            }
            $this->validateTransfer($transfer);
            $this->require($found === null, 'Multiple settlement transfers exist. Stop: possible duplicate payment.');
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
            && (int) data_get($t, 'metadata.care_booking_id') === 528
            && (int) data_get($t, 'metadata.care_booking_payment_id') === 294,
            'A new or mismatched Keri transfer exists. Review it before paying; do not resend.');
    }

    private function state(): array
    {
        $booking = CareBooking::findOrFail(528);
        $payment = $booking->payment()->findOrFail(294);

        return ['booking' => $booking->only(['id', 'care_request_id', 'caregiver_user_id', 'family_account_id', 'family_user_id',
            'status', 'dispute_status', 'worked_minutes', 'started_at', 'completed_at', 'scheduled_start_at',
            'caregiver_gross_rate_cents', 'family_care_rate_cents', 'family_processing_fee_rate_cents', 'caregiver_pay_key']),
            'destination' => $booking->caregiver?->caregiverProfile?->stripe_connect_account_id,
            'payment' => $payment->only(['id', 'status', 'currency', 'worked_minutes', 'amount_captured_cents', 'amount_refunded_cents',
                'caregiver_gross_amount_cents', 'stripe_processing_fee_cents', 'caregiver_amount_cents', 'overage_pending_cents',
                'stripe_transfer_id', 'stripe_customer_id', 'stripe_payment_intent_id', 'stripe_primary_charge_id', 'financial_reference']),
            // Routine fee-refresh and account-sync timestamps are not payment changes.
            'operations' => $payment->operations()->orderBy('id')->get()->map->only([
                'id', 'type', 'status', 'amount_cents', 'stripe_object_id', 'parent_operation_id'])->all(),
            'payout' => CaregiverPayoutItem::where('care_booking_id', 528)->first()?->only(['id', 'status', 'amount', 'stripe_transfer_ids', 'paid_at'])];
    }

    private function fingerprint(): string
    {
        return hash('sha256', json_encode($this->state(), JSON_THROW_ON_ERROR));
    }

    private function receipt(): ?CareBookingCorrection
    {
        $receipt = CareBookingCorrection::where('client_request_id', self::RECEIPT)->first();
        $this->require(! $receipt || ((int) $receipt->care_booking_id === 528 && $receipt->action === self::ACTION), 'Receipt identifier conflict. Nothing sent.');

        return $receipt;
    }

    private function result(string $status, string $transfer): array
    {
        return ['status' => $status, 'booking_id' => 528, 'paid_cents' => self::NET, 'transfer_id' => $transfer,
            'stripe_status_refreshed' => true, 'automatic_repayments_blocked' => true, 'customer_money_sent_or_refunded' => 0];
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
