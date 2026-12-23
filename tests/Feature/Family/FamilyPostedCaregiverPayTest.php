<?php

namespace Tests\Feature\Family;

use App\Livewire\CustomerCare\CaregiverPay;
use App\Livewire\CustomerCare\RequestActions;
use App\Livewire\Family\ManageCareRequest;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\MarketplaceNotificationDelivery;
use App\Models\User;
use App\Services\CustomerCare\CaregiverPayService;
use App\Services\Marketplace\CareRequestHiringService;
use App\Services\Notifications\MarketplaceNotificationContextBuilder;
use App\Services\RegularCare\CarePlanOccurrenceService;
use App\Services\RegularCare\CarePlanService;
use App\Services\RegularCare\SharedCareService;
use App\Support\MarketplaceEvent;
use App\Support\MarketplacePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FamilyPostedCaregiverPayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(8, 0));
        config(['services.stripe.bypass' => true, 'marketplace.caregiver_prelaunch_mode' => false]);
        Notification::fake();
        Mail::fake();
    }

    public static function requestTypes(): array
    {
        return [['one_time'], ['recurring']];
    }

    #[DataProvider('requestTypes')]
    public function test_family_posts_at_24_and_cs_can_override_in_edit_request_without_changing_family_price(string $type): void
    {
        [$request, $family, $caregiver] = $this->scenario($type);
        $pricing = app(MarketplacePricing::class);
        $before = $pricing->quoteForRequest($request, $caregiver->id, 120);
        $this->assertSame(2400, $before['caregiver_gross_rate_cents']);
        $this->assertSame(6200, $before['total_charge_cents']);
        $this->assertNotNull($request->caregiver_pay_key);
        $this->assertSame(1, $request->caregiver_pay_revision);

        Livewire::actingAs($this->staff())->test(RequestActions::class, ['careRequest' => $request->id])
            ->call('edit')->assertSet('caregiverHourlyRate', '24.00')->assertSee('Caregiver pay · CS only')
            ->set('caregiverHourlyRate', '31.25')->set('form.title', 'Updated care request')->call('save')->assertHasNoErrors();
        $after = $pricing->quoteForRequest($request->fresh(), $caregiver->id, 120);
        $this->assertSame(3125, $after['caregiver_gross_rate_cents']);
        $this->assertSame($before['total_charge_cents'], $after['total_charge_cents']);
        $this->assertDatabaseHas('caregiver_pay_changes', ['target_id' => $request->id, 'previous_rate_cents' => 2400, 'rate_cents' => 3125]);
        $this->actingAs($family);
        $request->refresh()->update(['additional_info' => 'A family detail changed.']);
        $this->assertSame(3125, $request->fresh()->caregiver_pay_override_cents);
        $this->assertSame(2, $request->fresh()->caregiver_pay_revision);
    }

    public function test_default_does_not_change_staff_managed_system_generated_or_existing_requests(): void
    {
        [$request, $family, $caregiver] = $this->scenario();
        foreach ([['staff_managed' => true], ['created_by_user_id' => $this->staff()->id],
            ['is_system_generated' => true], ['created_by_user_id' => null]] as $changes) {
            $other = new CareRequest(array_replace($request->only(['family_user_id', 'created_by_user_id', 'title', 'status', 'request_type',
                'requested_start_at', 'requested_end_at', 'address_line1', 'city', 'state', 'zip']), $changes));
            $other->save();
            $this->assertNull($other->caregiver_pay_override_cents);
            $this->assertSame(2700, app(MarketplacePricing::class)->caregiverQuoteForRequest($other, $caregiver->id)['caregiver_gross_rate_cents']);
        }
        // Existing rows without a default are not repriced by later edits.
        $other->update(['created_by_user_id' => $family->id, 'title' => 'Changed later']);
        $this->assertNull($other->fresh()->caregiver_pay_override_cents);
    }

    public static function recurringCases(): array
    {
        return [[false, 2400], [true, 2400], [false, 3125], [true, 3125]];
    }

    #[DataProvider('recurringCases')]
    public function test_regular_and_shared_care_inherit_pay_for_offers_and_generated_visits(bool $shared, int $rate): void
    {
        [$request, $family, $caregiver] = $this->scenario('recurring');
        if ($rate !== 2400) {
            $this->override($request, '31.25');
            $request->refresh();
        }
        $attributes = ['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => $rate / 100];
        if ($shared) {
            $service = app(SharedCareService::class);
            $attributes += ['selected_days' => [1], 'offered_schedule' => $service->offer($request, [1]), 'schedule_fingerprint' => $service->fingerprint($request)];
        }
        $application = $request->applications()->create($attributes);
        $plan = app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $family);
        $pricing = app(MarketplacePricing::class);
        $this->assertSame($rate, $pricing->quoteForPlan($plan, $caregiver->id, 60)['caregiver_gross_rate_cents']);
        $confirmation = $caregiver->notificationDeliveries()->where('event_key', MarketplaceEvent::CAREGIVER_HIRED)
            ->where('channel', 'email')->sole();
        $details = collect($confirmation->payload['email_details'])->pluck('value', 'label');
        $this->assertSame('$'.number_format($rate / 100, 2).'/hour', $details['Caregiver gross rate']);
        $this->assertFalse($details->has('Hourly rate'));
        $visits = $plan->generatedBookings()->orderBy('scheduled_start_at')->get();
        $this->assertGreaterThan(1, $visits->count());
        foreach ($visits as $visit) {
            $this->assertSame($rate, $visit->caregiver_gross_rate_cents);
            $this->assertSame($rate, $visit->application->caregiver_accepted_rate_cents);
            $this->assertSame(6200, $pricing->quoteForCurrentBooking($visit, 120)['total_charge_cents']);
        }
        $this->override($visits->first(), '40');
        $this->assertSame($rate, $request->fresh()->caregiver_pay_override_cents);
        $later = app(CarePlanOccurrenceService::class)->materialize($plan, through: now()->addWeeks(10))['created'];
        $this->assertNotEmpty($later);
        foreach ($later as $visit) {
            $this->assertSame($rate, $visit->caregiver_gross_rate_cents);
        }
        $context = app(MarketplaceNotificationContextBuilder::class);
        $familyMessage = json_encode($context->enrich($family, MarketplaceEvent::REGULAR_CARE_OFFERED, 'Care offer', '', [], $plan));
        $caregiverMessage = json_encode($context->enrich($caregiver, MarketplaceEvent::REGULAR_CARE_OFFERED, 'Care offer', '', [], $plan));
        $this->assertStringNotContainsString('Caregiver gross rate', $familyMessage);
        $this->assertStringContainsString('Caregiver gross rate', $caregiverMessage);
        $this->assertStringContainsString('$'.number_format($rate / 100, 2), $caregiverMessage);
        if (! $shared) {
            Livewire::actingAs($family)->test(\App\Livewire\Family\RegularCareShow::class, ['carePlan' => $plan->id])
                ->assertDontSee('caregiver_pay_override_cents')->assertDontSee(number_format($rate / 100, 2))
                ->call('setActiveTab', 'visits')->assertDontSee('caregiver_gross_rate_cents')->assertDontSee(number_format($rate / 100, 2));
        }
    }

    public static function recurringHireEmails(): array
    {
        return [
            'family hire' => [false, '24.00'],
            'hiring service with custom pay' => [true, '31.25'],
        ];
    }

    #[DataProvider('recurringHireEmails')]
    public function test_recurring_hire_email_shows_only_the_caregivers_gross_rate(bool $viaService, string $rate): void
    {
        [$request, $family, $caregiver] = $this->scenario('recurring');
        if ($rate !== '24.00') {
            $this->override($request, $rate);
            $request->refresh();
        }
        $application = $request->applications()->create([
            'caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 30,
        ]);

        if ($viaService) {
            app(CareRequestHiringService::class)->hire($family, $application->fresh());
        } else {
            Livewire::actingAs($family)->test(ManageCareRequest::class, ['careRequest' => $request->id])
                ->call('reviewHire', $application->id)
                ->call('confirmReviewedHire')->assertHasNoErrors();
        }

        $delivery = MarketplaceNotificationDelivery::query()
            ->where('user_id', $caregiver->id)->where('event_key', MarketplaceEvent::CAREGIVER_HIRED)
            ->where('channel', 'email')->sole();
        $details = collect($delivery->payload['email_details'])->pluck('value', 'label')->all();
        $this->assertSame('$'.$rate.'/hour', $details['Caregiver gross rate'] ?? null, json_encode($details));
        $this->assertSame($family->name, $details['Family']);
        $this->assertArrayNotHasKey('Hourly rate', $details);
        $this->assertNotContains('$30.00/hour', $details);
    }

    public function test_family_pages_livewire_and_serialized_records_never_expose_caregiver_pay(): void
    {
        [$request, $family, $caregiver] = $this->scenario();
        $this->override($request, '47.25');
        $request->refresh();
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 47.25]);
        $invitation = $request->invitations()->create(['family_user_id' => $family->id, 'invited_by_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id, 'status' => 'accepted']);
        $component = Livewire::actingAs($family)->test(ManageCareRequest::class, ['careRequest' => $request->id]);
        foreach (['overview', 'invite', 'applicants', 'start'] as $tab) {
            $component->call('setActiveTab', $tab)->assertStatus(200)->assertDontSee('47.25')->assertDontSee('caregiver_pay_override_cents');
        }
        $application->update(['status' => 'hired']);
        $booking = CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'scheduled',
            'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at, 'expected_minutes' => 120]);
        $this->assertSame(4725, $booking->caregiver_gross_rate_cents);
        $payment = new CareBookingPayment(['caregiver_gross_rate_cents' => 4725, 'caregiver_amount_cents' => 9450,
            'family_care_rate_cents' => 3000, 'metadata' => ['caregiver_pay' => 4725]]);
        $booking->setRelation('payment', $payment);
        $request->setRelation('booking', $booking)->setRelation('applications', collect([$application]))->setRelation('invitations', collect([$invitation]));
        $json = $request->toJson();
        foreach (['caregiver_pay_', 'caregiver_gross_', 'caregiver_accepted_', 'proposed_rate', '4725', '47.25', '9450'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
        Livewire::actingAs($family)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('setActiveTab', 'shift')->assertStatus(200)->assertDontSee('47.25')->assertDontSee('caregiver_gross_rate_cents');
        $message = app(MarketplaceNotificationContextBuilder::class)->enrich($family, MarketplaceEvent::NEW_APPLICANT, 'New application', '', [], $application);
        $this->assertStringNotContainsString('47.25', json_encode($message));
        $this->assertStringNotContainsString('Caregiver gross', json_encode($message));
    }

    public function test_family_cannot_open_cs_pay_editor_or_edit_request_actions(): void
    {
        [$request, $family] = $this->scenario();
        Livewire::actingAs($family)->test(CaregiverPay::class, ['careRequest' => $request->id])->assertForbidden();
        Livewire::actingAs($family)->test(RequestActions::class, ['careRequest' => $request->id])->assertForbidden();
        $this->assertSame(2400, $request->fresh()->caregiver_pay_override_cents);
    }

    public function test_family_price_agreements_stay_separate_and_estimates_hide_their_caregiver_terms(): void
    {
        [$request, $family, $caregiver] = $this->scenario();
        \App\Models\CarePricingAgreement::create(['family_account_id' => $request->family_account_id, 'all_caregivers' => true,
            'created_by_user_id' => $this->staff()->id, 'reason' => 'Approved assistance', 'program' => 'care_assistance', 'active' => true,
            'family_care_rate_cents' => 2200, 'family_processing_fee_rate_cents' => 100,
            'caregiver_gross_rate_cents' => 2000, 'caregiver_fee_policy' => 'successful_charge_balance_transaction']);
        $newRequest = $request->replicate(['caregiver_pay_override_cents', 'caregiver_pay_revision', 'caregiver_pay_key', 'care_assistance_pricing_agreement_id']);
        $newRequest->save();
        $quote = app(MarketplacePricing::class)->quoteForRequest($newRequest, $caregiver->id, 60);
        $this->assertSame(2400, $quote['caregiver_gross_rate_cents']);
        $this->assertSame(2300, $quote['total_charge_cents']);
        $component = Livewire::actingAs($family)->test(\App\Livewire\Family\CreateCareRequestWizard::class)
            ->call('getEstimateAgreementProperty')->assertStatus(200);
        $this->assertSame(2200, data_get($component->effects, 'returns.0.family_care_rate_cents'));
        $this->assertStringNotContainsString('caregiver_gross_rate_cents', json_encode($component->effects));
        $this->assertStringNotContainsString('caregiver_fee_policy', json_encode($component->effects));
    }

    public function test_invalid_details_roll_back_the_pay_change_and_stale_edits_cannot_overwrite_pay(): void
    {
        [$request] = $this->scenario();
        $component = Livewire::actingAs($this->staff())->test(RequestActions::class, ['careRequest' => $request->id])->call('edit');
        $component->set('caregiverHourlyRate', '35')->set('form.title', '')->call('save')->assertHasErrors();
        $this->assertSame(2400, $request->fresh()->caregiver_pay_override_cents);
        $this->assertDatabaseCount('caregiver_pay_changes', 0);
        $component->set('form.title', 'Care request');
        $this->override($request->fresh(), '32');
        $component->call('save')->assertHasErrors('amount');
        $this->assertSame(3200, $request->fresh()->caregiver_pay_override_cents);
    }

    private function override($target, string $amount): void
    {
        $pay = app(CaregiverPayService::class);
        $pay->save($this->staff(), $target, $amount, $pay->version($target));
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => 'customer_success']);
    }

    private function scenario(string $type = 'one_time'): array
    {
        $family = User::factory()->create(['role' => 'family']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'platform_hourly_rate' => 30,
            'screening_initial_approved_at' => now(), 'stripe_connect_account_id' => 'acct_family_pay_test',
            'stripe_connect_onboarding_completed_at' => now(), 'stripe_charges_enabled' => true, 'stripe_payouts_enabled' => true]);
        $request = CareRequest::create(['family_user_id' => $family->id, 'created_by_user_id' => $family->id,
            'title' => 'Family care', 'scope_of_work' => 'Companionship', 'status' => 'open', 'request_type' => $type,
            'requested_start_at' => $type === 'one_time' ? now()->addDays(4)->setTime(10, 0) : null,
            'requested_end_at' => $type === 'one_time' ? now()->addDays(4)->setTime(12, 0) : null,
            'recurring_days' => $type === 'recurring' ? [1, 3] : null,
            'recurring_start_time' => $type === 'recurring' ? '10:00' : null, 'recurring_end_time' => $type === 'recurring' ? '12:00' : null,
            'recurring_starts_on' => $type === 'recurring' ? '2026-12-14' : null,
            'address_line1' => '100 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $request->recipient()->create(['full_name' => 'Jamie', 'relationship_to_family' => 'Parent']);
        $request->tasks()->attach(CareTask::firstOrCreate(['name' => 'Companionship'])->id);

        return [$request, $family, $caregiver];
    }
}
