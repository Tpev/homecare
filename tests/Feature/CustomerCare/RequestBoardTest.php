<?php

namespace Tests\Feature\CustomerCare;

use App\Models\CareArrangement;
use App\Models\CarePlan;
use App\Models\CarePricingAgreement;
use App\Models\CareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RequestBoardTest extends TestCase
{
    use RefreshDatabase;

    private User $family;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->setDate(2027, 1, 1)->startOfDay());
        $this->actingAs(User::factory()->create(['role' => 'customer_success']));
        $this->family = User::factory()->create(['role' => 'family']);
    }

    public function test_preparing_a_family_during_request_creation_opens_their_request_form(): void
    {
        $response = $this->post(route('customer-care.customers.store'), [
            'family_picker_create' => '1', 'email' => 'new@example.test', 'name' => 'Casey White',
        ]);
        $response->assertRedirect(route('customer-care.create', User::where('email', 'new@example.test')->sole()));
        Notification::assertNothingSent();
    }

    public function test_tabs_are_mutually_exclusive_and_keep_archived_and_generated_requests_out(): void
    {
        $tabs = [
            'open' => 'Morning walk',
            'pending' => 'Afternoon errands',
            'cancelled' => 'Lunch assistance',
            'expired' => 'Evening shopping',
            'filled' => 'Breakfast companionship',
        ];
        foreach ($tabs as $tab => $title) {
            $this->posting($title, ['status' => $tab === 'pending' ? 'draft' : $tab]);
        }
        $this->posting('Removed posting', ['status' => 'cancelled', 'staff_archived_at' => now()]);
        $this->posting('Generated occurrence', ['is_system_generated' => true]);

        $this->board()->assertSeeText($tabs['open'])->assertDontSeeText(array_slice($tabs, 1))
            ->assertViewHas('counts', fn ($counts) => $counts['all'] === 5 && $counts['open'] === 1);
        foreach ($tabs as $tab => $title) {
            $this->board(['status' => $tab])->assertSeeText($title)
                ->assertDontSeeText(array_diff($tabs, [$title]));
        }
        $this->board(['status' => 'all'])->assertSeeText($tabs)
            ->assertDontSeeText(['Removed posting', 'Generated occurrence']);
        $this->board(['view' => 'archived'])->assertSeeText('Removed posting')->assertDontSeeText($tabs);
    }

    public function test_ended_positions_leave_open_without_changing_their_lifecycle_status(): void
    {
        $ended = $this->posting('Yesterday visit', ['requested_start_at' => now()->subHours(2), 'requested_end_at' => now()]);
        $this->posting('In progress window', ['requested_start_at' => now()->subHour(), 'requested_end_at' => now()->addHour()]);
        $this->posting('Old schedule', ['request_type' => 'recurring', 'recurring_ends_on' => today()->subDay()]);
        $this->posting('Final day', ['request_type' => 'recurring', 'recurring_ends_on' => today()]);

        $this->board()->assertSeeText(['In progress window', 'Final day'])->assertDontSeeText(['Yesterday visit', 'Old schedule']);
        $this->board(['status' => 'expired'])->assertSeeText(['Yesterday visit', 'Old schedule', 'Window ended']);
        $this->assertSame('open', $ended->fresh()->status);
    }

    public function test_list_shows_the_gross_offer_and_frequency_and_respects_pay_permissions(): void
    {
        config(['marketplace.pricing_v2.caregiver_gross_hourly_cents' => 2710]);
        $once = $this->posting('Afternoon visit', ['budget_max' => 55]);
        $weekly = $this->posting('Weekly care', ['request_type' => 'recurring']);
        $weekly->forceFill(['caregiver_pay_override_cents' => 3525])->saveQuietly();
        $booked = $this->posting('Confirmed visit', ['status' => 'filled']);
        $booking = $booked->booking()->create([
            'family_user_id' => $this->family->id, 'caregiver_user_id' => User::factory()->create(['role' => 'caregiver'])->id,
            'status' => 'scheduled',
        ]);
        $booking->forceFill(['caregiver_gross_rate_cents' => 3150])->saveQuietly();

        $this->board(['status' => 'all'])->assertSeeText(['Caregiver pay', 'One-time', 'Recurring', '$27.10/hr', '$35.25/hr', '$31.50/hr'])
            ->assertDontSeeText('$55.00/hr')
            ->assertViewHas('hourlyOffers', fn ($rates) => $rates[$once->id] === 2710 && $rates[$weekly->id] === 3525 && $rates[$booked->id] === 3150);

        $this->actingAs(User::factory()->create(['role' => 'sdr']));
        $this->board(['status' => 'all'])->assertViewHas('hourlyOffers', fn ($rates) => $rates === null)
            ->assertDontSeeText(['$27.10/hr', '$35.25/hr', '$31.50/hr'])->assertSeeText(['One-time', 'Recurring']);
    }

    public function test_list_honours_pinned_assistance_and_current_account_offers(): void
    {
        $standard = $this->posting('Normal terms', ['family_user_id' => User::factory()->create(['role' => 'family'])->id]);
        $terms = [
            'created_by_user_id' => auth()->id(),
            'reason' => 'Approved rate', 'all_caregivers' => true, 'active' => true,
            'family_care_rate_cents' => 2200, 'family_processing_fee_rate_cents' => 100,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction',
        ];
        $agreement = CarePricingAgreement::create([
            'family_account_id' => app(\App\Services\FamilyAccounts\FamilyAccountContext::class)->account($this->family)->id,
            'program' => 'care_assistance', 'caregiver_gross_rate_cents' => 2000,
        ] + $terms);
        $assisted = $this->posting('Assisted visit');
        $agreement->update(['active' => false]);
        CarePricingAgreement::create(['family_account_id' => $standard->family_account_id, 'caregiver_gross_rate_cents' => 2950] + $terms);

        $this->board(['sort' => 'soonest'])->assertSeeText(['$20.00/hr', '$29.50/hr'])
            ->assertViewHas('hourlyOffers', fn ($rates) => $rates[$standard->id] === 2950 && $rates[$assisted->id] === 2000);
    }

    public function test_browsing_older_requests_does_not_reprice_or_rewrite_them(): void
    {
        $booked = $this->posting('Legacy visit', ['status' => 'filled']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $application = $booked->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied']);
        $booking = $booked->booking()->create([
            'family_user_id' => $this->family->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'completed',
        ]);
        $booking->forceFill(['caregiver_gross_rate_cents' => null, 'caregiver_pay_override_cents' => null])->saveQuietly();
        $weekly = $this->posting('Legacy weekly', [
            'request_type' => 'recurring', 'recurring_starts_on' => '2026-12-01', 'recurring_ends_on' => '2026-12-31',
            'recurring_days' => [4], 'recurring_start_time' => '09:00', 'recurring_end_time' => '11:00',
            'requested_start_at' => null, 'requested_end_at' => null,
        ]);
        $undated = $this->posting('Awaiting dates', ['requested_start_at' => null, 'requested_end_at' => null]);
        $records = collect([$booked, $application, $booking, $weekly, $undated]);
        $snapshot = fn () => $records->map(fn ($record) => $record->fresh()->getRawOriginal())->all();
        $before = $snapshot();
        $this->travel(10)->minutes();

        $this->board(['status' => 'all'])->assertSeeText(['Legacy visit', 'Unavailable', 'Legacy weekly', 'Awaiting dates'])
            ->assertViewHas('hourlyOffers', fn ($rates) => $rates[$booked->id] === null);
        $this->board(['status' => 'expired', 'layout' => 'calendar', 'date' => '2026-12-31'])->assertSeeText('Legacy weekly');
        $this->board(['status' => 'closed'])->assertSeeText('Legacy visit');
        $this->assertSame($before, $snapshot());
        Notification::assertNothingSent();
    }

    public function test_list_and_calendar_separate_completed_visits_from_filled_positions(): void
    {
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        foreach (['scheduled', 'in_progress', 'paused', 'completed', 'reviewed', 'disputed'] as $status) {
            $item = $this->posting('Visit '.$status, ['status' => 'filled']);
            $item->booking()->create([
                'family_user_id' => $this->family->id, 'caregiver_user_id' => $caregiver->id,
                'status' => $status, 'family_confirmed_at' => $status === 'completed' ? now() : null,
            ]);
        }

        $filled = ['Visit scheduled', 'Visit in_progress', 'Visit paused'];
        $closed = ['Visit completed', 'Visit reviewed', 'Visit disputed'];
        foreach (['list', 'calendar'] as $layout) {
            $params = ['layout' => $layout, 'date' => '2027-01-02'];
            $this->board($params + ['status' => 'filled'])->assertSeeText($filled)->assertDontSeeText($closed)
                ->assertViewHas('counts', fn ($counts) => $counts['filled'] === 3 && $counts['closed'] === 3 && $counts['all'] === 6);
            $this->board($params + ['status' => 'closed'])->assertSeeText($closed)->assertDontSeeText($filled);
        }
    }

    public function test_recurring_coverage_closes_only_after_the_last_caregiver_agreement_ends(): void
    {
        $weekly = ['request_type' => 'recurring', 'status' => 'filled'];
        $shared = $this->posting('Shared care', $weekly);
        $arrangement = CareArrangement::create([
            'family_user_id' => $this->family->id, 'source_care_request_id' => $shared->id,
            'title' => 'Shared care', 'schedule_slots' => [], 'starts_on' => today(), 'timezone' => config('app.timezone'),
        ]);
        $shared->update(['care_arrangement_id' => $arrangement->id]);
        $plan = [
            'title' => 'Weekly care', 'family_user_id' => $this->family->id,
            'caregiver_user_id' => User::factory()->create(['role' => 'caregiver'])->id,
            'schedule_days' => [1], 'schedule_start_time' => '09:00', 'schedule_end_time' => '12:00',
            'starts_on' => today()->subWeek(), 'hourly_rate' => 28,
        ];
        $single = $this->posting('Ended weekly care', $weekly);
        CarePlan::create(['source_care_request_id' => $single->id, 'status' => 'ended'] + $plan);
        CarePlan::create(['care_arrangement_id' => $arrangement->id, 'status' => 'ended'] + $plan);
        $last = CarePlan::create(['care_arrangement_id' => $arrangement->id, 'status' => 'paused', 'ends_on' => today()] + $plan);

        $this->board(['status' => 'filled'])->assertSeeText($shared->title)->assertDontSeeText($single->title)
            ->assertViewHas('counts', fn ($counts) => $counts['filled'] === 1 && $counts['closed'] === 1);
        $last->update(['ends_on' => today()->subDay()]);
        $this->board(['status' => 'closed'])->assertSeeText([$shared->title, $single->title])
            ->assertViewHas('counts', fn ($counts) => $counts['closed'] === 2 && $counts['all'] === 2);
    }

    public function test_only_current_booking_cancellations_move_positions_to_cancelled(): void
    {
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $filled = $this->posting('Visit called off', ['status' => 'filled']);
        $open = $this->posting('Unreleased cancellation');
        $replacement = $this->posting('Replacement needed');
        foreach ([$filled, $open, $replacement] as $request) {
            $request->booking()->create([
                'family_user_id' => $this->family->id,
                'caregiver_user_id' => $caregiver->id,
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'replacement_released_at' => $request === $replacement ? now() : null,
            ]);
        }

        $this->board()->assertSeeText($replacement->title)->assertDontSeeText([$open->title, $filled->title]);
        $this->board(['status' => 'filled'])->assertDontSeeText($filled->title);
        $this->board(['status' => 'cancelled'])->assertSeeText([$open->title, $filled->title])
            ->assertDontSeeText($replacement->title);
    }

    public function test_search_finds_requests_by_id_title_family_and_location_without_bypassing_status(): void
    {
        $family = User::factory()->create(['role' => 'family', 'name' => 'Maya Reeves', 'email' => 'maya@example.test']);
        $attributes = ['family_user_id' => $family->id, 'city' => 'Charlotte', 'zip' => '28202'];
        $target = $this->posting('Weekend groceries', $attributes);
        $this->posting('Weekend pickup', $attributes + ['status' => 'cancelled']);
        $this->posting('Weekday transport');

        $this->board(['search' => 'Weekend'])->assertSeeText([$target->title, 'Weekend pickup'])->assertViewHas('status', 'all');
        $this->board(['requests' => 1])->assertViewHas('status', 'all');
        foreach (['#'.$target->id, 'Weekend', 'Maya Reeves', 'maya@example.test', 'Charlotte', '28202'] as $term) {
            $this->board(['search' => $term, 'status' => 'open'])->assertSeeText($target->title)
                ->assertDontSeeText(['Weekend pickup', 'Weekday transport']);
        }
    }

    public function test_filters_combine_and_only_count_active_applicants(): void
    {
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $applied = $this->posting('Daily outings', ['request_type' => 'recurring']);
        $shortlisted = $this->posting('Meal preparation', ['staff_managed' => false]);
        $withdrawn = $this->posting('Laundry help');
        foreach (['applied' => $applied, 'shortlisted' => $shortlisted, 'withdrawn' => $withdrawn] as $status => $request) {
            $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => $status]);
        }

        $this->board(['applicants' => 'some'])->assertSeeText([$applied->title, $shortlisted->title])
            ->assertDontSeeText($withdrawn->title)->assertViewHas('counts', fn ($counts) => $counts['all'] === 2);
        $this->board(['applicants' => 'none'])->assertSeeText($withdrawn->title)
            ->assertDontSeeText([$applied->title, $shortlisted->title]);
        $this->board(['applicants' => 'shortlisted'])->assertSeeText($shortlisted->title)
            ->assertDontSeeText([$applied->title, $withdrawn->title]);
        $this->board(['managed' => 'staff', 'type' => 'one_time'])->assertSeeText($withdrawn->title)
            ->assertDontSeeText([$applied->title, $shortlisted->title]);
        $this->board(['managed' => 'family', 'type' => 'recurring'])->assertDontSeeText([
            $applied->title, $shortlisted->title, $withdrawn->title,
        ]);
    }

    public function test_calendar_uses_the_full_filtered_set_and_honours_weekdays_and_inclusive_bounds(): void
    {
        $weekly = ['request_type' => 'recurring', 'recurring_starts_on' => '2027-01-10',
            'requested_start_at' => null, 'requested_end_at' => null];
        $this->posting('Sunday breakfast', $weekly + [
            'recurring_days' => [0], 'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00',
            'recurring_ends_on' => '2027-01-17',
        ]);
        $this->posting('Two weekday schedules', $weekly + ['recurring_schedule' => [
            ['day' => 0, 'start_time' => '12:00', 'end_time' => '13:00'],
            ['day' => 1, 'start_time' => '15:00', 'end_time' => '17:00'],
        ]]);
        $this->posting('Month end start', [
            'recurring_starts_on' => '2027-01-31', 'recurring_days' => [0],
            'recurring_start_time' => '09:00', 'recurring_end_time' => '11:00',
        ] + $weekly);
        $once = ['requested_start_at' => '2027-01-10 10:00', 'requested_end_at' => '2027-01-10 12:00'];
        $this->posting('One afternoon', $once);
        $this->posting('Unposted shift', $once + ['status' => 'draft']);
        // Fill the first list page with more recent postings on a different day.
        foreach (range(1, 30) as $number) {
            $this->posting('Other date '.$number);
        }

        $calendar = ['layout' => 'calendar'];
        $this->board($calendar + ['date' => '2027-01-10'])
            ->assertSeeTextInOrder(['Sunday breakfast', 'One afternoon', 'Two weekday schedules'])
            ->assertViewHas('calendar', fn ($month) => $month['days'][2] === 30 && $month['days'][10] === 3
                && $month['days'][11] === 1 && $month['days'][17] === 2 && $month['days'][24] === 1)
            ->assertDontSeeText(['Other date', 'Unposted shift']);
        $this->board($calendar + ['date' => '2027-01-10', 'status' => 'pending'])
            ->assertSeeText('Unposted shift')->assertDontSeeText(['Sunday breakfast', 'One afternoon']);
        $this->board($calendar + ['date' => '2027-01-10', 'type' => 'one_time'])
            ->assertSeeText('One afternoon')->assertDontSeeText(['Sunday breakfast', 'Two weekday schedules']);
        $this->board($calendar + ['date' => '2027-01-03'])->assertDontSeeText(['Sunday breakfast', 'Two weekday schedules']);
        $this->board($calendar + ['date' => '2027-01-11'])->assertSeeText('Two weekday schedules')
            ->assertDontSeeText(['Sunday breakfast', 'One afternoon']);
        $this->board($calendar + ['date' => '2027-01-17'])->assertSeeText('Sunday breakfast');
        $this->board($calendar + ['date' => '2027-01-24'])->assertDontSeeText('Sunday breakfast');
        $this->board($calendar + ['date' => '2027-01-31'])->assertSeeText('Month end start');
        $this->board($calendar + ['date' => '2027-02-07'])->assertSeeText('Two weekday schedules');
    }

    public function test_busy_days_paginate_chronologically_without_losing_request_filters(): void
    {
        foreach (range(0, 15) as $hour) {
            $this->posting(sprintf('Shift %02d', $hour), [
                'requested_start_at' => today()->addHours($hour),
                'requested_end_at' => today()->addHours($hour + 1),
            ]);
        }
        $query = ['layout' => 'calendar', 'date' => '2027-01-01', 'managed' => 'staff'];
        $this->board($query)->assertSeeTextInOrder(['Shift 00', 'Shift 14'])->assertDontSeeText('Shift 15')
            ->assertViewHas('calendar', fn ($month) => $month['agenda']->total() === 16);
        $this->board($query + ['agenda' => 2])->assertSeeText('Shift 15')->assertDontSeeText('Shift 00');
    }

    public function test_soonest_orders_the_entire_queue_before_list_pagination(): void
    {
        $this->posting('Next up', [
            'requested_start_at' => today()->addHours(8),
            'requested_end_at' => today()->addHours(9),
        ]);
        foreach (range(1, 25) as $number) {
            $this->posting('Later posting '.$number);
        }
        $this->board(['sort' => 'soonest'])->assertSeeTextInOrder(['Next up', 'Later posting']);
        $this->board(['sort' => 'soonest', 'requests' => 2])->assertDontSeeText('Next up')->assertSeeText('Later posting');
    }

    public function test_request_links_return_to_the_same_filtered_calendar_day(): void
    {
        $item = $this->posting('Meal prep');
        $selection = ['layout' => 'calendar', 'date' => '2027-01-02', 'search' => 'Meal', 'managed' => 'staff'];
        $state = $this->board($selection)->viewData('state');
        $url = route('customer-care.show', ['careRequest' => $item, 'board' => $state]);
        $this->board($selection)->assertSeeHtml(e($url));
        $index = route('customer-care.index', $state);
        $show = $this->get($url)->assertOk()->assertSeeText('Back to positions')->assertSeeHtml(e($index));
        foreach (['messages', 'activity', 'visits'] as $panel) {
            $panelUrl = route('customer-care.show', ['careRequest' => $item, 'panel' => $panel, 'board' => $state]);
            $show->assertSeeHtml(e($panelUrl));
            $this->get($panelUrl)->assertOk()->assertSeeHtml(e($url))->assertSeeHtml(e($index));
        }
    }

    public function test_malformed_calendar_dates_do_not_break_the_workspace(): void
    {
        foreach (['not-a-date', '2027-02-30'] as $date) {
            $this->board(['layout' => 'calendar', 'date' => $date]);
        }
    }

    private function board(array $query = []): TestResponse
    {
        return $this->get(route('customer-care.index', $query))->assertOk();
    }

    private function posting(string $title, array $attributes = []): CareRequest
    {
        return CareRequest::create($attributes + [
            'family_user_id' => $this->family->id, 'title' => $title, 'scope_of_work' => 'Companionship',
            'address_line1' => '100 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'request_type' => 'one_time', 'status' => 'open', 'staff_managed' => true,
            'requested_start_at' => '2027-01-02 09:00', 'requested_end_at' => '2027-01-02 11:00',
        ]);
    }
}
