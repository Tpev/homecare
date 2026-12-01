<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\RequestActions;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\User;
use App\Services\Booking\StaffCaregiverRemovalService;
use App\Services\RegularCare\CarePlanOccurrenceService;
use App\Services\RegularCare\CarePlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerCareQuickActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(8, 0));
        config(['services.stripe.bypass' => true, 'marketplace.caregiver_prelaunch_mode' => false]);
        Mail::fake();
        Notification::fake();
    }

    public static function roles(): array
    {
        return [['admin'], ['customer_success']];
    }

    #[DataProvider('roles')]
    public function test_staff_edit_booked_care_without_taking_over_or_changing_status(string $role): void
    {
        [$request, $booking] = $this->oneTime();
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAs($actor)->get(route('customer-care.show', $request))->assertOk()->assertSeeLivewire(RequestActions::class);
        Livewire::test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.title', 'Updated care')->set('form.care_notes', 'Updated instructions')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('customer-care.show', $request));
        $this->assertSame('Updated care', $request->fresh()->title);
        $this->assertSame('filled', $request->fresh()->status);
        $this->assertFalse($request->fresh()->staff_managed);
        $this->assertSame($booking->id, $request->fresh()->booking->id);
        $this->assertSame('Updated instructions', $request->fresh()->recipient->care_notes);
        $this->assertDatabaseHas('customer_care_actions', ['actor_user_id' => $actor->id, 'action' => 'request_updated']);
    }

    #[DataProvider('roles')]
    public function test_staff_remove_without_a_reason_from_cs_and_can_retry_safely(string $role): void
    {
        [$request, $booking] = $this->oneTime(['staff_managed' => true]);
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAs($actor)->get(route('customer-care.show', ['careRequest' => $request, 'panel' => 'visits']))->assertOk()->assertSee('Edit visit')->assertSee('Remove caregiver');
        $page = Livewire::test(RequestActions::class, ['careRequest' => $request->id])->call('startRemoval', $booking->id)
            ->assertSee('(optional)')->assertDontSee('wire:confirm', false);
        $page->call('removeCaregiver')->assertHasNoErrors();
        $this->assertSame('open', $request->fresh()->status);
        $this->assertNull($request->fresh()->booking);
        $this->assertSame('cancelled', $booking->fresh()->status);
        $page->call('removeCaregiver')->assertHasNoErrors();
        $this->assertSame(1, $booking->events()->where('event_type', StaffCaregiverRemovalService::EVENT)->count());
        Notification::assertNotSentTo($request->family, \App\Notifications\MarketplaceEventNotification::class);
    }

    public function test_staff_can_complete_an_open_request_missing_recipient_details(): void
    {
        $request = $this->careRequest();
        $request->recipient()->delete();
        $actor = User::factory()->create(['role' => 'customer_success']);
        Livewire::actingAs($actor)->test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.recipient_name', 'Pat Family')->call('save')->assertHasNoErrors();
        $this->assertSame('Pat Family', $request->fresh()->recipient->full_name);
        $this->assertSame('open', $request->fresh()->status);
    }

    public function test_past_dates_do_not_block_care_note_edits_and_completed_time_is_preserved(): void
    {
        [$request, $booking] = $this->oneTime();
        $booking->update(['status' => 'completed', 'scheduled_start_at' => now()->subDay(), 'scheduled_end_at' => now()->subDay()->addHours(2), 'worked_minutes' => 113]);
        $actor = User::factory()->create(['role' => 'customer_success']);
        Livewire::actingAs($actor)->test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.home_access_notes', 'Use the side door.')->call('save')->assertHasNoErrors();
        $this->assertSame(113, $booking->fresh()->worked_minutes);
        $this->assertSame('completed', $booking->fresh()->status);
    }

    public function test_stale_edit_does_not_overwrite_a_newer_change(): void
    {
        [$request] = $this->oneTime();
        $page = Livewire::actingAs(User::factory()->create(['role' => 'admin']))->test(RequestActions::class, ['careRequest' => $request->id])->call('edit');
        $request->update(['title' => 'Another operator saved this']);
        $page->set('form.title', 'Old form')->call('save')->assertHasErrors('edit');
        $this->assertSame('Another operator saved this', $request->fresh()->title);
    }

    public function test_one_visit_can_be_moved_without_changing_the_regular_schedule(): void
    {
        [$request, $plan] = $this->recurring(false);
        $booking = $plan->generatedBookings()->orderBy('scheduled_start_at')->firstOrFail();
        $slots = $plan->weeklyScheduleSlots();
        Livewire::actingAs(User::factory()->create(['role' => 'customer_success']))->test(RequestActions::class, ['careRequest' => $request->id])
            ->call('editVisit', $booking->id)->set('form.start', '2026-12-01T14:00')->set('form.end', '2026-12-01T16:00')
            ->call('save')->assertHasNoErrors();
        app(CarePlanOccurrenceService::class)->materialize($plan->fresh());
        $this->assertSame('14:00', $booking->fresh()->scheduled_start_at->format('H:i'));
        $this->assertSame($slots, $plan->fresh()->weeklyScheduleSlots());
    }

    public static function recurringKinds(): array
    {
        return [['standalone', false], ['shared', true]];
    }

    #[DataProvider('recurringKinds')]
    public function test_recurring_edits_update_future_visits_and_survive_generation(string $name, bool $shared): void
    {
        [$request, $plan] = $this->recurring($shared);
        $first = $plan->generatedBookings()->orderBy('scheduled_start_at')->firstOrFail();
        $first->update(['status' => 'completed', 'worked_minutes' => 120, 'completed_at' => now()->subDay(),
            'scheduled_start_at' => now()->subDay()->setTime(10, 0), 'scheduled_end_at' => now()->subDay()->setTime(12, 0)]);
        Livewire::actingAs(User::factory()->create(['role' => 'admin']))->test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.slots.0.start_time', '13:00')->set('form.slots.0.end_time', '15:00')
            ->set('form.care_notes', 'Updated recurring notes')->call('save')->assertHasNoErrors();
        $this->assertSame('13:00', $plan->fresh()->weeklyScheduleSlots()[0]['start_time']);
        $this->assertSame('completed', $first->fresh()->status);
        $this->assertSame(120, $first->fresh()->worked_minutes);
        $this->assertSame('Updated recurring notes', $plan->fresh()->recipient_snapshot['care_notes']);
        app(CarePlanOccurrenceService::class)->materialize($plan->fresh());
        $tuesdays = $plan->generatedBookings()->where('status', 'scheduled')->get()->filter(fn ($visit) => $visit->scheduled_start_at->dayOfWeek === 2);
        $this->assertNotEmpty($tuesdays);
        foreach ($tuesdays as $visit) {
            $this->assertSame('13:00', $visit->scheduled_start_at->format('H:i'));
        }
        Livewire::test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.slots.0.start_time', '10:00')->set('form.slots.0.end_time', '12:00')->call('save')->assertHasNoErrors();
        $this->assertTrue($plan->generatedBookings()->where('status', 'scheduled')->get()->contains(fn ($visit) => $visit->scheduled_start_at->dayOfWeek === 2 && $visit->scheduled_start_at->format('H:i') === '10:00'));
    }

    #[DataProvider('recurringKinds')]
    public function test_recurring_removal_offers_both_scopes_in_cs(string $name, bool $shared): void
    {
        [$request, $plan] = $this->recurring($shared);
        $visit = $plan->generatedBookings()->orderBy('scheduled_start_at')->firstOrFail();
        Livewire::actingAs(User::factory()->create(['role' => 'customer_success']))->test(RequestActions::class, ['careRequest' => $request->id])
            ->call('startRemoval', $visit->id)->assertSee('This visit only')->assertSee('All upcoming visits with this caregiver')
            ->set('scope', 'upcoming')->call('removeCaregiver')->assertHasNoErrors();
        $this->assertSame('ended', $plan->fresh()->status);
        $this->assertSame(0, $plan->generatedBookings()->where('status', 'scheduled')->count());
    }

    public function test_ending_active_care_preserves_worked_time_and_payment_for_review(): void
    {
        [$request, $booking] = $this->oneTime(['staff_managed' => true]);
        $booking->update(['status' => 'paused', 'started_at' => now()->subHour(), 'paused_at' => now()->subMinutes(10),
            'total_paused_seconds' => 300, 'scheduled_start_at' => now()->subHour(), 'scheduled_end_at' => now()->addHour()]);
        Livewire::actingAs(User::factory()->create(['role' => 'customer_success']))->test(RequestActions::class, ['careRequest' => $request->id])
            ->call('startRemoval', $booking->id)->assertSee('End visit &amp; reopen care', false)->call('removeCaregiver')->assertHasNoErrors();
        $this->assertSame('completed', $booking->fresh()->status);
        $this->assertSame(45, $booking->fresh()->worked_minutes);
        $this->assertSame(900, $booking->fresh()->total_paused_seconds);
        $this->assertNull($booking->fresh()->family_confirmed_at);
        $this->assertSame('draft', $booking->payment->fresh()->status);
        $replacement = CareRequest::where('replacement_for_booking_id', $booking->id)->sole();
        $this->assertSame('open', $replacement->status);
        $this->assertTrue($replacement->requested_start_at->gt(now()));
        $this->assertTrue($replacement->staff_managed);
        $this->assertSame($replacement->id, app(StaffCaregiverRemovalService::class)->remove(auth()->user(), $request, $booking->id, 'visit', '', true)->id);
    }

    public function test_overlapping_visit_changes_are_rejected_without_partial_edits(): void
    {
        [$request, $booking] = $this->oneTime();
        [$other, $otherBooking] = $this->oneTime();
        $otherBooking->update(['caregiver_user_id' => $booking->caregiver_user_id, 'scheduled_start_at' => '2026-12-02 14:00', 'scheduled_end_at' => '2026-12-02 16:00']);
        Livewire::actingAs(User::factory()->create(['role' => 'admin']))->test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.title', 'Must roll back')->set('form.start', '2026-12-02T14:00')->set('form.end', '2026-12-02T16:00')
            ->call('save')->assertHasErrors('edit');
        $this->assertSame('Companionship', $request->fresh()->title);
        $this->assertSame('2026-12-01', $booking->fresh()->scheduled_start_at->toDateString());
    }

    #[DataProvider('recurringKinds')]
    public function test_ending_active_recurring_care_reopens_today_and_future_care(string $name, bool $shared): void
    {
        [$request, $plan] = $this->recurring($shared);
        $booking = $plan->generatedBookings()->orderBy('scheduled_start_at')->firstOrFail();
        $this->travelTo($booking->scheduled_start_at->copy()->addHour());
        $booking->update(['status' => 'in_progress', 'started_at' => $booking->scheduled_start_at]);
        Livewire::actingAs(User::factory()->create(['role' => 'customer_success']))->test(RequestActions::class, ['careRequest' => $request->id])
            ->call('startRemoval', $booking->id)->set('scope', 'upcoming')->call('removeCaregiver')->assertHasNoErrors();
        $this->assertSame('completed', $booking->fresh()->status);
        $this->assertSame(60, $booking->fresh()->worked_minutes);
        $this->assertSame('ended', $plan->fresh()->status);
        $remaining = CareRequest::where('replacement_for_booking_id', $booking->id)->where('request_type', 'one_time')->sole();
        $this->assertTrue($remaining->requested_start_at->gt(now()));
        $this->assertTrue($remaining->requested_end_at->eq($booking->scheduled_end_at));
        $this->assertSame('open', $remaining->status);
        $candidate = $remaining->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'applied', 'proposed_rate' => 30]);
        $newBooking = app(\App\Services\Marketplace\CareRequestHiringService::class)->hire($request->family, $candidate)['booking'];
        $this->assertSame('scheduled', $newBooking->status);
        $this->assertNotSame($booking->id, $newBooking->id);
    }

    public function test_access_is_rechecked_and_bookings_are_scoped(): void
    {
        [$request, $booking] = $this->oneTime();
        [$other, $otherBooking] = $this->oneTime();
        foreach (['family', 'caregiver', 'sales'] as $role) {
            Livewire::actingAs(User::factory()->create(['role' => $role]))->test(RequestActions::class, ['careRequest' => $request->id])->assertForbidden();
        }
        $actor = User::factory()->create(['role' => 'admin']);
        try {
            Livewire::actingAs($actor)->test(RequestActions::class, ['careRequest' => $request->id])->call('startRemoval', $otherBooking->id);
            $this->fail('A different request’s booking must not be selectable.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame('scheduled', $otherBooking->fresh()->status);
        }
        $page = Livewire::test(RequestActions::class, ['careRequest' => $request->id])->call('edit');
        $actor->forceFill(['access_revoked_at' => now()])->save();
        $page->call('save')->assertForbidden();
        $this->assertSame('scheduled', $booking->fresh()->status);
    }

    #[DataProvider('recurringKinds')]
    public function test_edit_visit_can_update_the_caregivers_upcoming_schedule(string $name, bool $shared): void
    {
        [$request, $plan] = $this->recurring($shared);
        $visit = $plan->generatedBookings()->orderBy('scheduled_start_at')->firstOrFail();
        Livewire::actingAs(User::factory()->create(['role' => 'admin']))->test(RequestActions::class, ['careRequest' => $request->id])
            ->call('editVisit', $visit->id)->set('scope', 'upcoming')->set('form.slots.0.end_time', '13:00')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('13:00', $plan->fresh()->weeklyScheduleSlots()[0]['end_time']);
        $this->assertSame('13:00', $request->fresh()->recurringScheduleSlots()[0]['end_time']);
        $this->assertSame('scheduled', $visit->fresh()->status);
        $this->assertSame('13:00', $visit->fresh()->scheduled_end_at->format('H:i'));
        app(CarePlanOccurrenceService::class)->materialize($plan->fresh());
        $this->assertSame('scheduled', $visit->fresh()->status);
    }

    public function test_shared_schedule_edit_keeps_other_caregivers_assigned_visits(): void
    {
        $request = $this->careRequest(['request_type' => 'recurring', 'staff_managed' => true, 'requested_start_at' => null, 'requested_end_at' => null,
            'recurring_days' => [2, 4], 'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00',
            'recurring_starts_on' => '2026-12-01', 'recurring_ends_on' => '2026-12-31']);
        $plans = [];
        foreach ([2, 4] as $day) {
            $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'applied', 'proposed_rate' => 30, 'selected_days' => [$day]]);
            $plans[] = app(CarePlanService::class)->activateFromRecurringRequest($request->fresh(), $application, $request->family);
        }
        $unchanged = $plans[1]->generatedBookings()->get(['id', 'status', 'scheduled_start_at', 'scheduled_end_at'])->toArray();
        Livewire::actingAs(User::factory()->create(['role' => 'customer_success']))->test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.slots.0.start_time', '14:00')->set('form.slots.0.end_time', '16:00')->call('save')->assertHasNoErrors();
        $this->assertSame($unchanged, $plans[1]->generatedBookings()->get(['id', 'status', 'scheduled_start_at', 'scheduled_end_at'])->toArray());
        $this->assertSame('14:00', $plans[0]->fresh()->weeklyScheduleSlots()[0]['start_time']);
    }

    #[DataProvider('recurringKinds')]
    public function test_custom_pay_is_isolated_and_survives_recurring_schedule_recreation(string $name, bool $shared): void
    {
        [$request, $plan] = $this->recurring($shared);
        $visit = $plan->generatedBookings()->orderBy('scheduled_start_at')->firstOrFail();
        $actor = User::factory()->create(['role' => 'customer_success']);
        $pay = app(\App\Services\CustomerCare\CaregiverPayService::class);
        $pay->save($actor, $visit, '35', $pay->version($visit));
        $original = $visit->fresh();
        $this->assertSame(2700, $plan->generatedBookings()->whereKeyNot($visit->id)->first()->caregiver_gross_rate_cents);
        Livewire::actingAs($actor)->test(RequestActions::class, ['careRequest' => $request->id])->call('edit')
            ->set('form.slots.0.start_time', '13:00')->set('form.slots.0.end_time', '15:00')->call('save')->assertHasNoErrors();
        $rescheduled = $plan->generatedBookings()->where('status', 'scheduled')->whereDate('scheduled_start_at', $original->scheduled_start_at->toDateString())->sole();
        $this->assertSame(3500, $rescheduled->caregiver_gross_rate_cents);
        $this->assertSame($original->caregiver_pay_key, $rescheduled->caregiver_pay_key);
        $this->assertSame(3000, $rescheduled->family_care_rate_cents);
        app(CarePlanOccurrenceService::class)->materialize($plan->fresh());
        $this->assertSame(3500, $rescheduled->fresh()->caregiver_gross_rate_cents);
    }

    public function test_removal_preserves_advertised_pay_but_not_assigned_caregiver_increase(): void
    {
        $request = $this->careRequest(['staff_managed' => true]);
        $actor = User::factory()->create(['role' => 'admin']);
        $pay = app(\App\Services\CustomerCare\CaregiverPayService::class);
        $pay->save($actor, $request, '32', $pay->version($request));
        $caregiver = $this->caregiver();
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 32]);
        $result = app(\App\Services\Marketplace\CareRequestHiringService::class)->hire($request->family, $application);
        $booking = $result['booking'];
        $pay->save($actor, $booking, '37', $pay->version($booking));
        $replacement = app(StaffCaregiverRemovalService::class)->remove($actor, $request->fresh(), $booking->id, 'visit', '');
        $newCaregiver = $this->caregiver();
        $this->assertSame(3200, app(\App\Support\MarketplacePricing::class)->caregiverQuoteForRequest($replacement, $newCaregiver->id)['caregiver_gross_rate_cents']);
        $this->assertSame(3700, $booking->fresh()->caregiver_gross_rate_cents);
    }

    private function caregiver(): User
    {
        $user = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $user->id, 'status' => 'active', 'platform_hourly_rate' => 30,
            'screening_initial_approved_at' => now(), 'bio' => str_repeat('Experienced caregiver. ', 4), 'years_experience' => 5,
            'service_area_zip' => '27601', 'service_radius_miles' => 25, 'identity_verified_at' => now(), 'identity_verification_status' => 'approved']);

        return $user;
    }

    private function careRequest(array $extra = []): CareRequest
    {
        $request = CareRequest::create(array_merge(['family_user_id' => User::factory()->create(['role' => 'family'])->id,
            'title' => 'Companionship', 'scope_of_work' => 'Help at home.', 'status' => 'open', 'request_type' => 'one_time',
            'requested_start_at' => '2026-12-01 10:00', 'requested_end_at' => '2026-12-01 12:00',
            'address_line1' => '123 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601'], $extra));
        $request->recipient()->create(['full_name' => 'Care recipient', 'relationship_to_family' => 'Parent']);
        $request->tasks()->attach(CareTask::firstOrCreate(['name' => 'Companionship'])->id);

        return $request;
    }

    private function oneTime(array $extra = []): array
    {
        $request = $this->careRequest(['status' => 'filled', ...$extra]);
        $caregiver = $this->caregiver();
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 30]);
        $booking = CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $request->family_user_id, 'family_account_id' => $request->family_account_id, 'caregiver_user_id' => $caregiver->id,
            'status' => 'scheduled', 'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at]);
        CareBookingPayment::create(['care_booking_id' => $booking->id, 'family_user_id' => $request->family_user_id,
            'family_account_id' => $request->family_account_id, 'caregiver_user_id' => $caregiver->id, 'status' => 'draft', 'currency' => 'usd']);

        return [$request, $booking];
    }

    private function recurring(bool $shared): array
    {
        $request = $this->careRequest(['request_type' => 'recurring', 'staff_managed' => true, 'requested_start_at' => null, 'requested_end_at' => null,
            'recurring_days' => [2, 4], 'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00',
            'recurring_starts_on' => '2026-12-01', 'recurring_ends_on' => '2026-12-31']);
        $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'applied', 'proposed_rate' => 30,
            ...($shared ? ['selected_days' => [2, 4]] : [])]);
        $plan = app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $request->family);

        return [$request->fresh(), $plan->fresh()];
    }
}
