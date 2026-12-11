<?php

namespace App\Services\Payments;

use RuntimeException;
use Stripe\StripeClient as StripeSdk;

/** Provider access for the reviewed December 7 settlement only. No customer writes. */
class KeriMondayPayoutGateway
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
        $page = $this->client()->transfers->all(['destination' => KeriMondayPayout::DESTINATION, 'limit' => 100]);
        if ($page->has_more) {
            throw new RuntimeException('Transfer history exceeds this reviewed case. Nothing will be sent.');
        }

        return array_map(fn ($transfer) => $transfer->toArray(), $page->data);
    }

    public function inspect(): array
    {
        $client = $this->client();
        $platform = $client->accounts->retrieve()->toArray();
        $path = '/v2/core/accounts/'.KeriMondayPayout::DESTINATION.'?'
            .\Stripe\Util\Util::encodeParameters(['include' => ['defaults', 'configuration.recipient']], 'v2');
        $recipient = $client->rawRequest('get', $path, null, ['stripe_version' => '2026-09-30.preview'])->json;
        $balance = $client->balance->retrieve()->toArray();
        $charges = [];
        $refunds = [];
        foreach (array_keys(KeriMondayPayout::REFUNDED_CHARGES) as $id) {
            $charges[] = $client->charges->retrieve($id, ['expand' => ['balance_transaction']])->toArray();
            $page = $client->refunds->all(['charge' => $id, 'limit' => 100]);
            if ($page->has_more) {
                throw new RuntimeException('Incomplete refund history. Nothing will be sent.');
            }
            foreach ($page->data as $refund) {
                $refunds[] = $refund->toArray();
            }
        }

        return ['platform' => $platform['id'], 'livemode' => $balance['livemode'] ?? false,
            'recipient' => $recipient, 'available_usd_cents' => (int) collect($balance['available'])->where('currency', 'usd')->sum('amount'),
            'transfers' => $this->transfers(), 'charges' => $charges, 'refunds' => $refunds,
            'invoice' => $client->invoices->retrieve(KeriMondayPayout::INVOICE, [])->toArray(),
            'invoice_charge' => $client->charges->retrieve(KeriMondayPayout::INVOICE_CHARGE, ['expand' => ['balance_transaction']])->toArray()];
    }

    public function send(): array
    {
        return $this->client()->transfers->create([
            'amount' => KeriMondayPayout::NET, 'currency' => 'usd', 'destination' => KeriMondayPayout::DESTINATION,
            'transfer_group' => 'LOLO_'.KeriMondayPayout::REFERENCE,
            'description' => 'Keri Battles / Dec 7 2026: 14 hours at $20, less $9.60 prepaid invoice fee',
            'metadata' => ['manual_payout_receipt' => KeriMondayPayout::RECEIPT,
                'care_booking_id' => '477', 'care_booking_payment_id' => '285', 'caregiver_user_id' => '347',
                'family_account_id' => '66', 'financial_reference' => KeriMondayPayout::REFERENCE,
                'gross_cents' => '28000', 'fee_cents' => '960', 'invoice_id' => KeriMondayPayout::INVOICE],
        ], ['idempotency_key' => 'lolo:manual-payout:'.KeriMondayPayout::RECEIPT])->toArray();
    }
}
