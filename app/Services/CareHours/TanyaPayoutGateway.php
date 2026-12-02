<?php

namespace App\Services\CareHours;

use RuntimeException;
use Stripe\StripeClient;

/** Live provider adapter for the explicitly authorized, single Tanya reconciliation. */
class TanyaPayoutGateway
{
    private function client(): StripeClient
    {
        $key = (string) config('services.stripe.secret');
        if (config('services.stripe.bypass') || ! preg_match('/^(sk|rk)_live_/', $key)) {
            throw new RuntimeException('This command requires the production live Stripe configuration.');
        }

        // This adapter is used only by the explicit console command. Bound I/O
        // below the shared settlement locks and leave uncertain sends held.
        \Stripe\Stripe::setMaxNetworkRetries(0);
        \Stripe\HttpClient\CurlClient::instance()->setConnectTimeout(5)->setTimeout(20);

        return new StripeClient(['api_key' => $key]);
    }

    public function inspect(): array
    {
        $client = $this->client();
        $platform = $client->accounts->retrieve()->toArray();
        if ($platform['id'] !== TanyaPayoutReconciliation::PLATFORM) {
            throw new RuntimeException('The configured Stripe platform is not Lolo Care.');
        }
        // API v2 repeats array keys (include=a&include=b); v1 bracket syntax
        // is rejected as invalid_fields. Use the SDK's v2 encoder.
        $path = '/v2/core/accounts/'.TanyaPayoutReconciliation::DESTINATION.'?'
            .\Stripe\Util\Util::encodeParameters(['include' => ['defaults', 'configuration.recipient']], 'v2');
        $recipient = $client->rawRequest('get', $path, null, ['stripe_version' => '2026-09-30.preview'])->json;
        $balance = $client->balance->retrieve()->toArray();
        $transfers = [];
        $page = $client->transfers->all(['destination' => TanyaPayoutReconciliation::DESTINATION, 'limit' => 100]);
        if ($page->has_more) {
            throw new RuntimeException('Unexpected transfer history; review this case manually.');
        }
        foreach ($page->data as $transfer) {
            $transfers[] = $transfer->toArray();
        }

        return ['platform' => $platform['id'], 'recipient' => $recipient,
            'available_usd_cents' => (int) collect($balance['available'])->where('currency', 'usd')->sum('amount'),
            'livemode' => $balance['livemode'] ?? false, 'transfers' => $transfers];
    }

    public function send(): array
    {
        return $this->client()->transfers->create([
            'amount' => 18900, 'currency' => 'usd', 'destination' => TanyaPayoutReconciliation::DESTINATION,
            'description' => 'Tanya / Sonya Nov 26-29 reconciliation: $324 agreed, $135 previously received, $189 remaining',
            'metadata' => ['tanya_reconciliation_id' => TanyaPayoutReconciliation::BATCH,
                'caregiver_user_id' => '414', 'family_account_id' => '83', 'care_booking_ids' => '402,403,404,405',
                'allocation_403_cents' => '2700', 'allocation_404_cents' => '8100', 'allocation_405_cents' => '8100'],
        ], ['idempotency_key' => 'lolo:tanya:'.TanyaPayoutReconciliation::BATCH])->toArray();
    }
}
