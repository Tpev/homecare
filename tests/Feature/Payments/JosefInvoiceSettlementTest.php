<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\JosefInvoiceGateway;
use App\Services\Payments\JosefInvoiceSettlement as Settlement;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class JosefInvoiceSettlementTest extends TestCase
{
    use RefreshDatabase;

    private array $provider;

    private array $canceled = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        User::factory()->create(['id' => 609, 'role' => 'family']);
        User::factory()->create(['id' => 569, 'role' => 'caregiver']);
        FamilyAccount::forceCreate(['id' => 68, 'owner_user_id' => 609, 'status' => 'active']);
        foreach (Settlement::VISITS as $id => $visit) {
            $request = CareRequest::forceCreate(['family_user_id' => 609, 'family_account_id' => 68,
                'title' => 'Transportation', 'status' => 'filled', 'request_type' => 'one_time',
                'address_line1' => 'Test', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
            $offer = CareRequestApplication::create(['care_request_id' => $request->id, 'caregiver_user_id' => 569,
                'status' => 'hired', 'proposed_rate' => 30]);
            CareBooking::forceCreate(['id' => $id, 'care_request_id' => $request->id, 'care_request_application_id' => $offer->id,
                'family_user_id' => 609, 'family_account_id' => 68, 'caregiver_user_id' => 569, 'status' => 'reviewed',
                'financial_reference' => 'SHIFT-JOSEF-'.$id, 'pricing_version' => '2026-08-v2',
                'worked_minutes' => $visit['minutes'], 'family_care_rate_cents' => 3000,
                'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2700]);
            CareBookingPayment::forceCreate(['id' => $visit['payment'], 'care_booking_id' => $id,
                'family_user_id' => 609, 'family_account_id' => 68, 'caregiver_user_id' => 569,
                'financial_reference' => 'SHIFT-JOSEF-'.$id, 'pricing_version' => '2026-08-v2',
                'status' => 'failed', 'currency' => 'usd', 'stripe_customer_id' => Settlement::CUSTOMER,
                'stripe_payment_intent_id' => $id === 359 ? 'pi_3UZAkh6ewFB76RHF0WA638Wg' : 'pi_3UZDuX6ewFB76RHF1OZ8qtnM']);
        }
        $this->provider = ['platform' => Settlement::PLATFORM,
            'invoice' => ['id' => Settlement::INVOICE, 'customer' => Settlement::CUSTOMER, 'livemode' => true,
                'currency' => 'usd', 'collection_method' => 'send_invoice', 'status' => 'draft',
                'total' => 12710, 'amount_due' => 12710, 'amount_paid' => 0, 'amount_remaining' => 12710,
                'lines' => ['has_more' => false, 'data' => [
                    ['amount' => 5373, 'metadata' => ['care_booking_id' => '359']],
                    ['amount' => 7337, 'metadata' => ['care_booking_id' => '360']],
                ]]], 'old_intents' => [], 'invoice_payment' => null, 'charge' => null];
        foreach (Settlement::OLD_INTENTS as $id => $booking) {
            $this->provider['old_intents'][] = ['id' => $id, 'customer' => Settlement::CUSTOMER,
                'metadata' => ['care_booking_id' => (string) $booking], 'status' => 'requires_payment_method',
                'amount_received' => 0, 'amount_capturable' => 0];
        }
        $gateway = Mockery::mock(JosefInvoiceGateway::class);
        $gateway->shouldReceive('inspect')->andReturnUsing(fn () => $this->provider);
        $gateway->shouldReceive('cancel')->andReturnUsing(function ($id) {
            $this->canceled[] = $id;
            foreach ($this->provider['old_intents'] as &$intent) {
                if ($intent['id'] === $id) {
                    $intent['status'] = 'canceled';
                }
            }
        });
        $this->app->instance(JosefInvoiceGateway::class, $gateway);
    }

    public function test_preview_does_not_change_records_or_cancel_attempts(): void
    {
        $result = $this->service()->reconcile();
        $this->assertSame(12710, $result['total_cents']);
        $this->assertFalse($result['records_updated']);
        $this->assertSame([], $this->canceled);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 220, 'status' => 'failed']);
    }

    public function test_activation_links_both_visits_cancels_three_attempts_and_remains_unpaid(): void
    {
        $result = $this->service()->activate();
        $this->assertSame('awaiting_invoice_payment', $result['status']);
        $this->assertCount(3, $this->canceled);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 220, 'status' => 'draft', 'captured_at' => null]);
        $this->assertDatabaseCount('care_booking_payment_operations', 0);
        $this->service()->activate();
        $this->assertCount(3, $this->canceled);
        $this->assertDatabaseCount('care_booking_events', 2);
        Notification::assertNothingSent();
    }

    public function test_verified_invoice_payment_is_allocated_once_and_does_not_claim_caregiver_payment(): void
    {
        $this->service()->activate();
        $this->markProviderPaid();
        $this->assertTrue($this->service()->handle('invoice.paid', ['id' => Settlement::INVOICE], true, null));
        $this->service()->reconcile(true);
        $this->service()->handle('invoice.payment_succeeded', ['id' => Settlement::INVOICE], true, null);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 220, 'status' => 'captured', 'amount_captured_cents' => 5373, 'transferred_at' => null]);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 223, 'status' => 'captured', 'amount_captured_cents' => 7337, 'transferred_at' => null]);
        $this->assertDatabaseCount('care_booking_payment_operations', 2);
        $this->assertDatabaseCount('caregiver_payout_items', 0);
        $this->assertSame(12710, (int) CareBookingPaymentOperation::sum('amount_cents'));
        $this->assertCount(3, $this->canceled);
        Notification::assertNothingSent();
    }

    public function test_paid_event_payload_cannot_mark_an_unpaid_stripe_invoice_paid(): void
    {
        $this->service()->activate();
        $this->service()->handle('invoice.paid', ['id' => Settlement::INVOICE, 'status' => 'paid', 'amount_paid' => 12710], true, null);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 220, 'status' => 'draft', 'captured_at' => null]);
    }

    #[DataProvider('invalidProviderChanges')]
    public function test_unverified_or_changed_payments_never_settle(string $path, mixed $value): void
    {
        $this->service()->activate();
        $this->markProviderPaid();
        data_set($this->provider, $path, $value);
        try {
            $this->service()->reconcile(true);
            $this->fail('Expected verification failure.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('care_booking_payment_operations', 0);
            $this->assertDatabaseHas('care_booking_payments', ['id' => 220, 'captured_at' => null]);
        }
    }

    public static function invalidProviderChanges(): array
    {
        return [['invoice.customer', 'cus_wrong'], ['invoice.livemode', false], ['invoice.total', 12711],
            ['invoice.amount_paid', 5373], ['invoice.lines.data.1.amount', 7000], ['invoice.lines.has_more', true],
            ['charge.amount_refunded', 100], ['charge.disputed', true], ['charge.paid', false],
            ['invoice_payment.payment.type', 'payment_record'], ['invoice_payment.payment.payment_intent', 'pi_other'],
            ['old_intents.0.status', 'requires_payment_method'], ['old_intents.0.amount_received', 5373]];
    }

    public function test_changed_hours_abort_before_any_cancellation(): void
    {
        CareBooking::findOrFail(360)->update(['worked_minutes' => 150]);
        try {
            $this->service()->activate();
            $this->fail('Expected failure.');
        } catch (RuntimeException) {
            $this->assertSame([], $this->canceled);
        }
    }

    public function test_conflicting_charge_receipt_aborts_before_any_cancellation(): void
    {
        CareBookingPayment::findOrFail(220)->operations()->create(['care_booking_id' => 359, 'family_account_id' => 68,
            'financial_reference' => 'SHIFT-JOSEF-359', 'type' => 'charge', 'status' => 'succeeded',
            'amount_cents' => 5373, 'currency' => 'usd', 'idempotency_key' => 'another-payment', 'occurred_at' => now()]);
        $this->expectException(RuntimeException::class);
        $this->service()->activate();
    }

    public function test_delayed_old_failure_does_not_overwrite_invoice_receipt(): void
    {
        $this->service()->activate();
        $this->markProviderPaid();
        $this->service()->reconcile(true);
        app(BookingPaymentService::class)->handlePaymentIntentWebhook(['id' => 'pi_3UZAkh6ewFB76RHF0WA638Wg', 'status' => 'requires_payment_method']);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 220, 'status' => 'captured', 'amount_captured_cents' => 5373]);
        $payment = CareBookingPayment::findOrFail(220);
        app(BookingPaymentV2Service::class)->capture(CareBooking::findOrFail(359), $payment);
        $this->assertDatabaseCount('care_booking_payment_operations', 2);
    }

    #[DataProvider('chargeMethods')]
    public function test_charge_entry_points_block_even_before_invoice_is_paid(string $method): void
    {
        $this->expectException(PaymentException::class);
        app(StripeClient::class)->$method((new CareBooking)->forceFill(['id' => 359]), Settlement::CUSTOMER, 'pm_saved', 5373, 'usd');
    }

    public static function chargeMethods(): array
    {
        return [['createManualAuthorization'], ['createManualAuthorizationIntent'], ['createAndConfirmCharge']];
    }

    public function test_old_intent_cannot_be_captured(): void
    {
        $this->expectException(PaymentException::class);
        app(StripeClient::class)->capturePaymentIntent('pi_3UZAkh6ewFB76RHF0WA638Wg', 5373);
    }

    public function test_payment_recovery_and_transfer_are_held(): void
    {
        foreach (['recovery', 'transfer'] as $action) {
            try {
                if ($action === 'recovery') {
                    app(StripeClient::class)->createRecoveryBalanceIntent((new CareBooking)->forceFill(['id' => 360]), Settlement::CUSTOMER, 7337, 'usd', 'test');
                } else {
                    app(StripeClient::class)->createTransfer('acct_princess', 11070, 'usd', ['care_booking_id' => '359']);
                }
                $this->fail('Expected payment hold.');
            } catch (PaymentException) {
                $this->assertTrue(true);
            }
        }
        $this->assertFalse(app(BookingPaymentService::class)->canRetryAuthorization(CareBooking::findOrFail(359)));
    }

    public function test_other_visits_and_other_invoice_events_remain_unchanged(): void
    {
        Settlement::assertBookingAllowed(361);
        $result = app(StripeClient::class)->createManualAuthorization((new CareBooking)->forceFill(['id' => 361]), Settlement::CUSTOMER, 'pm_saved', 3100, 'usd');
        $this->assertSame('requires_capture', $result['status']);
        $this->assertFalse($this->service()->handle('invoice.paid', ['id' => 'in_other'], true, null));
    }

    public function test_verified_webhook_route_reconciles_once(): void
    {
        $this->service()->activate();
        $this->markProviderPaid();
        $event = ['id' => 'evt_josef_invoice', 'type' => 'invoice.paid', 'livemode' => true,
            'data' => ['object' => ['id' => Settlement::INVOICE]]];
        $stripe = Mockery::mock(StripeClient::class)->makePartial();
        $stripe->shouldReceive('constructWebhookEvent')->twice()->andReturn(\Stripe\Event::constructFrom($event));
        $this->app->instance(StripeClient::class, $stripe);
        $this->postJson('/webhooks/stripe', $event, ['Stripe-Signature' => 'test'])->assertOk();
        $this->postJson('/webhooks/stripe', $event, ['Stripe-Signature' => 'test'])->assertOk()->assertJson(['duplicate' => true]);
        $this->assertDatabaseCount('care_booking_payment_operations', 2);
        $this->assertDatabaseHas('stripe_webhook_events', ['stripe_event_id' => 'evt_josef_invoice', 'status' => 'processed']);
    }

    public function test_partially_completed_cancellation_can_resume_without_repeating_payment(): void
    {
        $this->provider['old_intents'][0]['status'] = 'canceled';
        $this->service()->activate();
        $this->assertCount(2, $this->canceled);
        $this->assertDatabaseCount('care_booking_payment_operations', 0);
    }

    public function test_gateway_reads_invoice_payment_relationship_without_mutations(): void
    {
        $this->markProviderPaid();
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only']);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->times(8)->andReturnUsing(function ($method, $url) {
            $this->assertSame('get', $method);
            $path = parse_url($url, PHP_URL_PATH);
            $response = match ($path) {
                '/v1/invoices/'.Settlement::INVOICE => $this->provider['invoice'],
                '/v1/payment_intents' => ['object' => 'list', 'data' => [], 'has_more' => false],
                '/v1/invoice_payments' => ['object' => 'list', 'data' => [$this->provider['invoice_payment']], 'has_more' => false],
                '/v1/payment_intents/pi_invoice' => ['id' => 'pi_invoice', 'object' => 'payment_intent',
                    'status' => 'succeeded', 'amount_received' => 12710,
                    'latest_charge' => array_merge($this->provider['charge'], ['object' => 'charge'])],
                '/v1/account' => ['id' => Settlement::PLATFORM, 'object' => 'account'],
                default => collect($this->provider['old_intents'])->firstWhere('id', basename($path)),
            };
            $this->assertNotNull($response, $url);

            return [json_encode($response), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $result = (new JosefInvoiceGateway)->inspect();
            $this->assertSame('ch_invoice', $result['charge']['id']);
            $this->assertSame('pi_invoice', $result['invoice_payment']['payment']['payment_intent']);
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    private function markProviderPaid(): void
    {
        $this->provider['invoice']['status'] = 'paid';
        $this->provider['invoice']['amount_paid'] = 12710;
        $this->provider['invoice']['amount_remaining'] = 0;
        $this->provider['invoice_payment'] = ['invoice' => Settlement::INVOICE, 'status' => 'paid', 'amount_paid' => 12710,
            'currency' => 'usd', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_invoice']];
        $this->provider['charge'] = ['id' => 'ch_invoice', 'payment_intent' => 'pi_invoice', 'customer' => Settlement::CUSTOMER,
            'livemode' => true, 'currency' => 'usd', 'paid' => true, 'captured' => true, 'amount' => 12710, 'amount_refunded' => 0, 'disputed' => false];
    }

    private function service(): Settlement
    {
        return app(Settlement::class);
    }
}
