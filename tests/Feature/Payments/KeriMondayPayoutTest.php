<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation as Operation;
use App\Models\CaregiverPayoutItem;
use App\Models\CaregiverProfile;
use App\Models\CareHourLedgerEntry;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\CareHours\PrepaidBookingSettlementService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\KeriMondayPayout;
use App\Services\Payments\KeriMondayPayoutGateway;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class KeriMondayPayoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $provider;

    private int $sends = 0;

    private bool $loseResponse = false;

    private bool $createTransfer = true;

    private bool $raceTransfer = false;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->setDate(2026, 12, 11));
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin']);
        User::factory()->create(['id' => 347, 'role' => 'caregiver']);
        User::factory()->create(['id' => 597, 'role' => 'family']);
        FamilyAccount::forceCreate(['id' => 66, 'owner_user_id' => 597, 'status' => 'active']);
        CaregiverProfile::forceCreate(['id' => 313, 'user_id' => 347, 'stripe_connect_account_id' => KeriMondayPayout::DESTINATION,
            'stripe_payouts_enabled' => false]);
        CareRequest::forceCreate(['id' => 512, 'family_user_id' => 597, 'family_account_id' => 66,
            'title' => 'Assistance', 'status' => 'filled', 'request_type' => 'one_time', 'address_line1' => 'Test',
            'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $offer = CareRequestApplication::create(['care_request_id' => 512, 'caregiver_user_id' => 347, 'status' => 'hired', 'proposed_rate' => 23]);
        CareBooking::forceCreate(['id' => 477, 'care_request_id' => 512, 'care_request_application_id' => $offer->id,
            'family_user_id' => 597, 'family_account_id' => 66, 'caregiver_user_id' => 347, 'status' => 'completed', 'dispute_status' => 'none',
            'financial_reference' => KeriMondayPayout::REFERENCE, 'pricing_version' => '2026-08-v2',
            'scheduled_start_at' => '2026-12-07 10:00:00', 'scheduled_end_at' => '2026-12-07 23:59:00',
            'started_at' => '2026-12-07 09:56:40', 'completed_at' => '2026-12-08 08:32:55', 'worked_minutes' => 1356,
            'expected_minutes' => 839, 'caregiver_gross_rate_cents' => 2000, 'family_care_rate_cents' => 2300,
            'family_processing_fee_rate_cents' => 0, 'caregiver_fee_policy' => 'successful_charge_balance_transaction']);
        $payment = CareBookingPayment::forceCreate(['id' => 285, 'care_booking_id' => 477,
            'family_user_id' => 597, 'family_account_id' => 66, 'caregiver_user_id' => 347,
            'financial_reference' => KeriMondayPayout::REFERENCE, 'pricing_version' => '2026-08-v2',
            'status' => 'transfer_failed', 'currency' => 'usd', 'stripe_customer_id' => KeriMondayPayout::CUSTOMER,
            'amount_captured_cents' => 51980, 'amount_refunded_cents' => 0, 'caregiver_amount_cents' => 43633,
            'caregiver_gross_amount_cents' => 45200, 'stripe_processing_fee_cents' => 1567, 'worked_minutes' => 1356]);
        foreach (KeriMondayPayout::REFUNDED_CHARGES as $id => $amount) {
            $payment->operations()->create(['care_booking_id' => 477, 'family_account_id' => 66,
                'financial_reference' => KeriMondayPayout::REFERENCE, 'type' => Operation::TYPE_CHARGE,
                'status' => 'succeeded', 'amount_cents' => $amount, 'currency' => 'usd', 'stripe_object_id' => $id,
                'idempotency_key' => 'charge-'.$id, 'occurred_at' => now()]);
        }
        $payment->operations()->create(['care_booking_id' => 477, 'family_account_id' => 66,
            'financial_reference' => KeriMondayPayout::REFERENCE, 'type' => Operation::TYPE_EARNING, 'status' => 'succeeded',
            'amount_cents' => 45200, 'currency' => 'usd', 'idempotency_key' => 'old-earning', 'occurred_at' => now()]);
        $this->provider = ['platform' => KeriMondayPayout::PLATFORM, 'livemode' => true, 'available_usd_cents' => 45189,
            'recipient' => ['id' => KeriMondayPayout::DESTINATION, 'livemode' => true, 'closed' => false,
                'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['status' => 'active']]]]]],
            'invoice' => ['id' => KeriMondayPayout::INVOICE, 'customer' => KeriMondayPayout::CUSTOMER, 'status' => 'paid', 'amount_paid' => 36800],
            'invoice_charge' => $this->charge(KeriMondayPayout::INVOICE_CHARGE, 36800, 0, 1097),
            'charges' => [], 'refunds' => [], 'transfers' => []];
        foreach (KeriMondayPayout::REFUNDED_CHARGES as $id => $amount) {
            $this->provider['charges'][] = $this->charge($id, $amount, $amount, $amount === 38594 ? 1149 : 418);
            $this->provider['refunds'][] = ['id' => 're_'.$amount, 'charge' => $id, 'amount' => $amount, 'currency' => 'usd', 'status' => 'succeeded'];
        }
        foreach (KeriMondayPayout::PREVIOUS_TRANSFERS as $id => $amount) {
            $this->provider['transfers'][] = $this->transfer($id, $amount, false);
        }
        $gateway = Mockery::mock(KeriMondayPayoutGateway::class);
        $gateway->shouldReceive('inspect')->andReturnUsing(fn () => $this->provider);
        $gateway->shouldReceive('transfers')->andReturnUsing(fn () => $this->raceTransfer
            ? array_merge($this->provider['transfers'], [$this->transfer('tr_racing', 100, false)]) : $this->provider['transfers']);
        $gateway->shouldReceive('send')->andReturnUsing(function () {
            $this->sends++;
            $transfer = $this->transfer('tr_keri', KeriMondayPayout::NET);
            if ($this->createTransfer) {
                $this->provider['transfers'][] = $transfer;
            }
            if ($this->loseResponse) {
                throw new RuntimeException('Lost response');
            }

            return $transfer;
        });
        $this->app->instance(KeriMondayPayoutGateway::class, $gateway);
        Notification::fake();
    }

    public function test_preview_is_read_only_and_shows_approved_terms(): void
    {
        $preview = $this->service()->preview($this->admin);
        $this->assertSame(27040, $preview['pay_cents']);
        $this->assertSame(960, $preview['stripe_fee_deduction_cents']);
        $this->assertSame(51980, $preview['customer_refunds_confirmed_cents']);
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->assertDatabaseHas('care_bookings', ['id' => 477, 'worked_minutes' => 1356]);
        $this->assertSame(0, $this->sends);
    }

    public function test_apply_records_exact_payment_and_refunds_and_repeated_runs_never_send_again(): void
    {
        $this->pay();
        $this->assertDatabaseHas('care_bookings', ['id' => 477, 'worked_minutes' => 840, 'completed_at' => '2026-12-08 08:32:55']);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 285, 'status' => 'refunded', 'amount_captured_cents' => 51980,
            'amount_refunded_cents' => 51980, 'caregiver_gross_amount_cents' => 28000, 'caregiver_amount_cents' => 27040,
            'stripe_processing_fee_cents' => 1567, 'stripe_transfer_id' => 'tr_keri']);
        $this->assertDatabaseHas('care_booking_payments', ['id' => 285, 'platform_margin_cents' => 2633]);
        $this->assertDatabaseHas('caregiver_payout_items', ['care_booking_id' => 477, 'status' => 'paid', 'amount' => 270.40, 'processing_fee_amount' => 9.60]);
        $this->assertDatabaseHas('caregiver_payouts', ['status' => 'paid', 'net_amount' => 270.40]);
        $this->assertSame(51980, (int) Operation::where('type', Operation::TYPE_REFUND)->sum('amount_cents'));
        $this->assertSame(0, CareHourLedgerEntry::count());
        $this->travel(3)->days(); // Beyond Stripe's idempotency retention window.
        $this->assertSame('already_paid', $this->service()->apply($this->admin, 'ignored-after-reservation')['status']);
        $this->assertSame('already_paid', $this->service()->recover($this->admin)['status']);
        $this->assertSame(1, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 1);
        Notification::assertNothingSent();
    }

    public function test_lost_provider_response_recovers_without_resending(): void
    {
        $this->loseResponse = true;
        try {
            $this->pay();
            $this->fail('Expected uncertain outcome.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('--reconcile', $error->getMessage());
        }
        $this->assertTrue(KeriMondayPayout::guarded(477));
        $this->assertSame('paid_and_reconciled', $this->service()->recover($this->admin)['status']);
        $this->assertSame(1, $this->sends);
    }

    public function test_missing_provider_transfer_never_dispatches_again_even_after_days(): void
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
            $this->fail('Expected hold.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('No confirmed', $error->getMessage());
        }
        $this->assertSame(1, $this->sends);
        $this->assertDatabaseMissing('caregiver_payout_items', ['care_booking_id' => 477, 'status' => 'paid']);
    }

    #[DataProvider('preflightChanges')]
    public function test_changed_provider_evidence_stops_before_writes(string $change): void
    {
        if ($change === 'unknown_transfer') {
            $this->provider['transfers'][] = $this->transfer('tr_unknown', 27040, false);
        } elseif ($change === 'duplicate_transfers') {
            $this->provider['transfers'][] = $this->transfer('tr_one', 27040);
            $this->provider['transfers'][] = $this->transfer('tr_two', 27040);
        } elseif ($change === 'orphan_transfer') {
            $this->provider['transfers'][] = $this->transfer('tr_orphan', 27040);
        } elseif ($change === 'refund_pending') {
            $this->provider['refunds'][0]['status'] = 'pending';
        } elseif ($change === 'fee_changed') {
            $this->provider['invoice_charge']['balance_transaction']['fee'] = 1098;
        } elseif ($change === 'test_mode') {
            $this->provider['livemode'] = false;
        } elseif ($change === 'wrong_destination') {
            $this->provider['recipient']['id'] = 'acct_other';
        }
        try {
            $this->pay();
            $this->fail('Expected preflight rejection.');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->sends);
            $this->assertDatabaseCount('care_booking_corrections', 0);
        }
    }

    public static function preflightChanges(): array
    {
        return array_map(fn ($value) => [$value], ['unknown_transfer', 'duplicate_transfers', 'orphan_transfer', 'refund_pending', 'fee_changed', 'test_mode', 'wrong_destination']);
    }

    public function test_transfer_created_between_preview_and_row_lock_stops_dispatch(): void
    {
        $preview = $this->service()->preview($this->admin);
        $this->raceTransfer = true;
        try {
            $this->service()->apply($this->admin, $preview['expected_state']);
            $this->fail('Expected racing transfer rejection.');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->sends);
            $this->assertDatabaseCount('care_booking_corrections', 0);
        }
    }

    public function test_insufficient_balance_and_changed_shift_do_not_reserve_or_pay(): void
    {
        $preview = $this->service()->preview($this->admin);
        $this->provider['available_usd_cents'] = 27039;
        try {
            $this->service()->apply($this->admin, $preview['expected_state']);
            $this->fail('Expected balance rejection.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('balance', $error->getMessage());
        }
        $this->provider['available_usd_cents'] = 45189;
        CareBooking::find(477)->update(['worked_minutes' => 840]);
        try {
            $this->service()->apply($this->admin, $preview['expected_state']);
            $this->fail('Expected stale preview rejection.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('changed after preview', $error->getMessage());
        }
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
    }

    public function test_routine_fee_timestamps_do_not_invalidate_preview(): void
    {
        $preview = $this->service()->preview($this->admin);
        Operation::query()->update(['processed_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);
        $this->service()->apply($this->admin, $preview['expected_state']);
        $this->assertSame(1, $this->sends);
    }

    public function test_late_payment_jobs_do_not_recalculate_or_reverse_manual_pay(): void
    {
        $this->pay();
        $payment = CareBookingPayment::find(285);
        app(BookingPaymentV2Service::class)->finalizeFeesAndTransfers($payment);
        app(BookingPaymentV2Service::class)->recordSucceededPaymentIntent($payment, ['id' => 'pi_late', 'status' => 'succeeded']);
        app(BookingPaymentV2Service::class)->handleChargeRefund(['id' => array_key_first(KeriMondayPayout::REFUNDED_CHARGES), 'refunds' => ['data' => []]]);
        $this->assertSame(27040, (int) $payment->fresh()->caregiver_amount_cents);
        $this->assertSame('paid', CaregiverPayoutItem::where('care_booking_id', 477)->value('status'));
        $this->assertSame(1, $this->sends);
    }

    public function test_all_automatic_transfer_paths_and_manual_transfer_reversal_are_blocked(): void
    {
        $this->pay();
        $stripe = app(StripeClient::class);
        $metadata = ['care_booking_id' => '477'];
        $calls = [
            fn () => $stripe->createTransfer('acct_other', 1, 'usd', $metadata),
            fn () => $stripe->createTransferForCharge('acct_other', 'ch_a', 'group', 1, 'usd', $metadata),
            fn () => $stripe->createShiftTransfer('acct_other', 1, 'usd', null, 'LOLO_'.KeriMondayPayout::REFERENCE, [], 'key'),
            fn () => $stripe->createPrepaidTransferForCharge('acct_other', 'ch_a', 1, 'usd', $metadata + ['care_hour_domain' => 'transfer'], 'key'),
            fn () => $stripe->createTransferReversal('tr_keri', 1),
            fn () => app(PrepaidBookingSettlementService::class)->settle(CareBooking::find(477)),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected automatic settlement guard.');
            } catch (PaymentException $error) {
                $this->assertStringContainsString('manual receipt', $error->userMessage);
            }
        }
        $this->assertSame(1, $this->sends);
    }

    public function test_command_defaults_to_preview_and_reconcile_cannot_create_a_payment(): void
    {
        $this->artisan('payments:pay-keri-monday')->assertSuccessful();
        $this->artisan('payments:pay-keri-monday --reconcile')->assertFailed();
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
    }

    public function test_non_admin_cannot_pay(): void
    {
        $this->expectException(RuntimeException::class);
        $this->service()->apply(User::find(347), 'unused');
    }

    public function test_gateway_sends_only_the_approved_platform_transfer_with_a_fixed_key(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only']);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/transfers', $url);
            $this->assertSame(27040, $params['amount']);
            $this->assertSame(KeriMondayPayout::DESTINATION, $params['destination']);
            $this->assertSame('usd', $params['currency']);
            $this->assertArrayNotHasKey('source_transaction', $params);
            $this->assertSame(KeriMondayPayout::RECEIPT, $params['metadata']['manual_payout_receipt']);
            $this->assertStringContainsString('lolo:manual-payout:'.KeriMondayPayout::RECEIPT, implode(' ', $headers));

            return [json_encode($this->transfer('tr_http', 27040) + ['object' => 'transfer']), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $this->assertSame('tr_http', (new KeriMondayPayoutGateway)->send()['id']);
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    public function test_gateway_uses_read_only_requests_and_correct_v2_include_encoding(): void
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
                $data = ['id' => KeriMondayPayout::PLATFORM, 'object' => 'account'];
            } elseif ($path === '/v1/balance') {
                $data = ['object' => 'balance', 'livemode' => true, 'available' => [['currency' => 'usd', 'amount' => 45189]]];
            } elseif ($path === '/v1/transfers') {
                $data = ['object' => 'list', 'data' => $this->provider['transfers'], 'has_more' => false];
            } elseif ($path === '/v1/refunds') {
                $data = ['object' => 'list', 'data' => array_values(array_filter($this->provider['refunds'], fn ($r) => $r['charge'] === $params['charge'])), 'has_more' => false];
            } elseif (str_starts_with($path, '/v1/invoices/')) {
                $data = $this->provider['invoice'] + ['object' => 'invoice'];
            } else {
                $data = collect(array_merge($this->provider['charges'], [$this->provider['invoice_charge']]))->firstWhere('id', basename($path));
                $this->assertNotNull($data);
                $data += ['object' => 'charge'];
            }

            return [json_encode($data), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $result = (new KeriMondayPayoutGateway)->inspect();
            $this->assertCount(2, $result['refunds']);
            $this->assertCount(2, $result['transfers']);
            $this->assertSame(45189, $result['available_usd_cents']);
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    private function pay(): array
    {
        return $this->service()->apply($this->admin, $this->service()->preview($this->admin)['expected_state']);
    }

    private function service(): KeriMondayPayout
    {
        return app(KeriMondayPayout::class);
    }

    private function transfer(string $id, int $amount, bool $manual = true): array
    {
        return ['id' => $id, 'amount' => $amount, 'amount_reversed' => 0, 'currency' => 'usd', 'livemode' => true,
            'destination' => KeriMondayPayout::DESTINATION, 'reversed' => false, 'source_transaction' => null,
            'metadata' => $manual ? ['manual_payout_receipt' => KeriMondayPayout::RECEIPT, 'care_booking_id' => '477'] : []];
    }

    private function charge(string $id, int $amount, int $refunded, int $fee): array
    {
        return ['id' => $id, 'amount' => $amount, 'amount_refunded' => $refunded, 'customer' => KeriMondayPayout::CUSTOMER,
            'currency' => 'usd', 'livemode' => true, 'paid' => true, 'captured' => true, 'disputed' => false, 'balance_transaction' => ['fee' => $fee]];
    }
}
