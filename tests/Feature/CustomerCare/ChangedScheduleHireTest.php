<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\ManageCareRequest;
use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Services\RegularCare\CarePlanService;
use App\Services\RegularCare\SharedCareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChangedScheduleHireTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        config(['services.stripe.bypass' => true, 'marketplace.caregiver_prelaunch_mode' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(string $role = 'customer_success'): array
    {
        $staff = User::factory()->create(['role' => $role]);
        $family = User::factory()->create(['role' => 'family']);
        $account = app(FamilyAccountContext::class)->account($family);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Joshua Schedule']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'slug' => 'schedule-'.$caregiver->id,
            'status' => 'active', 'screening_initial_approved_at' => now(), 'platform_hourly_rate' => 28]);
        $request = CareRequest::create(['family_account_id' => $account->id, 'family_user_id' => $family->id,
            'title' => 'Recurring companionship', 'status' => 'open', 'request_type' => 'recurring', 'staff_managed' => true,
            'recurring_days' => [1, 3], 'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00',
            'recurring_starts_on' => '2026-11-30', 'address_line1' => '100 Test Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $request->recipient()->create(['full_name' => 'Test recipient', 'recipient_is_requester' => false, 'relationship_to_family' => 'spouse']);
        $shared = app(SharedCareService::class);
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'shortlisted', 'proposed_rate' => 28,
            'selected_days' => [1, 3], 'offered_schedule' => $shared->offer($request, [1, 3]), 'schedule_fingerprint' => $shared->fingerprint($request)]);
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00', config('app.timezone')));

        return [$staff, $family, $request, $application];
    }

    public static function changedSchedules(): array
    {
        return [
            'CS confirms new hours' => ['customer_success', ['recurring_start_time' => '09:00', 'recurring_end_time' => '12:00'], [1, 3], '2026-12-07 09:00', 180],
            'admin confirms moved weekdays' => ['admin', ['recurring_days' => [2, 4]], [2, 4], '2026-12-03 08:00', 120],
            'CS confirms later first date' => ['customer_success', [], [1, 3], '2026-12-07 08:00', 120],
            'CS confirms remaining requested day' => ['customer_success', ['recurring_days' => [3]], [3], '2026-12-09 08:00', 120],
            'CS confirms changed end date' => ['customer_success', ['recurring_ends_on' => '2026-12-15'], [1, 3], '2026-12-07 08:00', 120],
        ];
    }

    #[DataProvider('changedSchedules')]
    public function test_staff_can_confirm_current_schedule_from_informational_review(string $role, array $changes, array $days, string $firstVisit, int $minutes): void
    {
        [$staff, $family, $request, $application] = $this->fixture($role);
        $request->update($changes);
        $oldOffer = $application->offered_schedule;
        $component = Livewire::actingAs($staff)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('reviewHire', $application->id)->assertHasNoErrors()
            ->assertSee(SharedCareService::SCHEDULE_CONFIRMATION_MESSAGE)
            ->assertSee('Confirm hire uses the schedule and first visit shown below.')
            ->assertViewHas('hireDecisionStart', fn ($date) => $date->format('Y-m-d H:i') === $firstVisit)
            ->assertViewHas('hireDecisionQuote', fn ($quote) => $quote['minutes'] === $minutes)
            ->assertSee('role="status" data-testid="hire-schedule-changed"', false);
        $this->assertSame($oldOffer, $application->fresh()->offered_schedule);
        $component->assertSee($request->recurring_ends_on?->format('M j, Y') ?? 'No end date');
        $this->assertDatabaseCount('care_bookings', 0);
        $component->call('confirmReviewedHire')->assertHasNoErrors();

        $plan = CarePlan::forSourceRequest($request->fresh())->sole();
        $booking = $plan->nextBooking;
        $this->assertSame('hired', $application->fresh()->status);
        $this->assertSame($days, $application->fresh()->selected_days);
        $this->assertSame($days, $plan->schedule_days);
        $this->assertSame($firstVisit, $booking->scheduled_start_at->format('Y-m-d H:i'));
        $this->assertSame($minutes, $booking->expected_minutes);
        $this->assertSame($staff->id, $plan->metadata['staff_actor_id']);
        if ($booking->payment) {
            $this->assertSame($staff->id, $booking->payment->initiated_by_user_id);
        }
        $audit = DB::table('customer_care_actions')->where('care_request_id', $request->id)->where('action', 'application_schedule_confirmed')->sole();
        $this->assertSame($staff->id, $audit->actor_user_id);
        $metadata = json_decode($audit->metadata, true);
        $this->assertEquals($oldOffer, $metadata['before']['offered_schedule']);
        $this->assertSame($days, $metadata['after']['selected_days']);
        $this->assertSame(2, $application->fresh()->offer_version);
        $this->assertNull($booking->family_terms_accepted_at);
        Notification::assertNotSentTo($family, \App\Notifications\MarketplaceEventNotification::class);
    }

    public function test_schedule_changed_after_review_is_shown_again_without_a_red_error_or_hire(): void
    {
        [$staff, , $request, $application] = $this->fixture();
        $component = Livewire::actingAs($staff)->test(ManageCareRequest::class, ['careRequest' => $request->id])->call('reviewHire', $application->id);
        $request->update(['recurring_start_time' => '15:00', 'recurring_end_time' => '17:00']);
        $component->call('confirmReviewedHire')->assertHasNoErrors()->assertSet('reviewingApplicationId', $application->id)
            ->assertViewHas('hireDecisionStart', fn ($date) => $date->format('Y-m-d H:i') === '2026-12-02 15:00');
        $this->assertDatabaseCount('care_bookings', 0);
        $this->assertSame('shortlisted', $application->fresh()->status);
        $component->call('confirmReviewedHire')->assertHasNoErrors();
        $this->assertSame('hired', $application->fresh()->status);
    }

    public function test_family_cannot_use_staff_confirmation_to_override_a_changed_offer(): void
    {
        [, $family, $request, $application] = $this->fixture();
        $request->update(['recurring_start_time' => '09:00']);
        $review = app(SharedCareService::class)->staffHireReview($request, $application);
        try {
            app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $family, confirmedScheduleToken: $review['token']);
            $this->fail('Family confirmation must not authorize a staff override.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('The requested schedule changed', $exception->getMessage());
        }
        $this->assertDatabaseCount('care_bookings', 0);
        $this->assertSame(1, $application->fresh()->offer_version);
    }

    public function test_service_rejects_an_outdated_confirmation_without_rewriting_the_application(): void
    {
        [$staff, $family, $request, $application] = $this->fixture();
        $review = app(SharedCareService::class)->staffHireReview($request, $application);
        $request->update(['recurring_end_time' => '12:00']);
        try {
            app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $family, staffActor: $staff, confirmedScheduleToken: $review['token']);
            $this->fail('The schedule shown to staff must match the confirmed schedule.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('hireScheduleConfirmation', $exception->errors());
        }
        $this->assertDatabaseCount('care_bookings', 0);
        $this->assertSame(1, $application->fresh()->offer_version);
    }

    public function test_staff_confirmation_does_not_override_an_ended_schedule(): void
    {
        [$staff, , $request, $application] = $this->fixture();
        $request->update(['recurring_ends_on' => '2026-12-01']);
        Livewire::actingAs($staff)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('reviewHire', $application->id)->call('confirmReviewedHire')->assertHasErrors('hire');
        $this->assertDatabaseCount('care_bookings', 0);
        $this->assertSame('shortlisted', $application->fresh()->status);
    }

    public function test_old_staff_hire_form_opens_current_schedule_review_and_can_confirm(): void
    {
        [$staff, , $request, $application] = $this->fixture();
        $this->actingAs($staff)->post(route('customer-care.action', $request), [
            'action' => 'hire', 'caregiver_id' => $application->caregiver_user_id,
            'funding_source' => 'card', 'reason' => 'Placement agreed with caregiver.',
        ])->assertRedirect(route('customer-care.show', ['careRequest' => $request, 'review_hire' => $application->id]));
        $this->assertDatabaseCount('care_bookings', 0);
        Livewire::withQueryParams(['review_hire' => $application->id])->actingAs($staff)
            ->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->assertSet('reviewedOfferVersion', 1)->assertSee(SharedCareService::SCHEDULE_CONFIRMATION_MESSAGE)
            ->call('confirmReviewedHire')->assertHasNoErrors();
        $this->assertSame('hired', $application->fresh()->status);
    }

    public function test_confirmation_keeps_caregiver_schedule_conflict_checks_and_original_application(): void
    {
        [$staff, , $request, $application] = $this->fixture();
        $otherFamily = User::factory()->create(['role' => 'family']);
        $otherAccount = app(FamilyAccountContext::class)->account($otherFamily);
        $otherRequest = $request->replicate();
        $otherRequest->forceFill(['family_user_id' => $otherFamily->id, 'family_account_id' => $otherAccount->id, 'staff_managed' => false])->save();
        $otherRequest->recipient()->create(['full_name' => 'Other recipient', 'recipient_is_requester' => true, 'relationship_to_family' => 'self']);
        $otherApplication = $otherRequest->applications()->create(['caregiver_user_id' => $application->caregiver_user_id, 'status' => 'applied', 'proposed_rate' => 28]);
        app(CarePlanService::class)->activateFromRecurringRequest($otherRequest, $otherApplication, $otherFamily);

        $before = $application->fresh()->only(['selected_days', 'offered_schedule', 'schedule_fingerprint', 'offer_version', 'status']);
        Livewire::actingAs($staff)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('reviewHire', $application->id)->call('confirmReviewedHire')->assertHasErrors('hire');
        $this->assertSame($before, $application->fresh()->only(array_keys($before)));
        $this->assertSame(0, CarePlan::forSourceRequest($request)->count());
        $this->assertSame(0, DB::table('customer_care_actions')->where('care_request_id', $request->id)->where('action', 'application_schedule_confirmed')->count());
    }
}
