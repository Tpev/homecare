<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Services\Payments\StripeClient;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class ManualInvoiceOnlyCustomerTest extends TestCase
{
    private const CUSTOMER = 'cus_VhgDd2sPk6u5ct';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_test_mock_only']);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        ApiRequestor::resetTelemetry();
        parent::tearDown();
    }

    public function test_saved_method_is_not_offered_even_if_readded_in_stripe(): void
    {
        ApiRequestor::setHttpClient(Mockery::mock(ClientInterface::class));
        $this->assertNull(app(StripeClient::class)->defaultPaymentMethodForCustomer(self::CUSTOMER));
    }

    #[DataProvider('chargeMethods')]
    public function test_all_booking_charge_entry_points_stop_before_provider_io(string $method): void
    {
        ApiRequestor::setHttpClient(Mockery::mock(ClientInterface::class));
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('manual invoice');
        app(StripeClient::class)->$method(new CareBooking(['id' => 477]), self::CUSTOMER, 'pm_saved', 100, 'usd');
    }

    public static function chargeMethods(): array
    {
        return [['createManualAuthorization'], ['createManualAuthorizationIntent'], ['createAndConfirmCharge']];
    }

    public function test_old_authorization_cannot_be_captured(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method, $url) {
            $this->assertSame('get', $method);
            $this->assertSame('https://api.stripe.com/v1/payment_intents/pi_existing', $url);

            return [json_encode(['id' => 'pi_existing', 'object' => 'payment_intent', 'customer' => self::CUSTOMER]), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $this->expectException(PaymentException::class);
        app(StripeClient::class)->capturePaymentIntent('pi_existing', 100);
    }

    public function test_failed_owner_lookup_never_attempts_capture(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method) {
            $this->assertSame('get', $method);

            return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'No such payment_intent']]), 404, []];
        });
        ApiRequestor::setHttpClient($http);
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('No such payment_intent');
        app(StripeClient::class)->capturePaymentIntent('pi_unknown', 100);
    }

    public function test_missing_owner_never_attempts_capture(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method) {
            $this->assertSame('get', $method);

            return [json_encode(['id' => 'pi_unknown', 'object' => 'payment_intent', 'customer' => null]), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('no verified billing account');
        app(StripeClient::class)->capturePaymentIntent('pi_unknown', 100);
    }

    public function test_other_customers_can_still_be_captured(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $calls = [];
        $http->shouldReceive('request')->times(3)->andReturnUsing(function ($method, $url, $headers, $params) use (&$calls) {
            $calls[] = [$method, $url];
            if ($method === 'post') {
                $this->assertSame('https://api.stripe.com/v1/payment_intents/pi_other/capture', $url);
                $this->assertSame(100, $params['amount_to_capture']);
            }

            return [json_encode(['id' => 'pi_other', 'object' => 'payment_intent', 'customer' => 'cus_other',
                'status' => 'succeeded', 'amount' => 100, 'amount_received' => 100, 'currency' => 'usd', 'latest_charge' => null]), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $result = app(StripeClient::class)->capturePaymentIntent('pi_other', 100);
        $this->assertSame('succeeded', $result['status']);
        $this->assertSame(['get', 'post', 'get'], array_column($calls, 0));
    }

    public function test_manual_customer_block_does_not_block_refunds(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/refunds', $url);
            $this->assertSame(38594, $params['amount']);

            return [json_encode(['id' => 're_test', 'object' => 'refund', 'status' => 'pending', 'amount' => 38594]), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $result = app(StripeClient::class)->createRefundForCharge('ch_3UjKRc6ewFB76RHF1xXzBZrU', 38594, 'duplicate');
        $this->assertSame('re_test', $result['id']);
    }
}
