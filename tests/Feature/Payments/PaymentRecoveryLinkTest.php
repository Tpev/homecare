<?php

namespace Tests\Feature\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Livewire\CustomerCare\PaymentRecovery;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\PaymentRecoveryLink;
use App\Models\User;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\PaymentRecoveryService;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PaymentRecoveryLinkTest extends TestCase
{
    use RefreshDatabase;

    private array $intents = [];

    private int $captures = 0;

    private int $creates = 0;

    private ?array $defaultCard = null;

    private int $defaultSaves = 0;

    private bool $failDefaultSave = false;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(8, 0));
        Mail::fake();
        Notification::fake();
        config(['services.stripe.bypass' => false, 'services.stripe.currency' => 'usd', 'services.twilio.bypass' => true,
            'services.twilio.sms_from' => '+19195550101', 'marketplace.payments.authorization_buffer_percent' => 0]);
        $stripe = Mockery::mock(StripeClient::class)->makePartial();
        $stripe->shouldReceive('isBypass')->andReturn(false);
        $stripe->shouldReceive('ensureFamilyCustomer')->andReturn('cus_recovery');
        $stripe->shouldReceive('defaultPaymentMethodForCustomer')->andReturnUsing(fn () => $this->defaultCard);
        $stripe->shouldReceive('prepareRecoveryCardForFuturePayments')->andReturnUsing(function ($id) {
            $this->intents[$id]['setup_future_usage'] = 'off_session';

            return $this->intents[$id];
        });
        $stripe->shouldReceive('recoveryPaymentMethodSummary')->andReturnUsing(fn ($customer, $method) =>
            ['id' => $method, 'type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]);
        $stripe->shouldReceive('setRecoveryDefaultPaymentMethod')->andReturnUsing(function ($customer, $method) {
            if ($this->failDefaultSave) {
                throw new PaymentException('Please check payment status again.');
            }
            $this->defaultSaves++;
            $this->defaultCard = ['id' => $method, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030];
        });
        $stripe->shouldReceive('createManualAuthorizationIntent')->andReturnUsing(function ($booking, $customer, $method, $amount) {
            $id = 'pi_recovery_'.(++$this->creates);

            return $this->intents[$id] = $this->intent($id, $amount);
        });
        $stripe->shouldReceive('createRecoveryBalanceIntent')->andReturnUsing(function ($booking, $customer, $amount) {
            $id = 'pi_balance_'.(++$this->creates);

            return $this->intents[$id] = $this->intent($id, $amount);
        });
        $stripe->shouldReceive('retrievePaymentIntent')->andReturnUsing(fn ($id) => $this->intents[$id]);
        $stripe->shouldReceive('cancelPaymentIntent')->andReturnUsing(function ($id) {
            $this->intents[$id]['status'] = 'canceled';
        });
        $stripe->shouldReceive('capturePaymentIntent')->andReturnUsing(function ($id, $amount) {
            $this->captures++;

            return $this->intents[$id] = array_merge($this->intents[$id], ['status' => 'succeeded', 'amount_received' => $amount,
                'latest_charge_id' => 'ch_'.$id, 'balance_transaction_id' => 'txn_'.$id, 'processing_fee_cents' => 0, 'fee_finalized' => true]);
        });
        $stripe->shouldReceive('createTransfer')->andReturn(['id' => 'tr_recovery']);
        $stripe->shouldReceive('createTransferForCharge')->andReturnUsing(fn ($destination, $charge) => ['id' => 'tr_'.$charge]);
        $this->app->instance(StripeClient::class, $stripe);
    }

    public function test_guest_page_is_private_and_contains_only_the_visit_payment(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $this->get($service->url($link))->assertOk()->assertSee('Temporary card hold')->assertSee('No login needed')
            ->assertDontSee($booking->family->email)->assertDontSee($booking->caregiver->name)->assertDontSee('caregiver_gross')
            ->assertDontSee('googletagmanager')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertGuest();
        $this->assertNull($link->fresh()->consented_at);
        $this->assertNotSame($link->token, DB::table('payment_recovery_links')->value('token'));
        $this->assertArrayNotHasKey('token', $link->toArray());
        $this->get('/payment-recovery/not-a-token')->assertGone();
        $this->postJson($this->startUrl($link))->assertUnprocessable();
        $this->postJson($this->startUrl($link), ['consent' => true])->assertUnprocessable();
        $this->assertSame(0, $this->creates);
    }

    public function test_guest_can_authorize_without_a_saved_card_or_login_and_duplicate_requests_reuse_the_intent(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $this->postJson($this->startUrl($link), ['consent' => true, 'save_default' => true])->assertOk()->assertJsonPath('state', 'confirm');
        $this->postJson($this->startUrl($link), ['consent' => true, 'save_default' => true])->assertOk();
        $this->assertSame(1, $this->creates);
        $id = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'requires_capture';
        $this->intents[$id]['payment_method_id'] = 'pm_recovery_new_card';
        $this->postJson($this->syncUrl($link))->assertOk()->assertJsonPath('state', 'completed')->assertJsonPath('defaultCardSaved', true);
        $this->postJson($this->syncUrl($link))->assertOk()->assertJsonPath('state', 'completed');
        $this->assertSame('authorized', $booking->payment->fresh()->status);
        $this->assertSame('pm_recovery_new_card', $booking->payment->fresh()->stripe_payment_method_id);
        $this->assertSame(0, $this->captures);
        $this->assertSame('pm_recovery_new_card', $this->defaultCard['id']);
        $this->assertSame(1, $this->defaultSaves);
        $this->assertSame('pm_recovery_new_card', $booking->familyAccount->fresh()->payment_method_summary['id']);
        $this->assertSame('ready', $booking->familyAccount->fresh()->payment_method_status);
        $this->assertNotNull($link->fresh()->default_card_saved_at);
        $this->assertGuest();
    }

    public function test_completed_visit_is_captured_once_and_existing_account_and_visit_terms_stay_unchanged(): void
    {
        [$booking, $link, $service] = $this->scenario(completed: true);
        $service->start($link);
        $link->refresh();
        $this->intents[$link->stripe_payment_intent_id]['status'] = 'requires_capture';
        $this->assertSame('completed', $service->sync($link)['state']);
        $service->sync($link->fresh());
        $service->finishForIntent($link->stripe_payment_intent_id);
        $this->assertSame(1, $this->captures);
        $this->assertSame(6200, (int) $booking->payment->fresh()->amount_captured_cents);
        $this->assertNotNull($booking->fresh()->family_confirmed_at);
        $this->assertSame(120, $booking->fresh()->worked_minutes);
        $this->assertNull($booking->fresh()->family_confirmed_by_user_id);
        $this->assertNotNull($link->fresh()->completed_at);
    }

    public function test_verified_webhook_completes_payment_without_the_customer_returning(): void
    {
        [, $link, $service] = $this->scenario(completed: true);
        $service->start($link);
        $link->refresh();
        $intent = $this->intents[$link->stripe_payment_intent_id];
        $intent['status'] = 'requires_capture';
        $this->intents[$intent['id']] = $intent;
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($intent);
        $service->finishForIntent($intent['id']);
        $this->assertNotNull($link->fresh()->completed_at);
        $this->assertSame(1, $this->captures);
        $this->assertSame(1, $this->defaultSaves);
        $this->assertNotNull($link->fresh()->default_card_saved_at);
    }

    public function test_failed_card_can_be_retried_and_success_query_strings_do_not_complete_it(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $service->start($link);
        $link->refresh();
        $this->get($service->url($link).'?payment_intent=pi_foreign&redirect_status=succeeded')->assertOk();
        $this->postJson($this->syncUrl($link), ['paymentIntentId' => 'pi_foreign'])->assertOk()->assertJsonPath('state', 'ready');
        $this->assertNull($link->fresh()->completed_at);
        $this->assertSame(0, $this->defaultSaves);
        $this->assertSame('failed', $booking->payment->fresh()->status);
        $service->start($link->fresh());
        $this->assertSame(1, $this->creates);
    }

    public function test_existing_bank_authentication_intent_is_reused(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $this->intents['pi_existing'] = $this->intent('pi_existing', $link->amount_cents, 'requires_action');
        $booking->payment->update(['stripe_payment_intent_id' => 'pi_existing']);
        $result = $service->start($link);
        $this->assertTrue($result['needsAuthentication']);
        $this->assertSame('pi_existing', $link->fresh()->stripe_payment_intent_id);
        $this->assertSame(0, $this->creates);
    }

    public function test_customer_can_replace_a_card_after_bank_verification_fails_or_an_intent_expires(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $service->start($link);
        $link->refresh();
        $old = $link->stripe_payment_intent_id;
        $this->intents[$old]['status'] = 'requires_action';
        $service->start($link->fresh(), newCard: true);
        $this->assertSame('canceled', $this->intents[$old]['status']);
        $this->assertNotSame($old, $link->fresh()->stripe_payment_intent_id);
        $second = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$second]['status'] = 'canceled';
        $service->start($link->fresh());
        $this->assertNotSame($second, $link->fresh()->stripe_payment_intent_id);
        $this->assertSame(3, $this->creates);
        $this->assertSame(0, $this->captures);
    }

    public function test_expired_revoked_changed_and_closed_account_links_cannot_start_payment(): void
    {
        foreach (['expired', 'revoked', 'changed', 'closed'] as $case) {
            [$booking, $link, $service] = $this->scenario();
            match ($case) {
                'expired' => $link->update(['expires_at' => now()->subMinute()]),
                'revoked' => $service->revoke($this->staff(), $link),
                'changed' => $booking->update(['scheduled_start_at' => $booking->scheduled_start_at->addHour()]),
                'closed' => $booking->familyAccount->update(['status' => 'closed']),
            };
            $this->get($service->url($link))->assertGone();
            $this->postJson($this->startUrl($link), ['consent' => true, 'save_default' => true])->assertGone();
        }
        $this->assertSame(0, $this->creates);
    }

    public function test_wrong_stripe_customer_or_amount_is_never_confirmed(): void
    {
        [, $link, $service] = $this->scenario();
        $service->start($link);
        $link->refresh();
        $this->intents[$link->stripe_payment_intent_id]['customer_id'] = 'cus_someone_else';
        $this->postJson($this->syncUrl($link))->assertUnprocessable();
        $this->intents[$link->stripe_payment_intent_id]['customer_id'] = 'cus_recovery';
        $this->intents[$link->stripe_payment_intent_id]['amount']++;
        $this->postJson($this->syncUrl($link))->assertUnprocessable();
        $this->assertSame(0, $this->captures);
    }

    public function test_changed_hours_after_consent_do_not_capture_from_a_delayed_webhook(): void
    {
        [$booking, $link, $service] = $this->scenario(completed: true);
        $service->start($link);
        $link->refresh();
        $booking->update(['worked_minutes' => 180]);
        $intent = $this->intents[$link->stripe_payment_intent_id];
        $intent['status'] = 'requires_capture';
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($intent);
        try {
            $service->finishForIntent($intent['id']);
        } catch (PaymentException) {
        }
        $this->assertSame(0, $this->captures);
        $this->assertNull($link->fresh()->completed_at);
    }

    public function test_cs_can_edit_and_send_sms_once_and_families_cannot_open_the_component(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $component = Livewire::actingAs($this->staff())->test(PaymentRecovery::class, ['careRequest' => $booking->care_request_id])
            ->call('open', $booking->id)->assertSet('linkId', $link->id)->assertSee('No login needed');
        $component->set('smsBody', 'Hello, your secure link: '.$service->url($link))->call('send')->assertHasNoErrors();
        $component->call('send')->assertHasNoErrors();
        $this->assertDatabaseCount('sms_messages', 1);
        $this->assertDatabaseHas('sms_messages', ['body' => 'Hello, your secure link: '.$service->url($link)]);
        Livewire::actingAs($booking->family)->test(PaymentRecovery::class, ['careRequest' => $booking->care_request_id])->assertForbidden();
    }

    public function test_sms_cannot_remove_the_link_and_other_request_booking_is_rejected(): void
    {
        [$booking] = $this->scenario();
        [$other] = $this->scenario();
        Livewire::actingAs($this->staff())->test(PaymentRecovery::class, ['careRequest' => $booking->care_request_id])
            ->call('open', $booking->id)->set('smsBody', 'No recovery link')->call('send')->assertHasErrors('smsBody');
        $this->assertDatabaseCount('sms_messages', 0);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::actingAs($this->staff())->test(PaymentRecovery::class, ['careRequest' => $booking->care_request_id])
            ->call('open', $other->id);
    }

    public function test_remaining_balance_is_recovered_without_charging_the_original_payment_again(): void
    {
        [$booking, $link, $service] = $this->scenario(completed: true);
        $service->start($link);
        $link->refresh();
        $this->intents[$link->stripe_payment_intent_id]['status'] = 'requires_capture';
        $service->sync($link);
        $booking->update(['worked_minutes' => 180]);
        $booking->payment->fresh()->update(['overage_pending_cents' => 3100]);
        $balance = $service->generate($this->staff(), $booking->fresh());
        $this->assertSame('balance', $balance->purpose);
        $this->assertSame(3100, $balance->amount_cents);
        $service->start($balance);
        $balance->refresh();
        $previousStatus = $booking->payment->fresh()->status;
        $service->sync($balance);
        $this->assertSame($previousStatus, $booking->payment->fresh()->status);
        $this->assertSame(6200, (int) $booking->payment->fresh()->amount_captured_cents);
        $id = $balance->stripe_payment_intent_id;
        $this->intents[$id] = array_merge($this->intents[$id], ['status' => 'succeeded', 'amount_received' => 3100,
            'payment_method_id' => 'pm_balance_new_card',
            'latest_charge_id' => 'ch_balance', 'balance_transaction_id' => 'txn_balance', 'processing_fee_cents' => 0, 'fee_finalized' => true]);
        $this->assertSame('completed', $service->sync($balance->fresh())['state']);
        $service->sync($balance->fresh());
        $this->assertSame(1, $this->captures);
        $this->assertSame(9300, (int) $booking->payment->fresh()->amount_captured_cents);
        $this->assertSame(2, $booking->payment->operations()->where('type', 'charge')->count());
        $this->assertSame('pm_balance_new_card', $this->defaultCard['id']);
        $this->assertNotNull($balance->fresh()->default_card_saved_at);
    }

    public function test_processing_intent_cannot_be_replaced_and_revoked_link_cannot_capture(): void
    {
        [$booking, $link, $service] = $this->scenario(completed: true);
        $service->start($link);
        $link->refresh();
        $id = $link->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'processing';
        $this->assertSame('processing', $service->start($link)['state']);
        $this->assertSame(1, $this->creates);
        $service->revoke($this->staff(), $link);
        $this->intents[$id]['status'] = 'requires_capture';
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($this->intents[$id]);
        $service->finishForIntent($id);
        $this->assertSame(0, $this->captures);
        $this->assertNull($link->fresh()->completed_at);
    }

    public function test_paid_and_disputed_visits_cannot_generate_another_link(): void
    {
        [$booking, $link, $service] = $this->scenario(completed: true);
        $booking->payment->update(['amount_captured_cents' => 6200, 'status' => 'captured']);
        $this->assertSame('completed', $service->state($link->fresh()));
        $booking->update(['status' => 'disputed']);
        $this->expectException(PaymentException::class);
        $service->generate($this->staff(), $booking->fresh());
    }

    public function test_balance_intent_uses_exact_amount_customer_and_idempotency_without_an_off_session_charge(): void
    {
        [$booking] = $this->scenario(completed: true);
        config(['services.stripe.secret' => 'sk_test_payment_recovery_fixture', 'services.stripe.bypass' => false]);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $params = $headers = [];
        $http->shouldReceive('request')->once()->with('post', 'https://api.stripe.com/v1/payment_intents', Mockery::any(), Mockery::any(), false, 'v1')
            ->andReturnUsing(function ($method, $url, $requestHeaders, $request) use (&$params, &$headers) {
                $params = $request;
                $headers = $requestHeaders;

                return [json_encode(['id' => 'pi_balance_sdk', 'object' => 'payment_intent', 'status' => 'requires_payment_method',
                    'amount' => 3100, 'currency' => 'usd', 'customer' => 'cus_recovery', 'client_secret' => 'pi_balance_sdk_secret_fixture']), 200, []];
            });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $intent = (new StripeClient)->createRecoveryBalanceIntent($booking, 'cus_recovery', 3100, 'usd', 'recovery-test-key');
            $this->assertSame('pi_balance_sdk', $intent['id']);
            $this->assertSame(3100, $params['amount']);
            $this->assertSame('cus_recovery', $params['customer']);
            $this->assertSame('automatic', $params['capture_method']);
            $this->assertArrayNotHasKey('confirm', $params);
            $this->assertArrayNotHasKey('off_session', $params);
            $this->assertStringContainsString('recovery-test-key', json_encode($headers));
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    public function test_next_recurring_visit_uses_the_new_default_card(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $this->defaultCard = ['id' => 'pm_old_card'];
        $plan = CarePlan::create(['family_user_id' => $booking->family_user_id, 'caregiver_user_id' => $booking->caregiver_user_id,
            'source_care_request_id' => $booking->care_request_id, 'source_care_booking_id' => $booking->id,
            'status' => CarePlan::STATUS_ACTIVE, 'title' => 'Weekly care', 'schedule_days' => [5],
            'schedule_start_time' => '09:00:00', 'schedule_end_time' => '11:00:00',
            'starts_on' => now()->addDay()->toDateString(), 'timezone' => 'America/New_York', 'hourly_rate' => 30]);
        $booking->update(['care_plan_id' => $plan->id]);
        $service->start($link);
        $id = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'requires_capture';
        $service->sync($link->fresh());

        $request = CareRequest::create(['family_user_id' => $booking->family_user_id, 'created_by_user_id' => $booking->family_user_id,
            'title' => 'Next recurring visit', 'address_line1' => '123 Test Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'status' => 'filled', 'request_type' => 'one_time', 'requested_start_at' => $booking->scheduled_start_at->addWeek(),
            'requested_end_at' => $booking->scheduled_end_at->addWeek()]);
        $application = $request->applications()->create(['caregiver_user_id' => $booking->caregiver_user_id, 'status' => 'hired', 'proposed_rate' => 24]);
        $next = $booking->replicate(['financial_reference', 'caregiver_pay_key']);
        $next->care_request_id = $request->id;
        $next->care_request_application_id = $application->id;
        $next->scheduled_start_at = $booking->scheduled_start_at->addWeek();
        $next->scheduled_end_at = $booking->scheduled_end_at->addWeek();
        $next->save();
        app(StripeClient::class)->shouldReceive('createManualAuthorization')->once()
            ->andReturnUsing(function ($visit, $customer, $method) use ($next, $plan, $link) {
                $this->assertSame($next->id, $visit->id);
                $this->assertSame($plan->id, $visit->care_plan_id);
                $this->assertSame('cus_recovery', $customer);
                $this->assertSame('pm_recovery_card', $method);

                return $this->intent('pi_next_recurring', $link->amount_cents, 'requires_capture');
            });
        $payment = app(BookingPaymentService::class)->authorizeForBooking($next->fresh(), notify: false);
        $this->assertSame('authorized', $payment->status);
        $this->assertSame('pm_recovery_card', $payment->stripe_payment_method_id);
        $this->assertSame($id, $booking->payment->fresh()->stripe_payment_intent_id);
        $this->assertSame(1, $this->defaultSaves);
    }

    public function test_saving_the_default_retries_without_charging_the_completed_visit_twice(): void
    {
        [$booking, $link, $service] = $this->scenario(completed: true);
        $this->defaultCard = ['id' => 'pm_previous'];
        $service->start($link);
        $id = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'requires_capture';
        $this->failDefaultSave = true;
        $this->postJson($this->syncUrl($link))->assertUnprocessable();
        $this->assertSame('pm_previous', $this->defaultCard['id']);
        $this->assertNull($link->fresh()->completed_at);
        $this->assertNull($link->fresh()->default_card_saved_at);
        $this->assertSame(1, $this->captures);

        $this->failDefaultSave = false;
        $this->postJson($this->syncUrl($link))->assertOk()->assertJsonPath('state', 'completed')->assertJsonPath('defaultCardSaved', true);
        $this->assertSame(1, $this->captures);
        $this->assertSame(6200, (int) $booking->payment->fresh()->amount_captured_cents);
        $this->assertSame('pm_recovery_card', $this->defaultCard['id']);
        $this->get($service->url($link))->assertSee('Your card is saved as your default');

        $this->defaultCard = ['id' => 'pm_later_billing_change'];
        $service->finishForIntent($id);
        $service->sync($link->fresh());
        $this->assertSame('pm_later_billing_change', $this->defaultCard['id']);
        $this->assertSame(1, $this->defaultSaves);
    }

    public function test_authorization_webhook_saves_default_even_when_customer_closes_the_page(): void
    {
        [, $link, $service] = $this->scenario();
        $service->start($link);
        $id = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'requires_capture';
        app(BookingPaymentService::class)->handlePaymentIntentWebhook($this->intents[$id]);
        $service->finishForIntent($id);
        $service->finishForIntent($id);
        $this->assertNotNull($link->fresh()->completed_at);
        $this->assertNotNull($link->fresh()->default_card_saved_at);
        $this->assertSame('pm_recovery_card', $this->defaultCard['id']);
        $this->assertSame(1, $this->defaultSaves);
        $this->assertSame(0, $this->captures);
    }

    public function test_delayed_callback_keeps_a_newer_billing_choice(): void
    {
        [, $link, $service] = $this->scenario();
        $this->defaultCard = ['id' => 'pm_previous'];
        $service->start($link);
        $id = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'requires_capture';
        $this->defaultCard = ['id' => 'pm_newer_choice'];
        $this->postJson($this->syncUrl($link))->assertOk()->assertJsonPath('state', 'completed')->assertJsonPath('defaultCardSaved', false);
        $this->assertSame('pm_newer_choice', $this->defaultCard['id']);
        $this->assertNotNull($link->fresh()->default_card_superseded_at);
        $this->assertNull($link->fresh()->default_card_saved_at);
        $this->assertSame(0, $this->defaultSaves);
    }

    public function test_unfinished_confirmation_never_replaces_the_default(): void
    {
        [, $link, $service] = $this->scenario();
        $this->defaultCard = ['id' => 'pm_previous'];
        $service->start($link);
        $id = $link->fresh()->stripe_payment_intent_id;
        foreach (['requires_action', 'requires_payment_method', 'processing', 'canceled'] as $status) {
            $this->intents[$id]['status'] = $status;
            $service->sync($link->fresh());
            $service->finishForIntent($id);
            $this->assertSame('pm_previous', $this->defaultCard['id']);
            $this->assertNull($link->fresh()->default_card_saved_at);
        }
        $this->assertSame(0, $this->defaultSaves);
    }

    public function test_recovery_started_before_default_card_disclosure_does_not_change_default(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $this->defaultCard = ['id' => 'pm_previous'];
        $this->intents['pi_legacy'] = $this->intent('pi_legacy', $link->amount_cents, 'requires_capture');
        $link->update(['stripe_payment_intent_id' => 'pi_legacy', 'consented_at' => now()]);
        $booking->payment->update(['stripe_payment_intent_id' => 'pi_legacy']);
        $this->postJson($this->syncUrl($link))->assertOk()->assertJsonPath('state', 'completed')->assertJsonPath('defaultCardSaved', false);
        $this->assertSame('pm_previous', $this->defaultCard['id']);
        $this->assertSame(0, $this->defaultSaves);
    }

    public function test_customer_or_future_usage_mismatch_cannot_save_a_default_card(): void
    {
        [$booking, $link, $service] = $this->scenario();
        $service->start($link);
        $id = $link->fresh()->stripe_payment_intent_id;
        $this->intents[$id]['status'] = 'requires_capture';
        $this->intents[$id]['setup_future_usage'] = null;
        $this->postJson($this->syncUrl($link))->assertUnprocessable();
        $this->intents[$id]['setup_future_usage'] = 'off_session';
        $booking->familyAccount->update(['stripe_customer_id' => 'cus_someone_else']);
        $this->postJson($this->syncUrl($link))->assertUnprocessable();
        $this->assertNull($link->fresh()->default_card_saved_at);
        $this->assertSame(0, $this->defaultSaves);
    }

    public function test_stripe_requests_prepare_future_usage_verify_ownership_and_set_default(): void
    {
        config(['services.stripe.secret' => 'sk_test_payment_recovery_fixture', 'services.stripe.bypass' => false]);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->once()->with('post', 'https://api.stripe.com/v1/payment_intents/pi_sdk', Mockery::any(), ['setup_future_usage' => 'off_session'], false, 'v1')
            ->andReturn([json_encode(['id' => 'pi_sdk', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'amount' => 6200,
                'currency' => 'usd', 'customer' => 'cus_recovery', 'setup_future_usage' => 'off_session']), 200, []]);
        $http->shouldReceive('request')->once()->with('get', 'https://api.stripe.com/v1/payment_methods/pm_sdk', Mockery::any(), Mockery::any(), false, 'v1')
            ->andReturn([json_encode(['id' => 'pm_sdk', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_recovery',
                'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]]), 200, []]);
        $http->shouldReceive('request')->once()->with('post', 'https://api.stripe.com/v1/customers/cus_recovery', Mockery::any(), ['invoice_settings' => ['default_payment_method' => 'pm_sdk']], false, 'v1')
            ->andReturnUsing(function ($method, $url, $headers) {
                $this->assertStringContainsString('recovery-default:pi_sdk:pm_sdk', json_encode($headers));

                return [json_encode(['id' => 'cus_recovery', 'object' => 'customer']), 200, []];
            });
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $stripe = new StripeClient;
            $this->assertSame('off_session', $stripe->prepareRecoveryCardForFuturePayments('pi_sdk')['setup_future_usage']);
            $this->assertSame('4242', $stripe->recoveryPaymentMethodSummary('cus_recovery', 'pm_sdk')['last4']);
            $stripe->setRecoveryDefaultPaymentMethod('cus_recovery', 'pm_sdk', 'pi_sdk');
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    public function test_stripe_payment_method_must_belong_to_the_same_customer(): void
    {
        config(['services.stripe.secret' => 'sk_test_payment_recovery_fixture', 'services.stripe.bypass' => false]);
        $http = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $http->shouldReceive('request')->once()->with('get', 'https://api.stripe.com/v1/payment_methods/pm_foreign', Mockery::any(), Mockery::any(), false, 'v1')
            ->andReturn([json_encode(['id' => 'pm_foreign', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_foreign', 'card' => []]), 200, []]);
        \Stripe\ApiRequestor::setHttpClient($http);
        try {
            $this->expectException(PaymentException::class);
            (new StripeClient)->recoveryPaymentMethodSummary('cus_recovery', 'pm_foreign');
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
            \Stripe\ApiRequestor::resetTelemetry();
        }
    }

    private function scenario(bool $completed = false): array
    {
        $family = User::factory()->create(['role' => 'family', 'phone' => '+19195550112']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'platform_hourly_rate' => 30, 'status' => 'active',
            'stripe_connect_account_id' => 'acct_recovery', 'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true,
            'stripe_connect_onboarding_completed_at' => now()]);
        $request = CareRequest::create(['family_user_id' => $family->id, 'created_by_user_id' => $family->id, 'title' => 'Recovery visit',
            'address_line1' => '123 Test Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'status' => 'filled', 'request_type' => 'one_time', 'requested_start_at' => now()->addDay(), 'requested_end_at' => now()->addDay()->addHours(2)]);
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 24]);
        $booking = CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => $completed ? 'completed' : 'scheduled',
            'scheduled_start_at' => now()->addDay(), 'scheduled_end_at' => now()->addDay()->addHours(2), 'expected_minutes' => 120,
            'worked_minutes' => $completed ? 120 : null, 'timesheet_submitted_at' => $completed ? now() : null,
            'completed_at' => $completed ? now() : null]);
        CareBookingPayment::create(['care_booking_id' => $booking->id, 'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id,
            'status' => 'failed', 'currency' => 'usd', 'stripe_customer_id' => 'cus_recovery']);
        $booking->familyAccount->update(['stripe_customer_id' => 'cus_recovery']);
        $service = app(PaymentRecoveryService::class);
        $link = $service->generate($this->staff(), $booking);

        return [$booking, $link, $service];
    }

    private function intent(string $id, int $amount, string $status = 'requires_payment_method'): array
    {
        return ['id' => $id, 'payment_intent_id' => $id, 'client_secret' => $id.'_secret_test', 'status' => $status,
            'amount' => $amount, 'amount_received' => 0, 'customer_id' => 'cus_recovery', 'currency' => 'usd',
            'payment_method_id' => 'pm_recovery_card', 'setup_future_usage' => null,
            'authorization_expires_at' => now()->addDays(6), 'livemode' => false];
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => 'customer_success']);
    }

    private function startUrl(PaymentRecoveryLink $link): string
    {
        return route('public.payment-recovery.start', $link->token);
    }

    private function syncUrl(PaymentRecoveryLink $link): string
    {
        return route('public.payment-recovery.sync', $link->token);
    }
}
