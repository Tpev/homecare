<?php

namespace Tests\Feature\Booking;

use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\User;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\BookingPaymentV2Service;
use App\Services\Payments\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AutoApproveTimesheetsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_visit_captures_and_pays_once_even_if_confirmation_is_later_cleared(): void
    {
        [$booking, $payment] = $this->createCompletedBooking();
        CaregiverProfile::create([
            'user_id' => $booking->caregiver_user_id, 'platform_hourly_rate' => 27, 'status' => 'active',
            'stripe_connect_account_id' => 'acct_caregiver', 'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true,
        ]);
        $booking->update(['pricing_version' => '2026-08-v2', 'family_care_rate_cents' => 3000,
            'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2700,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction']);
        $booking->forceFill(['caregiver_pay_key' => (string) \Illuminate\Support\Str::uuid()])->save();
        $payment->update(['pricing_version' => $booking->pricing_version, 'financial_reference' => $booking->financial_reference,
            'stripe_transfer_group' => 'visit_once']);
        $stripe = $this->mock(StripeClient::class);
        $stripe->shouldReceive('currency')->andReturn('usd');
        $stripe->shouldReceive('retrievePaymentIntent')->once()->with($payment->stripe_payment_intent_id)
            ->andReturn($this->hold($payment));
        $stripe->shouldReceive('capturePaymentIntent')->once()->andReturnUsing(function ($id, $amount, $key) use ($payment) {
            $this->assertSame($payment->stripe_payment_intent_id, $id);
            $this->assertNotEmpty($key);

            return ['id' => $id, 'status' => 'succeeded', 'amount_received' => $amount, 'latest_charge_id' => 'ch_once',
                'balance_transaction_id' => 'txn_once', 'processing_fee_cents' => 210, 'fee_finalized' => true];
        });
        $stripe->shouldNotReceive('createAndConfirmCharge', 'createManualAuthorizationIntent', 'cancelPaymentIntent');
        $stripe->shouldReceive('retrievePaymentIntentFinancials')->andReturn([
            'balance_transaction_id' => 'txn_once', 'processing_fee_cents' => 210, 'fee_finalized' => true,
        ]);
        $stripe->shouldReceive('findBookingShiftTransfers')->andReturn([]);
        $stripe->shouldReceive('findShiftTransfer')->andReturnNull();
        $stripe->shouldReceive('createShiftTransfer')->once()->andReturnUsing(function ($destination, $amount, $currency, $source) {
            $this->assertSame('ch_once', $source);

            return ['id' => 'tr_once', 'destination' => $destination, 'amount' => $amount,
                'currency' => $currency, 'source_transaction' => $source];
        });
        app(BookingPaymentV2Service::class)->recordAuthorization($payment);

        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 1 timesheet(s).');
        $this->assertNotNull($booking->fresh()->family_confirmed_at);
        $this->assertSame('tr_once', $payment->fresh()->stripe_transfer_id);
        $booking->update(['family_confirmed_at' => null]);
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        $this->assertSame(1, $booking->paymentOperations()->where('type', 'charge')->count());
        $this->assertSame(1, $booking->paymentOperations()->where('type', 'transfer')->count());
    }

    public function test_provider_mismatch_prior_capture_or_expiry_and_ambiguous_capture_are_never_retried(): void
    {
        $stripe = $this->mock(StripeClient::class);
        $stripe->shouldNotReceive('createAndConfirmCharge', 'createManualAuthorization', 'createManualAuthorizationIntent',
            'createTransfer', 'createShiftTransfer', 'cancelPaymentIntent');
        foreach ([
            ['status' => 'succeeded', 'amount_received' => 7200, 'amount_capturable' => 0],
            ['status' => 'canceled'], ['customer_id' => 'cus_VhgDd2sPk6u5ct'], ['care_booking_id' => 999],
            ['authorization_expires_at' => now()->subHour()], ['amount_received' => 500], [],
        ] as $changes) {
            [$booking, $payment] = $this->createCompletedBooking();
            $stripe->shouldReceive('retrievePaymentIntent')->once()->with($payment->stripe_payment_intent_id)
                ->andReturn(array_replace($this->hold($payment), $changes));
        }
        $stripe->shouldReceive('capturePaymentIntent')->once()
            ->with($payment->stripe_payment_intent_id, Mockery::any(), Mockery::any())
            ->andThrow(new \RuntimeException('Connection lost after request'));
        $this->artisan('homecare:auto-approve-timesheets')->assertFailed()
            ->expectsOutputToContain('7 timesheet(s) still need payment/support attention');
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        $this->assertSame(0, CareBooking::whereNotNull('family_confirmed_at')->count());
    }

    private function hold(CareBookingPayment $payment): array
    {
        return [
            'id' => $payment->stripe_payment_intent_id, 'status' => 'requires_capture', 'currency' => 'usd',
            'care_booking_id' => $payment->care_booking_id, 'customer_id' => 'cus_test', 'payment_method_id' => 'pm_test',
            'amount' => 7200, 'amount_received' => 0, 'amount_capturable' => 7200, 'capture_method' => 'manual',
        ];
    }

    public function test_command_auto_approves_timesheet_after_24_hours(): void
    {
        [$booking, $payment] = $this->createCompletedBooking([
            'timesheet_submitted_at' => now()->subHours(25),
        ]);

        $this->mock(BookingPaymentService::class, function ($mock) use ($booking, $payment): void {
            $mock->shouldReceive('canRetryAuthorization')->andReturn(false);
            $mock->shouldReceive('captureForBooking')
                ->once()
                ->with(Mockery::on(fn (CareBooking $capturedBooking): bool => $capturedBooking->id === $booking->id), true, null, true)
                ->andReturn($payment);
        });

        $this->artisan('homecare:auto-approve-timesheets --dry-run')->assertSuccessful()
            ->expectsOutputToContain('1 local candidate');
        $this->assertNull($booking->fresh()->auto_approval_attempted_at);
        $this->artisan('homecare:auto-approve-timesheets')
            ->assertExitCode(0);

        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        $this->assertNotNull($booking->fresh()->auto_approval_attempted_at);
        $this->assertNotNull($booking->fresh()?->family_confirmed_at);
        $this->assertDatabaseHas('care_booking_events', [
            'care_booking_id' => $booking->id,
            'actor_role' => 'system',
            'event_type' => 'timesheet_auto_confirmed_after_24h',
        ]);
    }

    public function test_broken_lookup_does_not_starve_later_bookings_or_approve_the_failed_visit(): void
    {
        [$first] = $this->createCompletedBooking(['timesheet_submitted_at' => now()->subHours(26)]);
        [$second, $payment] = $this->createCompletedBooking();
        $this->mock(BookingPaymentService::class, function ($mock) use ($first, $second, $payment): void {
            $mock->shouldReceive('canRetryAuthorization')->andReturn(false);
            $mock->shouldReceive('captureForBooking')->once()->with(Mockery::on(fn ($b) => $b->is($first)), true, null, true)
                ->andThrow(\Stripe\Exception\InvalidRequestException::factory('No such payment_intent', 404));
            $mock->shouldReceive('captureForBooking')->once()->with(Mockery::on(fn ($b) => $b->is($second)), true, null, true)
                ->andReturn($payment);
        });

        $this->artisan('homecare:auto-approve-timesheets')->assertFailed()
            ->expectsOutputToContain('Booking #'.$first->id.' needs manual review')
            ->expectsOutputToContain('Auto-approved booking #'.$second->id);
        $this->assertNull($first->fresh()->family_confirmed_at);
        $this->assertNotNull($second->fresh()->family_confirmed_at);
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        $this->assertNotNull($first->fresh()->auto_approval_attempted_at);
    }

    public function test_scheduler_never_renews_a_cancelled_or_expired_hold_or_charges_zero_worked_minutes(): void
    {
        [$old, $cancelled] = $this->createCompletedBooking();
        $cancelled->update(['status' => 'cancelled']);
        [$expired, $hold] = $this->createCompletedBooking();
        $hold->update(['authorization_expires_at' => now()->subHour()]);
        [$zero] = $this->createCompletedBooking(['worked_minutes' => 0]);
        $this->mock(\App\Services\Payments\StripeClient::class, function ($stripe): void {
            $stripe->shouldNotReceive('capturePaymentIntent', 'createManualAuthorization', 'createAndConfirmCharge');
        });
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()
            ->expectsOutput('Auto-approved 0 timesheet(s).');
        foreach ([$old, $expired, $zero] as $booking) {
            $this->assertNull($booking->fresh()->auto_approval_attempted_at);
            $this->assertNull($booking->fresh()->family_confirmed_at);
        }
    }

    public function test_pre_rollout_resubmissions_backdated_and_recent_visits_never_enter_the_queue(): void
    {
        [$old] = $this->createCompletedBooking();
        $old->forceFill(['auto_approval_enrolled_at' => null])->save();
        $old->update(['timesheet_submitted_at' => now()->subHours(24)]);
        [$backdated] = $this->createCompletedBooking();
        $backdated->forceFill(['auto_approval_enrolled_at' => now()->subHours(27)])->save();
        [$recent] = $this->createCompletedBooking(['timesheet_submitted_at' => now()->subHours(23)]);
        $this->mock(StripeClient::class)->shouldNotReceive('retrievePaymentIntent', 'capturePaymentIntent');
        $this->artisan('homecare:auto-approve-timesheets --dry-run')->assertSuccessful()->expectsOutputToContain('0 local candidate');
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        foreach ([$old, $backdated, $recent] as $booking) {
            $this->assertNull($booking->fresh()->auto_approval_attempted_at);
            $this->assertNull($booking->fresh()->family_confirmed_at);
        }
    }

    public function test_invoice_only_and_already_charged_or_paid_even_if_still_authorized_are_skipped(): void
    {
        [$timothy, $invoice] = $this->createCompletedBooking();
        $timothy->familyAccount->update(['stripe_customer_id' => 'cus_VhgDd2sPk6u5ct']);
        $invoice->update(['stripe_customer_id' => 'cus_VhgDd2sPk6u5ct']);
        [$charged, $charge] = $this->createCompletedBooking();
        $charge->update(['amount_captured_cents' => 100]);
        [$paid, $transfer] = $this->createCompletedBooking();
        $transfer->update(['stripe_transfer_id' => 'tr_already_paid']);
        $this->mock(StripeClient::class)->shouldNotReceive('retrievePaymentIntent', 'capturePaymentIntent', 'createAndConfirmCharge', 'createTransfer');
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        foreach ([$timothy, $charged, $paid] as $booking) {
            $this->assertNull($booking->fresh()->auto_approval_attempted_at);
            $this->assertNull($booking->fresh()->family_confirmed_at);
        }
    }

    public function test_command_skips_disputed_timesheets(): void
    {
        [$booking] = $this->createCompletedBooking([
            'timesheet_submitted_at' => now()->subHours(25),
            'dispute_opened_at' => now()->subHour(),
            'dispute_status' => 'open',
        ]);

        $this->mock(BookingPaymentService::class, function ($mock): void {
            $mock->shouldNotReceive('captureForBooking');
        });

        $this->artisan('homecare:auto-approve-timesheets')
            ->assertExitCode(0);

        $this->assertNull($booking->fresh()?->family_confirmed_at);
    }

    public function test_overlapping_record_or_insufficient_hold_cannot_start_a_second_charge(): void
    {
        [$visit] = $this->createCompletedBooking();
        [$overlap] = $this->createCompletedBooking();
        $overlap->forceFill(['family_account_id' => $visit->family_account_id,
            'family_user_id' => $visit->family_user_id, 'caregiver_user_id' => $visit->caregiver_user_id,
            'family_confirmed_at' => now()])->save();
        [$short, $payment] = $this->createCompletedBooking();
        $payment->update(['amount_authorized_cents' => 100]);
        $this->mock(StripeClient::class)->shouldNotReceive('retrievePaymentIntent', 'capturePaymentIntent',
            'createAndConfirmCharge', 'createManualAuthorization', 'createShiftTransfer');
        $this->artisan('homecare:auto-approve-timesheets')->assertFailed()
            ->expectsOutputToContain('Automatic approval requires an active hold covering the full visit.');
        $this->assertNull($visit->fresh()->auto_approval_attempted_at);
        $this->assertNull($short->fresh()->family_confirmed_at);
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
    }

    public function test_another_worker_claiming_the_visit_between_selection_and_update_wins(): void
    {
        [$booking] = $this->createCompletedBooking();
        $this->mock(BookingPaymentService::class, function ($payments) use ($booking): void {
            $payments->shouldReceive('canRetryAuthorization')->once()->andReturnUsing(function () use ($booking) {
                CareBooking::whereKey($booking->id)->update(['auto_approval_attempted_at' => now()]);

                return false;
            });
            $payments->shouldNotReceive('captureForBooking');
        });
        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful()->expectsOutput('Auto-approved 0 timesheet(s).');
        $this->assertNull($booking->fresh()->family_confirmed_at);
    }

    /**
     * @param  array<string, mixed>  $bookingOverrides
     * @return array{0: CareBooking, 1: CareBookingPayment}
     */
    private function createCompletedBooking(array $bookingOverrides = []): array
    {
        $family = User::factory()->create(['role' => 'family']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);

        $request = CareRequest::query()->create([
            'family_user_id' => $family->id,
            'title' => 'Auto approval test request',
            'status' => CareRequest::STATUS_FILLED,
            'request_type' => CareRequest::TYPE_ONE_TIME,
            'requested_start_at' => now()->subDays(2)->setTime(10, 0),
            'requested_end_at' => now()->subDays(2)->setTime(12, 0),
            'address_line1' => '123 Test St',
            'city' => 'Durham',
            'state' => 'NC',
            'zip' => '27703',
        ]);

        $application = CareRequestApplication::query()->create([
            'care_request_id' => $request->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareRequestApplication::STATUS_HIRED,
            'proposed_rate' => 30,
        ]);

        $request->familyAccount->update(['stripe_customer_id' => 'cus_test']);
        $booking = $this->travelTo(now()->subDays(4), fn () => CareBooking::query()->create([
            'care_request_id' => $request->id,
            'care_request_application_id' => $application->id,
            'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareBooking::STATUS_SCHEDULED,
            'scheduled_start_at' => $request->requested_start_at,
            'scheduled_end_at' => $request->requested_end_at,
        ]));
        $booking->update(array_merge([
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => $request->requested_start_at,
            'completed_at' => $request->requested_end_at,
            'timesheet_submitted_at' => now()->subHours(25),
            'worked_minutes' => 120,
            'dispute_status' => 'none',
        ], $bookingOverrides));

        $payment = CareBookingPayment::query()->create([
            'care_booking_id' => $booking->id,
            'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareBookingPayment::STATUS_AUTHORIZED,
            'currency' => 'usd',
            'stripe_customer_id' => 'cus_test',
            'stripe_payment_method_id' => 'pm_test',
            'stripe_payment_intent_id' => 'pi_test_'.$booking->id,
            'amount_authorized_cents' => 7200,
            'authorized_at' => now()->subDays(2),
        ]);

        return [$booking, $payment];
    }
}
