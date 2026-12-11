<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use App\Models\CaregiverPayoutItem;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\CareHours\PrepaidBookingSettlementService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\KeriAdrianPayout;
use App\Services\Payments\KeriAdrianPayoutGateway;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class KeriAdrianPayoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $provider;

    private int $sends = 0;

    private bool $loseResponse = false;

    private bool $createTransfer = true;

    private int $baselineTransactionLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baselineTransactionLevel = \Illuminate\Support\Facades\DB::transactionLevel();
        Notification::fake();
        $this->travelTo(now()->setDate(2026, 12, 12));
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin']);
        User::factory()->create(['id' => 347, 'role' => 'caregiver']);
        User::factory()->create(['id' => 502, 'role' => 'family']);
        FamilyAccount::forceCreate(['id' => 52, 'owner_user_id' => 502, 'status' => 'active']);
        CaregiverProfile::forceCreate(['id' => 313, 'user_id' => 347, 'stripe_connect_account_id' => KeriAdrianPayout::DESTINATION,
            'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => false]);
        CareRequest::forceCreate(['id' => 507, 'family_user_id' => 502, 'family_account_id' => 52,
            'title' => 'Assistance', 'status' => 'filled', 'request_type' => 'one_time', 'address_line1' => 'Test',
            'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $offer = CareRequestApplication::create(['care_request_id' => 507, 'caregiver_user_id' => 347, 'status' => 'hired', 'proposed_rate' => 30]);
        CareBooking::forceCreate(['id' => 528, 'care_request_id' => 507, 'care_request_application_id' => $offer->id,
            'family_user_id' => 502, 'family_account_id' => 52, 'caregiver_user_id' => 347, 'status' => 'reviewed', 'dispute_status' => 'none',
            'financial_reference' => KeriAdrianPayout::REFERENCE, 'pricing_version' => '2026-08-v2',
            'scheduled_start_at' => '2026-12-09 12:00:00', 'scheduled_end_at' => '2026-12-09 14:00:00',
            'started_at' => '2026-12-09 12:00:00', 'completed_at' => '2026-12-09 14:00:00', 'worked_minutes' => 120,
            'expected_minutes' => 120, 'caregiver_gross_rate_cents' => 2700, 'family_care_rate_cents' => 3000,
            'family_processing_fee_rate_cents' => 100, 'caregiver_fee_policy' => 'successful_charge_balance_transaction']);
        $payment = CareBookingPayment::forceCreate(['id' => 294, 'care_booking_id' => 528,
            'family_user_id' => 502, 'family_account_id' => 52, 'caregiver_user_id' => 347,
            'financial_reference' => KeriAdrianPayout::REFERENCE, 'pricing_version' => '2026-08-v2',
            'status' => 'transfer_failed', 'currency' => 'usd', 'stripe_customer_id' => KeriAdrianPayout::CUSTOMER,
            'stripe_payment_intent_id' => KeriAdrianPayout::INTENT, 'stripe_primary_charge_id' => KeriAdrianPayout::CHARGE,
            'amount_captured_cents' => 6200, 'amount_refunded_cents' => 0, 'caregiver_amount_cents' => 5190,
            'caregiver_gross_amount_cents' => 5400, 'stripe_processing_fee_cents' => 210, 'worked_minutes' => 120,
            'overage_pending_cents' => 0, 'platform_margin_cents' => 800]);
        $charge = $payment->operations()->create(['care_booking_id' => 528, 'family_account_id' => 52,
            'financial_reference' => KeriAdrianPayout::REFERENCE, 'type' => Operation::TYPE_CHARGE,
            'status' => 'succeeded', 'amount_cents' => 6200, 'currency' => 'usd', 'stripe_object_id' => KeriAdrianPayout::CHARGE,
            'idempotency_key' => 'charge-adrian', 'occurred_at' => now()]);
        $payment->operations()->create(['care_booking_id' => 528, 'family_account_id' => 52,
            'financial_reference' => KeriAdrianPayout::REFERENCE, 'type' => Operation::TYPE_PROCESSING_FEE,
            'status' => 'succeeded', 'amount_cents' => 210, 'currency' => 'usd', 'parent_operation_id' => $charge->id,
            'idempotency_key' => 'fee-adrian', 'occurred_at' => now(), 'processed_at' => now()]);
        $this->provider = ['platform' => KeriAdrianPayout::PLATFORM, 'livemode' => true, 'available_usd_cents' => 10000,
            'recipient' => ['id' => KeriAdrianPayout::DESTINATION, 'livemode' => true, 'closed' => false,
                'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['status' => 'active']]]]]],
            'account' => ['id' => KeriAdrianPayout::DESTINATION, 'charges_enabled' => true, 'payouts_enabled' => true],
            'intent' => ['id' => KeriAdrianPayout::INTENT, 'livemode' => true, 'customer' => KeriAdrianPayout::CUSTOMER,
                'currency' => 'usd', 'status' => 'succeeded', 'amount_received' => 6200, 'latest_charge' => KeriAdrianPayout::CHARGE],
            // Partial capture: charge.amount remains $74.40, but only $62 was received.
            'charge' => ['id' => KeriAdrianPayout::CHARGE, 'customer' => KeriAdrianPayout::CUSTOMER, 'livemode' => true,
                'currency' => 'usd', 'paid' => true, 'captured' => true, 'amount' => 7440, 'amount_refunded' => 0,
                'disputed' => false, 'balance_transaction' => ['amount' => 6200, 'fee' => 210]], 'transfers' => []];
        foreach (KeriAdrianPayout::PREVIOUS_TRANSFERS as $id => $amount) {
            $this->provider['transfers'][] = $this->transfer($id, $amount, false);
        }
        $gateway = Mockery::mock(KeriAdrianPayoutGateway::class);
        $gateway->shouldReceive('inspect')->andReturnUsing(fn () => $this->provider);
        $gateway->shouldReceive('send')->andReturnUsing(function () {
            // Reservation and hold must be committed before any network dispatch.
            $this->assertSame($this->baselineTransactionLevel, \Illuminate\Support\Facades\DB::transactionLevel());
            $this->assertTrue(KeriAdrianPayout::guarded(528));
            $this->assertTrue(CareBookingPayment::find(294)->hasPrepaidVisitHold());
            $this->assertTrue(CaregiverProfile::find(313)->stripeConnectIsReady());
            // A retry that starts after the profile becomes ready must still respect the reservation.
            app(BookingPaymentV2Service::class)->finalizeFeesAndTransfers(CareBookingPayment::find(294));
            $this->assertSame(0, Operation::where('type', Operation::TYPE_TRANSFER)->count());
            $this->sends++;
            $transfer = $this->transfer('tr_keri_adrian', 5190);
            if ($this->createTransfer) {
                $this->provider['transfers'][] = $transfer;
            }
            if ($this->loseResponse) {
                throw new RuntimeException('Lost response');
            }

            return $transfer;
        });
        $this->app->instance(KeriAdrianPayoutGateway::class, $gateway);
    }

    public function test_preview_does_not_refresh_profile_or_change_records_or_send_money(): void
    {
        $preview = $this->service()->preview($this->admin);
        $this->assertSame(5190, $preview['pay_cents']);
        $this->assertSame(210, $preview['stripe_fee_deduction_cents']);
        $this->assertFalse($preview['app_account_ready']);
        $this->assertFalse(CaregiverProfile::find(313)->stripeConnectIsReady());
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->assertSame(0, $this->sends);
    }

    public function test_payment_refreshes_status_and_records_one_transfer_and_paid_payout(): void
    {
        $result = $this->pay();
        $this->assertSame('paid_and_reconciled', $result['status']);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 294, 'status' => 'transferred', 'stripe_transfer_id' => 'tr_keri_adrian',
            'caregiver_amount_cents' => 5190, 'amount_captured_cents' => 6200, 'amount_refunded_cents' => 0, 'platform_margin_cents' => 800]);
        $this->assertDatabaseHas('caregiver_payout_items', ['care_booking_id' => 528, 'status' => 'paid', 'amount' => 51.90,
            'gross_amount' => 54, 'processing_fee_amount' => 2.10]);
        $this->assertDatabaseHas('caregiver_payouts', ['status' => 'paid', 'net_amount' => 51.90]);
        $this->assertTrue(CaregiverProfile::find(313)->stripeConnectIsReady());
        $this->assertNotNull(CaregiverProfile::find(313)->stripe_connect_last_synced_at);
        $this->travel(3)->days();
        $this->assertSame('already_paid', $this->service()->apply($this->admin, 'ignored')['status']);
        $this->assertSame('already_paid', $this->service()->recover($this->admin)['status']);
        $this->assertSame(1, $this->sends);
        $this->assertSame(1, Operation::where('type', Operation::TYPE_TRANSFER)->count());
        $this->assertDatabaseCount('care_booking_corrections', 1);
        Notification::assertNothingSent();
    }

    public function test_lost_response_recovers_without_sending_again(): void
    {
        $this->loseResponse = true;
        try {
            $this->pay();
            $this->fail('Expected uncertain result');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('--reconcile', $e->getMessage());
        }
        $this->travel(3)->days();
        $this->assertSame('paid_and_reconciled', $this->service()->recover($this->admin)['status']);
        $this->assertSame(1, $this->sends);
    }

    public function test_no_transfer_after_timeout_never_resends(): void
    {
        $this->loseResponse = true;
        $this->createTransfer = false;
        try {
            $this->pay();
        } catch (RuntimeException) {
        }
        $this->travel(3)->days();
        try {
            $this->service()->apply($this->admin, 'ignored');
            $this->fail('Expected hold');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No confirmed', $e->getMessage());
        }
        $this->assertSame(1, $this->sends);
        $this->assertDatabaseMissing('caregiver_payout_items', ['status' => 'paid']);
    }

    #[DataProvider('providerChanges')]
    public function test_changed_evidence_stops_without_writes(string $key, mixed $value): void
    {
        data_set($this->provider, $key, $value);
        try {
            $this->pay();
            $this->fail('Expected rejection');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->sends);
            $this->assertDatabaseCount('care_booking_corrections', 0);
            $this->assertFalse(CaregiverProfile::find(313)->stripeConnectIsReady());
        }
    }

    public static function providerChanges(): array
    {
        return [['available_usd_cents', 5189], ['livemode', false], ['platform', 'acct_other'],
            ['recipient.id', 'acct_other'], ['account.payouts_enabled', false],
            ['recipient.configuration.recipient.capabilities.stripe_balance.stripe_transfers.status', 'inactive'],
            ['charge.amount_refunded', 100], ['charge.disputed', true], ['charge.balance_transaction.fee', 211],
            ['charge.balance_transaction.amount', 7440], ['intent.amount_received', 7440], ['intent.status', 'requires_capture'],
            ['transfers.0.amount_reversed', 1]];
    }

    public function test_new_transfer_after_preview_prevents_dispatch(): void
    {
        $preview = $this->service()->preview($this->admin);
        $this->provider['transfers'][] = $this->transfer('tr_manual_elsewhere', 5190, false);
        try {
            $this->service()->apply($this->admin, $preview['expected_state']);
            $this->fail('Expected duplicate protection');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->sends);
            $this->assertDatabaseCount('care_booking_corrections', 0);
        }
    }

    public function test_shift_change_after_preview_stops_but_routine_fee_timestamps_do_not(): void
    {
        $preview = $this->service()->preview($this->admin);
        CareBooking::find(528)->update(['worked_minutes' => 121]);
        try {
            $this->service()->apply($this->admin, $preview['expected_state']);
            $this->fail('Expected rejection');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->sends);
        }
        CareBooking::find(528)->update(['worked_minutes' => 120]);
        Operation::where('type', 'processing_fee')->update(['processed_at' => now()->addMinute()]);
        $this->assertSame('paid_and_reconciled', $this->service()->apply($this->admin, $preview['expected_state'])['status']);
    }

    public function test_ambiguous_app_transfer_even_failed_blocks_payment(): void
    {
        CareBookingPayment::find(294)->operations()->create(['care_booking_id' => 528, 'family_account_id' => 52,
            'financial_reference' => KeriAdrianPayout::REFERENCE, 'type' => 'transfer', 'status' => 'failed',
            'amount_cents' => 5190, 'currency' => 'usd', 'idempotency_key' => 'ambiguous', 'occurred_at' => now()]);
        $this->expectException(RuntimeException::class);
        $this->pay();
    }

    public function test_old_jobs_and_transfer_paths_cannot_pay_again(): void
    {
        $this->pay();
        $payment = CareBookingPayment::find(294);
        app(BookingPaymentV2Service::class)->finalizeFeesAndTransfers($payment);
        app(BookingPaymentV2Service::class)->recordSucceededPaymentIntent($payment, ['id' => KeriAdrianPayout::INTENT, 'status' => 'succeeded']);
        $stripe = app(StripeClient::class);
        $metadata = ['care_booking_id' => '528'];
        $calls = [
            fn () => $stripe->createTransfer('acct_other', 1, 'usd', $metadata),
            fn () => $stripe->createTransferForCharge('acct_other', 'ch_a', 'group', 1, 'usd', $metadata),
            fn () => $stripe->createShiftTransfer('acct_other', 1, 'usd', null, 'LOLO_'.KeriAdrianPayout::REFERENCE, [], 'key'),
            fn () => $stripe->createPrepaidTransferForCharge('acct_other', 'ch_a', 1, 'usd', $metadata + ['care_hour_domain' => 'transfer'], 'key'),
            fn () => $stripe->createTransferReversal('tr_keri_adrian', 1),
            fn () => app(PrepaidBookingSettlementService::class)->settle(CareBooking::find(528)),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected receipt guard');
            } catch (PaymentException $e) {
                $this->assertStringContainsString('receipt', $e->userMessage);
            }
        }
        $this->assertSame(5190, (int) $payment->fresh()->caregiver_amount_cents);
        $this->assertSame(1, $this->sends);
    }

    public function test_recovery_can_record_a_success_after_stripe_readiness_changes(): void
    {
        $this->loseResponse = true;
        try {
            $this->pay();
        } catch (RuntimeException) {
        }
        $this->provider['account']['payouts_enabled'] = false;
        $this->assertSame('paid_and_reconciled', $this->service()->recover($this->admin)['status']);
        $this->assertFalse(CaregiverProfile::find(313)->stripeConnectIsReady());
        $this->assertSame(1, $this->sends);
    }

    public function test_command_preview_and_reconcile_without_receipt_never_pay(): void
    {
        $this->artisan('payments:pay-keri-adrian')->assertSuccessful();
        $this->artisan('payments:pay-keri-adrian --reconcile')->assertFailed();
        $this->artisan('payments:pay-keri-adrian --apply --reconcile')->assertFailed();
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
    }

    public function test_non_admin_cannot_pay(): void
    {
        $this->expectException(RuntimeException::class);
        $this->service()->apply(User::find(347), 'unused');
    }

    public function test_database_failure_after_transfer_recovers_without_resending(): void
    {
        $failOnce = true;
        CaregiverPayoutItem::creating(function () use (&$failOnce) {
            if ($failOnce) {
                $failOnce = false;
                throw new RuntimeException('Simulated database failure');
            }
        });
        try {
            $this->pay();
            $this->fail('Expected database failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('--reconcile', $e->getMessage());
        }
        $this->assertSame('tr_keri_adrian', data_get(CareBookingCorrection::where('action', KeriAdrianPayout::ACTION)->first()->provider_payload, 'transfer_id'));
        $this->assertSame(0, Operation::where('type', Operation::TYPE_TRANSFER)->count());
        $this->assertSame('paid_and_reconciled', $this->service()->recover($this->admin)['status']);
        $this->assertSame(1, $this->sends);
    }

    public function test_multiple_transfers_are_never_marked_as_one_payment(): void
    {
        $this->loseResponse = true;
        try {
            $this->pay();
        } catch (RuntimeException) {
        }
        $this->provider['transfers'][] = $this->transfer('tr_duplicate', 5190);
        try {
            $this->service()->recover($this->admin);
            $this->fail('Expected duplicate detection');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Multiple', $e->getMessage());
        }
        $this->assertDatabaseMissing('caregiver_payout_items', ['status' => 'paid']);
        $this->assertSame(1, $this->sends);
    }

    public function test_gateway_only_sends_exact_authorized_transfer_with_stable_key(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only']);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('post', $method);
            $this->assertSame('/v1/transfers', parse_url($url, PHP_URL_PATH));
            $this->assertSame(5190, $params['amount']);
            $this->assertSame(KeriAdrianPayout::DESTINATION, $params['destination']);
            $this->assertSame('usd', $params['currency']);
            $this->assertArrayNotHasKey('source_transaction', $params);
            $this->assertSame(KeriAdrianPayout::RECEIPT, $params['metadata']['manual_payout_receipt']);
            $this->assertStringContainsString('lolo:manual-payout:'.KeriAdrianPayout::RECEIPT, implode(' ', $headers));

            return [json_encode($this->transfer('tr_http', 5190) + ['object' => 'transfer']), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $this->assertSame('tr_http', (new KeriAdrianPayoutGateway)->send()['id']);
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    public function test_gateway_inspection_is_read_only_and_encodes_v2_includes_correctly(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only']);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('get', $method);
            $path = parse_url($url, PHP_URL_PATH);
            if (str_starts_with($path, '/v2/core/accounts/')) {
                $this->assertStringContainsString('include=defaults&include=configuration.recipient', $url);
                $data = $this->provider['recipient'];
            } elseif ($path === '/v1/account') {
                $data = ['id' => KeriAdrianPayout::PLATFORM, 'object' => 'account'];
            } elseif ($path === '/v1/accounts/'.KeriAdrianPayout::DESTINATION) {
                $data = $this->provider['account'] + ['object' => 'account'];
            } elseif ($path === '/v1/balance') {
                $data = ['object' => 'balance', 'livemode' => true, 'available' => [['currency' => 'usd', 'amount' => 10000]]];
            } elseif ($path === '/v1/transfers') {
                $this->assertSame(KeriAdrianPayout::DESTINATION, $params['destination']);
                $data = ['object' => 'list', 'data' => $this->provider['transfers'], 'has_more' => false];
            } elseif ($path === '/v1/payment_intents/'.KeriAdrianPayout::INTENT) {
                $data = $this->provider['intent'] + ['object' => 'payment_intent', 'client_secret' => 'must-not-be-retained'];
            } elseif ($path === '/v1/charges/'.KeriAdrianPayout::CHARGE) {
                $data = $this->provider['charge'] + ['object' => 'charge'];
            } else {
                $this->fail('Unexpected provider request');
            }

            return [json_encode($data), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $result = (new KeriAdrianPayoutGateway)->inspect();
            $this->assertCount(3, $result['transfers']);
            $this->assertSame(10000, $result['available_usd_cents']);
            $this->assertArrayNotHasKey('client_secret', $result['intent']);
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    public function test_gateway_refuses_truncated_transfer_history(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only']);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturn([json_encode(['object' => 'list', 'data' => [], 'has_more' => true]), 200, []]);
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $this->expectException(RuntimeException::class);
            (new KeriAdrianPayoutGateway)->transfers();
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    private function pay(): array
    {
        return $this->service()->apply($this->admin, $this->service()->preview($this->admin)['expected_state']);
    }

    private function service(): KeriAdrianPayout
    {
        return app(KeriAdrianPayout::class);
    }

    private function transfer(string $id, int $amount, bool $manual = true): array
    {
        return ['id' => $id, 'amount' => $amount, 'amount_reversed' => 0, 'currency' => 'usd', 'livemode' => true,
            'destination' => KeriAdrianPayout::DESTINATION, 'reversed' => false, 'source_transaction' => null,
            'metadata' => $manual ? ['manual_payout_receipt' => KeriAdrianPayout::RECEIPT,
                'care_booking_id' => '528', 'care_booking_payment_id' => '294'] : []];
    }
}
