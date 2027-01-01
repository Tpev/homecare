<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingChangeRequest;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CareHourAccount;
use App\Models\CareHourAllocation;
use App\Models\CareHourBookingFunding;
use App\Models\CareHourLot;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\DecemberStripeReview;
use App\Services\Payments\DecemberVisitSettlement as Batch;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class DecemberVisitSettlementTest extends TestCase
{
    use RefreshDatabase;

    private array $holds = [];

    private array $captures = [];

    private array $sent = [];

    private string $scenario = '';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 1)->setTime(16, 0));
        Notification::fake();
        Mail::fake();
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only',
            'services.twilio.bypass' => true, 'care_hours.enabled' => true]);
        $this->fakeStripe();
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'admin']);
        foreach (Batch::VISITS as $id => $v) {
            $this->visit($id, $v);
        }
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        ApiRequestor::resetTelemetry();
        parent::tearDown();
    }

    private function visit(int $id, array $v): void
    {
        $family = ['family_account_id' => $v['account'], 'family_user_id' => $v['family']];
        $pair = $family + ['caregiver_user_id' => $v['caregiver']];
        User::factory()->create(['id' => $v['family'], 'role' => 'family']);
        FamilyAccount::forceCreate(['id' => $v['account'], 'owner_user_id' => $v['family'], 'status' => 'active',
            'stripe_customer_id' => $v['customer'] ?? null]);
        if (! User::find($v['caregiver'])) {
            User::factory()->create(['id' => $v['caregiver'], 'role' => 'caregiver']);
            CaregiverProfile::forceCreate(['user_id' => $v['caregiver'], 'stripe_connect_account_id' => $v['destination'],
                'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true]);
        }
        $r = CareRequest::forceCreate($family + ['title' => 'Visit', 'status' => 'filled', 'request_type' => 'one_time',
            'address_line1' => 'Test', 'city' => 'Test', 'state' => 'NC', 'zip' => '27601', 'staff_managed' => isset($v['plan'])]);
        $a = $r->applications()->create(['caregiver_user_id' => $v['caregiver'], 'status' => 'hired', 'proposed_rate' => 27]);
        if (isset($v['plan'])) {
            CarePlan::forceCreate($pair + ['id' => $v['plan'], 'status' => 'active', 'title' => 'Regular',
                'starts_on' => '2026-12-01', 'schedule_days' => [1], 'schedule_start_time' => '14:00',
                'schedule_end_time' => '17:00', 'hourly_rate' => 30, 'accepted_at' => '2026-12-01']);
        }
        $b = CareBooking::forceCreate($pair + [
            'id' => $id, 'financial_reference' => $v['reference'], 'care_request_id' => $r->id, 'care_request_application_id' => $a->id,
            'care_plan_id' => $v['plan'] ?? null, 'status' => 'completed', 'dispute_status' => 'none',
            'family_terms_accepted_at' => isset($v['plan']) ? null : '2026-11-24', 'pricing_version' => '2026-08-v2',
            'scheduled_start_at' => $id === 597 ? '2026-12-30 13:00:00' : $v['start'],
            'scheduled_end_at' => $id === 597 ? '2026-12-30 14:00:00' : $v['end'],
            'started_at' => $v['start'], 'completed_at' => $v['end'], 'timesheet_submitted_at' => $v['end'],
            'worked_minutes' => $v['minutes'], 'expected_minutes' => $id === 597 ? 60 : $v['minutes'],
            'family_care_rate_cents' => 3000, 'family_processing_fee_rate_cents' => 100,
            'caregiver_gross_rate_cents' => $id === 597 ? 2400 : 2700,
            'caregiver_pay_key' => in_array($id, [555, 597]) ? (string) \Illuminate\Support\Str::uuid() : null,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction',
        ]);
        foreach (['checked_in_by_caregiver' => 'start', 'checked_out_by_caregiver' => 'end'] as $type => $key) {
            $b->events()->create(['actor_role' => 'caregiver', 'event_type' => $type, 'actor_user_id' => $v['caregiver'], 'happened_at' => $v[$key]]);
        }
        if ($id === 597) {
            $this->prepaid($b);

            return;
        }
        $p = CareBookingPayment::forceCreate($pair + [
            'id' => $v['payment'], 'care_booking_id' => $id, 'financial_reference' => $v['reference'],
            'pricing_version' => '2026-08-v2', 'status' => 'cancelled', 'stripe_customer_id' => $v['customer'],
            'stripe_payment_intent_id' => $v['intent'], 'stripe_payment_method_id' => 'pm_old',
            'currency' => 'usd', 'amount_authorized_cents' => $v['hold'],
        ]);
        app(BookingPaymentV2Service::class)->recordAuthorization($p);
    }

    private function prepaid(CareBooking $b): void
    {
        $b->events()->create(['actor_role' => 'admin', 'event_type' => 'staff_rescheduled_visit',
            'actor_user_id' => 1, 'happened_at' => '2026-12-29']);
        CareBookingChangeRequest::forceCreate(['id' => 33, 'care_booking_id' => 597, 'requester_user_id' => 798,
            'type' => 'reschedule', 'status' => 'pending', 'reason' => 'Time', 'proposed_start_at' => '2026-12-30 13:00:00',
            'proposed_end_at' => '2026-12-30 16:00:00']);
        CareHourAccount::forceCreate(['id' => 7, 'family_account_id' => 106, 'display_name' => 'Test']);
        CareHourLot::forceCreate(['id' => 4, 'care_hour_account_id' => 7, 'total_minutes' => 300,
            'paid_minutes' => 300, 'processing_fee_cents' => 15020, 'issued_at' => '2026-12-23']);
        DB::table('care_hour_manual_credits')->insert(['id' => 4, 'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'family_account_id' => 106, 'care_hour_lot_id' => 4, 'actor_user_id' => 1, 'minutes' => 300,
            'amount_cents' => 15500, 'reference' => strtolower(DecemberStripeReview::PACKAGE), 'reason' => 'Invoice']);
        CareHourBookingFunding::forceCreate(['id' => 48, 'care_booking_id' => 597, 'care_hour_account_id' => 7,
            'selected_by_user_id' => 798, 'status' => 'ready', 'planned_minutes' => 60, 'reserved_minutes' => 60,
            'currency' => 'usd', 'committed_at' => '2026-12-24']);
        CareHourAllocation::create(['care_hour_account_id' => 7, 'care_hour_lot_id' => 4, 'care_booking_id' => 597,
            'start_minute' => 0, 'minutes' => 60, 'status' => 'reserved']);
    }

    private function fakeStripe(): void
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->andReturnUsing(function ($method, $url, $headers, $params) {
            $this->assertSame('get', $method);
            $path = parse_url($url, PHP_URL_PATH);
            $list = ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => $path];
            if ($path === '/v1/account') {
                $data = ['object' => 'account', 'id' => 'acct_1TdVro6ewFB76RHF'];
            } elseif (str_starts_with($path, '/v1/accounts/')) {
                $data = ['object' => 'account', 'id' => basename($path), 'payouts_enabled' => true, 'capabilities' => ['transfers' => 'active']];
            } elseif ($path === '/v1/transfers') {
                $data = $list;
                if ($this->scenario === 'transfer') {
                    $data['data'][] = ['object' => 'transfer', 'id' => 'tr_old', 'metadata' => ['care_booking_id' => '399']];
                }
            } elseif ($path === '/v1/payment_intents') {
                $data = $list;
                foreach (Batch::VISITS as $id => $v) {
                    if ($id !== 597 && ($params['customer'] ?? null) === $v['customer']) {
                        $data['data'][] = ['object' => 'payment_intent', 'id' => $v['intent'], 'livemode' => true];
                    }
                }
                if ($this->scenario === 'charge') {
                    $data['data'][] = ['object' => 'payment_intent', 'id' => 'pi_also', 'metadata' => ['care_booking_id' => '399']];
                }
            } elseif ($path === '/v1/charges') {
                $data = $list;
                if ($this->scenario === 'legacy') {
                    $data['data'][] = ['object' => 'charge', 'id' => 'ch_old', 'captured' => true];
                }
            } elseif ($path === '/v1/charges/'.DecemberStripeReview::PACKAGE) {
                $data = ['object' => 'charge', 'id' => DecemberStripeReview::PACKAGE, 'payment_intent' => 'pi_3Uq0P06ewFB76RHF0ISLs1T5',
                    'livemode' => true, 'paid' => true, 'captured' => true, 'currency' => 'usd', 'amount' => 15500,
                    'amount_captured' => 15500, 'amount_refunded' => 0, 'disputed' => false,
                    'balance_transaction' => ['currency' => 'usd', 'fee' => $this->scenario === 'fee' ? 100 : 480, 'net' => 15020]];
            } elseif ($path === '/v1/balance') {
                $data = ['object' => 'balance', 'livemode' => true, 'available' => [['currency' => 'usd', 'amount' => 3000]]];
            } else {
                throw new \LogicException('Unexpected Stripe call '.$path);
            }

            return [json_encode($data, JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $stripe = Mockery::mock(StripeClient::class)->makePartial();
        $stripe->shouldReceive('defaultPaymentMethodForCustomer')->andReturnUsing(fn () => ['id' => $this->scenario === 'card' ? 'pm_changed' : 'pm_old']);
        $stripe->shouldReceive('retrieveVisitHoldForReview')->andReturnUsing(function ($intent) {
            foreach (Batch::VISITS as $id => $v) {
                if ($id !== 597 && $intent === $v['intent']) {
                    return ['id' => $intent, 'status' => 'canceled', 'amount' => $v['hold'], 'customer_id' => $v['customer'],
                        'currency' => 'usd', 'payment_method_id' => 'pm_old', 'capture_method' => 'manual',
                        'care_booking_id' => $id, 'amount_received' => 0, 'amount_capturable' => 0,
                        'cancellation_reason' => $this->scenario === 'expiry' ? 'automatic' : 'expired'];
                }
            }
            throw new \LogicException;
        });
        $stripe->shouldReceive('createManualAuthorization')->andReturnUsing(function ($b, $customer, $method, $amount, $currency, $key) {
            $v = Batch::VISITS[$b->id];
            $this->assertSame([$v['customer'], 'pm_old', $v['charge'], 'usd'], [$customer, $method, $amount, $currency]);
            $this->assertStringStartsWith('booking-renew-', $key);
            $this->holds[] = $b->id;

            return ['payment_intent_id' => 'pi_new_'.$b->id, 'amount' => $amount,
                'status' => $this->scenario === 'action' ? 'requires_action' : 'requires_capture'];
        });
        $stripe->shouldReceive('retrievePaymentIntent')->andReturnUsing(function ($intent) {
            $id = (int) substr($intent, 7);
            $v = Batch::VISITS[$id];

            return ['id' => $intent, 'amount' => $v['charge'], 'care_booking_id' => $id, 'currency' => 'usd',
                'status' => 'requires_capture', 'customer_id' => $v['customer'], 'capture_method' => 'manual',
                'payment_method_id' => 'pm_old', 'amount_received' => 0, 'amount_capturable' => $v['charge']];
        });
        $stripe->shouldReceive('capturePaymentIntent')->andReturnUsing(function ($intent, $amount) {
            $id = (int) substr($intent, 7);
            $this->assertSame($intent, CareBooking::findOrFail($id)->payment->stripe_payment_intent_id);
            $this->captures[] = $amount;
            if ($this->scenario === 'lost') {
                throw new PaymentException('Lost capture response');
            }

            return ['id' => $intent, 'status' => 'succeeded', 'amount_received' => $amount,
                'latest_charge_id' => 'ch_'.$id, 'balance_transaction_id' => 'txn_'.$id,
                'processing_fee_cents' => 100, 'fee_finalized' => true];
        });
        $stripe->shouldReceive('findBookingShiftTransfers')->andReturn([]);
        $stripe->shouldReceive('findShiftTransfer')->andReturnNull();
        $stripe->shouldReceive('createShiftTransfer', 'createTransfer')->andReturnUsing(
            fn ($dest, $amount) => $this->send($dest, $amount)
        );
        $stripe->shouldReceive('createTransferForCharge')->andReturnUsing(
            fn ($dest, $source, $group, $amount) => $this->send($dest, $amount)
        );
        $stripe->shouldNotReceive('createAndConfirmCharge', 'createManualAuthorizationIntent', 'cancelPaymentIntent');
        $this->app->instance(StripeClient::class, $stripe);
    }

    private function send(string $destination, int $amount): array
    {
        $this->sent[] = $amount;
        if ($this->scenario === 'failed-transfer') {
            throw new PaymentException('Transfer failed');
        }

        return ['id' => 'tr_'.$amount, 'destination' => $destination, 'amount' => $amount, 'currency' => 'usd', 'source_transaction' => 'ch_555'];
    }

    public function test_all_four_settle_once_and_only_after_review(): void
    {
        $batch = app(Batch::class);
        foreach (array_keys(Batch::VISITS) as $id) {
            $this->assertSame('ready', $batch->preview($id)['status']);
        }
        $this->artisan('payments:settle-december-four')->expectsOutputToContain('$396.29')->assertSuccessful();
        $this->assertSame([], $this->holds);
        $this->assertSame(15020, CareHourLot::find(4)->processing_fee_cents);
        $this->assertDatabaseCount('caregiver_payout_items', 0);
        foreach (array_keys(Batch::VISITS) as $id) {
            $result = $batch->apply($id, $this->admin);
            $this->assertSame('paid', $result['status'], json_encode($result));
        }
        $this->artisan('payments:settle-december-four --apply')->assertSuccessful();
        $this->assertSame([399, 555, 518], $this->holds);
        $this->assertSame([24852, 10695, 4082], $this->captures);
        $this->assertSame([21545, 9215, 3455, 1613], $this->sent);
        $this->assertSame(4, CareBooking::whereNotNull('family_confirmed_at')->count());
        $this->assertDatabaseCount('caregiver_payout_items', 4);
        $this->assertSame(480, CareHourLot::find(4)->processing_fee_cents);
        $this->assertSame(258, CareHourAccount::find(7)->balance()['available_minutes']);
        $this->assertDatabaseHas('care_hour_settlements', ['care_booking_id' => 597, 'paid_cents' => 1613, 'card_minutes' => 0, 'prepaid_minutes' => 42]);
        $this->assertSame('rejected', CareBookingChangeRequest::find(33)->status);
    }

    public function test_command_only_processes_ready_rows_after_exact_confirmation(): void
    {
        CareBooking::find(518)->update(['worked_minutes' => 80]);
        $this->artisan('payments:settle-december-four --apply')
            ->expectsQuestion('Type SETTLE 399,555,597 to confirm', 'SETTLE 399,555,518,597')->assertFailed();
        $this->assertSame([], $this->holds);
        $this->artisan('payments:settle-december-four --apply')
            ->expectsQuestion('Type SETTLE 399,555,597 to confirm', 'SETTLE 399,555,597')->assertFailed();
        $this->assertSame([24852, 10695], $this->captures);
        $this->assertSame([21545, 9215, 1613], $this->sent);
        $this->assertNull(CareBooking::find(518)->family_confirmed_at);
        $this->assertSame(1, CareBooking::find(555)->family_confirmed_by_user_id);
        $this->assertNull(CareBooking::find(555)->family_terms_accepted_at);
    }

    public function test_existing_stripe_activity_changed_card_wrong_fee_or_unverified_expiry_blocks_before_claim(): void
    {
        foreach (['charge', 'legacy', 'transfer', 'card', 'expiry', 'fee'] as $scenario) {
            $this->scenario = $scenario;
            try {
                app(Batch::class)->apply($scenario === 'fee' ? 597 : 399, $this->admin);
                $this->fail('Should block '.$scenario);
            } catch (\RuntimeException $e) {
                $this->assertSame(\RuntimeException::class, $e::class);
            }
        }
        $this->assertSame([], $this->holds);
        $this->assertSame([], $this->sent);
        $this->assertSame(15020, CareHourLot::find(4)->processing_fee_cents);
        $this->assertDatabaseMissing('care_booking_events', ['event_type' => 'december_2026_settlement_claimed']);
    }

    public function test_lost_capture_and_bank_action_are_never_retried_or_approved(): void
    {
        $service = app(Batch::class);
        foreach ([399 => 'lost', 518 => 'action'] as $id => $scenario) {
            $this->scenario = $scenario;
            try {
                $service->apply($id, $this->admin);
                $this->fail('Should stop after '.$scenario);
            } catch (PaymentException|\RuntimeException $e) {
                $this->assertStringContainsString($id === 399 ? 'Lost capture' : 'family action', $e->getMessage());
            }
            $this->assertNull(CareBooking::find($id)->family_confirmed_at);
            $this->assertSame('review_required', $service->preview($id)['status']);
            try {
                $service->apply($id, $this->admin);
                $this->fail('Replayed an uncertain send.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Already attempted', $e->getMessage());
            }
        }
        $this->assertSame([399, 518], $this->holds);
        $this->assertSame([24852], $this->captures);
        $this->assertSame([], $this->sent);
    }

    public function test_failed_transfer_preserves_capture_and_never_reports_paid(): void
    {
        $this->scenario = 'failed-transfer';
        $service = app(Batch::class);
        $result = $service->apply(399, $this->admin);
        $this->assertSame('review_required', $result['status']);
        $this->assertSame(24852, $result['captured_cents']);
        $this->assertNull($result['paid_cents']);
        $this->assertSame('review_required', $service->preview(399)['status']);
        $this->assertSame([24852], $this->captures);
    }

    public function test_invoice_only_dispute_changed_prepaid_funding_and_clock_edits_prevent_all_sends(): void
    {
        config(['services.stripe.manual_invoice_only_customers' => [Batch::VISITS[399]['customer']]]);
        CareBooking::find(555)->update(['dispute_status' => 'open']);
        CareBooking::find(518)->events()->where('event_type', 'checked_in_by_caregiver')->update(['happened_at' => now()]);
        CareHourBookingFunding::find(48)->update(['reserved_minutes' => 41]);
        $this->artisan('payments:settle-december-four --apply')->expectsOutputToContain('Invoice-only')
            ->expectsOutputToContain('clock history changed')->assertFailed();
        $this->assertSame([], $this->captures);
        $this->assertSame([], $this->holds);
        $this->assertSame([], $this->sent);
        $this->assertSame('pending', CareBookingChangeRequest::find(33)->status);
    }
}
