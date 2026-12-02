<?php

namespace Tests\Feature\CareHours;

use App\Models\CareBooking;
use App\Models\CareBookingCorrection;
use App\Models\CaregiverPayout;
use App\Models\CaregiverPayoutItem;
use App\Models\CaregiverProfile;
use App\Models\CareHourAccount;
use App\Models\CareHourBookingFunding;
use App\Models\CareHourPaymentOperation;
use App\Models\CareHourSettlement;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\FamilyAccount;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\CareHours\CareHourWebhookService;
use App\Services\CareHours\PrepaidBookingSettlementService;
use App\Services\CareHours\PrepaidTransferPlanner;
use App\Services\CareHours\TanyaPayoutGateway;
use App\Services\CareHours\TanyaPayoutReconciliation;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class TanyaPayoutReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $history;

    private array $batch;

    private int $sends = 0;

    private bool $loseResponse = false;

    private bool $createTransfer = true;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->setDate(2026, 12, 2));
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin']);
        User::factory()->create(['id' => 414, 'role' => 'caregiver']);
        User::factory()->create(['id' => 665, 'role' => 'family']);
        FamilyAccount::forceCreate(['id' => 83, 'owner_user_id' => 665, 'status' => 'active']);
        CaregiverProfile::forceCreate(['id' => 371, 'user_id' => 414, 'stripe_connect_account_id' => TanyaPayoutReconciliation::DESTINATION]);
        CareHourAccount::forceCreate(['id' => 2, 'family_account_id' => 83, 'display_name' => 'Sonya', 'currency' => 'usd', 'active' => true]);
        foreach (TanyaPayoutReconciliation::BOOKINGS as $i => $id) {
            $start = now()->setDate(2026, 11, 26 + $i)->setTime($i === 0 ? 17 : 12, 0);
            $minutes = $i === 0 ? 120 : 180;
            $request = CareRequest::forceCreate(['id' => [420, 428, 429, 430][$i], 'family_user_id' => 665, 'family_account_id' => 83,
                'title' => 'Care', 'status' => 'filled', 'request_type' => 'one_time', 'address_line1' => '123 Test', 'city' => 'Raleigh',
                'state' => 'NC', 'zip' => '27601', 'requested_start_at' => $start, 'requested_end_at' => $start->copy()->addMinutes($minutes)]);
            $application = CareRequestApplication::create(['care_request_id' => $request->id, 'caregiver_user_id' => 414, 'status' => 'hired', 'proposed_rate' => 27]);
            CareBooking::forceCreate(['id' => $id, 'care_request_id' => $request->id, 'care_request_application_id' => $application->id,
                'family_user_id' => 665, 'family_account_id' => 83, 'caregiver_user_id' => 414, 'status' => $i === 3 ? 'disputed' : 'completed',
                'dispute_status' => $i === 3 ? 'open' : 'none', 'dispute_reason' => $i === 3 ? 'Missing pay' : null,
                'scheduled_start_at' => $start, 'scheduled_end_at' => $start->copy()->addMinutes($minutes),
                'started_at' => $start, 'completed_at' => $start->copy()->addMinutes([129, 181, 180, 180][$i]),
                'worked_minutes' => [129, 181, 180, 180][$i], 'expected_minutes' => $minutes, 'caregiver_gross_rate_cents' => 2700]);
            CareHourBookingFunding::forceCreate(['id' => $i + 1, 'care_booking_id' => $id, 'care_hour_account_id' => 2,
                'selected_by_user_id' => 665, 'status' => 'ready', 'planned_minutes' => $minutes, 'committed_at' => $start]);
            CareHourSettlement::forceCreate(['id' => $i + 1, 'care_booking_id' => $id, 'care_hour_booking_funding_id' => $i + 1,
                'status' => ['partially_settled', 'payout_pending', 'payout_pending', 'funding_on_hold'][$i], 'revision' => 1,
                'worked_minutes' => [129, 181, 180, 180][$i], 'prepaid_minutes' => $minutes, 'card_minutes' => [9, 1, 0, 0][$i],
                'amount_due_cents' => [465, 52, 0, 0][$i], 'caregiver_gross_cents' => [5805, 8145, 8100, 8100][$i],
                'caregiver_net_cents' => [5805, 8145, 8100, 8100][$i], 'paid_cents' => $i === 0 ? 5400 : 0,
                'payable_cents' => [5400, 8100, 8100, null][$i], 'package_fee_cents' => 0, 'card_fee_cents' => 0]);
            CareHourPaymentOperation::forceCreate(['id' => $i + 1, 'public_id' => (string) Str::uuid(), 'operation_key' => 'original-'.$i,
                'care_hour_booking_funding_id' => $i + 1, 'care_hour_settlement_id' => $i + 1, 'kind' => 'transfer',
                'status' => $i === 0 ? 'succeeded' : 'unknown', 'amount_cents' => $i === 0 ? 5400 : 8100, 'currency' => 'usd',
                'destination_account_id' => TanyaPayoutReconciliation::DESTINATION, 'livemode' => true,
                'stripe_transfer_id' => $i === 0 ? array_keys(TanyaPayoutReconciliation::ORIGINAL)[1] : null]);
        }
        SupportTicket::forceCreate(['id' => 111, 'opener_user_id' => 414, 'care_booking_id' => 405, 'care_request_id' => 430,
            'family_account_id' => 83, 'category' => 'dispute', 'status' => 'in_progress', 'subject' => 'Missing pay', 'description' => 'Remaining 189']);
        $this->batch = $this->transfer('tr_batch', 18900, ['tanya_reconciliation_id' => TanyaPayoutReconciliation::BATCH]);
        $this->history = ['platform' => TanyaPayoutReconciliation::PLATFORM, 'livemode' => true, 'available_usd_cents' => 111082,
            'recipient' => ['id' => TanyaPayoutReconciliation::DESTINATION, 'livemode' => true, 'closed' => false,
                'metadata' => ['user_id' => '414', 'caregiver_profile_id' => '371'],
                'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['status' => 'active']]]]]],
            'transfers' => [$this->transfer(array_keys(TanyaPayoutReconciliation::ORIGINAL)[0], 8100),
                $this->transfer(array_keys(TanyaPayoutReconciliation::ORIGINAL)[1], 5400)]];
        $gateway = Mockery::mock(TanyaPayoutGateway::class);
        $gateway->shouldReceive('inspect')->andReturnUsing(fn () => $this->history);
        $gateway->shouldReceive('send')->andReturnUsing(function () {
            $this->sends++;
            if ($this->createTransfer) {
                $this->history['transfers'][] = $this->batch;
            }
            if ($this->loseResponse) {
                throw new RuntimeException('Simulated lost response');
            }

            return $this->batch;
        });
        $this->app->instance(TanyaPayoutGateway::class, $gateway);
        Notification::fake(); // Exclude fixture-creation notices from the reconciliation assertion.
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        ApiRequestor::resetTelemetry();
        parent::tearDown();
    }

    public function test_preview_does_not_change_records_or_send_money(): void
    {
        $service = app(TanyaPayoutReconciliation::class);
        $before = $service->preview($this->admin)['expected_state'];
        $this->artisan('care-hours:pay-tanya-189')->assertSuccessful();
        $this->assertSame($before, $service->preview($this->admin)['expected_state']);
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->assertDatabaseCount('care_booking_events', 0);
    }

    public function test_exact_payment_reconciles_every_visit_and_resists_reruns_scheduler_and_webhooks(): void
    {
        $this->apply();
        $this->assertSame(1, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 4);
        $this->assertSame(32400, CareHourSettlement::sum('paid_cents'));
        $this->assertSame([465, 52, 0, 0], CareHourSettlement::orderBy('id')->pluck('amount_due_cents')->all());
        $this->assertSame([129, 181, 180, 180], CareBooking::orderBy('id')->pluck('worked_minutes')->all());
        $this->assertSame(['succeeded', 'cancelled', 'cancelled', 'cancelled'], CareHourPaymentOperation::orderBy('id')->pluck('status')->all());
        $this->assertSame('resolved', SupportTicket::find(111)->status);
        $this->assertSame('Missing pay', CareBooking::find(405)->dispute_reason);
        $this->assertSame('completed', CareBooking::find(405)->status);
        $this->assertDatabaseCount('care_booking_payments', 0);
        $this->assertDatabaseCount('support_ticket_messages', 0);
        $allocations = CareBookingCorrection::orderBy('care_booking_id')->get()->flatMap(fn ($r) => $r->provider_payload['allocations']);
        $this->assertSame(32400, $allocations->sum('amount_cents'));
        $this->assertSame(18900, $allocations->where('transfer_id', 'tr_batch')->sum('amount_cents'));
        $this->assertSame(5400, CareHourPaymentOperation::find(1)->amount_cents);
        $this->assertSame(1, CareHourPaymentOperation::find(1)->care_hour_settlement_id);
        $this->mock(StripeClient::class); // Any ordinary transfer/reversal call is an error.
        foreach (CareHourSettlement::all() as $settlement) {
            app(PrepaidBookingSettlementService::class)->settle($settlement->booking);
            app(PrepaidBookingSettlementService::class)->reconcile($settlement);
            app(PrepaidTransferPlanner::class)->pay($settlement);
        }
        $this->assertTrue(app(CareHourWebhookService::class)->handle('transfer.created', $this->history['transfers'][1], true));
        $this->assertTrue(app(CareHourWebhookService::class)->handle('transfer.created', $this->batch, true));
        $this->travel(30)->days(); // Beyond Stripe's idempotency retention window.
        $this->apply();
        $this->artisan('care-hours:pay-tanya-189', ['--reconcile' => true])->assertSuccessful();
        $this->assertSame(1, $this->sends);
        $this->assertSame(32400, CareHourSettlement::sum('paid_cents'));
        $this->assertSame('324.00', number_format(CaregiverPayoutItem::sum('amount'), 2));
        Notification::assertNothingSent();
    }

    public function test_lost_response_can_be_reconciled_without_resending(): void
    {
        $this->loseResponse = true;
        try {
            $this->apply();
            $this->fail('Expected uncertain result');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('--reconcile', $error->getMessage());
        }
        $this->travel(30)->days();
        $result = app(TanyaPayoutReconciliation::class)->recover($this->admin);
        $this->assertSame('reconciled', $result['status']);
        $this->assertSame(1, $this->sends);
    }

    public function test_existing_payout_items_are_updated_in_place_and_shared_totals_are_reconciled(): void
    {
        $payout = CaregiverPayout::create(['caregiver_user_id' => 414, 'period_start_on' => '2026-11-26', 'period_end_on' => '2026-11-29',
            'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'usd', 'gross_amount' => 301.5, 'net_amount' => 301.5]);
        foreach (TanyaPayoutReconciliation::BOOKINGS as $i => $id) {
            CaregiverPayoutItem::create(['caregiver_payout_id' => $payout->id, 'caregiver_user_id' => 414, 'care_booking_id' => $id,
                'status' => 'scheduled', 'currency' => 'usd', 'gross_amount' => [58.05, 81.45, 81, 81][$i], 'amount' => [58.05, 81.45, 81, 81][$i],
                'stripe_transfer_ids' => $i === 0 ? [array_keys(TanyaPayoutReconciliation::ORIGINAL)[1]] : [], 'included_at' => now()]);
        }
        $ids = CaregiverPayoutItem::pluck('id')->all();
        $this->apply();
        $this->assertDatabaseCount('caregiver_payouts', 1);
        $this->assertSame($ids, CaregiverPayoutItem::pluck('id')->all());
        $this->assertSame('324.00', $payout->fresh()->net_amount);
        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(1, $this->sends);
    }

    public function test_missing_provider_result_keeps_permanent_hold_and_never_resends(): void
    {
        $this->loseResponse = true;
        $this->createTransfer = false;
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->apply();
                $this->fail('Expected hold');
            } catch (RuntimeException) {
            }
            $this->travel(30)->days();
        }
        $this->assertSame(1, $this->sends);
        $this->assertTrue(TanyaPayoutReconciliation::guarded(403));
        $this->assertSame('manual_submitted', CareBookingCorrection::first()->status);
        $this->assertSame('in_progress', SupportTicket::find(111)->status);
        $this->mock(StripeClient::class);
        app(PrepaidTransferPlanner::class)->pay(CareHourSettlement::find(2));
    }

    public static function unsafeChanges(): array
    {
        return array_map(fn ($value) => [$value], ['extra_transfer', 'wrong_recipient', 'test_mode', 'reversed', 'balance', 'visit', 'operation', 'extra_shortfall']);
    }

    #[DataProvider('unsafeChanges')]
    public function test_drift_prevents_payment_and_reservation(string $change): void
    {
        $service = app(TanyaPayoutReconciliation::class);
        $fingerprint = $service->preview($this->admin)['expected_state'];
        match ($change) {
            'extra_transfer' => $this->history['transfers'][] = $this->transfer('tr_unexpected', 18900),
            'wrong_recipient' => $this->history['recipient']['metadata']['user_id'] = '999',
            'test_mode' => $this->history['livemode'] = false,
            'reversed' => $this->history['transfers'][0]['amount_reversed'] = 1,
            'balance' => $this->history['available_usd_cents'] = 18899,
            'visit' => CareBooking::find(403)->update(['worked_minutes' => 240]),
            'operation' => CareHourPaymentOperation::find(2)->update(['status' => 'requested']),
            'extra_shortfall' => CareHourPaymentOperation::create(['public_id' => (string) Str::uuid(), 'operation_key' => 'extra',
                'care_hour_booking_funding_id' => 1, 'kind' => 'shortfall', 'status' => 'captured', 'amount_cents' => 465]),
        };
        try {
            $service->apply($this->admin, $fingerprint);
            $this->fail('Expected rejection');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
    }

    public function test_recovery_refuses_to_overwrite_a_changed_visit_after_money_was_sent(): void
    {
        $this->loseResponse = true;
        try {
            $this->apply();
        } catch (RuntimeException) {
        }
        CareBooking::find(403)->update(['worked_minutes' => 200]);
        try {
            app(TanyaPayoutReconciliation::class)->recover($this->admin);
            $this->fail('Expected checkpoint failure');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('changed after reservation', $error->getMessage());
        }
        $this->assertSame(1, $this->sends);
        $this->assertSame(5400, CareHourSettlement::sum('paid_cents'));
    }

    public function test_reversal_webhook_flags_attention_without_releasing_automatic_payments(): void
    {
        $this->apply();
        $event = array_replace($this->batch, ['amount_reversed' => 18900, 'reversed' => true]);
        app(CareHourWebhookService::class)->handle('transfer.reversed', $event, true);
        $this->assertSame(4, CareBookingCorrection::where('status', 'manual_attention')->count());
        $this->assertSame(4, CareHourSettlement::where('status', 'funding_on_hold')->count());
        $this->mock(StripeClient::class);
        app(PrepaidTransferPlanner::class)->pay(CareHourSettlement::find(2));
        $this->assertSame(1, $this->sends);
    }

    public function test_gateway_uses_live_platform_scope_exact_cents_and_stable_idempotency(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_for_http_test_only']);
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/transfers', $url);
            $this->assertSame(18900, $params['amount']);
            $this->assertSame(TanyaPayoutReconciliation::DESTINATION, $params['destination']);
            $this->assertSame('usd', $params['currency']);
            $this->assertArrayNotHasKey('source_transaction', $params);
            $this->assertContains('Idempotency-Key: lolo:tanya:'.TanyaPayoutReconciliation::BATCH, $headers);

            return [json_encode($this->batch + ['object' => 'transfer']), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $this->assertSame('tr_batch', (new TanyaPayoutGateway)->send()['id']);
    }

    public function test_gateway_inspection_checks_current_platform_recipient_balance_and_complete_history(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_for_http_test_only']);
        $paths = [];
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->times(4)->andReturnUsing(function ($method, $url, $headers, $params) use (&$paths) {
            $this->assertSame('get', $method);
            $path = parse_url($url, PHP_URL_PATH);
            $paths[] = $path;
            $result = match ($path) {
                '/v1/account' => ['id' => TanyaPayoutReconciliation::PLATFORM, 'object' => 'account'],
                '/v2/core/accounts/'.TanyaPayoutReconciliation::DESTINATION => $this->history['recipient'] + ['object' => 'v2.core.account'],
                '/v1/balance' => ['object' => 'balance', 'livemode' => true, 'available' => [['currency' => 'usd', 'amount' => 111082]]],
                '/v1/transfers' => ['object' => 'list', 'has_more' => false, 'data' => $this->history['transfers'], 'url' => '/v1/transfers'],
            };
            if (str_starts_with($path, '/v2/')) {
                $this->assertContains('Stripe-Version: 2026-09-30.preview', $headers);
                $this->assertSame('include=defaults&include=configuration.recipient', parse_url($url, PHP_URL_QUERY));
            }
            if ($path === '/v1/transfers') {
                $this->assertSame(TanyaPayoutReconciliation::DESTINATION, $params['destination']);
            }

            return [json_encode($result), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $result = (new TanyaPayoutGateway)->inspect();
        $this->assertSame(111082, $result['available_usd_cents']);
        $this->assertCount(2, $result['transfers']);
        $this->assertCount(4, array_unique($paths));
    }

    public function test_console_apply_requires_typed_confirmation_and_runs_the_payment_once(): void
    {
        $question = 'Type PAY 189 to authorize exactly $189 and the displayed ledger allocation';
        $this->artisan('care-hours:pay-tanya-189', ['--apply' => true])->expectsQuestion($question, 'no')->assertFailed();
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->artisan('care-hours:pay-tanya-189', ['--apply' => true])->expectsQuestion($question, 'PAY 189')->assertSuccessful();
        $this->assertSame(1, $this->sends);
    }

    public function test_failed_provider_preview_reports_safe_diagnostics_without_sending_or_directing_recovery(): void
    {
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_for_http_test_only']);
        $this->app->instance(TanyaPayoutGateway::class, new TanyaPayoutGateway);
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && str_ends_with($url, '/v1/account'))
            ->andReturn([json_encode(['id' => TanyaPayoutReconciliation::PLATFORM, 'object' => 'account']), 200, []]);
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && str_contains($url, '/v2/core/accounts/'))
            ->andReturn([json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'invalid_fields',
                'message' => 'Sensitive provider response must not be printed: sk_live_mock_for_http_test_only']]),
                400, ['Request-Id' => 'req_safe_diagnostic']]);
        ApiRequestor::setHttpClient($http);

        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('care-hours:pay-tanya-189', ['--apply' => true]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        foreach (['Preview failed. This run made no payment attempt or reconciliation changes.',
            '"http_status": 400', '"stripe_code": "invalid_fields"', '"request_id": "req_safe_diagnostic"'] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }
        foreach (['Sensitive provider response', 'sk_live_mock_for_http_test_only', '--reconcile'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $output);
        }
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount('care_booking_corrections', 0);
    }

    public function test_manual_transfer_records_all_visits_once_without_sending_money(): void
    {
        $recorder = $this->manualRecorder();
        $before = CareHourSettlement::orderBy('id')->get()->toArray();
        $this->assertSame('verified_ready_to_record', $recorder->run()['status']);
        $this->assertSame($before, CareHourSettlement::orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->assertDatabaseCount('caregiver_payout_items', 0);
        // The scheduled reconciliation changes timestamps even when the money has not changed.
        $this->travel(11)->minutes();
        CareHourSettlement::query()->update(['updated_at' => now()]);
        $this->history['available_usd_cents'] = 0; // Already paid: platform liquidity is irrelevant.
        $originalOperation = CareHourPaymentOperation::find(1)->toArray();
        $result = $recorder->run(true);
        $this->assertSame('reconciled', $result['status']);
        $this->assertSame(0, $result['money_sent_by_command']);
        $this->assertSame(32400, CareHourSettlement::sum('paid_cents'));
        $this->assertSame([465, 52, 0, 0], CareHourSettlement::orderBy('id')->pluck('amount_due_cents')->all());
        $this->assertSame([129, 181, 180, 180], CareBooking::orderBy('id')->pluck('worked_minutes')->all());
        $this->assertSame($originalOperation, CareHourPaymentOperation::find(1)->toArray());
        $this->assertSame(['succeeded', 'cancelled', 'cancelled', 'cancelled'], CareHourPaymentOperation::orderBy('id')->pluck('status')->all());
        $this->assertSame('resolved', SupportTicket::find(111)->status);
        $this->assertSame('resolved', CareBooking::find(405)->dispute_status);
        $this->assertSame('Missing pay', CareBooking::find(405)->dispute_reason);
        $receipts = CareBookingCorrection::orderBy('care_booking_id')->get();
        $allocations = $receipts->flatMap(fn ($r) => $r->provider_payload['allocations']);
        $this->assertSame(32400, $allocations->sum('amount_cents'));
        $this->assertSame(18900, $allocations->where('transfer_id', \TanyaManualTransferRecord::TRANSFER)->sum('amount_cents'));
        $this->assertSame(45, $receipts[1]->preview['friday_extra_minute_cents_not_authorized']);
        $this->mock(StripeClient::class); // Every ordinary payment or reversal call must fail this test.
        foreach (CareHourSettlement::all() as $settlement) {
            app(PrepaidBookingSettlementService::class)->settle($settlement->booking);
            app(PrepaidBookingSettlementService::class)->reconcile($settlement);
            app(PrepaidTransferPlanner::class)->pay($settlement);
        }
        $this->assertTrue(app(CareHourWebhookService::class)->handle('transfer.created', $this->history['transfers'][1], true));
        app(CareHourWebhookService::class)->handle('transfer.created', $this->history['transfers'][2], true);
        $this->travel(30)->days();
        $this->assertSame('already_reconciled', $recorder->run(true)['status']);
        $this->assertDatabaseCount('care_booking_corrections', 4);
        $this->assertDatabaseCount('care_booking_events', 4);
        $this->assertDatabaseCount('caregiver_payout_items', 4);
        $this->assertSame(4, CareHourSettlement::where('status', 'paid')->count());
        $this->assertSame('324.00', number_format(CaregiverPayoutItem::sum('amount'), 2));
        $this->assertDatabaseCount('care_booking_payments', 0);
        $this->assertDatabaseCount('support_ticket_messages', 0);
        $this->assertSame(0, $this->sends);
        Notification::assertNothingSent();
    }

    public function test_manual_recorder_reuses_existing_payout_items_and_shared_batch(): void
    {
        $recorder = $this->manualRecorder();
        $payout = CaregiverPayout::create(['caregiver_user_id' => 414, 'period_start_on' => '2026-11-26', 'period_end_on' => '2026-11-29',
            'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'usd', 'gross_amount' => 301.5, 'net_amount' => 301.5]);
        foreach (TanyaPayoutReconciliation::BOOKINGS as $i => $id) {
            CaregiverPayoutItem::create(['caregiver_payout_id' => $payout->id, 'caregiver_user_id' => 414, 'care_booking_id' => $id,
                'status' => 'scheduled', 'currency' => 'usd', 'gross_amount' => [58.05, 81.45, 81, 81][$i], 'amount' => [58.05, 81.45, 81, 81][$i],
                'stripe_transfer_ids' => $i === 0 ? [array_keys(TanyaPayoutReconciliation::ORIGINAL)[1]] : [], 'included_at' => now()]);
        }
        $ids = CaregiverPayoutItem::pluck('id')->all();
        $recorder->run(true);
        $this->assertDatabaseCount('caregiver_payouts', 1);
        $this->assertSame($ids, CaregiverPayoutItem::pluck('id')->all());
        $this->assertSame('324.00', $payout->fresh()->net_amount);
        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(0, $this->sends);
    }

    public static function unsafeManualChanges(): array
    {
        return array_map(fn ($value) => [$value], ['amount', 'recipient', 'reversed', 'missing', 'extra_transfer', 'visit', 'operation']);
    }

    #[DataProvider('unsafeManualChanges')]
    public function test_manual_recorder_rejects_mismatches_without_any_writes(string $change): void
    {
        $recorder = $this->manualRecorder();
        match ($change) {
            'amount' => $this->history['transfers'][2]['amount'] = 18899,
            'recipient' => $this->history['transfers'][2]['destination'] = 'acct_wrong',
            'reversed' => $this->history['transfers'][2]['amount_reversed'] = 1,
            'missing' => array_pop($this->history['transfers']),
            'extra_transfer' => $this->history['transfers'][] = $this->transfer('tr_unexpected', 18900),
            'visit' => CareBooking::find(403)->update(['worked_minutes' => 240]),
            'operation' => CareHourPaymentOperation::find(2)->update(['status' => 'requested']),
        };
        $before = CareHourSettlement::orderBy('id')->get()->toArray();
        try {
            $recorder->run(true);
            $this->fail('Expected mismatch rejection');
        } catch (RuntimeException) {
        }
        $this->assertSame($before, CareHourSettlement::orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->assertDatabaseCount('care_booking_events', 0);
        $this->assertDatabaseCount('caregiver_payout_items', 0);
        $this->assertSame('in_progress', SupportTicket::find(111)->status);
        $this->assertSame(0, $this->sends);
    }

    public function test_manual_recorder_rolls_back_all_changes_if_a_later_record_fails(): void
    {
        $recorder = $this->manualRecorder();
        $wrongPayout = CaregiverPayout::create(['caregiver_user_id' => 665, 'period_start_on' => '2026-11-29', 'period_end_on' => '2026-11-29',
            'scheduled_for' => now(), 'status' => 'processing', 'currency' => 'usd']);
        CaregiverPayoutItem::create(['caregiver_payout_id' => $wrongPayout->id, 'caregiver_user_id' => 414, 'care_booking_id' => 405,
            'status' => 'scheduled', 'currency' => 'usd', 'gross_amount' => 81, 'amount' => 81, 'stripe_transfer_ids' => []]);
        $before = CareHourSettlement::orderBy('id')->get()->toArray();
        try {
            $recorder->run(true);
            $this->fail('Expected batch ownership rejection');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Payout batch belongs to another caregiver', $error->getMessage());
        }
        $this->assertSame($before, CareHourSettlement::orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('care_booking_corrections', 0);
        $this->assertDatabaseCount('care_booking_events', 0);
        $this->assertDatabaseCount('caregiver_payouts', 1);
        $this->assertDatabaseCount('caregiver_payout_items', 1);
        $this->assertSame(['succeeded', 'unknown', 'unknown', 'unknown'], CareHourPaymentOperation::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, $this->sends);
    }

    private function manualRecorder(): \TanyaManualTransferRecord
    {
        if (! defined('TANYA_RECORD_LIBRARY_ONLY')) {
            define('TANYA_RECORD_LIBRARY_ONLY', true);
        }
        require_once base_path('scripts/operations/record-tanya-manual-payment.php');
        $this->history['transfers'][] = $this->transfer(\TanyaManualTransferRecord::TRANSFER, 18900);

        return new \TanyaManualTransferRecord;
    }

    private function apply(): array
    {
        $service = app(TanyaPayoutReconciliation::class);

        return $service->apply($this->admin, $service->preview($this->admin)['expected_state']);
    }

    private function transfer(string $id, int $amount, array $metadata = []): array
    {
        return ['id' => $id, 'amount' => $amount, 'currency' => 'usd', 'destination' => TanyaPayoutReconciliation::DESTINATION,
            'livemode' => true, 'amount_reversed' => 0, 'reversed' => false, 'source_transaction' => null, 'metadata' => $metadata];
    }
}
