<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\CaregiverPay;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CarePricingAgreement;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\CustomerCare\CaregiverPayService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\ShiftEarningsTransferService;
use App\Services\Payments\StripeClient;
use App\Support\MarketplacePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class CaregiverPayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(8, 0));
        config(['services.stripe.bypass' => true]);
        Notification::fake();
        Mail::fake();
    }

    public function test_shift_override_changes_only_caregiver_pay_and_blank_restores_standard(): void
    {
        [$request, $caregiver] = $this->scenario();
        $pricing = app(MarketplacePricing::class);
        $before = $pricing->quoteForRequest($request, $caregiver->id, 240);
        $this->save($request, '35.25');
        $after = $pricing->quoteForRequest($request->fresh(), $caregiver->id, 240);
        $this->assertSame(14100, $after['caregiver_gross_amount_cents']);
        $this->assertSame($before['total_charge_cents'], $after['total_charge_cents']);
        $this->assertSame(1700, $after['platform_contribution_cents']);
        $this->save($request->fresh(), null);
        $this->assertSame(2700, $pricing->caregiverQuoteForRequest($request->fresh(), $caregiver->id)['caregiver_gross_rate_cents']);
        $this->assertDatabaseCount('caregiver_pay_changes', 2);
    }

    public function test_care_assistance_fallback_and_payment_guard_preserve_family_program_price(): void
    {
        [$request, $caregiver] = $this->scenario();
        $agreement = CarePricingAgreement::create(['family_account_id' => $request->family_account_id, 'all_caregivers' => true,
            'created_by_user_id' => $this->actor()->id, 'reason' => 'Approved assistance',
            'program' => 'care_assistance', 'active' => true, 'family_care_rate_cents' => 2200,
            'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2000,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction']);
        $request->forceFill(['care_assistance_pricing_agreement_id' => $agreement->id])->save();
        $this->assertSame(2000, app(MarketplacePricing::class)->caregiverQuoteForRequest($request, $caregiver->id)['caregiver_gross_rate_cents']);
        $this->save($request, '30');
        $booking = $this->book($request->fresh(), $caregiver);
        $pricing = app(MarketplacePricing::class);
        $this->assertFalse($pricing->hasUnappliedAgreement($booking));
        $this->assertSame(9200, $pricing->quoteForCurrentBooking($booking, 240)['total_charge_cents']);
        $this->assertSame(3000, $booking->caregiver_gross_rate_cents);
        $this->save($booking, '35');
        $this->assertFalse($pricing->hasUnappliedAgreement($booking->fresh()));
        $this->assertSame(2200, $booking->fresh()->family_care_rate_cents);
    }

    public function test_existing_applicants_keep_higher_offer_and_new_applicants_receive_new_rate(): void
    {
        [$request, $caregiver] = $this->scenario();
        $this->save($request, '35');
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 35]);
        $this->save($request->fresh(), '25');
        $newCaregiver = User::factory()->create(['role' => 'caregiver']);
        $pricing = app(MarketplacePricing::class);
        $this->assertSame(3500, $pricing->caregiverQuoteForRequest($request->fresh(), $caregiver->id)['caregiver_gross_rate_cents']);
        $this->assertSame(2500, $pricing->caregiverQuoteForRequest($request->fresh(), $newCaregiver->id)['caregiver_gross_rate_cents']);
        $booking = $this->book($request->fresh(), $caregiver, $application);
        $this->assertSame(3500, $booking->caregiver_gross_rate_cents);
    }

    public function test_preexisting_offer_without_snapshot_is_frozen_before_price_change(): void
    {
        [$request, $caregiver] = $this->scenario();
        $offer = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 999]);
        DB::table('care_request_applications')->where('id', $offer->id)->update(['caregiver_accepted_rate_cents' => null, 'caregiver_accepted_fee_policy' => null]);
        $this->save($request, '20');
        $this->assertSame(2700, $offer->fresh()->caregiver_accepted_rate_cents);
    }

    public function test_booked_increase_preserves_authorization_and_rejects_reduction(): void
    {
        [$request, $caregiver] = $this->scenario();
        $booking = $this->book($request, $caregiver);
        $payment = $this->payment($booking);
        $payment->update(['status' => 'authorized', 'amount_authorized_cents' => 14000, 'stripe_payment_intent_id' => 'pi_original']);
        $this->save($booking, '35');
        $this->assertSame(3500, $booking->fresh()->caregiver_gross_rate_cents);
        $this->assertSame(14000, $payment->fresh()->amount_authorized_cents);
        $this->assertSame('pi_original', $payment->fresh()->stripe_payment_intent_id);
        $this->expectException(ValidationException::class);
        $this->save($booking->fresh(), null);
    }

    public function test_stale_save_cannot_overwrite_and_completed_visit_is_locked(): void
    {
        [$request, $caregiver] = $this->scenario();
        $booking = $this->book($request, $caregiver);
        $version = app(CaregiverPayService::class)->version($booking);
        $this->save($booking, '32');
        try {
            app(CaregiverPayService::class)->save($this->actor(), $booking, '33', $version);
            $this->fail('Stale save accepted');
        } catch (ValidationException) {
            $this->assertSame(3200, $booking->fresh()->caregiver_gross_rate_cents);
        }
        $booking->refresh()->update(['status' => 'completed', 'worked_minutes' => 240]);
        $this->expectException(ValidationException::class);
        $this->save($booking->fresh(), '34');
    }

    public function test_active_increase_uses_entire_visit_and_duplicate_save_is_a_noop(): void
    {
        [$request, $caregiver] = $this->scenario();
        $booking = $this->book($request, $caregiver);
        $booking->update(['status' => 'in_progress', 'started_at' => now()->subHour()]);
        $this->save($booking, '35');
        $this->save($booking->fresh(), '35');
        $this->assertSame(14000, app(MarketplacePricing::class)->quoteForCurrentBooking($booking->fresh(), 240)['caregiver_gross_amount_cents']);
        $this->assertDatabaseCount('caregiver_pay_changes', 1);
    }

    public function test_cs_can_save_from_panel_and_sdr_cannot_access_it(): void
    {
        [$request] = $this->scenario();
        Livewire::actingAs($this->actor())->test(CaregiverPay::class, ['careRequest' => $request->id])->call('edit')
            ->assertSee('Family price')->set('amount', '35.50')->call('save')->assertHasNoErrors();
        $this->assertSame(3550, (int) $request->fresh()->caregiver_pay_override_cents);
        Livewire::actingAs(User::factory()->create(['role' => 'sdr']))->test(CaregiverPay::class, ['careRequest' => $request->id])->assertForbidden();
    }

    public function test_card_transfers_use_charge_capacity_and_platform_funds_once(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $service = app(ShiftEarningsTransferService::class);
        $service->transfer($payment, collect([$charge]));
        $service->transfer($payment->fresh(), collect([$charge]));
        $transfers = $payment->operations()->where('type', 'transfer')->get();
        $this->assertCount(2, $transfers);
        $this->assertSame(12400, (int) $transfers->firstWhere('metadata.funding_source', 'charge')?->amount_cents);
        $this->assertSame(1200, (int) $transfers->firstWhere('metadata.funding_source', 'platform')?->amount_cents);
        $this->assertSame(13600, (int) $transfers->sum('amount_cents'));
        $this->assertSame('transferred', $payment->fresh()->status);
    }

    public function test_insufficient_platform_balance_retains_entitlement_and_retries_only_remainder(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $stripe = Mockery::mock(StripeClient::class);
        $stripe->shouldReceive('findBookingShiftTransfers')->andReturn([]);
        $stripe->shouldReceive('findShiftTransfer')->andReturnNull();
        $attempts = [];
        $stripe->shouldReceive('createShiftTransfer')->andReturnUsing(function ($destination, $amount, $currency, $source, $group, $metadata, $key) use (&$attempts) {
            $attempts[] = [$source, $amount, $key];
            if ($source === null && count($attempts) === 2) {
                throw new \App\Exceptions\Payments\DefinitiveTransferFailure('Insufficient LoLo balance');
            }

            return ['id' => 'tr_'.count($attempts), 'amount' => $amount, 'currency' => $currency, 'destination' => $destination, 'source_transaction' => $source];
        });
        $service = new ShiftEarningsTransferService($stripe);
        $service->transfer($payment, collect([$charge]));
        $this->assertSame('transfer_failed', $payment->fresh()->status);
        $this->assertSame(13600, $payment->fresh()->caregiver_amount_cents);
        $service->transfer($payment->fresh(), collect([$charge]));
        $this->assertCount(3, $attempts);
        $this->assertSame([null, 1200], array_slice($attempts[2], 0, 2));
        $this->assertSame('transferred', $payment->fresh()->status);
    }

    public function test_unknown_transfer_is_recovered_without_second_provider_creation(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $stripe = Mockery::mock(StripeClient::class);
        $stripe->shouldReceive('findBookingShiftTransfers')->andReturn([]);
        $transfers = [];
        $stripe->shouldReceive('createShiftTransfer')->twice()->andReturnUsing(function ($destination, $amount, $currency, $source, $group, $metadata) use (&$transfers) {
            $result = ['id' => 'tr_'.$metadata['funding_source'], 'amount' => $amount, 'currency' => $currency, 'destination' => $destination, 'source_transaction' => $source];
            $transfers[$metadata['shift_pay_key']] = $result;
            if ($source !== null) {
                throw new \App\Exceptions\Payments\PaymentException('Timed out after transfer');
            }

            return $result;
        });
        // Capture the mutable provider store by reference for reconciliation.
        $stripe->shouldReceive('findShiftTransfer')->andReturnUsing(function ($destination, $fingerprint) use (&$transfers) {
            return $transfers[$fingerprint] ?? null;
        });
        $service = new ShiftEarningsTransferService($stripe);
        $service->transfer($payment, collect([$charge]));
        $service->transfer($payment->fresh(), collect([$charge]));
        $this->assertSame('transferred', $payment->fresh()->status);
        $this->assertDatabaseCount('caregiver_pay_changes', 1);
    }

    public function test_prepaid_override_keeps_minutes_and_eligibility_and_settles_custom_gross(): void
    {
        config(['care_hours.enabled' => true]);
        [$request, $caregiver] = $this->scenario();
        $booking = $this->book($request, $caregiver);
        $account = app(\App\Services\CareHours\ManualCareHourCreditService::class)->credit($this->actor(), $request->family, [
            'request_key' => (string) \Illuminate\Support\Str::uuid(), 'hours' => 4, 'amount' => 124,
            'reference' => 'offline-test-payment', 'reason' => 'Verified received payment', 'processing_fee' => 0]);
        $funding = app(\App\Services\CareHours\PrepaidBookingFundingService::class);
        $record = $funding->selectForBooking($booking, $account, $request->family);
        $funding->prepare($booking);
        $before = $account->balance();
        $this->save($booking->fresh(), '35');
        $this->assertSame($before, $account->balance());
        $this->assertSame('ready', $record->fresh()->status);
        $booking->refresh()->update(['status' => 'completed', 'worked_minutes' => 240, 'completed_at' => now()]);
        $this->travelBack();
        $settlement = app(\App\Services\CareHours\PrepaidBookingSettlementService::class)->settle($booking->fresh());
        $settlement = app(\App\Services\CareHours\PrepaidBookingSettlementService::class)->reconcile($settlement);
        $this->assertSame(240, $account->balance()['used_minutes']);
        $this->assertSame(14000, $settlement->caregiver_gross_cents);
        $this->assertSame(240, $settlement->prepaid_minutes);
        $this->assertSame(0, $settlement->card_minutes);
        $this->assertDatabaseCount('care_booking_payments', 0);
    }

    public function test_finalized_ledger_records_negative_margin_and_goodwill_refund_keeps_pay(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $payment->operations()->create(['care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
            'financial_reference' => $payment->financial_reference, 'parent_operation_id' => $charge->id,
            'type' => 'processing_fee', 'status' => 'succeeded', 'amount_cents' => 400, 'currency' => 'usd',
            'stripe_object_id' => 'txn_test_fee', 'idempotency_key' => 'fee:'.$payment->id]);
        $service = app(BookingPaymentV2Service::class);
        $result = $service->finalizeFeesAndTransfers($payment);
        $this->assertSame(-1600, $result->platform_margin_cents);
        $this->assertSame(1600, $result->platform_contribution_cents);
        $this->assertSame(13600, $result->caregiver_amount_cents);
        $this->assertSame('transferred', $result->status);
        $service->refund($result->booking, $result, 3100, 'requested_by_customer');
        $this->assertSame(0, (int) $payment->operations()->where('type', 'transfer_reversal')->sum('amount_cents'));
        $this->assertSame(3100, $payment->fresh()->amount_refunded_cents);
    }

    public function test_exact_refund_adjustment_reverses_both_funding_parts_without_repaying_them(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $payment->operations()->create(['care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
            'financial_reference' => $payment->financial_reference, 'parent_operation_id' => $charge->id,
            'type' => 'processing_fee', 'status' => 'succeeded', 'amount_cents' => 400, 'currency' => 'usd',
            'stripe_object_id' => 'txn_test_fee', 'idempotency_key' => 'fee:'.$payment->id]);
        app(ShiftEarningsTransferService::class)->transfer($payment, collect([$charge]));
        app(BookingPaymentV2Service::class)->refund($payment->booking, $payment->fresh(), 12400, 'requested_by_customer', 13600, 'corrected-hours');
        $this->assertSame(13600, (int) $payment->operations()->where('type', 'transfer_reversal')->where('status', 'succeeded')->sum('amount_cents'));
        app(ShiftEarningsTransferService::class)->transfer($payment->fresh(), collect([$charge]));
        $this->assertSame(2, $payment->operations()->where('type', 'transfer')->count());
    }

    public function test_provider_receipts_survive_lost_local_records_and_a_later_fee_credit(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $payment->update(['caregiver_amount_cents' => 13700]);
        $receipts = collect(['charge' => 12400, 'platform' => 1200])->map(function ($amount, $funding) use ($payment, $charge) {
            return ['id' => 'tr_recovered_'.$funding, 'amount' => $amount, 'currency' => 'usd', 'destination' => 'acct_pay_test',
                'source_transaction' => $funding === 'charge' ? $charge->stripe_object_id : null,
                'metadata' => ['shift_pay_key' => 'old-key-'.$funding, 'care_booking_id' => (string) $payment->care_booking_id,
                    'financial_reference' => $payment->financial_reference, 'funding_source' => $funding, 'family_charge_id' => $charge->stripe_object_id]];
        })->values()->all();
        $stripe = Mockery::mock(StripeClient::class);
        $stripe->shouldReceive('findBookingShiftTransfers')->twice()->andReturn($receipts);
        $stripe->shouldReceive('findShiftTransfer')->once()->andReturnNull();
        $stripe->shouldReceive('createShiftTransfer')->once()->andReturnUsing(function ($destination, $amount, $currency, $source) {
            $this->assertSame(100, $amount);
            $this->assertNull($source);

            return ['id' => 'tr_credit', 'amount' => $amount, 'currency' => $currency, 'destination' => $destination, 'source_transaction' => null];
        });
        $service = new ShiftEarningsTransferService($stripe);
        $service->transfer($payment, collect([$charge]));
        $service->transfer($payment->fresh(), collect([$charge]));
        $this->assertSame(13700, (int) $payment->operations()->where('type', 'transfer')->sum('amount_cents'));
        $this->assertSame(3, $payment->operations()->where('type', 'transfer')->count());
        $this->assertSame('transferred', $payment->fresh()->status);
    }

    public function test_external_refund_webhook_does_not_reduce_custom_caregiver_pay_on_replay(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $payment->operations()->create(['care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
            'financial_reference' => $payment->financial_reference, 'parent_operation_id' => $charge->id,
            'type' => 'processing_fee', 'status' => 'succeeded', 'amount_cents' => 400, 'currency' => 'usd',
            'stripe_object_id' => 'txn_test_fee', 'idempotency_key' => 'fee:'.$payment->id]);
        $service = app(BookingPaymentV2Service::class);
        $service->finalizeFeesAndTransfers($payment);
        $refund = ['id' => 're_external', 'charge' => $charge->stripe_object_id, 'status' => 'succeeded', 'amount' => 3100,
            'balance_transaction' => ['id' => 'txn_external_refund', 'reporting_category' => 'refund', 'fee' => 0]];
        $this->assertTrue($service->handleRefund($refund));
        $this->assertTrue($service->handleRefund($refund));
        $this->assertSame(3100, $payment->fresh()->amount_refunded_cents);
        $this->assertSame(0, $payment->operations()->where('type', 'transfer_reversal')->count());
        $this->assertSame(2, $payment->operations()->where('type', 'transfer')->count());
    }

    public function test_invited_caregiver_retains_pay_and_processing_policy_after_advertised_rate_decreases(): void
    {
        [$request, $caregiver] = $this->scenario();
        $this->save($request, '35');
        $invitation = $request->invitations()->create(['caregiver_user_id' => $caregiver->id, 'family_user_id' => $request->family_user_id, 'invited_by_user_id' => $request->family_user_id, 'status' => 'pending']);
        $invitation->forceFill(['caregiver_accepted_fee_policy' => CarePricingAgreement::PLATFORM_PAYS_PROCESSING])->save();
        $this->save($request->fresh(), '25');
        $quote = app(MarketplacePricing::class)->caregiverQuoteForRequest($request->fresh(), $caregiver->id);
        $this->assertSame(3500, $quote['caregiver_gross_rate_cents']);
        $this->assertSame(CarePricingAgreement::PLATFORM_PAYS_PROCESSING, $quote['caregiver_fee_policy']);
    }

    public function test_old_unknown_transfer_never_gets_a_new_creation_attempt(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $payment->operations()->create(['care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
            'financial_reference' => $payment->financial_reference, 'parent_operation_id' => $charge->id,
            'type' => 'transfer', 'status' => 'failed', 'amount_cents' => 12400, 'currency' => 'usd', 'idempotency_key' => 'unknown-transfer',
            'metadata' => ['shift_pay' => true, 'funding_source' => 'charge', 'destination' => 'acct_pay_test', 'source_charge_id' => 'ch_pay_test',
                'attempted_at' => now()->subDays(2)->toIso8601String()]]);
        $stripe = Mockery::mock(StripeClient::class);
        $stripe->shouldReceive('findBookingShiftTransfers')->andReturn([]);
        $stripe->shouldReceive('findShiftTransfer')->once()->andReturnNull();
        $stripe->shouldNotReceive('createShiftTransfer');
        (new ShiftEarningsTransferService($stripe))->transfer($payment, collect([$charge]));
        $this->assertSame('transfer_failed', $payment->fresh()->status);
        $this->assertStringContainsString('uncertain', $payment->fresh()->last_error);
    }

    public function test_changed_earnings_do_not_send_an_obsolete_pending_reservation(): void
    {
        [$payment, $charge] = $this->fundedPayment();
        $payment->operations()->create(['care_booking_id' => $payment->care_booking_id, 'family_account_id' => $payment->family_account_id,
            'financial_reference' => $payment->financial_reference, 'parent_operation_id' => $charge->id,
            'type' => 'transfer', 'status' => 'failed', 'amount_cents' => 13600, 'currency' => 'usd', 'idempotency_key' => 'stale-reservation',
            'metadata' => ['shift_pay' => true, 'funding_source' => 'platform', 'destination' => 'acct_pay_test']]);
        $payment->update(['caregiver_amount_cents' => 13000]);
        $stripe = Mockery::mock(StripeClient::class);
        $stripe->shouldReceive('findBookingShiftTransfers')->once()->andReturn([]);
        $stripe->shouldNotReceive('createShiftTransfer');
        (new ShiftEarningsTransferService($stripe))->transfer($payment->fresh(), collect([$charge]));
        $this->assertSame('transfer_failed', $payment->fresh()->status);
        $this->assertStringContainsString('reservation', $payment->fresh()->last_error);
    }

    public function test_customer_cannot_receive_caregiver_rate_as_a_proposed_family_price(): void
    {
        [$request, $caregiver] = $this->scenario();
        $this->save($request, '35');
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 35]);
        $context = app(\App\Services\Notifications\MarketplaceNotificationContextBuilder::class)->enrich($request->family,
            \App\Support\MarketplaceEvent::NEW_APPLICANT, 'New application', 'A caregiver applied.', [], $application);
        $this->assertStringNotContainsString('Proposed rate', json_encode($context));
        $this->assertStringNotContainsString('$35', json_encode($context));
        $this->actingAs($this->actor())->get(route('customer-care.caregiver-pay-guide'))->assertOk()->assertSee('Care Assistance')->assertSee('gross hourly rate');
    }

    private function actor(): User
    {
        return User::factory()->create(['role' => 'customer_success']);
    }

    private function save($target, ?string $amount): void
    {
        $service = app(CaregiverPayService::class);
        $service->save($this->actor(), $target, $amount, $service->version($target));
    }

    private function scenario(): array
    {
        $request = CareRequest::create(['family_user_id' => User::factory()->create(['role' => 'family'])->id,
            'title' => 'Care', 'status' => 'open', 'request_type' => 'one_time', 'requested_start_at' => now()->addDay(),
            'requested_end_at' => now()->addDay()->addHours(4), 'address_line1' => '123 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'platform_hourly_rate' => 27,
            'stripe_connect_account_id' => 'acct_pay_test', 'stripe_connect_onboarding_completed_at' => now(),
            'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true, 'screening_initial_approved_at' => now()]);

        return [$request, $caregiver];
    }

    private function book(CareRequest $request, User $caregiver, $application = null): CareBooking
    {
        $application ??= $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 27]);
        $request->update(['status' => 'filled']);

        return CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $request->family_user_id, 'caregiver_user_id' => $caregiver->id, 'status' => 'scheduled',
            'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at, 'expected_minutes' => 240]);
    }

    private function payment(CareBooking $booking): CareBookingPayment
    {
        return CareBookingPayment::create(['care_booking_id' => $booking->id, 'family_user_id' => $booking->family_user_id,
            'caregiver_user_id' => $booking->caregiver_user_id, 'status' => 'draft', 'currency' => 'usd',
            ...app(BookingPaymentV2Service::class)->paymentSnapshotAttributes($booking)]);
    }

    private function fundedPayment(): array
    {
        [$request, $caregiver] = $this->scenario();
        $booking = $this->book($request, $caregiver);
        $this->save($booking, '35');
        $booking->refresh()->update(['status' => 'completed', 'worked_minutes' => 240]);
        $payment = $this->payment($booking->fresh());
        $payment->update(['status' => 'captured', 'amount_captured_cents' => 12400, 'caregiver_gross_amount_cents' => 14000, 'caregiver_amount_cents' => 13600]);
        $charge = $payment->operations()->create(['care_booking_id' => $booking->id, 'family_account_id' => $booking->family_account_id,
            'financial_reference' => $booking->financial_reference, 'type' => 'charge', 'status' => 'succeeded',
            'amount_cents' => 12400, 'currency' => 'usd', 'stripe_object_id' => 'ch_pay_test', 'idempotency_key' => 'charge:'.$payment->id]);

        return [$payment, $charge];
    }
}
