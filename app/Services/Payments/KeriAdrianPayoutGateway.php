<?php

namespace App\Services\Payments;

use RuntimeException;
use Stripe\StripeClient as StripeSdk;

/** Read the reviewed evidence and send only the authorized caregiver transfer. */
class KeriAdrianPayoutGateway
{
    private function client(): StripeSdk
    {
        $key = (string) config('services.stripe.secret');
        if (config('services.stripe.bypass') || ! preg_match('/^(sk|rk)_live_/', $key)) {
            throw new RuntimeException('Live production Stripe configuration is required.');
        }
        \Stripe\Stripe::setMaxNetworkRetries(0);
        \Stripe\HttpClient\CurlClient::instance()->setConnectTimeout(5)->setTimeout(20);

        return new StripeSdk(['api_key' => $key]);
    }

    public function transfers(): array
    {
        $page = $this->client()->transfers->all(['destination' => KeriAdrianPayout::DESTINATION, 'limit' => 100]);
        if ($page->has_more) {
            throw new RuntimeException('Incomplete transfer history. Review required; nothing sent.');
        }

        return array_map(fn ($transfer) => $transfer->toArray(), $page->data);
    }

    public function inspect(): array
    {
        $client = $this->client();
        $path = '/v2/core/accounts/'.KeriAdrianPayout::DESTINATION.'?'
            .\Stripe\Util\Util::encodeParameters(['include' => ['defaults', 'configuration.recipient']], 'v2');
        $recipient = $client->rawRequest('get', $path, null, ['stripe_version' => '2026-09-30.preview'])->json;
        $balance = $client->balance->retrieve()->toArray();
        $intent = $client->paymentIntents->retrieve(KeriAdrianPayout::INTENT, [])->toArray();

        return ['platform' => $client->accounts->retrieve()->id, 'livemode' => $balance['livemode'] ?? false,
            'recipient' => $recipient,
            // Mirror the existing profile fields from Stripe; v2 capability is checked separately.
            'account' => $client->accounts->retrieve(KeriAdrianPayout::DESTINATION)->toArray(),
            'available_usd_cents' => (int) collect($balance['available'])->where('currency', 'usd')->sum('amount'),
            'intent' => array_intersect_key($intent, array_flip(['id', 'livemode', 'customer', 'currency', 'status', 'amount_received', 'latest_charge'])),
            'charge' => $client->charges->retrieve(KeriAdrianPayout::CHARGE, ['expand' => ['balance_transaction']])->toArray(),
            'transfers' => $this->transfers()];
    }

    public function send(): array
    {
        return $this->client()->transfers->create([
            'amount' => KeriAdrianPayout::NET, 'currency' => 'usd', 'destination' => KeriAdrianPayout::DESTINATION,
            'transfer_group' => 'LOLO_'.KeriAdrianPayout::REFERENCE,
            'description' => 'Keri Battles / Adrian Wilson / Dec 9 2026: $54 less $2.10 Stripe fee',
            'metadata' => ['manual_payout_receipt' => KeriAdrianPayout::RECEIPT,
                'care_booking_id' => '528', 'care_booking_payment_id' => '294', 'caregiver_user_id' => '347',
                'family_account_id' => '52', 'financial_reference' => KeriAdrianPayout::REFERENCE,
                'gross_cents' => '5400', 'fee_cents' => '210', 'source_charge_id' => KeriAdrianPayout::CHARGE],
        ], ['idempotency_key' => 'lolo:manual-payout:'.KeriAdrianPayout::RECEIPT])->toArray();
    }
}
