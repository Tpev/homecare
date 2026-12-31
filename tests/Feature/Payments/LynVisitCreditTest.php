<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Livewire\Family\ManageCareRequest;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareRequest;
use App\Models\CaregiverProfile;
use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\LynVisitCredit as Credit;
use App\Services\Payments\PaymentRecoveryService;
use App\Services\Payments\StripeClient;
use App\Support\MarketplacePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class LynVisitCreditTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'care-hours:lyn-dec30-credit --admin=1';
    private CareBooking $booking;
    private array $intent;
    private array $transfers = [];
    private int $captures = 0;
    private int $sends = 0;
    private bool $loseCapture = false;
    private bool $loseTransfer = false;
    private int $balance = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_live_mock_only',
            'services.twilio.bypass' => true]);
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(15, 0));
        User::factory()->create(['id' => 1, 'role' => 'admin']);
        $family = User::factory()->create(['id' => 782, 'role' => 'family']);
        User::factory()->create(['id' => 554, 'role' => 'caregiver']);
        FamilyAccount::forceCreate(['id' => 103, 'owner_user_id' => 782, 'status' => 'active', 'stripe_customer_id' => Credit::CUSTOMER]);
        CaregiverProfile::forceCreate(['user_id' => 554, 'platform_hourly_rate' => 24, 'status' => 'active',
            'stripe_connect_account_id' => Credit::DESTINATION, 'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true]);
        $request = CareRequest::forceCreate(['id' => 630, 'family_account_id' => 103, 'family_user_id' => 782, 'created_by_user_id' => 782,
            'title' => 'Completed visit', 'address_line1' => '123 Test Street', 'city' => 'Charlotte', 'state' => 'NC', 'zip' => '28270',
            'status' => 'filled', 'request_type' => 'one_time',
            'requested_start_at' => '2026-12-30 11:00:00', 'requested_end_at' => '2026-12-30 15:00:00']);
        $application = $request->applications()->create(['caregiver_user_id' => 554, 'status' => 'hired', 'proposed_rate' => 24]);
        $this->booking = $b = CareBooking::forceCreate([
            'id' => 584, 'care_request_id' => 630, 'care_request_application_id' => $application->id,
            'family_account_id' => 103, 'family_user_id' => 782, 'caregiver_user_id' => 554, 'status' => 'completed',
            'financial_reference' => Credit::REFERENCE, 'family_terms_accepted_at' => now()->subDays(9),
            'caregiver_pay_key' => (string) \Illuminate\Support\Str::uuid(), 'caregiver_pay_revision' => 1,
            'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at,
            'started_at' => '2026-12-30 10:59:39', 'completed_at' => '2026-12-30 13:27:57',
            'timesheet_submitted_at' => '2026-12-30 13:27:57', 'worked_minutes' => 148, 'expected_minutes' => 240,
            'pricing_version' => '2026-08-v2', 'family_care_rate_cents' => 3000,
            'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2400,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction',
        ])->fresh();
        $p = CareBookingPayment::forceCreate([
            'id' => 344, 'care_booking_id' => 584, 'family_account_id' => 103, 'family_user_id' => 782,
            'caregiver_pay_revision' => 1,
            'caregiver_user_id' => 554, 'financial_reference' => Credit::REFERENCE, 'stripe_transfer_group' => 'LOLO_'.Credit::REFERENCE,
            'pricing_version' => $b->pricing_version, 'status' => 'authorized', 'currency' => 'usd',
            'stripe_customer_id' => Credit::CUSTOMER, 'stripe_payment_method_id' => 'pm_link',
            'stripe_payment_intent_id' => Credit::INTENT, 'amount_authorized_cents' => 14880,
            'authorized_at' => now()->subDays(3), 'authorization_expires_at' => now()->addDays(2),
        ]);
        $this->intent = [
            'id' => Credit::INTENT, 'object' => 'payment_intent', 'currency' => 'usd', 'metadata' => ['care_booking_id' => '584'],
            'customer' => Credit::CUSTOMER, 'payment_method' => 'pm_link', 'amount' => 14880, 'livemode' => true,
            'amount_capturable' => 14880, 'amount_received' => 0, 'capture_method' => 'manual', 'status' => 'requires_capture',
            'latest_charge' => Credit::CHARGE,
        ];
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->andReturnUsing(function ($method, $url) {
            $this->assertSame('get', $method);
            $result = match (parse_url($url, PHP_URL_PATH)) {
                '/v1/payment_intents/'.Credit::INTENT => $this->intent,
                '/v1/payment_intents' => ['object' => 'list', 'has_more' => false, 'data' => [$this->intent]],
                '/v1/transfers' => ['object' => 'list', 'has_more' => false, 'data' => $this->transfers],
                '/v1/balance' => ['object' => 'balance', 'available' => [['currency' => 'usd', 'amount' => $this->balance]]],
                '/v2/core/accounts/'.Credit::DESTINATION => ['id' => Credit::DESTINATION, 'livemode' => true,
                    'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['status' => 'active']]]]]],
            };

            return [json_encode($result, JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $stripe = Mockery::mock(StripeClient::class)->makePartial();
        $stripe->shouldNotReceive('createAndConfirmCharge', 'createManualAuthorization', 'createTransferForCharge', 'cancelPaymentIntent');
        $stripe->shouldReceive('capturePaymentIntent')->andReturnUsing(function ($id, $amount, $key) {
            $this->assertSame([Credit::INTENT, 4547, 'payment-v2:344:capture-primary:4547'], [$id, $amount, $key]);
            $this->captures++;
            $this->intent = array_replace($this->intent, ['amount_received' => $amount, 'status' => 'succeeded', 'amount_capturable' => 0,
                'latest_charge' => ['id' => Credit::CHARGE, 'object' => 'charge', 'refunds' => ['data' => []],
                    'balance_transaction' => ['object' => 'balance_transaction', 'id' => 'txn_test', 'fee' => 162]]]);
            if ($this->loseCapture) {
                throw new PaymentException('Lost capture response');
            }

            return $this->receipt();
        });
        $stripe->shouldReceive('findShiftTransfer')->andReturnNull();
        $stripe->shouldReceive('createShiftTransfer')->andReturnUsing(function ($destination, $amount, $currency, $source, $group, $metadata, $key) {
            $this->assertSame([Credit::DESTINATION, 5758, 'usd', null, 'LOLO_'.Credit::REFERENCE], [$destination, $amount, $currency, $source, $group]);
            $this->assertStringContainsString(Credit::REFERENCE, $key);
            $this->sends++;
            $this->transfers[] = $result = ['object' => 'transfer', 'id' => 'tr_test', 'destination' => $destination, 'amount' => $amount,
                'currency' => $currency, 'source_transaction' => $source, 'metadata' => $metadata];
            if ($this->loseTransfer) {
                throw new PaymentException('Lost transfer response');
            }

            return $result;
        });
        $this->app->instance(StripeClient::class, $stripe);
        app(BookingPaymentV2Service::class)->recordAuthorization($p);
        $this->actingAs($family);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        ApiRequestor::resetTelemetry();
        parent::tearDown();
    }

    private function receipt(): array
    {
        return ['id' => Credit::INTENT, 'amount_received' => 4547, 'status' => 'succeeded', 'latest_charge_id' => Credit::CHARGE,
            'balance_transaction_id' => 'txn_test', 'processing_fee_cents' => 162, 'fee_finalized' => true];
    }

    private function applyCredit(): int
    {
        $this->artisan(self::COMMAND.' --apply')->assertSuccessful();

        return Credit::receipt($this->booking);
    }

    public function test_preview_apply_and_replay_leave_all_money_for_review(): void
    {
        $this->artisan(self::COMMAND)->expectsOutputToContain('preview')->assertSuccessful();
        $this->assertNull(Credit::receipt($this->booking));
        $this->assertSame(7647, app(MarketplacePricing::class)->quoteForCurrentBooking($this->booking, 148)['total_charge_cents']);
        $id = $this->applyCredit();
        $this->assertSame($id, $this->applyCredit());
        $this->assertNull($this->booking->fresh()->family_confirmed_at);
        $this->assertSame(0, $this->captures + $this->sends);
        $other = clone $this->booking;
        $other->id = 583;
        $this->assertSame(7647, app(MarketplacePricing::class)->quoteForCurrentBooking($other, 148)['total_charge_cents']);
        Livewire::test(ManageCareRequest::class, ['careRequest' => 630])->call('reviewCompletion')
            ->assertSee('One complimentary hour applied')->assertSee('Approve hours and pay $45.47')
            ->call('confirmReviewedCompletion')->assertHasNoErrors();
        $b = $this->booking->fresh();
        $this->assertNotNull($b->family_confirmed_at);
        $this->assertSame(148, $b->worked_minutes);
        $this->assertSame(148, $b->payment->worked_minutes);
        $this->assertSame('transferred', $b->payment->status);
        $this->assertSame(4547, $b->payment->amount_captured_cents);
        $this->assertSame(5920, $b->payment->caregiver_gross_amount_cents);
        $this->assertSame(5758, $b->payment->caregiver_amount_cents);
        $this->assertSame(1373, $b->payment->platform_contribution_cents);
        $this->assertSame($id, $this->applyCredit());
        app(BookingPaymentService::class)->captureForBooking($this->booking, reviewedCredit: $id);
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($this->receipt());
        app(BookingPaymentService::class)->handleTransferWebhook(['id' => 'tr_test']);
        app(BookingPaymentService::class)->handlePaymentIntentWebhook(['id' => Credit::INTENT, 'status' => 'requires_capture', 'amount' => 14880]);
        $this->assertSettledOnce();
    }

    private function assertSettledOnce(): void
    {
        $this->assertSame([1, 1], [$this->captures, $this->sends]);
        $this->assertSame(1, $this->booking->paymentOperations()->where('type', 'charge')->count());
        $this->assertSame(1, $this->booking->paymentOperations()->where('type', 'transfer')->count());
        $this->assertSame('transferred', $this->booking->fresh()->payment->status);
    }

    public function test_background_and_recovery_paths_never_collect(): void
    {
        $this->applyCredit();
        $this->artisan('homecare:auto-approve-timesheets')->run();
        $this->assertNull($this->booking->fresh()->family_confirmed_at);
        $this->assertSame(0, $this->captures + $this->sends);
        $this->expectException(PaymentException::class);
        app(PaymentRecoveryService::class)->offer($this->booking);
    }

    public function test_stale_review_and_changed_time_cannot_collect(): void
    {
        $old = Livewire::test(ManageCareRequest::class, ['careRequest' => 630])->call('reviewCompletion');
        $id = $this->applyCredit();
        $old->call('confirmReviewedCompletion');
        $this->assertNull($this->booking->fresh()->family_confirmed_at);
        $this->booking->update(['worked_minutes' => 240]);
        $this->expectException(PaymentException::class);
        try {
            app(BookingPaymentService::class)->captureForBooking($this->booking, reviewedCredit: $id);
        } finally {
            $this->assertSame(0, $this->captures + $this->sends);
        }
    }

    #[DataProvider('unsafeCases')]
    public function test_unsafe_input_is_rejected(string $case): void
    {
        match ($case) {
            'captured' => $this->booking->payment->update(['amount_captured_cents' => 4547]),
            'transferred' => $this->booking->payment->update(['stripe_transfer_id' => 'tr_unexpected']),
            'time' => $this->booking->update(['worked_minutes' => 240]),
            'dispute' => $this->booking->update(['dispute_opened_at' => now()]),
            'new_owner' => $this->intent['customer'] = 'cus_different',
            'expired' => $this->intent['status'] = 'canceled',
            'prior_stripe_payment' => $this->intent['amount_received'] = 4547,
            'prior_stripe_transfer' => $this->transfers[] = ['object' => 'transfer', 'id' => 'tr_duplicate'],
            'insufficient_balance' => $this->balance = 250,
        };
        $this->artisan(self::COMMAND.' --apply')->assertFailed();
        $this->assertNull(Credit::receipt($this->booking));
        $this->assertSame(0, $this->captures + $this->sends);
    }

    public static function unsafeCases(): iterable
    {
        foreach (['captured', 'transferred', 'time', 'dispute', 'new_owner', 'expired', 'prior_stripe_payment', 'prior_stripe_transfer', 'insufficient_balance'] as $case) {
            yield $case => [$case];
        }
    }

    public function test_lost_capture_response_and_webhook_use_actual_minutes_once(): void
    {
        $id = $this->applyCredit();
        $this->loseCapture = true;
        $payments = app(BookingPaymentService::class);
        try {
            $payments->captureForBooking($this->booking, reviewedCredit: $id);
            $this->fail('Expected lost response.');
        } catch (PaymentException $e) {
            $this->assertSame('Lost capture response', $e->userMessage);
        }
        $payments->handlePaymentIntentWebhook($this->receipt());
        $payments->captureForBooking($this->booking, reviewedCredit: $id);
        $this->assertSame(148, $this->booking->fresh()->payment->worked_minutes);
        $this->assertSettledOnce();
    }

    public function test_lost_capture_is_recovered_without_waiting_for_a_webhook(): void
    {
        $id = $this->applyCredit();
        $this->loseCapture = true;
        $service = app(BookingPaymentService::class);
        try {
            $service->captureForBooking($this->booking, reviewedCredit: $id);
            $this->fail('Expected lost response.');
        } catch (PaymentException $e) {
            $this->assertSame('Lost capture response', $e->userMessage);
        }
        $service->captureForBooking($this->booking, reviewedCredit: $id);
        $this->assertSettledOnce();
    }

    public function test_existing_stripe_activity_after_credit_stops_approval(): void
    {
        $id = $this->applyCredit();
        $this->transfers[] = ['object' => 'transfer', 'id' => 'tr_unexpected'];
        $this->expectException(PaymentException::class);
        try {
            app(BookingPaymentService::class)->captureForBooking($this->booking, reviewedCredit: $id);
        } finally {
            $this->assertSame(0, $this->captures + $this->sends);
        }
    }

    public function test_lost_transfer_is_recovered_by_reference(): void
    {
        $id = $this->applyCredit();
        $this->loseTransfer = true;
        $service = app(BookingPaymentService::class);
        $payment = $service->captureForBooking($this->booking, reviewedCredit: $id);
        $this->assertSame('transfer_failed', $payment->status);
        $service->retryTransfer($payment);
        $this->assertSettledOnce();
    }
}
