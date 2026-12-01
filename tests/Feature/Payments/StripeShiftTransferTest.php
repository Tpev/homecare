<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\DefinitiveTransferFailure;
use App\Services\Payments\StripeClient;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class StripeShiftTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_test_local_stub']);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(new \Stripe\HttpClient\CurlClient);
        parent::tearDown();
    }

    public function test_charge_and_platform_transfer_payloads_use_distinct_funding_and_idempotency(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $calls = [];
        $http->shouldReceive('request')->twice()->andReturnUsing(function ($method, $url, $headers, $params) use (&$calls) {
            $calls[] = compact('headers', 'params');
            $this->assertSame('post', $method);
            $this->assertStringEndsWith('/v1/transfers', $url);

            return [json_encode(['id' => 'tr_stub', 'object' => 'transfer'] + $params), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $stripe = new StripeClient;
        $stripe->createShiftTransfer('acct_stub', 12400, 'usd', 'ch_stub', 'LOLO_stub', ['shift_pay_key' => 'fingerprint'], 'charge-key');
        $stripe->createShiftTransfer('acct_stub', 1200, 'usd', null, 'LOLO_stub', ['shift_pay_key' => 'fingerprint-2'], 'platform-key');
        $this->assertSame('ch_stub', $calls[0]['params']['source_transaction']);
        $this->assertArrayNotHasKey('source_transaction', $calls[1]['params']);
        $this->assertContains('Idempotency-Key: charge-key', $calls[0]['headers']);
        $this->assertContains('Idempotency-Key: platform-key', $calls[1]['headers']);
    }

    public function test_insufficient_balance_is_a_confirmed_retryable_failure(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturn([json_encode(['error' => [
            'type' => 'invalid_request_error', 'code' => 'balance_insufficient', 'message' => 'Insufficient balance',
        ]]), 400, []]);
        ApiRequestor::setHttpClient($http);
        $this->expectException(DefinitiveTransferFailure::class);
        (new StripeClient)->createShiftTransfer('acct_stub', 1200, 'usd', null, 'LOLO_stub', [], 'retry-key');
    }

    public function test_receipt_recovery_uses_the_booking_transfer_group(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('get', $method);
            $this->assertSame('LOLO_stub', $params['transfer_group']);

            return [json_encode(['object' => 'list', 'url' => '/v1/transfers', 'has_more' => false, 'data' => [
                ['id' => 'tr_shift', 'object' => 'transfer', 'metadata' => ['shift_pay_key' => 'fingerprint']],
                ['id' => 'tr_unrelated', 'object' => 'transfer', 'metadata' => []],
            ]]), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $receipts = (new StripeClient)->findBookingShiftTransfers('LOLO_stub');
        $this->assertSame(['tr_shift'], array_column($receipts, 'id'));
    }
}
