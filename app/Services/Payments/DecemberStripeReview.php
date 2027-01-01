<?php

namespace App\Services\Payments;

use App\Models\CareBooking;
use RuntimeException;
use Stripe\StripeClient as StripeSdk;

/** Read-only provider checks. Never create a charge or transfer through this client. */
class DecemberStripeReview
{
    public const PACKAGE = 'ch_3Uq0P06ewFB76RHF0KHpQnAQ';

    public function __construct(private readonly StripeClient $stripe) {}

    public function check(CareBooking $booking, array $visit): void
    {
        $key = (string) config('services.stripe.secret');
        if ($this->stripe->isBypass() || ! preg_match('/^(sk|rk)_live_/', $key) || $this->stripe->currency() !== 'usd') {
            throw new RuntimeException('Live USD Stripe configuration required.');
        }

        $sdk = new StripeSdk($key);
        if ($sdk->accounts->retrieve()->id !== 'acct_1TdVro6ewFB76RHF') {
            throw new RuntimeException('Unexpected Stripe platform.');
        }
        $account = $sdk->accounts->retrieve($visit['destination']);
        if ($account->id !== $visit['destination'] || ! $account->payouts_enabled || $account->capabilities->transfers !== 'active') {
            throw new RuntimeException('Check the caregiver’s Stripe transfer capability.');
        }

        $window = ['limit' => 100, 'created' => ['gte' => $booking->created_at->copy()->subDay()->timestamp]];
        $transfers = $sdk->transfers->all($window + ['destination' => $visit['destination']]);
        foreach ($transfers->autoPagingIterator() as $transfer) {
            $id = (int) ($transfer->metadata->care_booking_id ?? 0);
            if (! $id || $id === $booking->id || ($transfer->metadata->financial_reference ?? null) === $booking->financial_reference
                || $transfer->transfer_group === 'LOLO_'.$booking->financial_reference
                || $transfer->transfer_group === 'care-hours-booking-'.$booking->id) {
                throw new RuntimeException('Existing or unattributed Stripe transfer '.$transfer->id.'. Review first.');
            }
        }

        if ($booking->id === 597) {
            $this->checkPrepaid($sdk);

            return;
        }

        $payment = $booking->payment;
        $method = $payment->stripe_payment_method_id;
        $old = $this->stripe->retrieveVisitHoldForReview($visit['intent']);
        $expected = [
            'id' => $visit['intent'], 'status' => 'canceled', 'cancellation_reason' => 'expired',
            'capture_method' => 'manual', 'amount' => $visit['hold'], 'currency' => 'usd',
            'care_booking_id' => $booking->id, 'customer_id' => $visit['customer'], 'payment_method_id' => $method,
            'amount_received' => 0, 'amount_capturable' => 0,
        ];
        foreach ($expected as $field => $value) {
            if (($old[$field] ?? null) !== $value) {
                throw new RuntimeException('Unverified original hold ('.$field.').');
            }
        }
        if (($this->stripe->defaultPaymentMethodForCustomer($visit['customer'])['id'] ?? null) !== $method) {
            throw new RuntimeException('Original saved card no longer matches.');
        }

        $intents = $sdk->paymentIntents->all($window + ['customer' => $visit['customer']]);
        $found = false;
        foreach ($intents->autoPagingIterator() as $intent) {
            if ($intent->id === $visit['intent']) {
                $found = $intent->livemode === true;

                continue;
            }
            $id = (int) ($intent->metadata->care_booking_id ?? 0);
            if (! $id || $id === $booking->id || ($intent->metadata->financial_reference ?? null) === $booking->financial_reference) {
                throw new RuntimeException('Additional or unattributed Stripe payment '.$intent->id.'. Review first.');
            }
        }
        if (! $found) {
            throw new RuntimeException('Original live intent missing from customer history.');
        }

        // Legacy charges can exist without a PaymentIntent.
        foreach ($sdk->charges->all($window + ['customer' => $visit['customer']])->autoPagingIterator() as $charge) {
            $id = (int) ($charge->metadata->care_booking_id ?? 0);
            if ($charge->captured && (! $id || $id === $booking->id || $charge->payment_intent === $visit['intent']
                || ($charge->metadata->financial_reference ?? null) === $booking->financial_reference)) {
                throw new RuntimeException('Existing or unattributed Stripe charge '.$charge->id.'. Review first.');
            }
        }
    }

    private function checkPrepaid(StripeSdk $sdk): void
    {
        $charge = $sdk->charges->retrieve(self::PACKAGE, ['expand' => ['balance_transaction']]);
        $txn = $charge->balance_transaction;
        if ($charge->id !== self::PACKAGE || ! $charge->livemode || ! $charge->paid || ! $charge->captured
            || $charge->payment_intent !== 'pi_3Uq0P06ewFB76RHF0ISLs1T5' || $charge->currency !== 'usd'
            || $charge->amount !== 15500 || $charge->amount_captured !== 15500 || $charge->amount_refunded !== 0
            || $charge->disputed !== false || $txn->currency !== 'usd' || $txn->fee !== 480 || $txn->net !== 15020) {
            throw new RuntimeException('Jim’s original prepaid payment, refund status or fee changed.');
        }

        $balance = $sdk->balance->retrieve();
        if (! $balance->livemode || collect($balance->available)->where('currency', 'usd')->sum('amount') < 1613) {
            throw new RuntimeException('Available platform balance does not cover Marisol.');
        }
    }
}
