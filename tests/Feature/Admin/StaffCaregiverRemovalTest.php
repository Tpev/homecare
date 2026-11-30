<?php

namespace Tests\Feature\Admin;

use App\Exceptions\Payments\PaymentException;
use App\Livewire\Admin\CareRequestShow;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\Booking\StaffCaregiverRemovalService;
use App\Services\Marketplace\CareRequestHiringService;
use App\Services\Payments\StripeClient;
use App\Services\RegularCare\CarePlanOccurrenceService;
use App\Services\RegularCare\CarePlanService;
use App\Services\RegularCare\SharedCareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffCaregiverRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(8, 0));
        config(['services.stripe.bypass' => true, 'marketplace.caregiver_prelaunch_mode' => false]);
        Notification::fake();
    }

    #[DataProvider('staffRoles')]
    public function test_staff_removes_a_one_time_caregiver_and_can_hire_a_replacement(string $role): void
    {
        [$request, $booking] = $this->oneTime();
        $actor = User::factory()->create(['role' => $role]);
        $candidate = $request->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'not_selected', 'proposed_rate' => 30]);
        $originalCaregiverId = $booking->caregiver_user_id;
        $page = Livewire::actingAs($actor)->test(CareRequestShow::class, ['careRequest' => $request])
            ->assertSee('Remove caregiver')->call('startCaregiverRemoval', $booking->id)
            ->assertDontSee('All upcoming visits with this caregiver')
            ->set('removalReason', 'The family requested a replacement.')
            ->call('removeCaregiver')->assertHasNoErrors()->assertSee('is open for a replacement');
        $this->assertSame('open', $request->fresh()->status);
        $this->assertNull($request->fresh()->booking);
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame($actor->id, $booking->fresh()->cancelled_by_user_id);
        $this->assertSame($originalCaregiverId, $booking->fresh()->caregiver_user_id);
        $this->assertSame('withdrawn', $booking->application->fresh()->status);
        $this->assertSame('applied', $candidate->fresh()->status);
        $this->assertSame('cancelled', $booking->payment->fresh()->status);

        $result = app(CareRequestHiringService::class)->hire($request->family, $candidate->fresh());
        $this->assertNotSame($booking->id, $result['booking']->id);
        // A double click or stale browser must not remove the replacement.
        $this->remove($request, $booking, 'visit', $actor);
        $this->assertSame('filled', $request->fresh()->status);
        $this->assertSame($result['booking']->id, $request->fresh()->booking->id);
        $this->assertSame(1, $booking->events()->where('event_type', StaffCaregiverRemovalService::EVENT)->count());
    }

    public static function staffRoles(): array
    {
        return [['admin'], ['customer_success']];
    }

    #[DataProvider('recurringKinds')]
    public function test_one_recurring_visit_reopens_without_ending_or_regenerating_the_assignment(bool $shared): void
    {
        [$source, $plan] = $this->recurring($shared);
        $bookings = $plan->generatedBookings()->orderBy('scheduled_start_at')->get();
        $visit = $bookings->first();
        $other = $bookings->get(1);
        Livewire::actingAs(User::factory()->create(['role' => 'customer_success']))
            ->test(CareRequestShow::class, ['careRequest' => $source])
            ->call('startCaregiverRemoval', $visit->id)
            ->assertSee('This visit only')->assertSee('All upcoming visits with this caregiver');
        $source->update(['is_private' => true]);
        $replacement = $this->remove($source, $visit);
        $this->assertSame('one_time', $replacement->request_type);
        $this->assertSame('open', $replacement->status);
        $this->assertFalse($replacement->is_system_generated);
        $this->assertTrue($replacement->is_private);
        $this->assertNull($replacement->care_plan_id);
        $this->assertSame($visit->id, $replacement->replacement_for_booking_id);
        $this->assertTrue($replacement->requested_start_at->eq($visit->scheduled_start_at));
        $this->assertTrue($plan->fresh()->isLive());
        $this->assertSame('scheduled', $other->fresh()->status);
        app(CarePlanOccurrenceService::class)->materialize($plan->fresh());
        $this->assertSame('cancelled', $visit->fresh()->status);
        $this->assertSame(1, $plan->generatedBookings()->where('scheduled_start_at', $visit->scheduled_start_at)->count());

        $application = $replacement->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'applied', 'proposed_rate' => 30]);
        $hired = app(CareRequestHiringService::class)->hire($source->family, $application)['booking'];
        $this->assertSame('scheduled', $hired->status);
        if ($shared) {
            $this->assertNotNull($visit->fresh()->care_arrangement_need_id);
            $this->assertSame($visit->fresh()->care_arrangement_need_id, $hired->care_arrangement_need_id);
        }
        $this->assertSame($replacement->id, $this->remove($source, $visit)->id);
        $this->assertSame('filled', $replacement->fresh()->status);
    }

    #[DataProvider('recurringKinds')]
    public function test_all_upcoming_visits_end_only_this_caregiver_and_allow_a_new_hire(bool $shared): void
    {
        [$source, $plan] = $this->recurring($shared);
        $visits = $plan->generatedBookings()->orderBy('scheduled_start_at')->get();
        $past = $visits->first();
        $past->update(['scheduled_start_at' => now()->subDay(), 'scheduled_end_at' => now()->subDay()->addHours(2),
            'status' => 'completed', 'worked_minutes' => 120, 'completed_at' => now()->subDay()->addHours(2)]);
        $visit = $visits->get(1);
        $replacement = $this->remove($source, $visit, 'upcoming');
        $this->assertSame('ended', $plan->fresh()->status);
        $this->assertSame('completed', $past->fresh()->status);
        $this->assertNull($past->fresh()->replacement_released_at);
        foreach ($visits->skip(1) as $upcoming) {
            $this->assertSame('cancelled', $upcoming->fresh()->status);
            $this->assertNotNull($upcoming->fresh()->replacement_released_at);
        }
        $this->assertSame('recurring', $replacement->request_type);
        $this->assertSame('open', $replacement->status);
        if ($shared) {
            $this->assertSame($source->id, $replacement->id);
        } else {
            $this->assertNotSame($source->id, $replacement->id);
        }
        app(CarePlanOccurrenceService::class)->materialize($plan);
        $this->assertSame(0, $plan->generatedBookings()->where('status', 'scheduled')->count());
        $application = $replacement->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'applied', 'proposed_rate' => 30,
            ...($shared ? ['selected_days' => [2, 4]] : [])]);
        $newPlan = app(CarePlanService::class)->activateFromRecurringRequest($replacement, $application, $source->family);
        $this->assertNotSame($plan->id, $newPlan->id);
        $this->assertTrue($newPlan->isLive());
    }

    public static function recurringKinds(): array
    {
        return ['standalone' => [false], 'shared' => [true]];
    }

    public function test_shared_care_removal_keeps_the_other_caregivers_visits(): void
    {
        [$source, $plan] = $this->recurring(true, [2]);
        $application = $source->applications()->create(['caregiver_user_id' => $this->caregiver()->id,
            'status' => 'applied', 'proposed_rate' => 30, 'selected_days' => [4]]);
        $otherPlan = app(SharedCareService::class)->hire($source->fresh(), $application, $source->family);
        $otherIds = $otherPlan->generatedBookings()->where('status', 'scheduled')->pluck('id')->all();
        $replacement = $this->remove($source->fresh(), $plan->nextBooking, 'upcoming');
        $this->assertSame($source->id, $replacement->id);
        $this->assertTrue($otherPlan->fresh()->isLive());
        $this->assertSame($otherIds, $otherPlan->generatedBookings()->where('status', 'scheduled')->pluck('id')->all());
        $this->assertSame([2], array_column(app(SharedCareService::class)->availableSlots($source->fresh()), 'day'));
    }

    public function test_payment_release_failure_leaves_booking_and_request_unchanged(): void
    {
        [$request, $booking] = $this->oneTime();
        $booking->payment->update(['status' => 'authorized', 'stripe_payment_intent_id' => 'pi_remove_test']);
        $this->mock(StripeClient::class)->shouldReceive('cancelPaymentIntent')->once()->andThrow(new PaymentException('Unavailable'));
        try {
            $this->remove($request, $booking);
            $this->fail('Expected payment release to block reopening.');
        } catch (ValidationException) {
            $this->assertSame('scheduled', $booking->fresh()->status);
            $this->assertSame('filled', $request->fresh()->status);
            $this->assertNull($booking->fresh()->replacement_released_at);
            $this->assertSame(0, $booking->events()->where('event_type', StaffCaregiverRemovalService::EVENT)->count());
        }
    }

    public function test_removing_a_prepaid_visit_returns_reserved_hours(): void
    {
        [$request, $booking] = $this->oneTime();
        $request->update(['staff_managed' => true]);
        $booking->payment->delete();
        $booking->refresh();
        $actor = User::factory()->create(['role' => 'customer_success']);
        $wallet = app(\App\Services\CareHours\ManualCareHourCreditService::class)->credit($actor, $request->family, [
            'request_key' => (string) \Illuminate\Support\Str::uuid(), 'hours' => 5, 'amount' => '150.00',
            'reference' => 'REMOVAL-TEST', 'reason' => 'Offline care payment received.',
        ]);
        $funding = app(\App\Services\CareHours\PrepaidBookingFundingService::class);
        $funding->selectForBooking($booking, $wallet, $request->family, $actor);
        $funding->prepare($booking);
        $this->assertSame(180, $wallet->balance()['available_minutes']);
        $this->remove($request, $booking, 'visit', $actor);
        $this->assertSame(300, $wallet->balance()['available_minutes']);
        $this->assertSame('released', $funding->forBooking($booking)->status);
        $this->assertSame('open', $request->fresh()->status);
    }

    public function test_all_visits_are_validated_before_any_are_cancelled(): void
    {
        [$request, $plan] = $this->recurring(false);
        $visits = $plan->generatedBookings()->orderBy('scheduled_start_at')->get();
        $visits->last()->update(['worked_minutes' => 15]);
        try {
            $this->remove($request, $visits->first(), 'upcoming');
            $this->fail('A visit with recorded care must prevent a bulk removal.');
        } catch (ValidationException) {
            $this->assertSame($visits->count(), $plan->generatedBookings()->where('status', 'scheduled')->count());
            $this->assertTrue($plan->fresh()->isLive());
            $this->assertSame(0, CareRequest::whereNotNull('replacement_for_booking_id')->count());
        }
    }

    public function test_bulk_reopening_does_not_duplicate_an_existing_single_visit_replacement(): void
    {
        [$request, $plan] = $this->recurring(false);
        $visits = $plan->generatedBookings()->orderBy('scheduled_start_at')->get();
        $replacement = $this->remove($request, $visits->first());
        try {
            $this->remove($request, $visits->get(1), 'upcoming');
            $this->fail('An existing single-visit replacement must be resolved first.');
        } catch (ValidationException) {
            $this->assertSame('open', $replacement->fresh()->status);
            $this->assertSame('scheduled', $visits->get(1)->fresh()->status);
            $this->assertTrue($plan->fresh()->isLive());
        }
    }

    #[DataProvider('unsafeVisits')]
    public function test_started_or_paid_care_cannot_be_removed(string $target, array $attributes): void
    {
        [$request, $booking] = $this->oneTime();
        ($target === 'booking' ? $booking : $booking->payment)->update($attributes);
        $this->expectException(ValidationException::class);
        $this->remove($request, $booking);
    }

    public static function unsafeVisits(): array
    {
        return [
            ['booking', ['status' => 'in_progress', 'started_at' => '2026-11-30 08:00:00']],
            ['booking', ['worked_minutes' => 10]],
            ['payment', ['amount_captured_cents' => 6000]],
            ['payment', ['stripe_transfer_id' => 'tr_paid']],
        ];
    }

    public function test_booking_ids_and_current_staff_access_are_checked(): void
    {
        [$request, $booking] = $this->oneTime();
        [$other] = $this->oneTime();
        $actor = User::factory()->create(['role' => 'customer_success']);
        try {
            Livewire::actingAs($actor)->test(CareRequestShow::class, ['careRequest' => $other])
                ->call('startCaregiverRemoval', $booking->id);
            $this->fail('An unrelated booking must be rejected.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame('scheduled', $booking->fresh()->status);
        }
        $page = Livewire::actingAs($actor)->test(CareRequestShow::class, ['careRequest' => $request])
            ->call('startCaregiverRemoval', $booking->id)->set('removalReason', 'Caregiver is unavailable.');
        User::whereKey($actor->id)->update(['role' => 'sdr']);
        $page->call('removeCaregiver')->assertForbidden();
        $this->assertSame('scheduled', $booking->fresh()->status);
    }

    private function remove(CareRequest $request, CareBooking $booking, string $scope = 'visit', ?User $actor = null): CareRequest
    {
        return app(StaffCaregiverRemovalService::class)->remove($actor ?? User::factory()->create(['role' => 'customer_success']),
            $request, $booking->id, $scope, 'The family requested a replacement.');
    }

    private function caregiver(): User
    {
        $user = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $user->id, 'status' => 'active', 'platform_hourly_rate' => 30,
            'screening_initial_approved_at' => now(), 'bio' => str_repeat('Experienced caregiver. ', 4), 'years_experience' => 5,
            'service_area_zip' => '27601', 'service_radius_miles' => 25, 'identity_verified_at' => now(), 'identity_verification_status' => 'approved']);

        return $user;
    }

    private function request(array $extra = []): CareRequest
    {
        $family = User::factory()->create(['role' => 'family']);
        $request = CareRequest::create(array_merge(['family_user_id' => $family->id,
            'title' => 'Companionship', 'status' => 'open', 'request_type' => 'one_time',
            'requested_start_at' => now()->addDay()->setTime(10, 0), 'requested_end_at' => now()->addDay()->setTime(12, 0),
            'address_line1' => '123 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601'], $extra));
        $request->recipient()->create(['full_name' => 'Care recipient', 'relationship_to_family' => 'Parent']);

        return $request;
    }

    private function oneTime(): array
    {
        $request = $this->request(['status' => 'filled']);
        $caregiver = $this->caregiver();
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 30]);
        $booking = CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $request->family_user_id, 'family_account_id' => $request->family_account_id, 'caregiver_user_id' => $caregiver->id,
            'status' => 'scheduled', 'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at]);
        CareBookingPayment::create(['care_booking_id' => $booking->id, 'family_user_id' => $request->family_user_id,
            'family_account_id' => $request->family_account_id, 'caregiver_user_id' => $caregiver->id, 'status' => 'draft', 'currency' => 'usd']);

        return [$request, $booking];
    }

    private function recurring(bool $shared, array $days = [2, 4]): array
    {
        $request = $this->request(['request_type' => 'recurring', 'requested_start_at' => null, 'requested_end_at' => null,
            'recurring_days' => [2, 4], 'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00',
            'recurring_starts_on' => '2026-12-01', 'recurring_ends_on' => '2026-12-31']);
        $application = $request->applications()->create(['caregiver_user_id' => $this->caregiver()->id, 'status' => 'applied', 'proposed_rate' => 30,
            ...($shared ? ['selected_days' => $days] : [])]);
        $plan = app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $request->family);

        return [$request->fresh(), $plan->fresh()];
    }
}
