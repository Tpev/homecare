<?php

namespace Tests\Feature\Family;

use App\Livewire\Marketing\HomepageCareRequest;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\FamilyHouseholdProfile;
use App\Models\FamilyOnboarding;
use App\Models\User;
use App\Services\Family\FamilyOnboardingService;
use App\Services\Family\HomepageCareRequestService;
use App\Services\FamilyAccounts\FamilyAccountProvisioner;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HomepageCareRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Event::fake([Registered::class]);
        Http::preventStrayRequests();
    }

    public function test_guest_creates_account_only_at_last_step_and_posts_a_real_request_once(): void
    {
        $component = $this->ready();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('care_requests', 0);
        $component->assertSee('Review & post your request')->assertSee('Companionship')
            ->set('name', 'Jamie Family')->set('phone', '919-555-0101')->set('email', 'JAMIE@example.test')->set('password', 'RequestTest!2026')
            ->set('accept_terms', true)->call('submit')->assertHasNoErrors();
        $request = CareRequest::sole();
        $user = User::where('email', 'jamie@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check('RequestTest!2026', $user->password));
        $this->assertSame('family', $user->role);
        $this->assertSame('919-555-0101', $user->phone);
        $this->assertSame('open', $request->status);
        $this->assertSame(2400, $request->caregiver_pay_override_cents);
        $this->assertSame($user->id, $request->family_user_id);
        $this->assertNotNull($request->family_account_id);
        $this->assertSame('2026-12-14 09:00', $request->requested_start_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-14 11:00', $request->requested_end_at->format('Y-m-d H:i'));
        $this->assertSame('Morgan Parent', $request->recipient->full_name);
        $this->assertCount(2, $request->tasks);
        $this->assertSame('completed', FamilyOnboarding::sole()->status);
        $this->assertSame('not_asked', FamilyOnboarding::sole()->submitted_snapshot['welcome_visit']);
        $this->assertFalse(app(FamilyOnboardingService::class)->pending($user));
        $this->assertDatabaseCount('family_welcome_visits', 0);
        $this->assertDatabaseHas('leads', ['family_account_id' => $request->family_account_id, 'email' => 'jamie@example.test']);
        $this->assertStringNotContainsString('RequestTest!2026', json_encode(session(HomepageCareRequest::SESSION_KEY)));
        $component->assertRedirect(route('family.requests.show', ['careRequest' => $request->id, 'tab' => 'invite'], false))
            ->call('submit')->assertHasNoErrors();
        $this->assertDatabaseCount('care_requests', 1);
        $this->assertDatabaseCount('users', 1);
        Event::assertDispatchedTimes(Registered::class, 1);
        $this->get(route('family.requests.show', ['careRequest' => $request->id, 'tab' => 'invite']))->assertOk();
        $this->get(route('family.requests.index'))->assertOk();
    }

    public function test_recurring_different_days_are_preserved_and_first_actual_visit_is_used(): void
    {
        $form = $this->data(['care_for' => 'self', 'request_type' => 'recurring', 'days' => [3, 5], 'different_hours' => true,
            'day_schedule' => [3 => ['start_time' => '08:00', 'duration' => '120'], 5 => ['start_time' => '13:00', 'duration' => '180']],
            'end_date' => '2027-02-01']);
        $user = User::factory()->create(['role' => 'family', 'name' => 'Care for myself']);
        $component = $this->ready($form, $user)->assertSee('Weekly, starting')->call('submit')->assertHasNoErrors();
        $request = CareRequest::sole();
        $this->assertSame('2026-12-16', $request->recurring_starts_on->toDateString());
        $this->assertSame(2400, $request->caregiver_pay_override_cents);
        $this->assertSame('2027-02-01', $request->recurring_ends_on->toDateString());
        $this->assertSame([['day' => 3, 'start_time' => '08:00', 'end_time' => '10:00'], ['day' => 5, 'start_time' => '13:00', 'end_time' => '16:00']], $request->recurringScheduleSlots());
        $this->assertNull($request->requested_start_at);
        $this->assertSame($user->name, $request->recipient->full_name);
        $this->assertTrue($request->recipient->recipient_is_requester);
        $this->assertDatabaseCount('users', 1);
        Event::assertNotDispatched(Registered::class);
    }

    public function test_new_drafts_start_tomorrow_in_the_care_timezone_and_keep_chosen_dates(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 02:00:00', 'UTC'));
        Livewire::test(HomepageCareRequest::class)->assertSet('form.start_date', '2026-12-11')
            ->set('form', $this->data(['start_date' => '2026-12-20']))->call('nextStep')->assertHasNoErrors();
        Livewire::test(HomepageCareRequest::class)->assertSet('form.start_date', '2026-12-20');
    }

    public function test_long_one_time_visit_keeps_its_exact_duration_across_midnight(): void
    {
        $user = User::factory()->create(['role' => 'family']);
        $this->ready($this->data(['duration' => '12_plus', 'custom_hours' => '16.5']), $user)
            ->assertSee('Dec 15, 1:30 AM')->call('submit')->assertHasNoErrors();
        $request = CareRequest::sole();
        $this->assertSame('2026-12-15 01:30', $request->requested_end_at->format('Y-m-d H:i'));
        $this->assertEquals(990, $request->requested_start_at->diffInMinutes($request->requested_end_at));
    }

    public function test_long_weekly_visit_uses_common_and_per_day_total_hours(): void
    {
        $service = app(HomepageCareRequestService::class);
        $form = $service->validate($this->data(['request_type' => 'recurring', 'days' => [1],
            'duration' => '12_plus', 'custom_hours' => '13.5']));
        $this->assertSame('22:30', $service->schedule($form)['recurring_schedule'][0]['end_time']);
        $form['different_hours'] = true;
        $form['custom_hours'] = ''; // The hidden common duration does not constrain per-day hours.
        $form['day_schedule'] = [1 => ['start_time' => '07:00', 'duration' => '12_plus', 'custom_hours' => '14']];
        $user = User::factory()->create(['role' => 'family']);
        $this->ready($form, $user)->call('submit')->assertHasNoErrors();
        $this->assertSame([['day' => 1, 'start_time' => '07:00', 'end_time' => '21:00']], CareRequest::sole()->recurringScheduleSlots());
    }

    public function test_signup_requires_a_phone_number_before_creating_the_account(): void
    {
        $component = $this->ready()->set('name', 'Jamie')->set('email', 'jamie@example.test')->set('password', 'RequestTest!2026')->set('accept_terms', true);
        foreach (['', '        ', 'not-a-phone', '1234567'] as $phone) {
            $component->set('phone', $phone)->call('submit')->assertHasErrors('phone');
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('care_requests', 0);
        }
        $component->set('phone', '(919) 555-0101')->call('submit')->assertHasNoErrors();
        $this->assertSame('(919) 555-0101', User::sole()->phone);
    }

    public function test_homepage_choice_opens_a_dedicated_page_without_creating_an_account(): void
    {
        $this->get(route('landing', ['utm_source' => 'homepage-test']))->assertOk()
            ->assertSee('data-testid="care-request-entry"', false)
            ->assertDontSee('data-testid="homepage-care-request"', false)
            ->assertSessionMissing(HomepageCareRequest::SESSION_KEY);
        $this->post(route('landing.request-care.start'), ['type' => 'recurring'])
            ->assertRedirect(route('landing.request-care'));
        $this->get(route('landing.request-care'))->assertOk()->assertSeeText('Regular care')
            ->assertSee('data-testid="homepage-care-request"', false)
            ->assertDontSee('Support that fits your life')->assertDontSee('Free to post')
            ->assertSessionHas(HomepageCareRequest::SESSION_KEY.'.form.request_type', 'recurring');
        $this->assertSame('homepage-test', session(\App\Services\FamilyAcquisition\FamilySignupAttribution::SESSION_KEY.'.utm_source'));
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('care_requests', 0);
    }

    public function test_entry_choice_is_consumed_once_and_refresh_preserves_the_current_step(): void
    {
        $this->post(route('landing.request-care.start'), ['type' => 'recurring']);
        $this->get(route('landing.request-care'))->assertOk();
        Livewire::test(HomepageCareRequest::class)
            ->set('form', $this->data(['request_type' => 'recurring', 'days' => [1, 3]]))
            ->call('nextStep')->call('nextStep')->assertHasNoErrors()->assertSet('step', 3);
        $this->get(route('landing.request-care'))->assertOk()->assertSeeText('Who will we be helping?')
            ->assertSessionHas(HomepageCareRequest::SESSION_KEY.'.step', 3);
        $this->post(route('landing.request-care.start'), ['type' => 'one_time']);
        $this->get(route('landing.request-care'))->assertOk()->assertSeeText('What would you like help with?')
            ->assertSessionHas(HomepageCareRequest::SESSION_KEY.'.form.request_type', 'one_time')
            ->assertSessionHas(HomepageCareRequest::SESSION_KEY.'.form.zip', '27704');
    }

    public function test_invalid_homepage_choices_do_not_start_a_request(): void
    {
        $this->from(route('landing'))->post(route('landing.request-care.start'), ['type' => 'invalid'])
            ->assertRedirect(route('landing'))->assertSessionHasErrors('type')
            ->assertSessionMissing('homepage_care_request_type');
        $this->assertDatabaseCount('care_requests', 0);
    }

    public function test_existing_family_signs_in_at_the_end_without_reentering_care_details(): void
    {
        $user = User::factory()->create(['role' => 'family', 'email' => 'existing@example.test', 'password' => 'ExistingPass!2026']);
        app(FamilyOnboardingService::class)->enrollRegistration($user);
        $this->ready()->call('setAuthMode', 'login')->set('email', 'existing@example.test')->set('password', 'bad-password')
            ->call('submit')->assertHasErrors('email')->assertSet('form.city', 'Durham')
            ->set('password', 'ExistingPass!2026')->call('submit')->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('care_requests', 1);
        $this->assertFalse(app(FamilyOnboardingService::class)->pending($user));
    }

    public function test_refresh_and_back_keep_the_request_but_never_store_account_credentials(): void
    {
        $component = Livewire::test(HomepageCareRequest::class)->set('form', $this->data())->call('nextStep')->assertSet('step', 2);
        $key = $component->get('draftKey');
        $restored = Livewire::test(HomepageCareRequest::class)->assertSet('draftKey', $key)->assertSet('step', 2)->assertSet('form.zip', '27704');
        $restored->set('form.start_time', '13:30')->call('goToStep', 1)->assertSet('form.start_time', '13:30')
            ->call('nextStep')->call('nextStep')->call('nextStep')->set('password', 'NeverSaveMe!')->call('goToStep', 3);
        $this->assertStringNotContainsString('NeverSaveMe!', json_encode(session(HomepageCareRequest::SESSION_KEY)));
        Livewire::test(HomepageCareRequest::class)->assertSet('step', 3)->assertSet('password', '');
    }

    public function test_old_tabs_cannot_overwrite_a_newer_draft_or_restart_it_on_submit(): void
    {
        $first = Livewire::test(HomepageCareRequest::class)->set('form', $this->data());
        $other = Livewire::test(HomepageCareRequest::class)->set('form', $this->data());
        $first->call('nextStep')->assertSet('step', 2);
        $other->call('nextStep')->assertHasErrors('draft');
        $this->assertSame(2, session(HomepageCareRequest::SESSION_KEY.'.step'));
    }

    public function test_each_step_validates_and_accounts_are_not_created_for_invalid_requests(): void
    {
        Livewire::test(HomepageCareRequest::class)->call('nextStep')->assertHasErrors(['form.care_for', 'form.tasks', 'form.zip'])->assertSet('step', 1);
        $this->ready()->set('name', 'Jamie')->set('phone', '919-555-0101')->set('email', 'jamie@example.test')->set('password', 'RequestTest!2026')
            ->set('accept_terms', true)->set('form.tasks', [999999])->call('submit')->assertHasErrors('form.tasks.0');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('care_requests', 0);
    }

    public function test_duplicate_email_prompts_sign_in_and_preserves_the_request(): void
    {
        User::factory()->create(['role' => 'family', 'email' => 'jamie@example.test']);
        $this->ready()->set('name', 'Jamie')->set('phone', '919-555-0101')->set('email', 'jamie@example.test')->set('password', 'RequestTest!2026')
            ->set('accept_terms', true)->call('submit')->assertHasErrors('email')->assertSee('Choose Sign in')
            ->assertSet('step', 4)->assertSet('form.address_line1', '100 Test Street');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('care_requests', 0);
    }

    public function test_retry_returns_the_posted_request_even_after_its_start_time(): void
    {
        $user = User::factory()->create(['role' => 'family']);
        $component = $this->ready($this->data(['start_date' => '2026-12-10', 'start_time' => '11:00']), $user);
        $component->call('submit')->assertHasNoErrors();
        $request = CareRequest::sole();
        $this->travel(3)->hours();
        $component->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('family.requests.show', ['careRequest' => $request->id, 'tab' => 'invite'], false));
        $this->assertSame($request->id, app(HomepageCareRequestService::class)->publish($user, $component->get('form'), $component->get('draftKey'))->id);
        $this->assertDatabaseCount('care_requests', 1);
    }

    public function test_switching_to_one_visit_ignores_the_previous_weekly_end_date(): void
    {
        $user = User::factory()->create(['role' => 'family']);
        $this->ready($this->data(['end_date' => '2026-12-11']), $user)->call('submit')->assertHasNoErrors();
        $this->assertSame('one_time', CareRequest::sole()->request_type);
        $this->assertNull(CareRequest::sole()->recurring_ends_on);
    }

    public function test_publication_failure_rolls_back_the_new_account_and_preserves_the_draft(): void
    {
        $component = $this->ready()->set('name', 'Jamie')->set('phone', '919-555-0101')->set('email', 'jamie@example.test')->set('password', 'RequestTest!2026')->set('accept_terms', true);
        $this->mock(FamilyOnboardingService::class)->shouldReceive('completeFromPostedRequest')->once()
            ->andThrow(ValidationException::withMessages(['submit' => 'Please retry posting.']));
        $component->call('submit')->assertHasErrors('submit')->assertSet('step', 4)->assertSet('form.city', 'Durham');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('family_accounts', 0);
        $this->assertDatabaseCount('care_requests', 0);
        $this->assertDatabaseCount('care_request_recipients', 0);
        Event::assertNotDispatched(Registered::class);
    }

    public function test_signed_in_non_family_and_revoked_accounts_cannot_publish(): void
    {
        foreach (['caregiver', 'admin'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->ready(user: $user)->call('submit')->assertForbidden();
        }
        $user = User::factory()->create(['role' => 'family']);
        $component = $this->ready(user: $user);
        $user->forceFill(['access_revoked_at' => now()])->save();
        $component->call('submit')->assertForbidden();
        $this->assertDatabaseCount('care_requests', 0);
    }

    public function test_existing_saved_household_details_are_not_overwritten_by_a_new_request(): void
    {
        $user = User::factory()->create(['role' => 'family']);
        $account = app(FamilyAccountProvisioner::class)->provisionOwner($user);
        $household = FamilyHouseholdProfile::create(['family_account_id' => $account->id, 'family_user_id' => $user->id,
            'address_line1' => 'Existing home', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $this->ready(user: $user)->call('submit')->assertHasNoErrors();
        $this->assertSame('Existing home', $household->fresh()->address_line1);
        $this->assertSame('100 Test Street', CareRequest::sole()->address_line1);
    }

    public static function invalidSchedules(): array
    {
        return [
            'past time' => [['start_date' => '2026-12-10', 'start_time' => '09:00'], 'form.start_time'],
            'bad length' => [['duration' => '10'], 'form.duration'],
            'no weekly days' => [['request_type' => 'recurring'], 'form.days'],
            'no visit in range' => [['request_type' => 'recurring', 'days' => [3], 'end_date' => '2026-12-14'], 'form.end_date'],
            'overnight recurrence' => [['request_type' => 'recurring', 'days' => [1], 'start_time' => '23:00'], 'form.start_time'],
            'missing per-day hours' => [['request_type' => 'recurring', 'days' => [1], 'different_hours' => true], 'form.day_schedule.1.start_time'],
            'DST gap' => [['start_date' => '2027-03-14', 'start_time' => '02:30'], 'form.start_time'],
            'missing long duration' => [['duration' => '12_plus'], 'form.custom_hours'],
            'invalid long duration' => [['duration' => '12_plus', 'custom_hours' => '12.75'], 'form.custom_hours'],
            'too short for long choice' => [['duration' => '12_plus', 'custom_hours' => '4'], 'form.custom_hours'],
            'too long for one visit' => [['duration' => '12_plus', 'custom_hours' => '25'], 'form.custom_hours'],
            'missing weekday long duration' => [['request_type' => 'recurring', 'days' => [1], 'different_hours' => true,
                'day_schedule' => [1 => ['start_time' => '08:00', 'duration' => '12_plus']]], 'form.day_schedule.1.custom_hours'],
            'weekday crosses midnight' => [['request_type' => 'recurring', 'days' => [1], 'different_hours' => true,
                'day_schedule' => [1 => ['start_time' => '12:00', 'duration' => '12_plus', 'custom_hours' => '13']]], 'form.day_schedule.1.start_time'],
        ];
    }

    #[DataProvider('invalidSchedules')]
    public function test_invalid_schedule_never_reaches_publication(array $changes, string $error): void
    {
        try {
            app(HomepageCareRequestService::class)->validate($this->data($changes));
            $this->fail('Invalid schedule was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($error, $exception->errors());
        }
        $this->assertDatabaseCount('care_requests', 0);
    }

    public function test_submission_keys_do_not_grant_access_to_another_familys_request(): void
    {
        $first = User::factory()->create(['role' => 'family']);
        $second = User::factory()->create(['role' => 'family']);
        $key = (string) Str::uuid();
        $service = app(HomepageCareRequestService::class);
        $service->publish($first, $this->data(), $key);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->publish($second, $this->data(), $key);
    }

    private function ready(?array $form = null, ?User $user = null)
    {
        session()->forget(HomepageCareRequest::SESSION_KEY);
        if ($user) {
            $this->actingAs($user);
        }

        return Livewire::test(HomepageCareRequest::class)->set('form', $form ?? $this->data())
            ->call('nextStep')->assertHasNoErrors()->call('nextStep')->assertHasNoErrors()
            ->call('nextStep')->assertHasNoErrors()->assertSet('step', 4);
    }

    private function data(array $changes = []): array
    {
        return array_replace(HomepageCareRequestService::defaults(), ['care_for' => 'other', 'zip' => '27704',
            'tasks' => [CareTask::firstOrCreate(['name' => 'Companionship'])->id, CareTask::firstOrCreate(['name' => 'Meal preparation'])->id],
            'start_date' => '2026-12-14', 'start_time' => '09:00', 'duration' => '120', 'recipient_name' => 'Morgan Parent',
            'relationship' => 'Parent', 'address_line1' => '100 Test Street', 'city' => 'Durham', 'state' => 'NC',
            'notes' => 'Help with breakfast and a short walk.'], $changes);
    }
}
