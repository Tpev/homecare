<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\ManageCareRequest;
use App\Models\CareArrangement;
use App\Models\CareArrangementNeed;
use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\ContinuousCoveragePlan;
use App\Models\ContinuousCoverageShift;
use App\Models\FamilyCaregiverFavorite;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use App\Services\CustomerCare\CaregiverWeekdayShifts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class CaregiverWeekdayShiftsTest extends TestCase
{
    use RefreshDatabase;

    private User $family;

    private User $caregiver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'America/New_York', 'marketplace.caregiver_prelaunch_mode' => false]);
        $this->travelTo(Carbon::parse('2026-12-07 07:00', 'America/New_York'));
        Notification::fake();
        $this->family = User::factory()->create(['role' => 'family']);
        $this->caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Weekday Morgan']);
    }

    public function test_any_shift_on_the_actual_requested_date_counts_without_hour_overlap(): void
    {
        $request = $this->request();
        $this->booking('2026-12-14 16:00', '2026-12-14 18:00');
        $this->assertSame([1], $this->busyDays($request));
        $request->update(['requested_start_at' => '2026-12-21 08:00', 'requested_end_at' => '2026-12-21 10:00']);
        $this->assertSame([], $this->busyDays($request->fresh()));
    }

    public function test_recurring_request_only_marks_requested_days_within_its_dates(): void
    {
        $request = $this->recurringRequest();
        $this->booking('2026-12-14 16:00', '2026-12-14 18:00');
        $this->booking('2026-12-18 17:00', '2026-12-18 19:00');
        $this->booking('2026-12-15 17:00', '2026-12-15 19:00');
        $this->booking('2026-12-23 17:00', '2026-12-23 19:00');
        $this->booking('2026-12-09 17:00', '2026-12-09 19:00');
        $summary = $this->summary($request);
        $this->assertSame([1, 3, 5], array_column($summary['days'], 'day'));
        $this->assertSame([1, 5], $this->busyDays($request));
        $this->assertSame(2, $summary['busy_count']);
    }

    public function test_cancelled_released_completed_and_other_caregivers_shifts_are_ignored(): void
    {
        foreach (['cancelled', 'completed', 'reviewed'] as $status) {
            $this->booking('2026-12-14 16:00', '2026-12-14 18:00', ['status' => $status]);
        }
        $this->booking('2026-12-14 16:00', '2026-12-14 18:00', ['replacement_released_at' => now()]);
        $this->booking('2026-12-14 16:00', '2026-12-14 18:00', ['caregiver_user_id' => User::factory()->create(['role' => 'caregiver'])->id]);
        $this->assertSame([], $this->busyDays($this->request()));
    }

    public function test_overnight_shifts_touch_both_days_but_midnight_end_is_exclusive(): void
    {
        $request = $this->request(['requested_start_at' => '2026-12-14 22:00', 'requested_end_at' => '2026-12-15 02:00']);
        $booking = $this->booking('2026-12-14 23:00', '2026-12-15 01:00');
        $this->assertSame([1, 2], $this->busyDays($request));
        $booking->update(['scheduled_end_at' => '2026-12-15 00:00']);
        $this->assertSame([1], $this->busyDays($request));
        $booking->update(['scheduled_start_at' => '2026-12-13 23:00', 'scheduled_end_at' => '2026-12-14 01:00']);
        $this->assertSame([1], $this->busyDays($request));
    }

    public function test_recurring_commitments_are_detected_beyond_generation_window_and_without_an_end_date(): void
    {
        $plan = $this->plan(['starts_on' => '2027-12-13', 'schedule_slots' => [
            ['day' => 1, 'start_time' => '16:00', 'end_time' => '18:00'],
            ['day' => 5, 'start_time' => '11:00', 'end_time' => '14:00'],
        ], 'schedule_days' => [1, 5]]);
        $request = $this->recurringRequest(['recurring_ends_on' => null]);
        $this->assertSame([1, 5], $this->busyDays($request));
        $this->assertDatabaseCount('care_bookings', 0);
        $this->assertSame('active', $plan->fresh()->status);
        $request->update(['recurring_ends_on' => '2027-12-12']);
        $this->assertSame([], $this->busyDays($request->fresh()));
    }

    public function test_overnight_shift_does_not_change_the_date_window_for_other_caregivers(): void
    {
        $request = $this->request();
        $other = User::factory()->create(['role' => 'caregiver']);
        $this->booking('2026-12-13 22:00', '2026-12-14 02:00');
        $this->booking('2026-12-14 16:00', '2026-12-14 18:00', ['caregiver_user_id' => $other->id]);
        $results = app(CaregiverWeekdayShifts::class)->forCaregivers($request, [$this->caregiver->id, $other->id]);
        $this->assertSame(1, $results[$this->caregiver->id]['busy_count']);
        $this->assertSame(1, $results[$other->id]['busy_count']);
    }

    public function test_pauses_resume_dates_and_inactive_plans_are_respected(): void
    {
        $request = $this->recurringRequest();
        $plan = $this->plan(['status' => 'paused', 'pause_starts_on' => '2026-12-07', 'resumes_on' => '2026-12-21']);
        $this->assertSame([], $this->busyDays($request));
        $request->update(['recurring_ends_on' => null]);
        $this->assertSame([1], $this->busyDays($request->fresh()));
        $this->assertSame('paused', $plan->fresh()->status);
        $plan->update(['resumes_on' => null]);
        $this->assertSame([], $this->busyDays($request->fresh()));
        foreach (['ended', 'cancelled', 'pending_caregiver', 'declined'] as $status) {
            $plan->update(['status' => $status, 'pause_starts_on' => null]);
            $this->assertSame([], $this->busyDays($request->fresh()));
        }
        $plan->update(['status' => 'payment_attention']);
        $this->assertSame([1], $this->busyDays($request->fresh()));
    }

    public function test_cancelled_and_rescheduled_occurrences_do_not_reappear_from_the_recurring_pattern(): void
    {
        $plan = $this->plan();
        $booking = $this->booking('2026-12-14 16:00', '2026-12-14 18:00', [
            'care_plan_id' => $plan->id, 'plan_visit_kind' => 'regular', 'status' => 'cancelled',
            'occurrence_key' => 'regular-care:'.$plan->id.':regular:2026-12-14:16:00',
        ]);
        $request = $this->request();
        $this->assertSame([], $this->busyDays($request));
        $booking->update(['status' => 'scheduled', 'scheduled_start_at' => '2026-12-15 16:00', 'scheduled_end_at' => '2026-12-15 18:00']);
        $this->assertSame([], $this->busyDays($request));
        $request->update(['requested_start_at' => '2026-12-15 08:00', 'requested_end_at' => '2026-12-15 10:00']);
        $this->assertSame([2], $this->busyDays($request->fresh()));
        $this->assertSame([1], $this->busyDays($this->recurringRequest(['recurring_ends_on' => null])));
    }

    public function test_shared_care_suppression_is_respected_before_a_booking_exists(): void
    {
        $request = $this->request();
        $arrangement = CareArrangement::create(['title' => 'Shared care', 'family_user_id' => $this->family->id, 'source_care_request_id' => $request->id,
            'starts_on' => '2026-12-14', 'timezone' => config('app.timezone'), 'schedule_slots' => [['day' => 1, 'start_time' => '16:00', 'end_time' => '18:00']]]);
        $plan = $this->plan(['care_arrangement_id' => $arrangement->id]);
        $need = CareArrangementNeed::create(['need_key' => 'test-monday', 'care_arrangement_id' => $arrangement->id, 'starts_at' => '2026-12-14 16:00',
            'ends_at' => '2026-12-14 18:00', 'status' => 'waived']);
        $this->assertSame([], $this->busyDays($request));
        $need->update(['status' => 'needed', 'suppressed_plan_ids' => [$plan->id]]);
        $this->assertSame([], $this->busyDays($request));
        $need->update(['suppressed_plan_ids' => []]);
        $this->assertSame([1], $this->busyDays($request));
    }

    public function test_plan_timezone_is_converted_to_the_requests_calendar_day(): void
    {
        $this->plan(['timezone' => 'UTC', 'schedule_start_time' => '01:00', 'schedule_end_time' => '03:00']);
        $request = $this->request(['requested_start_at' => '2026-12-13 08:00', 'requested_end_at' => '2026-12-13 10:00']);
        $this->assertSame([0], $this->busyDays($request));
        $this->assertSame([], $this->busyDays($this->request()));
    }

    public function test_assigned_continuous_coverage_shifts_count_until_released(): void
    {
        $plan = ContinuousCoveragePlan::create(['family_user_id' => $this->family->id, 'title' => 'Continuous care',
            'starts_on' => '2026-12-14', 'recipient_snapshot' => [], 'address_snapshot' => [], 'hourly_rate' => 28]);
        $shift = ContinuousCoverageShift::create(['continuous_coverage_plan_id' => $plan->id, 'occurrence_key' => 'test-shift',
            'assigned_caregiver_user_id' => $this->caregiver->id, 'status' => 'confirmed',
            'scheduled_start_at' => '2026-12-14 18:00', 'scheduled_end_at' => '2026-12-15 06:00', 'scheduled_minutes' => 720]);
        $request = $this->request();
        $this->assertSame([1], $this->busyDays($request));
        $shift->update(['released_at' => now()]);
        $this->assertSame([], $this->busyDays($request));
        $shift->update(['released_at' => null, 'status' => 'cancelled']);
        $this->assertSame([], $this->busyDays($request));
    }

    public function test_each_shift_identifies_its_own_customer_across_booking_and_recurring_sources(): void
    {
        $request = $this->recurringRequest();
        $booking = $this->booking('2026-12-14 16:00', '2026-12-14 18:00');
        $booking->family->update(['name' => 'Jamie Booking Customer']);
        $recurringCustomer = User::factory()->create(['role' => 'family', 'name' => 'Taylor Recurring Customer']);
        $this->plan(['family_user_id' => $recurringCustomer->id, 'schedule_days' => [3]]);
        $coverageCustomer = User::factory()->create(['role' => 'family', 'name' => 'Jordan Coverage Customer']);
        $coverage = ContinuousCoveragePlan::create(['family_user_id' => $coverageCustomer->id, 'title' => 'Continuous care',
            'starts_on' => '2026-12-14', 'recipient_snapshot' => [], 'address_snapshot' => [], 'hourly_rate' => 28]);
        ContinuousCoverageShift::create(['continuous_coverage_plan_id' => $coverage->id, 'occurrence_key' => 'customer-shift',
            'assigned_caregiver_user_id' => $this->caregiver->id, 'status' => 'confirmed',
            'scheduled_start_at' => '2026-12-18 18:00', 'scheduled_end_at' => '2026-12-19 06:00', 'scheduled_minutes' => 720]);

        $details = array_column($this->summary($request)['days'], 'detail');
        $this->assertSame(['Jamie Booking Customer', 'Taylor Recurring Customer', 'Jordan Coverage Customer'], array_column($details, 'customer_name'));
        $this->assertSame(['Existing shift', 'Recurring care commitment', 'Continuous coverage shift'], array_column($details, 'kind'));
        $this->assertDatabaseCount('care_bookings', 1);
    }

    public function test_indicators_are_staff_only_and_do_not_block_invitation_or_shortlist(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $request = $this->recurringRequest();
        $profile = CaregiverProfile::create(['user_id' => $this->caregiver->id, 'slug' => 'weekday-morgan', 'status' => 'active',
            'screening_initial_approved_at' => now(), 'identity_verified_at' => now(), 'platform_hourly_rate' => 28,
            'bio' => 'Experienced caregiver offering companionship and practical help.', 'years_experience' => 5,
            'service_area_zip' => '27601', 'service_radius_miles' => 10, 'is_accepting_new_clients' => true]);
        $profile->skills()->sync([Skill::firstOrCreate(['name' => 'Companionship'])->id]);
        $profile->languages()->sync([Language::firstOrCreate(['name' => 'English'])->id]);
        $profile->availabilities()->create(['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '12:00']);
        $booking = $this->booking('2026-12-14 16:00', '2026-12-14 18:00');
        $booking->family->update(['name' => 'Other Booked Customer']);
        FamilyCaregiverFavorite::create(['family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id]);

        $component = Livewire::actingAs($staff)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('setCaregiverView', 'search')->assertSee('Existing shifts on 1 of 3 requested days')
            ->assertSee('Other Booked Customer')
            ->assertSee('data-weekday="1" data-busy="true"', false)
            ->assertSee('data-weekday="3" data-busy="false"', false)
            ->set('caregiverSearch', 'Morgan')->assertSee('Existing shifts on 1 of 3 requested days')
            ->call('setCaregiverView', 'saved')->assertSee('Existing shifts on 1 of 3 requested days')->assertSee('Other Booked Customer')
            ->call('beginCaregiverInvitation', $this->caregiver->id)->assertSee('Existing shifts on 1 of 3 requested days')->assertSee('Other Booked Customer')
            ->call('sendCaregiverInvitation')->assertHasNoErrors()
            ->call('setCaregiverView', 'invited')->assertSee('Existing shifts on 1 of 3 requested days')->assertSee('Other Booked Customer');
        $this->assertDatabaseHas('care_request_invitations', ['care_request_id' => $request->id, 'caregiver_user_id' => $this->caregiver->id]);
        $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver->id, 'status' => 'applied', 'proposed_rate' => 28]);
        $component->call('setApplicantView', 'all')->assertSee('Existing shifts on 1 of 3 requested days')
            ->call('shortlist', $application->id)->assertHasNoErrors()
            ->call('setApplicantView', 'shortlisted')->assertSee('Existing shifts on 1 of 3 requested days')->assertSee('Other Booked Customer');
        $this->assertSame('shortlisted', $application->fresh()->status);

        Livewire::actingAs($this->family)->test(\App\Livewire\Family\ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('setCaregiverView', 'search')->assertDontSee('caregiver-weekday-shifts')->assertDontSee('Other Booked Customer')
            ->call('setApplicantView', 'all')->assertDontSee('caregiver-weekday-shifts')->assertDontSee('Other Booked Customer');
    }

    public function test_queries_are_batched_across_caregivers_and_reading_does_not_write(): void
    {
        $this->plan();
        $request = $this->recurringRequest();
        $ids = User::factory()->count(12)->create(['role' => 'caregiver'])->pluck('id')->push($this->caregiver->id)->all();
        foreach (array_slice($ids, 0, 12) as $caregiverId) {
            $this->plan(['caregiver_user_id' => $caregiverId]);
        }
        DB::enableQueryLog();
        $summary = app(CaregiverWeekdayShifts::class)->forCaregivers($request, $ids);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(13, $summary);
        $this->assertLessThanOrEqual(6, count($queries));
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select', strtolower($query['query']));
        }
        $this->assertDatabaseCount('care_bookings', 0);
    }

    private function request(array $attributes = []): CareRequest
    {
        $request = CareRequest::create(array_replace([
            'family_user_id' => $this->family->id, 'staff_managed' => true, 'title' => 'Weekday companionship',
            'scope_of_work' => 'Companionship and help at home.', 'request_type' => 'one_time', 'status' => 'open',
            'requested_start_at' => '2026-12-14 08:00', 'requested_end_at' => '2026-12-14 10:00',
            'address_line1' => '100 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
        ], $attributes));
        $request->recipient()->create(['full_name' => 'Jamie', 'relationship_to_family' => 'Parent']);
        $request->tasks()->attach(CareTask::firstOrCreate(['name' => 'Companionship'])->id);

        return $request;
    }

    private function recurringRequest(array $attributes = []): CareRequest
    {
        return $this->request(array_replace(['request_type' => 'recurring', 'recurring_days' => [1, 3, 5],
            'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00',
            'recurring_starts_on' => '2026-12-14', 'recurring_ends_on' => '2026-12-20'], $attributes));
    }

    private function booking(string $start, string $end, array $attributes = []): CareBooking
    {
        $request = $this->request(['family_user_id' => User::factory()->create(['role' => 'family'])->id]);
        $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver->id, 'status' => 'hired', 'proposed_rate' => 28]);

        return CareBooking::create(array_replace(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $request->family_user_id, 'caregiver_user_id' => $this->caregiver->id,
            'status' => 'scheduled', 'scheduled_start_at' => $start, 'scheduled_end_at' => $end], $attributes));
    }

    private function plan(array $attributes = []): CarePlan
    {
        return CarePlan::create(array_replace(['title' => 'Existing recurring care', 'family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id,
            'status' => 'active', 'schedule_days' => [1], 'schedule_start_time' => '16:00', 'schedule_end_time' => '18:00',
            'starts_on' => '2026-12-14', 'timezone' => config('app.timezone'), 'hourly_rate' => 28], $attributes));
    }

    private function summary(CareRequest $request): array
    {
        return app(CaregiverWeekdayShifts::class)->forCaregivers($request, [$this->caregiver->id])[$this->caregiver->id];
    }

    private function busyDays(CareRequest $request): array
    {
        return array_column(array_filter($this->summary($request)['days'], fn ($day) => $day['busy']), 'day');
    }
}
