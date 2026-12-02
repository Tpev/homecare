<?php

/** Record an already completed Stripe transfer. This script makes no Stripe writes. */
use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CareBookingEvent;
use App\Models\CareBookingPayment;
use App\Models\CaregiverPayout;
use App\Models\CaregiverPayoutItem;
use App\Models\CareHourAccount;
use App\Models\CareHourBookingFunding;
use App\Models\CareHourPaymentOperation;
use App\Models\CareHourSettlement;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\CareHours\TanyaPayoutGateway;
use App\Services\CareHours\TanyaPayoutReconciliation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TanyaManualTransferRecord
{
    public const TRANSFER = 'tr_1UiClt6ewFB76RHFUQWXpArx';

    private const BOOKINGS = [402, 403, 404, 405];

    public function run(bool $apply = false): array
    {
        return $this->locked(function () use ($apply): array {
            // inspect() uses GET requests only. No send(), transfer creation or reversal is called.
            $provider = app(TanyaPayoutGateway::class)->inspect();
            $expected = TanyaPayoutReconciliation::ORIGINAL + [self::TRANSFER => 18900];
            $this->check($provider['platform'] === TanyaPayoutReconciliation::PLATFORM && $provider['livemode'] === true
                && data_get($provider, 'recipient.id') === TanyaPayoutReconciliation::DESTINATION
                && data_get($provider, 'recipient.livemode') === true
                && (string) data_get($provider, 'recipient.metadata.user_id') === '414'
                && (string) data_get($provider, 'recipient.metadata.caregiver_profile_id') === '371', 'Stripe account identity differs.');
            $seen = [];
            foreach ($provider['transfers'] as $transfer) {
                $id = $transfer['id'];
                $this->check(isset($expected[$id]) && ! isset($seen[$id]) && $transfer['amount'] === $expected[$id]
                    && $transfer['currency'] === 'usd' && $transfer['destination'] === TanyaPayoutReconciliation::DESTINATION
                    && $transfer['livemode'] === true && (int) $transfer['amount_reversed'] === 0
                    && empty($transfer['reversed']) && empty($transfer['source_transaction']), 'Unexpected transfer, amount, destination or reversal; records left unchanged.');
                $seen[$id] = $transfer;
            }
            $this->check(count($seen) === 3, 'The three verified transfers totaling $324 are not all present.');

            return DB::transaction(function () use ($apply, $seen): array {
                $bookings = CareBooking::whereIn('id', self::BOOKINGS)->orderBy('id')->lockForUpdate()->get();
                $settlements = CareHourSettlement::whereIn('care_booking_id', self::BOOKINGS)->orderBy('id')->lockForUpdate()->get();
                $fundings = CareHourBookingFunding::whereIn('care_booking_id', self::BOOKINGS)->orderBy('id')->lockForUpdate()->get();
                $operations = CareHourPaymentOperation::whereIn('care_hour_booking_funding_id', [1, 2, 3, 4])->orderBy('id')->lockForUpdate()->get();
                $items = CaregiverPayoutItem::whereIn('care_booking_id', self::BOOKINGS)->orderBy('care_booking_id')->lockForUpdate()->get();
                $receipts = CareBookingCorrection::whereIn('care_booking_id', self::BOOKINGS)->orderBy('care_booking_id')->lockForUpdate()->get();
                $ticket = SupportTicket::lockForUpdate()->findOrFail(111);
                $this->check(User::findOrFail(1)->role === 'admin'
                    && User::findOrFail(414)->caregiverProfile?->stripe_connect_account_id === TanyaPayoutReconciliation::DESTINATION,
                    'Administrator or Tanya account mapping differs.');
                $this->check($bookings->count() === 4 && $settlements->count() === 4 && $fundings->count() === 4
                    && (int) CareHourAccount::findOrFail(2)->family_account_id === 83
                    && (int) $ticket->opener_user_id === 414 && (int) $ticket->care_booking_id === 405 && (int) $ticket->family_account_id === 83
                    && ! CareBookingPayment::whereIn('care_booking_id', self::BOOKINGS)->exists(), 'Booking, funding or support-ticket mapping differs.');
                foreach ($bookings as $i => $booking) {
                    $this->check((int) $booking->caregiver_user_id === 414 && (int) $booking->family_user_id === 665
                        && (int) $booking->family_account_id === 83 && (int) $booking->care_request_id === [420, 428, 429, 430][$i]
                        && (int) $booking->worked_minutes === [129, 181, 180, 180][$i]
                        && $booking->scheduled_start_at->toDateString() === '2026-11-'.(26 + $i)
                        && in_array($booking->status, ['completed', 'reviewed', 'disputed'], true), 'Visit identity or worked time differs.');
                    $settlement = $settlements[$i];
                    $funding = $fundings[$i];
                    $this->check((int) $settlement->id === $i + 1 && (int) $settlement->care_booking_id === $booking->id
                        && (int) $settlement->care_hour_booking_funding_id === $i + 1 && $settlement->currency === 'usd'
                        && (int) $funding->id === $i + 1 && (int) $funding->care_booking_id === $booking->id
                        && (int) $funding->care_hour_account_id === 2 && $funding->status !== 'released', 'Settlement or funding mapping differs.');
                }
                if ($receipts->isNotEmpty()) {
                    $this->check($receipts->count() === 4 && $receipts->every(fn ($r) => $r->action === TanyaPayoutReconciliation::ACTION
                        && $r->status === 'manual_paid' && data_get($r->requested_changes, 'external_transfer_id') === self::TRANSFER),
                        'Existing reconciliation needs review; no records overwritten.');
                    $this->verifyPaid();

                    return ['status' => 'already_reconciled', 'transfer_id' => self::TRANSFER, 'money_sent_by_command' => 0];
                }
                $this->check($operations->count() === 4, 'Unexpected payment operations; records left unchanged.');
                foreach ($operations as $i => $operation) {
                    $this->check($operation->kind === 'transfer' && (int) $operation->care_hour_settlement_id === $i + 1
                        && (int) $operation->care_hour_booking_funding_id === $i + 1 && $operation->livemode === true
                        && $operation->destination_account_id === TanyaPayoutReconciliation::DESTINATION && $operation->currency === 'usd'
                        && ! $operation->source_charge_id && ! $operation->source_purchase_id
                        && (int) $operation->amount_cents === ($i === 0 ? 5400 : 8100)
                        && ($i === 0 ? $operation->status === 'succeeded' && $operation->stripe_transfer_id === array_keys(TanyaPayoutReconciliation::ORIGINAL)[1]
                            : in_array($operation->status, ['unknown', 'failed'], true) && ! $operation->stripe_transfer_id), 'An original payout attempt changed.');
                    $this->check((int) $settlements[$i]->paid_cents === ($i === 0 ? 5400 : 0)
                        && (int) $settlements[$i]->caregiver_net_cents === [5805, 8145, 8100, 8100][$i]
                        && (int) $settlements[$i]->amount_due_cents === [465, 52, 0, 0][$i], 'Existing settlement money differs.');
                }
                foreach ($items as $item) {
                    $this->check((int) $item->caregiver_user_id === 414 && $item->currency === 'usd' && ! $item->care_booking_payment_id
                        && array_diff($item->stripe_transfer_ids ?? [], array_keys(TanyaPayoutReconciliation::ORIGINAL)) === [], 'Existing payout item differs.');
                }
                if (! $apply) {
                    return ['status' => 'verified_ready_to_record', 'transfer_id' => self::TRANSFER, 'confirmed_total_cents' => 32400,
                        'bookings' => self::BOOKINGS, 'money_sent_by_command' => 0];
                }
                $before = ['bookings' => $bookings->toArray(), 'settlements' => $settlements->toArray(),
                    'fundings' => $fundings->toArray(), 'operations' => $operations->toArray(), 'payout_items' => $items->toArray(), 'ticket' => $ticket->toArray()];
                foreach ($bookings as $i => $booking) {
                    $oldCredit = [8100, 5400, 0, 0][$i];
                    $newCredit = [0, 2700, 8100, 8100][$i];
                    $allocations = [];
                    if ($oldCredit) {
                        $allocations[] = ['transfer_id' => array_keys(TanyaPayoutReconciliation::ORIGINAL)[$i], 'amount_cents' => $oldCredit];
                    }
                    if ($newCredit) {
                        $allocations[] = ['transfer_id' => self::TRANSFER, 'amount_cents' => $newCredit];
                    }
                    $receipt = CareBookingCorrection::create(['client_request_id' => '3ea89774-503f-45c2-a50b-'.str_pad((string) $booking->id, 12, '0', STR_PAD_LEFT),
                        'care_booking_id' => $booking->id, 'support_ticket_id' => 111, 'actor_admin_user_id' => 1,
                        'source' => 'manual_payout_reconciliation', 'action' => TanyaPayoutReconciliation::ACTION, 'status' => 'manual_paid',
                        'caregiver_delta_cents' => $newCredit, 'reason' => 'Owner sent $189 directly in Stripe. Record the $324 scheduled-shift agreement, including $81 Thanksgiving. Preserve times and customer balances.',
                        'before_snapshot' => $before, 'requested_changes' => ['batch' => TanyaPayoutReconciliation::BATCH,
                            'external_transfer_id' => self::TRANSFER, 'agreed_cents' => 8100, 'previous_credit_cents' => $oldCredit, 'new_credit_cents' => $newCredit],
                        'preview' => ['verified_transfers' => $seen, 'friday_extra_minute_cents_not_authorized' => 45],
                        'provider_payload' => ['transfer_id' => self::TRANSFER, 'allocations' => $allocations, 'provider_confirmed_total_cents' => 32400],
                        'internal_note_client_id' => (string) Str::uuid(), 'public_reply_client_id' => (string) Str::uuid(),
                        'payout_applied_at' => now(), 'applied_at' => now()]);
                    $settlement = $settlements[$i];
                    $settlement->update(['caregiver_gross_cents' => 8100, 'caregiver_net_cents' => 8100, 'payable_cents' => 8100,
                        'paid_cents' => 8100, 'status' => 'paid', 'paid_at' => now(), 'last_error' => null, 'revision' => $settlement->revision + 1]);
                    $item = $items->firstWhere('care_booking_id', $booking->id);
                    $payout = $item ? CaregiverPayout::lockForUpdate()->findOrFail($item->caregiver_payout_id)
                        : CaregiverPayout::create(['caregiver_user_id' => 414, 'period_start_on' => $booking->scheduled_start_at->toDateString(),
                            'period_end_on' => $booking->scheduled_start_at->toDateString(), 'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'usd']);
                    $this->check((int) $payout->caregiver_user_id === 414 && $payout->currency === 'usd', 'Payout batch belongs to another caregiver or currency.');
                    CaregiverPayoutItem::updateOrCreate(['care_booking_id' => $booking->id], ['caregiver_payout_id' => $payout->id,
                        'caregiver_user_id' => 414, 'care_booking_payment_id' => null, 'financial_reference' => 'CHS-'.$settlement->id,
                        'status' => 'paid', 'currency' => 'usd', 'gross_amount' => 81, 'processing_fee_amount' => 0, 'amount' => 81,
                        'stripe_transfer_ids' => array_column($allocations, 'transfer_id'), 'included_at' => $item?->included_at ?? now(), 'paid_at' => now(),
                        'notes' => 'Manual Stripe settlement; allocation receipt #'.$receipt->id.'. Original times and customer overages preserved.']);
                    $all = $payout->items()->get();
                    $allPaid = $all->every(fn ($row) => $row->status === 'paid');
                    $payout->update(['gross_amount' => $all->sum('gross_amount'), 'net_amount' => $all->sum('amount'),
                        'adjustments_amount' => $all->sum('amount') - $all->sum('gross_amount'), 'status' => $allPaid ? 'paid' : 'processing', 'paid_at' => $allPaid ? now() : null]);
                    if ($booking->id === 405 && $booking->dispute_status === 'open') {
                        $booking->update(['status' => 'completed', 'dispute_status' => 'resolved']);
                    }
                    $receipt->update(['after_snapshot' => ['settlement' => $settlement->fresh()->toArray(), 'worked_minutes_preserved' => $booking->worked_minutes]]);
                    CareBookingEvent::create(['care_booking_id' => $booking->id, 'actor_user_id' => 1, 'actor_role' => 'admin',
                        'event_type' => 'manual_payout_reconciled', 'happened_at' => now(),
                        'payload' => ['care_booking_correction_id' => $receipt->id, 'transfer_id' => self::TRANSFER, 'allocations' => $allocations]]);
                }
                foreach ($operations as $operation) {
                    if ($operation->status !== 'succeeded') {
                        $operation->update(['status' => 'cancelled', 'last_error' => 'Superseded by verified manual Stripe transfer '.self::TRANSFER,
                            'metadata' => array_merge($operation->metadata ?? [], ['tanya_reconciliation_id' => TanyaPayoutReconciliation::BATCH,
                                'prior_status' => $operation->status, 'external_transfer_id' => self::TRANSFER])]);
                    }
                }
                $ticket->update(['status' => 'resolved', 'resolved_at' => now(), 'admin_note' => trim(($ticket->admin_note ?? '')."\n"
                    .'Owner manually transferred $189: '.self::TRANSFER.'. $324 total verified; four shifts recorded paid. Original $54 reassigned to Friday in the receipt. Friday extra minute ($0.45) preserved for separate review. No funds or messages sent by recorder.')]);
                $this->verifyPaid();

                return ['status' => 'reconciled', 'transfer_id' => self::TRANSFER, 'bookings_marked_paid' => self::BOOKINGS,
                    'total_paid_cents' => 32400, 'automatic_repayments_blocked' => true, 'money_sent_by_command' => 0];
            }, 3);
        });
    }

    private function verifyPaid(): void
    {
        foreach (self::BOOKINGS as $id) {
            $settlement = CareHourSettlement::where('care_booking_id', $id)->firstOrFail();
            $item = CaregiverPayoutItem::where('care_booking_id', $id)->firstOrFail();
            $this->check($settlement->status === 'paid' && (int) $settlement->paid_cents === 8100 && $item->status === 'paid'
                && (string) $item->amount === '81.00' && TanyaPayoutReconciliation::guarded($id), 'Paid records or duplicate-payment protection failed verification.');
        }
    }

    private function locked(callable $work, int $i = 0): mixed
    {
        return $i === 4 ? $work() : Cache::lock('care-hours:settlement:'.self::BOOKINGS[$i], 600)->block(10, fn () => $this->locked($work, $i + 1));
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}

// Tests load the recorder without booting a second application. Production runs against the active release.
if (! defined('TANYA_RECORD_LIBRARY_ONLY')) {
    require '/var/www/homecare/vendor/autoload.php';
    $app = require '/var/www/homecare/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    try {
        if (! $app->environment('production') || trim((string) @file_get_contents('/var/www/homecare-deploy/compatibility/prepaid-care-hours.floor')) !== 'homecare-prepaid-care-hours-v4') {
            throw new RuntimeException('The deployed duplicate-payment protections are required.');
        }
        $apply = in_array('--apply', $argv ?? [], true);
        echo json_encode((new TanyaManualTransferRecord)->run($apply), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Record-only command stopped; no funds were sent by this command. '
            .(get_class($error) === RuntimeException::class ? $error->getMessage() : 'Check failed: '.get_class($error)).PHP_EOL);
        exit(1);
    }
}
