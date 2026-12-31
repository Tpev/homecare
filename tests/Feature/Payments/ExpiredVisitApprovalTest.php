<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Livewire\Family\ManageCareRequest;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class ExpiredVisitApprovalTest extends TestCase
{
    use RefreshDatabase;

    private CareBooking $booking;
    private array $intents;
    private string $method = 'pm_link';
    private string $authorization = 'requires_capture';
    private bool $loseResponse = false;
    private int $holds = 0;
    private int $captures = 0;
    private int $transfers = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        config(['services.stripe.bypass' => false, 'services.stripe.secret' => 'sk_test_mock_only', 'services.twilio.bypass' => true]);
        $family = User::factory()->create(['role' => 'family']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create([
            'user_id' => $caregiver->id, 'platform_hourly_rate' => 24, 'status' => 'active',
            'stripe_connect_account_id' => 'acct_caregiver', 'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true,
        ]);
        $request = CareRequest::create([
            'family_user_id' => $family->id, 'created_by_user_id' => $family->id, 'title' => 'Completed visit',
            'address_line1' => '123 Test Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'status' => 'filled', 'request_type' => 'one_time',
            'requested_start_at' => now()->subDays(8)->setTime(11, 0), 'requested_end_at' => now()->subDays(8)->setTime(15, 0),
        ]);
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 24]);
        $this->booking = $b = CareBooking::create([
            'care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'completed',
            'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at,
            'family_terms_accepted_at' => now()->subDays(9), 'timesheet_submitted_at' => now()->subDays(8),
            'completed_at' => now()->subDays(8), 'worked_minutes' => 137, 'expected_minutes' => 240,
            'pricing_version' => '2026-08-v2', 'family_care_rate_cents' => 3000,
            'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2400,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction',
        ])->fresh();
        $b->forceFill(['caregiver_pay_key' => (string) \Illuminate\Support\Str::uuid()])->save();
        $b->familyAccount->update(['stripe_customer_id' => 'cus_family']);
        $p = CareBookingPayment::create([
            'care_booking_id' => $b->id, 'family_account_id' => $b->family_account_id, 'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id, 'financial_reference' => $b->financial_reference,
            'pricing_version' => $b->pricing_version, 'status' => 'cancelled', 'currency' => 'usd',
            'stripe_customer_id' => 'cus_family', 'stripe_payment_method_id' => 'pm_link',
            'stripe_payment_intent_id' => 'pi_old', 'amount_authorized_cents' => 14880,
            'authorized_at' => now()->subDays(9), 'authorization_expires_at' => null,
        ]);
        $this->intents['pi_old'] = [
            'id' => 'pi_old', 'currency' => 'usd', 'care_booking_id' => $b->id, 'customer_id' => 'cus_family',
            'payment_method_id' => 'pm_link', 'amount' => 14880, 'amount_received' => 0, 'amount_capturable' => 0,
            'status' => 'canceled', 'cancellation_reason' => 'expired', 'capture_method' => 'manual',
        ];
        // Exercise the real SDK and mapper for the old hold, including the per-request version.
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->andReturnUsing(function ($method, $url, $headers) {
            $this->assertSame('get', $method);
            $this->assertSame('https://api.stripe.com/v1/payment_intents/pi_old', $url);
            $this->assertContains('Stripe-Version: 2026-04-22.dahlia', $headers);
            $old = $this->intents['pi_old'];
            $old['object'] = 'payment_intent';
            $old['metadata'] = ['care_booking_id' => (string) $old['care_booking_id']];
            $old['customer'] = $old['customer_id'];
            $old['payment_method'] = $old['payment_method_id'];
            unset($old['care_booking_id'], $old['customer_id'], $old['payment_method_id']);

            return [json_encode($old, JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($http);
        $stripe = Mockery::mock(StripeClient::class)->makePartial();
        $stripe->shouldReceive('retrievePaymentIntent')->with('pi_new')->andReturnUsing(fn ($id) => $this->intents[$id]);
        $stripe->shouldReceive('defaultPaymentMethodForCustomer')->with('cus_family')
            ->andReturnUsing(fn () => ['id' => $this->method, 'type' => 'link', 'brand' => 'link', 'last4' => null]);
        $stripe->shouldReceive('createManualAuthorization')->andReturnUsing(function ($visit, $customer, $method, $amount, $currency, $key) use ($b) {
            $this->assertSame([$b->id, 'cus_family', 'pm_link', 7078, 'usd'], [$visit->id, $customer, $method, $amount, $currency]);
            $this->assertStringStartsWith('booking-renew-', $key);
            $this->holds++;

            return $this->intents['pi_new'] = array_merge($this->intents['pi_old'], [
                'id' => 'pi_new', 'payment_intent_id' => 'pi_new', 'amount' => $amount, 'amount_capturable' => $amount,
                'status' => $this->authorization, 'cancellation_reason' => null, 'authorization_expires_at' => null,
            ]);
        });
        $stripe->shouldReceive('capturePaymentIntent')->andReturnUsing(function ($id, $amount, $key) use ($p) {
            $this->assertSame(['pi_new', 7078, 'payment-v2:'.$p->id.':capture-renewed-pi_new:7078'], [$id, $amount, $key]);
            $this->assertSame('pi_new', $p->fresh()->stripe_payment_intent_id);
            $this->captures++;
            $this->intents[$id] = array_merge($this->intents[$id], [
                'amount_received' => $amount, 'amount_capturable' => 0, 'status' => 'succeeded', 'latest_charge_id' => 'ch_new',
                'balance_transaction_id' => 'txn_new', 'processing_fee_cents' => 235, 'fee_finalized' => true,
            ]);
            if ($this->loseResponse) {
                throw new PaymentException('Lost capture response');
            }

            return $this->intents[$id];
        });
        $stripe->shouldNotReceive('createAndConfirmCharge', 'createManualAuthorizationIntent', 'cancelPaymentIntent');
        $stripe->shouldReceive('findBookingShiftTransfers')->andReturn([]);
        $stripe->shouldReceive('findShiftTransfer')->andReturnNull();
        $stripe->shouldReceive('createShiftTransfer')->andReturnUsing(function ($destination, $amount, $currency, $source) {
            $this->assertSame(['acct_caregiver', 5245, 'usd', 'ch_new'], [$destination, $amount, $currency, $source]);
            $this->transfers++;

            return ['id' => 'tr_new', 'destination' => $destination, 'amount' => $amount,
                'currency' => $currency, 'source_transaction' => $source];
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

    public function test_review_renews_only_the_actual_total_and_books_one_charge(): void
    {
        $b = $this->booking;
        Livewire::test(ManageCareRequest::class, ['careRequest' => $b->care_request_id])
            ->call('reviewCompletion')->assertSee('70.78')->call('confirmReviewedCompletion')->assertHasNoErrors();
        $this->assertNotNull($b->fresh()->family_confirmed_at);
        $this->assertSame(7078, $b->fresh()->payment->amount_captured_cents);
        $this->assertSame(5480, $b->fresh()->payment->caregiver_gross_amount_cents);
        $this->assertSame(1, $b->paymentOperations()->where('type', 'charge')->count());
        $this->assertSame('transferred', $b->fresh()->payment->status, (string) $b->fresh()->payment->last_error);
        $this->assertSame(1, $b->paymentOperations()->where('type', 'transfer')->count());
        $this->assertDatabaseCount('payment_recovery_links', 0);
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($this->intents['pi_old']);
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($this->intents['pi_new']);
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful();
        $this->assertSame([1, 1, 1], [$this->holds, $this->captures, $this->transfers]);
    }

    public function test_lost_response_reconciles_the_saved_intent_without_a_second_charge(): void
    {
        $this->loseResponse = true;
        $b = $this->booking;
        $service = app(BookingPaymentService::class);
        $service->renewReviewedHold($b, $service->expiredHoldReview($b));
        try {
            $service->captureForBooking($b);
            $this->fail('Expected an ambiguous capture');
        } catch (PaymentException $e) {
            $this->assertSame('Lost capture response', $e->userMessage);
        }
        $service->captureForBooking($b->fresh());
        $this->assertSame(1, $b->paymentOperations()->where('type', 'charge')->count());
        $this->assertSame([1, 1], [$this->holds, $this->captures]);
    }

    public function test_verification_stops_before_capture_and_confirmation(): void
    {
        $this->authorization = 'requires_action';
        $b = $this->booking;
        Livewire::test(ManageCareRequest::class, ['careRequest' => $b->care_request_id])
            ->call('reviewCompletion')->call('confirmReviewedCompletion');
        $this->assertNull($b->fresh()->family_confirmed_at);
        $this->assertSame('authorization_required', $b->fresh()->payment->status);
        $this->assertSame([1, 0], [$this->holds, $this->captures]);
    }

    public function test_replayed_approval_cannot_issue_another_authorization(): void
    {
        $service = app(BookingPaymentService::class);
        $b = $this->booking;
        $stale = $b->fresh();
        $review = $service->expiredHoldReview($stale);
        $service->renewReviewedHold($b, $review);
        try {
            $service->renewReviewedHold($stale, $review);
            $this->fail('A stale review must be rejected');
        } catch (PaymentException) {
            $this->assertSame([1, 0], [$this->holds, $this->captures]);
        }
    }

    public function test_changed_total_after_renewal_cannot_be_charged_as_an_overage(): void
    {
        $service = app(BookingPaymentService::class);
        $b = $this->booking;
        $service->renewReviewedHold($b, $service->expiredHoldReview($b));
        $b->update(['worked_minutes' => 240]);
        try {
            $service->captureForBooking($b);
            $this->fail('The total changed after review');
        } catch (PaymentException) {
            $this->assertSame([1, 0], [$this->holds, $this->captures]);
        }
    }

    #[DataProvider('unsafeChanges')]
    public function test_ineligible_recovery_never_creates_a_hold(string $change): void
    {
        $service = app(BookingPaymentService::class);
        $b = $this->booking;
        $review = $service->expiredHoldReview($b);
        match ($change) {
            'hours' => $b->update(['worked_minutes' => 138]),
            'payment' => $b->payment->update(['amount_captured_cents' => 7078]),
            'dispute' => $b->update(['dispute_opened_at' => now()]),
            'method' => $this->method = 'pm_changed',
            'reason' => $this->intents['pi_old']['cancellation_reason'] = 'requested_by_customer',
            'ambiguous' => $this->intents['pi_old']['cancellation_reason'] = 'automatic',
            'capturable' => $this->intents['pi_old']['amount_capturable'] = 14880,
            'unknown' => $this->intents['pi_old']['amount_received'] = null,
            'customer' => $this->intents['pi_old']['customer_id'] = 'cus_different',
            'received' => $this->intents['pi_old']['amount_received'] = 1,
            'status' => $this->intents['pi_old']['status'] = 'processing',
        };
        try {
            $service->renewReviewedHold($b, $review);
            $this->fail('Unsafe replacement');
        } catch (PaymentException) {
            $this->assertSame([0, 0], [$this->holds, $this->captures]);
            $this->assertSame('pi_old', $b->payment->fresh()->stripe_payment_intent_id);
        }
    }

    public static function unsafeChanges(): array
    {
        return [['hours'], ['payment'], ['dispute'], ['method'], ['reason'], ['customer'], ['received'], ['status'],
            ['ambiguous'], ['capturable'], ['unknown']];
    }
}
