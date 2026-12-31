<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBookingPayment;
use Stripe\StripeClient as StripeSdk;
use Throwable;

/** Provider reads only. The existing payment service owns all writes. */
class LynVisitStripeReview
{
    public function __construct(private readonly StripeClient $stripe) {}

    public function unpaidHold(CareBookingPayment $payment, bool $resume = false): array
    {
        $key = (string) config('services.stripe.secret');
        if ($this->stripe->isBypass() || ! preg_match('/^(sk|rk)_live_/', $key)) {
            throw new PaymentException('Live Stripe verification is required for #584.');
        }

        try {
            $sdk = new StripeSdk($key);
            $intent = $this->stripe->retrievePaymentIntent(LynVisitCredit::INTENT);
            if (($intent['id'] ?? null) !== LynVisitCredit::INTENT || ($intent['livemode'] ?? false) !== true
                || ($intent['customer_id'] ?? null) !== LynVisitCredit::CUSTOMER || ($intent['care_booking_id'] ?? null) !== 584
                || ($intent['latest_charge_id'] ?? null) !== LynVisitCredit::CHARGE || ! $payment->stripe_payment_method_id
                || ($intent['payment_method_id'] ?? null) !== $payment->stripe_payment_method_id
                || ($intent['currency'] ?? null) !== 'usd' || ($intent['capture_method'] ?? null) !== 'manual') {
                throw new PaymentException('The live Stripe payment does not match the reviewed visit.');
            }
            if ($resume && $intent['status'] === 'succeeded') {
                LynVisitCredit::assertCaptured($intent);
            } elseif ($intent['status'] !== 'requires_capture' || $intent['amount_received'] !== 0
                || $intent['amount'] !== 14880 || $intent['amount_capturable'] !== 14880) {
                throw new PaymentException('The original unpaid hold is no longer available. Review Stripe before continuing.');
            }

            // Fail closed on new or unclassified activity, even without LoLo metadata.
            $intents = $sdk->paymentIntents->all(['customer' => LynVisitCredit::CUSTOMER, 'limit' => 100]);
            $transfers = $sdk->transfers->all(['destination' => LynVisitCredit::DESTINATION, 'limit' => 100]);
            $group = $sdk->transfers->all(['transfer_group' => $payment->stripe_transfer_group, 'limit' => 1]);
            if ($intents->has_more || $transfers->has_more || $group->has_more || $group->data
                || collect($intents->data)->contains(fn ($i) => $i->id !== LynVisitCredit::INTENT
                    && ! in_array($i->id, ['pi_3Usilu6ewFB76RHF0Dc5tqNF', 'pi_3UpTCM6ewFB76RHF0pvokSPd'], true))
                || collect($transfers->data)->contains(fn ($t) => $t->id !== 'tr_3Usilu6ewFB76RHF0qk4tOSJ')) {
                throw new PaymentException('Additional Stripe activity found. Reconcile before approving #584.');
            }

            $recipient = $sdk->rawRequest('get', '/v2/core/accounts/'.LynVisitCredit::DESTINATION
                .'?include=defaults&include=configuration.recipient', null, ['stripe_version' => '2026-09-30.preview'])->json;
            if (($recipient['id'] ?? null) !== LynVisitCredit::DESTINATION || ! ($recipient['livemode'] ?? false)
                || ($recipient['closed'] ?? false)
                || data_get($recipient, 'configuration.recipient.capabilities.stripe_balance.stripe_transfers.status') !== 'active'
                || $this->stripe->availableBalanceCents('usd') < LynVisitCredit::GROSS) {
                throw new PaymentException('Check Eileen’s transfer capability and LoLo’s available USD balance before approval.');
            }

            return $intent;
        } catch (PaymentException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new PaymentException('Could not verify Stripe activity for #584. No capture requested.', $e->getMessage());
        }
    }
}
