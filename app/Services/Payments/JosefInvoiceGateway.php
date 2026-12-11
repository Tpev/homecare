<?php

namespace App\Services\Payments;

use RuntimeException;
use Stripe\StripeClient;

class JosefInvoiceGateway
{
    private function client(): StripeClient
    {
        $key = (string) config('services.stripe.secret');
        if (config('services.stripe.bypass') || ! preg_match('/^(sk|rk)_live_/', $key)) {
            throw new RuntimeException('Live Stripe configuration is required.');
        }

        return new StripeClient(['api_key' => $key, 'stripe_version' => '2026-09-30.preview']);
    }

    public function inspect(): array
    {
        $client = $this->client();
        $invoice = $client->invoices->retrieve(JosefInvoiceSettlement::INVOICE)->toArray();
        $page = $client->paymentIntents->all(['customer' => JosefInvoiceSettlement::CUSTOMER, 'limit' => 100]);
        if ($page->has_more) {
            throw new RuntimeException('Payment history exceeds this reviewed case.');
        }
        $old = [];
        foreach (array_keys(JosefInvoiceSettlement::OLD_INTENTS) as $id) {
            $old[] = $client->paymentIntents->retrieve($id)->toArray();
        }
        $payment = null;
        $charge = null;
        if ($invoice['status'] === 'paid') {
            // The installed SDK predates InvoicePaymentService; use its authenticated raw GET.
            $path = '/v1/invoice_payments?'.http_build_query(['invoice' => JosefInvoiceSettlement::INVOICE, 'status' => 'paid', 'limit' => 100]);
            $payments = $client->rawRequest('get', $path, null, [])->json;
            if (($payments['has_more'] ?? true) || count($payments['data'] ?? []) !== 1) {
                throw new RuntimeException('Expected one Stripe invoice payment; review split or external payments.');
            }
            $payment = $payments['data'][0];
            if (data_get($payment, 'payment.type') !== 'payment_intent') {
                throw new RuntimeException('An external payment cannot be automatically reconciled.');
            }
            $intent = $client->paymentIntents->retrieve($payment['payment']['payment_intent'], ['expand' => ['latest_charge']]);
            if ($intent->status !== 'succeeded' || (int) $intent->amount_received !== JosefInvoiceSettlement::TOTAL) {
                throw new RuntimeException('Invoice funds are not confirmed by Stripe.');
            }
            $charge = $intent->latest_charge?->toArray();
        }
        foreach ($page->data as $intent) {
            if (! isset(JosefInvoiceSettlement::OLD_INTENTS[$intent->id])
                && $intent->id !== data_get($payment, 'payment.payment_intent')
                && ((int) $intent->amount_received > 0 || (int) $intent->amount_capturable > 0
                    || JosefInvoiceSettlement::guarded((int) ($intent->metadata['care_booking_id'] ?? 0)))) {
                throw new RuntimeException('Unexpected customer payment found. Review before collecting the invoice.');
            }
        }

        return ['platform' => $client->accounts->retrieve()->id, 'invoice' => $invoice,
            'old_intents' => $old, 'invoice_payment' => $payment, 'charge' => $charge];
    }

    public function cancel(string $id): void
    {
        if (! isset(JosefInvoiceSettlement::OLD_INTENTS[$id])) {
            throw new RuntimeException('Only the three reviewed failed attempts can be canceled.');
        }
        $client = $this->client();
        $intent = $client->paymentIntents->retrieve($id);
        if ($intent->customer !== JosefInvoiceSettlement::CUSTOMER || (int) $intent->amount_received !== 0
            || (int) $intent->amount_capturable !== 0 || ! in_array($intent->status, ['requires_payment_method', 'canceled'], true)) {
            throw new RuntimeException('Payment changed before cancellation; no new collection is allowed.');
        }
        if ($intent->status !== 'canceled') {
            $client->paymentIntents->cancel($id, ['cancellation_reason' => 'duplicate'],
                ['idempotency_key' => 'josef-invoice-cancel:'.$id]);
        }
    }
}
