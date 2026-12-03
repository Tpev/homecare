<?php

namespace Tests\Feature\CustomerCare;

use App\Jobs\ReleaseRemovedRequestPayment;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareBookingTimeCorrection;
use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\CareHours\ManualCareHourCreditService;
use App\Services\CustomerCare\ManagedCareRequestRemovalService;
use App\Services\CustomerCare\ManagedCareService;
use App\Services\Payments\BookingPaymentService;
use App\Services\RegularCare\CarePlanOccurrenceService;
use App\Services\RegularCare\CarePlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManagedCareRequestRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(12, 0));
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        config(['marketplace.caregiver_prelaunch_mode' => false]);
    }

    public static function permittedStaff(): array
    {
        return [
            [['role' => 'admin']],
            [['role' => 'customer_success']],
            [['role' => 'sdr', 'email' => 'customer-success@carelolo.com']],
        ];
    }

    #[DataProvider('permittedStaff')]
    public function test_one_confirmation_closes_posting_and_pending_outreach_without_a_required_note(array $attributes): void
    {
        $actor = User::factory()->create($attributes);
        $request = $this->request();
        $caregiver = $this->caregiver();
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 30]);
        $invitation = $request->invitations()->create(['family_user_id' => $request->family_user_id, 'caregiver_user_id' => $this->caregiver()->id, 'status' => 'pending']);
        $this->actingAs($actor)->get(route('customer-care.show', $request))->assertOk()
            ->assertSee('End care &amp; remove request', false)->assertSee('Note (optional)');

        $this->post(route('customer-care.action', $request), ['action' => 'end_and_remove'])
            ->assertSessionHasNoErrors()->assertRedirect(route('customer-care.customer', $request->family_user_id));
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertNotNull($request->fresh()->staff_archived_at);
        $this->assertSame('not_selected', $application->fresh()->status);
        $this->assertSame('cancelled', $invitation->fresh()->status);
        $this->post(route('customer-care.action', $request), ['action' => 'end_and_remove'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('customer_care_actions')->where('care_request_id', $request->id)->where('action', 'request_removed_with_care')->count());
        $this->get(route('customer-care.customer', $request->family_user_id))->assertDontSee($request->title);
        $this->get(route('customer-care.show', $request))->assertOk()->assertSee('outstanding payment or hours reviews are preserved');
        Notification::assertNotSentTo($request->family, \App\Notifications\MarketplaceEventNotification::class);
    }

    public function test_ended_plan_with_old_unstarted_visits_and_outstanding_reviews_can_be_removed(): void
    {
        [$request, $plan] = $this->recurring();
        $plan->update(['status' => 'ended', 'ended_at' => now()->subDay()]);
        $old = $plan->generatedBookings()->firstOrFail();
        $old->update(['scheduled_start_at' => now()->subDays(3), 'scheduled_end_at' => now()->subDays(3)->addHours(2)]);
        $completed = $plan->generatedBookings()->whereKeyNot($old->id)->firstOrFail();
        $completed->update(['status' => 'completed',
            'started_at' => now()->subDay()->subHours(2), 'completed_at' => now()->subDay(), 'worked_minutes' => 120,
            'dispute_status' => 'open', 'dispute_opened_at' => now(), 'dispute_reason' => 'Hours need review.']);
        $correction = $completed->timeCorrections()->create([
            'client_request_id' => (string) Str::uuid(), 'requester_user_id' => $completed->caregiver_user_id,
            'family_user_id' => $request->family_user_id, 'family_account_id' => $request->family_account_id,
            'version' => 1, 'status' => CareBookingTimeCorrection::STATUS_PENDING_FAMILY, 'submitted_at' => now(),
            'reason_code' => 'other', 'explanation' => 'Preserve this pending hours review.',
            'proposed_started_at' => now()->subDay()->subHours(2), 'proposed_completed_at' => now()->subDay(),
            'proposed_break_minutes' => 0, 'proposed_worked_minutes' => 120, 'original_snapshot' => [], 'financial_preview' => [],
        ]);
        $change = $old->changeRequests()->create(['requester_user_id' => $old->caregiver_user_id,
            'type' => 'cancel', 'status' => 'pending', 'reason' => 'Old cancellation still pending.']);
        $before = $completed->fresh()->getAttributes();
        $correctionBefore = $correction->fresh()->getAttributes();
        $actor = User::factory()->create(['role' => 'customer_success']);

        $this->actingAs($actor)->post(route('customer-care.action', $request), ['action' => 'end_and_remove'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($request->fresh()->staff_archived_at);
        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertSame('withdrawn', $change->fresh()->status);
        $this->assertSame($before, $completed->fresh()->getAttributes());
        $this->assertSame($correctionBefore, $correction->fresh()->getAttributes());
        Queue::assertPushed(ReleaseRemovedRequestPayment::class, fn ($job) => $job->bookingId === $old->id);
        $this->get(route('customer-care.show', ['careRequest' => $request, 'panel' => 'visits']))
            ->assertOk()->assertSee('Time correction #'.$correction->id);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_removal_ends_all_linked_schedules_and_prevents_new_visits(bool $shared): void
    {
        [$request, $plan] = $this->recurring($shared);
        $plan->update(['status' => 'payment_attention', 'resumes_on' => now()->addDay()]);
        $plan->scheduleChanges()->create(['requested_by_user_id' => $request->family_user_id,
            'type' => 'schedule', 'status' => 'pending', 'effective_on' => now()->addDay(),
            'current_schedule' => [], 'proposed_schedule' => []]);
        [$otherRequest, $otherPlan] = $this->recurring();
        app(ManagedCareRequestRemovalService::class)->remove(User::factory()->create(['role' => 'admin']), $request);
        $this->assertSame('ended', $plan->fresh()->status);
        $this->assertFalse(CarePlan::forSourceRequest($request)->whereNotIn('status', ['ended', 'cancelled', 'declined', 'expired'])->exists());
        $this->assertNull($plan->fresh()->resumes_on);
        $this->assertSame('cancelled', $plan->scheduleChanges()->firstOrFail()->status);
        $this->assertFalse($plan->generatedBookings()->where('status', 'scheduled')->exists());
        $count = CareBooking::count();
        app(CarePlanOccurrenceService::class)->materialize($plan);
        $this->assertSame($count, CareBooking::count());
        $this->assertNotSame('ended', $otherPlan->fresh()->status);
        $this->assertNull($otherRequest->fresh()->staff_archived_at);
        if ($shared) {
            $this->assertSame('ended', \App\Models\CareArrangement::findOrFail($plan->care_arrangement_id)->status);
            $this->assertNotNull($plan->sourceCareRequest->fresh()->staff_archived_at);
        }
        app(ManagedCareService::class)->restore(User::factory()->create(['role' => 'admin']), $request);
        $this->assertNull($request->fresh()->staff_archived_at);
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame('ended', $plan->fresh()->status);
    }

    public function test_running_care_stops_with_recorded_time_and_no_automatic_approval(): void
    {
        $request = $this->request(['status' => 'filled']);
        $booking = $this->booking($request, ['status' => 'paused', 'started_at' => now()->subHours(2),
            'paused_at' => now()->subMinutes(10), 'total_paused_seconds' => 300]);
        app(ManagedCareRequestRemovalService::class)->remove(User::factory()->create(['role' => 'admin']), $request);
        $booking->refresh();
        $this->assertSame('completed', $booking->status);
        $this->assertSame(105, $booking->worked_minutes);
        $this->assertNull($booking->paused_at);
        $this->assertNull($booking->family_confirmed_at);
        $this->assertNull($booking->cancelled_at);
        Queue::assertNotPushed(ReleaseRemovedRequestPayment::class);
        $this->travel(25)->hours();
        $this->mock(BookingPaymentService::class)->shouldNotReceive('captureForBooking');
        $this->artisan('homecare:auto-approve-timesheets')->expectsOutput('Auto-approved 0 timesheet(s).')->assertSuccessful();
        $this->assertNull($booking->fresh()->family_confirmed_at);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_prepaid_unused_hours_are_released_once_unless_under_review(bool $underReview): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $request = $this->request(['status' => 'filled']);
        $booking = $this->booking($request, ['expected_minutes' => 120, 'caregiver_gross_rate_cents' => 2700]);
        $account = app(ManualCareHourCreditService::class)->credit($actor, $request->family, [
            'request_key' => (string) Str::uuid(), 'hours' => 5, 'amount' => '155.00',
            'reference' => 'REMOVAL-TEST', 'reason' => 'Offline payment already received.',
        ]);
        $funding = app(\App\Services\CareHours\PrepaidBookingFundingService::class);
        $funding->selectForBooking($booking, $account, $actor);
        $funding->prepare($booking);
        if ($underReview) {
            $booking->update(['dispute_status' => 'open', 'dispute_opened_at' => now()]);
        }
        $this->assertSame(120, (int) $account->balance()['reserved_minutes']);
        $service = app(ManagedCareRequestRemovalService::class);
        $service->remove($actor, $request);
        $this->assertSame($underReview ? 120 : 0, (int) $account->balance()['reserved_minutes']);
        $this->assertSame($underReview ? 180 : 300, (int) $account->balance()['available_minutes']);
        $count = DB::table('care_hour_ledger_entries')->count();
        $service->remove($actor, $request);
        $this->assertSame($count, DB::table('care_hour_ledger_entries')->count());
        $this->assertDatabaseCount('care_hour_manual_credits', 1);
    }

    public function test_unrelated_sdr_and_revoked_accounts_cannot_use_the_new_action(): void
    {
        $request = $this->request();
        foreach (['sdr', 'family', 'caregiver', 'sales'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->post(route('customer-care.action', $request), ['action' => 'end_and_remove'])->assertStatus($role === 'family' ? 404 : 403);
        }
        $revoked = User::factory()->create(['role' => 'admin']);
        $revoked->forceFill(['access_revoked_at' => now()])->save();
        $this->actingAs($revoked)->post(route('customer-care.action', $request), ['action' => 'end_and_remove'])->assertRedirect('/')->assertSessionHasErrors();
        $this->assertNull($request->fresh()->staff_archived_at);
        $unmanaged = $this->request(['staff_managed' => false]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('customer-care.action', $unmanaged), ['action' => 'end_and_remove'])->assertForbidden();
    }

    public function test_payment_release_job_retries_failed_cancellation_and_preserves_captured_payments(): void
    {
        $booking = $this->booking($this->request(), ['status' => 'cancelled']);
        $payment = CareBookingPayment::create(['care_booking_id' => $booking->id,
            'family_user_id' => $booking->family_user_id, 'family_account_id' => $booking->family_account_id,
            'caregiver_user_id' => $booking->caregiver_user_id, 'status' => 'authorized', 'currency' => 'usd']);
        $job = new ReleaseRemovedRequestPayment($booking->id);
        $payments = $this->mock(BookingPaymentService::class);
        $payments->shouldReceive('cancelForBooking')->once();
        try {
            $job->handle($payments);
            $this->fail('A failed authorization release must remain retryable.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('awaiting release', $error->getMessage());
        }
        $payment->update(['status' => 'captured', 'amount_captured_cents' => 6000, 'captured_at' => now()]);
        $job->handle($payments);
        $this->assertSame('captured', $payment->fresh()->status);
        $this->assertSame(6000, $payment->fresh()->amount_captured_cents);
    }

    public function test_payment_release_job_cancels_authorizations_once(): void
    {
        $booking = $this->booking($this->request(), ['status' => 'cancelled']);
        $payment = CareBookingPayment::create(['care_booking_id' => $booking->id,
            'family_user_id' => $booking->family_user_id, 'family_account_id' => $booking->family_account_id,
            'caregiver_user_id' => $booking->caregiver_user_id, 'status' => 'authorized', 'currency' => 'usd']);
        $payments = $this->mock(BookingPaymentService::class);
        $payments->shouldReceive('cancelForBooking')->once()->andReturnUsing(fn () => $payment->update(['status' => 'cancelled']));
        $job = new ReleaseRemovedRequestPayment($booking->id);
        $job->handle($payments);
        $job->handle($payments);
        $this->assertSame('cancelled', $payment->fresh()->status);
    }

    private function request(array $attributes = []): CareRequest
    {
        return CareRequest::create(['family_user_id' => User::factory()->create(['role' => 'family'])->id,
            'title' => 'Removal test '.Str::uuid(), 'status' => 'open', 'staff_managed' => true,
            'request_type' => 'one_time', 'requested_start_at' => now()->addDay(), 'requested_end_at' => now()->addDay()->addHours(2),
            'address_line1' => '123 Test Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601', ...$attributes]);
    }

    private function caregiver(): User
    {
        $user = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $user->id, 'status' => 'active', 'screening_initial_approved_at' => now(), 'platform_hourly_rate' => 30]);

        return $user;
    }

    private function booking(CareRequest $request, array $attributes = []): CareBooking
    {
        return CareBooking::create(['care_request_id' => $request->id, 'family_user_id' => $request->family_user_id,
            'family_account_id' => $request->family_account_id, 'caregiver_user_id' => $this->caregiver()->id,
            'status' => 'scheduled', 'scheduled_start_at' => now()->addDay(), 'scheduled_end_at' => now()->addDay()->addHours(2), ...$attributes]);
    }

    private function recurring(bool $shared = false): array
    {
        $request = $this->request(['request_type' => 'recurring', 'requested_start_at' => null, 'requested_end_at' => null,
            'recurring_days' => [1, 3, 5], 'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00',
            'recurring_starts_on' => '2026-12-04', 'recurring_ends_on' => '2026-12-31']);
        $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver()->id,
            'status' => 'applied', 'proposed_rate' => 30, ...($shared ? ['selected_days' => [1]] : [])]);
        $plan = app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $request->family);
        if ($shared) {
            $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver()->id,
                'status' => 'applied', 'proposed_rate' => 30, 'selected_days' => [3, 5]]);
            app(CarePlanService::class)->activateFromRecurringRequest($request->fresh(), $application, $request->family);
        }

        return [$request->fresh(), $plan->fresh()];
    }
}
