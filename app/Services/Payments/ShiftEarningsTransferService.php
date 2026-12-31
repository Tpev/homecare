<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\DefinitiveTransferFailure;
use App\Exceptions\Payments\PaymentException;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use Illuminate\Support\Collection;

/** Called under BookingPaymentV2Service's booking/payment lock. */
class ShiftEarningsTransferService
{
    public function __construct(private readonly StripeClient $stripe) {}

    public function transfer(CareBookingPayment $payment, Collection $charges): CareBookingPayment
    {
        $profile = $payment->booking->caregiver?->caregiverProfile;
        if (! $profile?->stripeConnectIsReady() || ! $profile->stripe_connect_account_id) {
            return $this->pending($payment, 'Caregiver payment account is not ready. Earnings remain owed.');
        }
        $destination = $profile->stripe_connect_account_id;
        $net = max(0, (int) $payment->caregiver_amount_cents);
        try {
            $this->recoverReceipts($payment, $charges, $destination);
        } catch (PaymentException $exception) {
            return $this->pending($payment, $exception->userMessage);
        }
        $operations = $payment->operations()->where('type', Operation::TYPE_TRANSFER)->get();
        $complimentaryVisit = $payment->care_booking_id === LynVisitCredit::BOOKING;
        if ($complimentaryVisit && ($operations->count() > 1 || $operations->contains(fn ($op) =>
            (int) $op->amount_cents !== $net || data_get($op->metadata, 'funding_source') !== 'platform'))) {
            return $this->pending($payment, 'Review the prior complimentary visit transfer before paying again.');
        }
        $unpaid = $operations->where('status', '!=', Operation::STATUS_SUCCEEDED);
        if ($unpaid->isNotEmpty() && (int) $operations->sum('amount_cents') > $net) {
            return $this->pending($payment, 'Earnings changed while a transfer was pending. Reconcile its reservation before retrying.');
        }
        // Resume existing reservations before allocating any additional money.
        foreach ($unpaid as $operation) {
            if (! data_get($operation->metadata, 'shift_pay')) {
                return $this->pending($payment, 'An earlier transfer needs reconciliation before custom pay can settle.');
            }
            if (! $this->send($payment, $operation, $destination)) {
                return $payment->fresh();
            }
        }
        $operations = $payment->operations()->where('type', Operation::TYPE_TRANSFER)->get();
        $remaining = max(0, $net - (int) $operations->sum('amount_cents'));
        $chargeTotal = (int) $charges->sum('amount_cents');
        if ($remaining && $chargeTotal <= 0) {
            return $this->pending($payment, 'Family payment must be reconciled before caregiver earnings can settle.');
        }
        $prefix = 0;
        foreach ($charges as $charge) {
            $prefix += (int) $charge->amount_cents;
            $target = intdiv($net * $prefix, max(1, $chargeTotal)) - intdiv($net * ($prefix - (int) $charge->amount_cents), max(1, $chargeTotal));
            $forCharge = $operations->where('parent_operation_id', $charge->id);
            $amount = min($remaining, max(0, $target - (int) $forCharge->sum('amount_cents')));
            // Reversals never restore the lifetime source-charge transfer capacity.
            $usedSource = (int) $forCharge->filter(fn ($op) => data_get($op->metadata, 'funding_source') !== 'platform')->sum('amount_cents');
            $source = min($amount, max(0, (int) $charge->amount_cents - $usedSource));
            // This visit exceeds its charge. Use a single transfer from LoLo's available balance.
            if ($complimentaryVisit) {
                $source = 0;
            }
            foreach (['charge' => $source, 'platform' => $amount - $source] as $funding => $part) {
                if ($part <= 0) {
                    continue;
                }
                $key = 'shift-pay:'.$payment->id.':'.$charge->id.':'.$funding.':target-'.$target.':'.$part;
                if ($complimentaryVisit) {
                    $key = 'shift-pay:'.LynVisitCredit::REFERENCE.':complimentary-hour';
                }
                $operation = $payment->operations()->firstOrCreate(['idempotency_key' => $key], [
                    'care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
                    'financial_reference' => $payment->financial_reference, 'parent_operation_id' => $charge->id,
                    'type' => Operation::TYPE_TRANSFER, 'status' => Operation::STATUS_PENDING, 'amount_cents' => $part,
                    'currency' => $payment->currency, 'occurred_at' => now(),
                    'metadata' => ['shift_pay' => true, 'funding_source' => $funding, 'destination' => $destination,
                        'source_charge_id' => $funding === 'charge' ? $charge->stripe_object_id : null],
                ]);
                if (! $this->send($payment, $operation, $destination)) {
                    return $payment->fresh();
                }
                $remaining -= $part;
            }
        }
        $paid = $payment->operations()->where('type', Operation::TYPE_TRANSFER)->where('status', Operation::STATUS_SUCCEEDED)->sum('amount_cents');
        $payment->forceFill(['status' => $paid >= $net ? CareBookingPayment::STATUS_TRANSFERRED : CareBookingPayment::STATUS_TRANSFER_FAILED,
            'transferred_at' => $paid >= $net ? ($payment->transferred_at ?: now()) : null,
            'stripe_transfer_id' => $payment->operations()->where('type', Operation::TYPE_TRANSFER)->where('status', Operation::STATUS_SUCCEEDED)->value('stripe_object_id'),
            'last_error' => $paid >= $net ? null : 'Caregiver payment pending. The remaining earnings are still owed.'])->save();

        return $payment->fresh();
    }

    private function recoverReceipts(CareBookingPayment $payment, Collection $charges, string $destination): void
    {
        foreach ($this->stripe->findBookingShiftTransfers($payment->stripe_transfer_group) as $receipt) {
            $metadata = $receipt['metadata'] ?? [];
            $charge = $charges->firstWhere('stripe_object_id', $metadata['family_charge_id'] ?? $receipt['source_transaction'] ?? null);
            $funding = $metadata['funding_source'] ?? null;
            if (! $charge || ! in_array($funding, ['charge', 'platform'], true)
                || ($receipt['destination'] ?? null) !== $destination || ($receipt['currency'] ?? null) !== $payment->currency
                || (int) ($receipt['amount'] ?? 0) <= 0 || (int) ($metadata['care_booking_id'] ?? 0) !== $payment->care_booking_id
                || ($metadata['financial_reference'] ?? '') !== $payment->financial_reference
                || ($receipt['source_transaction'] ?? null) !== ($funding === 'charge' ? $charge->stripe_object_id : null)) {
                throw new PaymentException('An earlier provider transfer has different shift terms. Reconcile it before paying again.');
            }
            $existing = $payment->operations()->where('type', Operation::TYPE_TRANSFER)->where('stripe_object_id', $receipt['id'])->first();
            if ($existing) {
                continue;
            }
            // A stable provider receipt wins over regenerated local IDs and changing fee credits.
            $operation = $payment->operations()->where('type', Operation::TYPE_TRANSFER)->get()
                ->first(fn ($op) => hash('sha256', $op->idempotency_key) === ($metadata['shift_pay_key'] ?? ''));
            $operation ??= $payment->operations()->make([
                'care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
                'financial_reference' => $payment->financial_reference, 'type' => Operation::TYPE_TRANSFER,
                'idempotency_key' => 'recovered-shift-transfer:'.$receipt['id'], 'occurred_at' => now(),
            ]);
            if ($operation->exists && (int) $operation->amount_cents !== (int) $receipt['amount']) {
                throw new PaymentException('The provider transfer amount differs from its reservation. Review before retrying.');
            }
            $operation->forceFill(['parent_operation_id' => $charge->id, 'status' => Operation::STATUS_SUCCEEDED,
                'amount_cents' => $receipt['amount'], 'currency' => $payment->currency, 'stripe_object_id' => $receipt['id'],
                'stripe_parent_object_id' => $receipt['source_transaction'] ?? null, 'processed_at' => now(), 'failed_at' => null, 'last_error' => null,
                'metadata' => array_replace((array) $operation->metadata, ['shift_pay' => true, 'funding_source' => $funding,
                    'destination' => $destination, 'source_charge_id' => $receipt['source_transaction'] ?? null, 'recovered_from_provider' => true])])->save();
        }
    }

    private function send(CareBookingPayment $payment, Operation $operation, string $destination): bool
    {
        if ($operation->status === Operation::STATUS_SUCCEEDED) {
            return true;
        }
        $metadata = (array) $operation->metadata;
        $key = (string) $operation->idempotency_key;
        $fingerprint = hash('sha256', $key);
        try {
            if (($metadata['destination'] ?? '') !== $destination) {
                throw new PaymentException('The payout destination changed. Reconcile the original transfer before retrying.');
            }
            $transfer = $this->stripe->findShiftTransfer($destination, $fingerprint, $payment->created_at->copy()->subDay()->timestamp);
            if (! $transfer) {
                $attempted = $metadata['attempted_at'] ?? null;
                if ($attempted && ! ($metadata['definitive_failure'] ?? false) && now()->diffInHours(\Illuminate\Support\Carbon::parse($attempted), true) >= 23) {
                    throw new PaymentException('An earlier transfer outcome is uncertain. Reconcile it before retrying; earnings remain owed.');
                }
                $attempt = (int) ($metadata['attempt'] ?? 0) + (($metadata['definitive_failure'] ?? false) ? 1 : 0);
                $metadata = array_replace($metadata, ['attempted_at' => ($metadata['definitive_failure'] ?? false) ? now()->toIso8601String() : ($attempted ?: now()->toIso8601String()), 'attempt' => $attempt, 'definitive_failure' => false]);
                $operation->forceFill(['metadata' => $metadata, 'status' => Operation::STATUS_PENDING])->save();
                $transfer = $this->stripe->createShiftTransfer($destination, (int) $operation->amount_cents, $operation->currency,
                    $metadata['source_charge_id'] ?? null, $payment->stripe_transfer_group,
                    ['shift_pay_key' => $fingerprint, 'care_booking_id' => (string) $payment->care_booking_id,
                        'financial_reference' => $payment->financial_reference, 'funding_source' => $metadata['funding_source'],
                        'family_charge_id' => (string) $operation->parent->stripe_object_id],
                    $key.':attempt-'.$attempt);
            }
            if ((int) ($transfer['amount'] ?? -1) !== (int) $operation->amount_cents
                || ($transfer['currency'] ?? '') !== $operation->currency || ($transfer['destination'] ?? '') !== $destination
                || ($transfer['source_transaction'] ?? null) !== ($metadata['source_charge_id'] ?? null)) {
                throw new PaymentException('The provider transfer does not match the recorded shift payment. Review before retrying.');
            }
            $operation->forceFill(['status' => Operation::STATUS_SUCCEEDED, 'stripe_object_id' => $transfer['id'],
                'stripe_parent_object_id' => $metadata['source_charge_id'] ?? null, 'processed_at' => now(), 'failed_at' => null, 'last_error' => null])->save();

            return true;
        } catch (PaymentException $exception) {
            $operation->forceFill(['status' => Operation::STATUS_FAILED, 'failed_at' => now(), 'last_error' => $exception->userMessage,
                'metadata' => array_replace((array) $operation->metadata, ['definitive_failure' => $exception instanceof DefinitiveTransferFailure])])->save();
            $this->pending($payment, $exception->userMessage);

            return false;
        }
    }

    private function pending(CareBookingPayment $payment, string $message): CareBookingPayment
    {
        $payment->forceFill(['status' => CareBookingPayment::STATUS_TRANSFER_FAILED, 'last_error' => $message])->save();

        return $payment->fresh();
    }
}
