<?php

namespace App\Services\CareHours;

use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CareBookingEvent;
use App\Models\CaregiverPayout;
use App\Models\CaregiverPayoutItem;
use App\Models\CareHourBookingFunding;
use App\Models\CareHourPaymentOperation;
use App\Models\CareHourSettlement;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Case-specific agreement receipt. Original visits, transfers and customer balances remain auditable. */
class TanyaPayoutReconciliation
{
    public const BATCH = '3ea89774-503f-45c2-a50b-83c15a9c0189';

    public const ACTION = 'tanya_nov2026_settlement';

    public const PLATFORM = 'acct_1TdVro6ewFB76RHF';

    public const DESTINATION = 'acct_1UCjCq610bLHqb95';

    public const BOOKINGS = [402, 403, 404, 405];

    public const ORIGINAL = ['tr_1UgU0p6ewFB76RHFrGqJKsge' => 8100, 'tr_1UgZzp6ewFB76RHFKugU2NUl' => 5400];

    private const NEW_ALLOCATIONS = [402 => 0, 403 => 2700, 404 => 8100, 405 => 8100];

    private const OLD_ALLOCATIONS = [402 => 8100, 403 => 5400, 404 => 0, 405 => 0];

    public function __construct(private readonly TanyaPayoutGateway $gateway) {}

    /** A durable receipt disables ALL automatic payout/reversal recalculation, including after a crash. */
    public static function guarded(int $bookingId): bool
    {
        return in_array($bookingId, self::BOOKINGS, true)
            && CareBookingCorrection::where('care_booking_id', $bookingId)->where('action', self::ACTION)->exists();
    }

    public function preview(User $admin): array
    {
        $this->require($admin->role === 'admin', 'An existing administrator must be selected.');
        $state = $this->state();
        $this->validateContext($state);
        $provider = $this->gateway->inspect();
        $batch = $this->validateHistory($provider);
        $receipts = $this->receipts();
        $this->require($receipts->count() === 0 || $receipts->count() === 4, 'Incomplete receipt set; manual review required.');
        $this->require(! $batch || $receipts->count() === 4, 'A batch transfer exists without all app receipts. Do not send again.');
        if ($receipts->isEmpty()) {
            $this->validateOriginalOperations($state);
        }

        return ['batch' => self::BATCH, 'admin' => ['id' => $admin->id, 'name' => $admin->name],
            'caregiver' => 'Tanya #414', 'family' => 'Sonya Peterson #83', 'currency' => 'usd',
            'agreed_total_cents' => 32400, 'previously_received_cents' => 13500, 'new_transfer_cents' => 18900,
            'allocations' => array_map(fn ($id) => ['booking_id' => $id, 'agreed_cents' => 8100,
                'previous_credit_cents' => self::OLD_ALLOCATIONS[$id], 'new_credit_cents' => self::NEW_ALLOCATIONS[$id]], self::BOOKINGS),
            'available_usd_cents' => $provider['available_usd_cents'],
            'existing_receipts' => $receipts->map->only(['id', 'status', 'care_booking_id', 'last_error'])->all(),
            'existing_batch_transfer' => $batch['id'] ?? null,
            'expected_state' => $this->fingerprint($state),
            'notes' => ['Original check-in/out and worked minutes are preserved.',
                'The $54 originally tagged to Thanksgiving is credited to Friday in the adjustment journal; Stripe history is not rewritten.',
                'The separate Friday minute ($0.45) is outside the authorized $189 and remains documented for review.',
                'Existing customer overage balances are preserved; no customer charge or refund is made.',
                'Existing receipts make reruns recovery-only: no further transfer request is dispatched.']];
    }

    public function apply(User $admin, string $expectedState): array
    {
        $this->require($admin->role === 'admin', 'An existing administrator must be selected.');

        return $this->withLocks(function () use ($admin, $expectedState): array {
            if ($this->receipts()->isNotEmpty()) {
                return $this->recoverLocked();
            }
            $provider = $this->gateway->inspect();
            $this->require($this->validateHistory($provider) === null, 'The reconciliation transfer already exists.');
            $this->require($provider['available_usd_cents'] >= 18900, 'Insufficient available USD balance. Nothing changed.');
            $this->require(data_get($provider, 'recipient.configuration.recipient.capabilities.stripe_balance.stripe_transfers.status') === 'active', 'Tanya cannot currently receive transfers.');
            DB::transaction(function () use ($admin, $expectedState): void {
                CareBooking::whereIn('id', self::BOOKINGS)->orderBy('id')->lockForUpdate()->get();
                CareHourSettlement::whereIn('care_booking_id', self::BOOKINGS)->orderBy('id')->lockForUpdate()->get();
                $state = $this->state();
                $this->validateContext($state);
                $this->validateOriginalOperations($state);
                $this->require(hash_equals($expectedState, $this->fingerprint($state)), 'App records changed after preview. Run the preview again; nothing was paid.');
                foreach (self::BOOKINGS as $id) {
                    CareBookingCorrection::create([
                        'client_request_id' => $this->receiptUuid($id), 'care_booking_id' => $id, 'support_ticket_id' => 111,
                        'actor_admin_user_id' => $admin->id, 'source' => 'manual_payout_reconciliation', 'action' => self::ACTION,
                        'status' => 'manual_reserved', 'caregiver_delta_cents' => self::NEW_ALLOCATIONS[$id],
                        'reason' => 'Owner authorized exactly $189 remaining for Sonya visits, $81 per scheduled shift including the Thanksgiving agreement. Preserve original time and customer balances.',
                        'before_snapshot' => $state, 'requested_changes' => ['batch' => self::BATCH, 'agreed_cents' => 8100,
                            'previous_credit_cents' => self::OLD_ALLOCATIONS[$id], 'new_credit_cents' => self::NEW_ALLOCATIONS[$id]],
                        'preview' => ['expected_state' => $expectedState, 'original_transfer_ids' => array_keys(self::ORIGINAL),
                            'friday_extra_minute_cents_not_authorized' => 45],
                        'internal_note_client_id' => (string) Str::uuid(), 'public_reply_client_id' => (string) Str::uuid(),
                    ]);
                    $this->event($id, $admin->id, 'manual_payout_reserved', ['batch' => self::BATCH, 'new_credit_cents' => self::NEW_ALLOCATIONS[$id]]);
                }
                foreach (CareHourPaymentOperation::whereIn('care_hour_booking_funding_id', [1, 2, 3, 4])->get() as $operation) {
                    if ($operation->status !== 'succeeded') {
                        $operation->update(['status' => 'cancelled', 'last_error' => 'Superseded by audited reconciliation '.self::BATCH,
                            'metadata' => array_merge($operation->metadata ?? [], ['tanya_reconciliation_id' => self::BATCH,
                                'prior_status' => $operation->status, 'provider_history_verified_no_transfer' => true])]);
                    }
                }
                CareHourSettlement::whereIn('care_booking_id', self::BOOKINGS)->update([
                    'status' => 'funding_on_hold', 'paid_at' => null,
                    'last_error' => 'Owner-authorized manual reconciliation pending. Do not retry the old transfers. Receipt '.self::BATCH,
                ]);
                $checkpoint = $this->fingerprint($this->state());
                foreach ($this->receipts() as $receipt) {
                    $receipt->update(['provider_payload' => ['checkpoint' => $checkpoint]]);
                }
            });
            // Commit intent before Stripe I/O. A retry NEVER dispatches again, even after key expiry.
            DB::transaction(function (): void {
                $rows = $this->receipts();
                $this->require($rows->count() === 4 && $rows->every(fn ($r) => $r->status === 'manual_reserved'), 'Receipt state changed; do not dispatch.');
                foreach ($rows as $receipt) {
                    $receipt->update(['status' => 'manual_submitted', 'attempt_count' => 1]);
                }
            });
            try {
                $result = $this->gateway->send();
                $this->validateTransfer($result, 18900);
                $this->require(data_get($result, 'metadata.tanya_reconciliation_id') === self::BATCH, 'Transfer receipt does not identify this reconciliation.');
                // Save provider identity before any subsequent verification that could fail.
                foreach ($this->receipts() as $receipt) {
                    $receipt->update(['provider_payload' => array_merge($receipt->provider_payload ?? [], ['transfer_id' => $result['id']])]);
                }

                return $this->recoverLocked();
            } catch (Throwable $error) {
                foreach ($this->receipts() as $receipt) {
                    if ($receipt->status !== 'manual_paid') {
                        $receipt->update(['last_error' => 'Provider outcome needs read-only reconciliation; no automatic resend.']);
                    }
                }
                throw new RuntimeException('Payment outcome needs verification. Rerun with --reconcile; it can only read Stripe and finish the receipt. Do not create another payment.', 0, $error);
            }
        });
    }

    public function recover(User $admin): array
    {
        $this->require($admin->role === 'admin', 'An existing administrator must be selected.');

        return $this->withLocks(fn () => $this->recoverLocked());
    }

    private function recoverLocked(): array
    {
        $rows = $this->receipts();
        $this->require($rows->count() === 4, 'No complete reconciliation receipt exists; use the preview first.');
        $this->require(! $rows->contains(fn ($r) => $r->status === 'manual_attention'), 'Provider history changed after reconciliation; manual review is required. Automatic payments remain blocked.');
        $batch = $this->validateHistory($this->gateway->inspect());
        $this->require($batch !== null, 'No confirmed $189 transfer was found. The case remains held; this recovery never sends money.');
        if ($rows->every(fn ($r) => $r->status === 'manual_paid')) {
            $this->verifyFinished($batch['id']);

            return ['status' => 'already_reconciled', 'transfer_id' => $batch['id'], 'new_money_sent_this_run' => false];
        }
        DB::transaction(function () use ($batch): void {
            CareBooking::whereIn('id', self::BOOKINGS)->orderBy('id')->lockForUpdate()->get();
            $rows = $this->receipts();
            $checkpoint = $this->fingerprint($this->state());
            $this->require($rows->every(fn ($r) => in_array($r->status, ['manual_submitted', 'manual_reserved'], true)
                && data_get($r->provider_payload, 'checkpoint') === $checkpoint),
                'App records changed after reservation. Money must not be sent again; review the saved receipt.');
            foreach ($this->receipts() as $receipt) {
                $id = (int) $receipt->care_booking_id;
                $settlement = CareHourSettlement::where('care_booking_id', $id)->lockForUpdate()->firstOrFail();
                $this->require($settlement->currency === 'usd', 'Settlement currency changed.');
                $allocations = $this->allocations($id, $batch['id']);
                $settlement->update(['caregiver_gross_cents' => 8100, 'caregiver_net_cents' => 8100,
                    'payable_cents' => 8100, 'paid_cents' => 8100, 'status' => 'paid', 'paid_at' => now(),
                    'last_error' => null, 'revision' => $settlement->revision + 1]);
                $booking = $settlement->booking;
                $oldItem = CaregiverPayoutItem::where('care_booking_id', $id)->first();
                $payout = $oldItem?->payout ?: CaregiverPayout::create(['caregiver_user_id' => 414,
                    'period_start_on' => $booking->scheduled_start_at->toDateString(), 'period_end_on' => $booking->scheduled_start_at->toDateString(),
                    'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'usd', 'gross_amount' => 0,
                    'adjustments_amount' => 0, 'net_amount' => 0]);
                CaregiverPayoutItem::updateOrCreate(['care_booking_id' => $id], ['caregiver_payout_id' => $payout->id,
                    'caregiver_user_id' => 414, 'care_booking_payment_id' => null, 'financial_reference' => 'CHS-'.$settlement->id,
                    'status' => 'paid', 'currency' => 'usd', 'gross_amount' => 81, 'processing_fee_amount' => 0, 'amount' => 81,
                    'stripe_transfer_ids' => array_column($allocations, 'transfer_id'), 'included_at' => now(), 'paid_at' => now(),
                    'notes' => 'Agreed scheduled-shift settlement. Allocation journal: correction #'.$receipt->id.'. Original times and customer overages preserved.']);
                $items = $payout->items()->get();
                $allPaid = $items->every(fn ($item) => $item->status === 'paid');
                $payout->update(['gross_amount' => $items->sum('gross_amount'), 'net_amount' => $items->sum('amount'),
                    'adjustments_amount' => $items->sum('amount') - $items->sum('gross_amount'),
                    'status' => $allPaid ? 'paid' : 'processing', 'paid_at' => $allPaid ? now() : null]);
                if ($id === 405 && $booking->dispute_status === 'open') {
                    $booking->update(['status' => 'completed', 'dispute_status' => 'resolved']);
                }
                $receipt->update(['status' => 'manual_paid', 'provider_payload' => ['transfer_id' => $batch['id'],
                    'allocations' => $allocations, 'provider_confirmed_total_cents' => 32400],
                    'after_snapshot' => ['settlement' => $settlement->fresh()->toArray(), 'worked_minutes_preserved' => $booking->worked_minutes],
                    'last_error' => null, 'payout_applied_at' => now(), 'applied_at' => now()]);
                $this->event($id, $receipt->actor_admin_user_id, 'manual_payout_reconciled', ['batch' => self::BATCH,
                    'care_booking_correction_id' => $receipt->id, 'allocations' => $allocations]);
            }
            $ticket = SupportTicket::lockForUpdate()->findOrFail(111);
            $ticket->update(['status' => 'resolved', 'resolved_at' => now(), 'admin_note' => trim(($ticket->admin_note ?? '')."\n"
                .'Owner-authorized $189 transferred to Stripe; $324 agreed total including $135 previously received. Receipt '.self::BATCH
                .'; transfer '.$batch['id'].'. Friday extra minute ($0.45) not included; preserved for separate review. No bank-arrival claim or message sent.')]);
        });
        $this->verifyFinished($batch['id']);

        return ['status' => 'reconciled', 'transfer_id' => $batch['id'], 'total_paid_cents' => 32400,
            'bank_arrival' => 'Follows Tanya Stripe payout schedule; not confirmed by this command.', 'automatic_repayments_blocked' => true];
    }

    /** Signed webhook history can flag a discrepancy, never authorize another payment. */
    public function handleTransferEvent(array $object, ?bool $livemode, ?string $connectedAccount): bool
    {
        $id = $object['id'] ?? '';
        $operation = CareHourPaymentOperation::whereIn('care_hour_settlement_id', [1, 2, 3, 4])
            ->where('public_id', data_get($object, 'metadata.care_hour_operation_id', '__none__'))->first();
        if (! isset(self::ORIGINAL[$id]) && data_get($object, 'metadata.tanya_reconciliation_id') !== self::BATCH && ! $operation) {
            return false;
        }
        if ($this->receipts()->isEmpty()) {
            return false;
        }
        $this->require(! $connectedAccount && ($livemode ?? ($object['livemode'] ?? false)) === true, 'Reconciliation event has the wrong provider scope.');

        return $this->withLocks(function () use ($object, $id): bool {
            try {
                $this->validateTransfer($object, self::ORIGINAL[$id] ?? 18900);
                $this->require(isset(self::ORIGINAL[$id]) || data_get($object, 'metadata.tanya_reconciliation_id') === self::BATCH,
                    'A superseded operation unexpectedly transferred money.');
            } catch (Throwable) {
                DB::transaction(function (): void {
                    foreach ($this->receipts() as $receipt) {
                        $receipt->update(['status' => 'manual_attention', 'last_error' => 'Transfer or reversal history changed; review Stripe before any further action.']);
                    }
                    CareHourSettlement::whereIn('care_booking_id', self::BOOKINGS)->update([
                        'status' => 'funding_on_hold', 'paid_at' => null,
                        'last_error' => 'Manual reconciliation needs provider review; automatic payments remain blocked.',
                    ]);
                });
            }

            return true;
        });
    }

    private function state(): array
    {
        return ['bookings' => CareBooking::whereIn('id', self::BOOKINGS)->orderBy('id')->get()->map->only([
            'id', 'caregiver_user_id', 'family_user_id', 'family_account_id', 'care_request_id', 'status', 'dispute_status',
            'scheduled_start_at', 'scheduled_end_at', 'started_at', 'completed_at', 'worked_minutes', 'expected_minutes', 'caregiver_gross_rate_cents', 'updated_at'])->all(),
            'settlements' => CareHourSettlement::whereIn('care_booking_id', self::BOOKINGS)->orderBy('id')->get()->toArray(),
            'fundings' => CareHourBookingFunding::whereIn('care_booking_id', self::BOOKINGS)->orderBy('id')->get()->toArray(),
            'operations' => CareHourPaymentOperation::whereIn('care_hour_booking_funding_id', [1, 2, 3, 4])->orderBy('id')->get()->toArray(),
            'payout_items' => CaregiverPayoutItem::whereIn('care_booking_id', self::BOOKINGS)->orderBy('id')->get()->toArray(),
            'care_hour_family' => \App\Models\CareHourAccount::findOrFail(2)->family_account_id,
            'ticket' => SupportTicket::findOrFail(111)->only(['id', 'opener_user_id', 'care_booking_id', 'family_account_id', 'status', 'updated_at']),
            'caregiver_account' => User::findOrFail(414)->caregiverProfile?->stripe_connect_account_id];
    }

    private function validateContext(array $state): void
    {
        $this->require(count($state['bookings']) === 4 && count($state['settlements']) === 4 && count($state['fundings']) === 4, 'Expected exactly four Sonya bookings and settlements.');
        $this->require($state['caregiver_account'] === self::DESTINATION, 'Tanya account mapping changed.');
        $this->require((int) $state['care_hour_family'] === 83, 'Prepaid account belongs to a different family.');
        foreach ($state['bookings'] as $index => $booking) {
            $this->require((int) $booking['caregiver_user_id'] === 414 && (int) $booking['family_account_id'] === 83
                && (int) $booking['family_user_id'] === 665 && (int) $booking['worked_minutes'] === [129, 181, 180, 180][$index]
                && (int) $booking['care_request_id'] === [420, 428, 429, 430][$index]
                && (int) $booking['expected_minutes'] === ($index === 0 ? 120 : 180)
                && str_starts_with((string) $booking['scheduled_start_at'], '2026-11-'.(26 + $index))
                && in_array($booking['status'], ['completed', 'reviewed', 'disputed'], true), 'Visit identity, time or state changed; review the amount again.');
            $settlement = $state['settlements'][$index];
            $this->require((int) $settlement['id'] === $index + 1 && (int) $settlement['care_booking_id'] === self::BOOKINGS[$index]
                && (int) $settlement['care_hour_booking_funding_id'] === $index + 1 && $settlement['currency'] === 'usd', 'Settlement mapping changed.');
            $funding = $state['fundings'][$index];
            $this->require((int) $funding['id'] === $index + 1 && (int) $funding['care_booking_id'] === self::BOOKINGS[$index]
                && (int) $funding['care_hour_account_id'] === 2 && $funding['currency'] === 'usd'
                && $funding['status'] !== 'released', 'Prepaid funding mapping or state changed.');
        }
        $this->require((int) $state['ticket']['opener_user_id'] === 414 && (int) $state['ticket']['care_booking_id'] === 405
            && (int) $state['ticket']['family_account_id'] === 83, 'Dispute ticket identity changed.');
        $this->require(! \App\Models\CareBookingPayment::whereIn('care_booking_id', self::BOOKINGS)->exists(), 'Unexpected card-payment ledger; review before proceeding.');
    }

    private function validateOriginalOperations(array $state): void
    {
        $this->require(count($state['operations']) === 4, 'Unexpected payment operations; review before paying.');
        foreach ($state['settlements'] as $index => $settlement) {
            $this->require((int) $settlement['paid_cents'] === ($index === 0 ? 5400 : 0)
                && (int) $settlement['caregiver_net_cents'] === [5805, 8145, 8100, 8100][$index]
                && (int) $settlement['amount_due_cents'] === [465, 52, 0, 0][$index],
                'Existing settlement money changed. Review before making another transfer.');
        }
        $this->require(! CareBookingCorrection::whereIn('care_booking_id', self::BOOKINGS)->exists(),
            'An existing booking correction needs review before this reconciliation.');
        foreach ($state['payout_items'] as $item) {
            $this->require((int) $item['caregiver_user_id'] === 414 && $item['currency'] === 'usd'
                && empty($item['care_booking_payment_id'])
                && array_diff($item['stripe_transfer_ids'] ?? [], array_keys(self::ORIGINAL)) === [],
                'Existing payout ledger differs from the verified Stripe history.');
        }
        foreach ($state['operations'] as $index => $operation) {
            $this->require($operation['kind'] === 'transfer' && (int) $operation['care_hour_settlement_id'] === $index + 1
                && (int) $operation['care_hour_booking_funding_id'] === $index + 1
                && $operation['destination_account_id'] === self::DESTINATION && (bool) $operation['livemode']
                && $operation['currency'] === 'usd' && ! $operation['source_charge_id'] && ! $operation['source_purchase_id'], 'Original transfer identity changed.');
            $this->require((int) $operation['amount_cents'] === ($index === 0 ? 5400 : 8100), 'Original transfer amount changed.');
            $this->require($index === 0 ? $operation['status'] === 'succeeded' && $operation['stripe_transfer_id'] === array_keys(self::ORIGINAL)[1]
                : in_array($operation['status'], ['unknown', 'failed'], true) && ! $operation['stripe_transfer_id'], 'An original attempt changed; inspect it first.');
        }
    }

    private function validateHistory(array $provider): ?array
    {
        $this->require($provider['platform'] === self::PLATFORM && $provider['livemode'] === true
            && data_get($provider, 'recipient.id') === self::DESTINATION && data_get($provider, 'recipient.livemode') === true,
            'Stripe account or environment mismatch.');
        $this->require((string) data_get($provider, 'recipient.metadata.user_id') === '414'
            && (string) data_get($provider, 'recipient.metadata.caregiver_profile_id') === '371'
            && data_get($provider, 'recipient.closed') === false, 'Stripe recipient identity changed.');
        $seen = [];
        $batch = null;
        foreach ($provider['transfers'] as $transfer) {
            $id = $transfer['id'];
            $this->require(! isset($seen[$id]), 'Repeated provider transfer identity.');
            $seen[$id] = true;
            if (isset(self::ORIGINAL[$id])) {
                $this->validateTransfer($transfer, self::ORIGINAL[$id]);
            } else {
                $this->require($batch === null && data_get($transfer, 'metadata.tanya_reconciliation_id') === self::BATCH,
                    'Additional or unexpected Tanya transfer found. No new money may be sent.');
                $this->validateTransfer($transfer, 18900);
                $batch = $transfer;
            }
        }
        foreach (array_keys(self::ORIGINAL) as $id) {
            $this->require(isset($seen[$id]), 'A previously confirmed transfer is missing.');
        }

        return $batch;
    }

    private function validateTransfer(array $transfer, int $amount): void
    {
        $this->require(! empty($transfer['id']) && (int) ($transfer['amount'] ?? -1) === $amount
            && ($transfer['currency'] ?? '') === 'usd' && ($transfer['destination'] ?? '') === self::DESTINATION
            && ($transfer['livemode'] ?? false) === true && (int) ($transfer['amount_reversed'] ?? -1) === 0
            && empty($transfer['reversed']) && empty($transfer['source_transaction']), 'Transfer amount, destination, source, environment or reversal differs.');
    }

    private function allocations(int $bookingId, string $batchId): array
    {
        $result = [];
        if (self::OLD_ALLOCATIONS[$bookingId]) {
            $result[] = ['transfer_id' => array_keys(self::ORIGINAL)[$bookingId === 402 ? 0 : 1], 'amount_cents' => self::OLD_ALLOCATIONS[$bookingId]];
        }
        if (self::NEW_ALLOCATIONS[$bookingId]) {
            $result[] = ['transfer_id' => $batchId, 'amount_cents' => self::NEW_ALLOCATIONS[$bookingId]];
        }

        return $result;
    }

    private function verifyFinished(string $batchId): void
    {
        $this->require($this->receipts()->every(fn ($r) => $r->status === 'manual_paid' && data_get($r->provider_payload, 'transfer_id') === $batchId), 'Receipts did not reconcile.');
        foreach (self::BOOKINGS as $id) {
            $settlement = CareHourSettlement::where('care_booking_id', $id)->firstOrFail();
            $item = CaregiverPayoutItem::where('care_booking_id', $id)->firstOrFail();
            $this->require($settlement->status === 'paid' && (int) $settlement->paid_cents === 8100
                && $item->status === 'paid' && (string) $item->amount === '81.00' && self::guarded($id), 'App payout verification failed; automatic payouts remain guarded.');
        }
    }

    private function receipts()
    {
        $rows = CareBookingCorrection::where('action', self::ACTION)->whereIn('care_booking_id', self::BOOKINGS)->orderBy('care_booking_id')->get();
        $this->require($rows->every(fn ($r) => $r->client_request_id === $this->receiptUuid((int) $r->care_booking_id)
            && data_get($r->requested_changes, 'batch') === self::BATCH), 'Unexpected reconciliation receipt; review before proceeding.');

        return $rows;
    }

    private function withLocks(callable $work, int $index = 0): mixed
    {
        if ($index === count(self::BOOKINGS)) {
            return $work();
        }

        return Cache::lock('care-hours:settlement:'.self::BOOKINGS[$index], 600)->block(10, fn () => $this->withLocks($work, $index + 1));
    }

    private function receiptUuid(int $bookingId): string
    {
        return '3ea89774-503f-45c2-a50b-'.str_pad((string) $bookingId, 12, '0', STR_PAD_LEFT);
    }

    private function fingerprint(array $state): string
    {
        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }

    private function event(int $id, int $admin, string $type, array $payload): void
    {
        CareBookingEvent::create(['care_booking_id' => $id, 'actor_user_id' => $admin, 'actor_role' => 'admin',
            'event_type' => $type, 'payload' => $payload, 'happened_at' => now()]);
    }
}
