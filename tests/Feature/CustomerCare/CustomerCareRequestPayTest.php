<?php

namespace Tests\Feature\CustomerCare;

use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\CarePricingAgreement;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\User;
use App\Services\CustomerCare\CaregiverPayService;
use App\Services\CustomerCare\ManagedCareService;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Services\RegularCare\CarePlanOccurrenceService;
use App\Services\RegularCare\CarePlanService;
use App\Services\RegularCare\SharedCareService;
use App\Support\MarketplacePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerCareRequestPayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(8, 0));
        Notification::fake();
        Mail::fake();
        config(['services.stripe.bypass' => true, 'marketplace.caregiver_prelaunch_mode' => false]);
    }

    public function test_cs_and_admin_can_set_pay_on_creation_and_retries_preserve_the_original_offer(): void
    {
        foreach (['customer_success', 'admin'] as $role) {
            [$staff, $family, $caregiver] = $this->people($role);
            $input = $this->input(['caregiver_hourly_rate' => '35.25']);
            $this->actingAs($staff)->get(route('customer-care.create', $family))->assertOk()->assertSee('name="caregiver_hourly_rate"', false);
            $this->post(route('customer-care.store', $family), $input)->assertSessionHasNoErrors()->assertRedirect();
            $request = CareRequest::where('staff_request_key', $input['request_key'])->sole();
            $this->assertSame(3525, $request->caregiver_pay_override_cents);
            $this->assertSame(3525, app(MarketplacePricing::class)->caregiverQuoteForRequest($request, $caregiver->id)['caregiver_gross_rate_cents']);
            $this->assertDatabaseHas('caregiver_pay_changes', ['target_id' => $request->id, 'actor_user_id' => $staff->id, 'rate_cents' => 3525, 'revision' => 1]);
            $this->post(route('customer-care.store', $family), array_replace($input, ['caregiver_hourly_rate' => '40']))->assertSessionHasNoErrors();
            $this->assertSame(1, CareRequest::where('staff_request_key', $input['request_key'])->count());
            $this->assertSame(1, DB::table('caregiver_pay_changes')->where('caregiver_pay_key', $request->caregiver_pay_key)->count());
            $this->assertSame(3525, $request->fresh()->caregiver_pay_override_cents);
            $this->get(route('customer-care.edit', $request))->assertOk()->assertDontSee('name="caregiver_hourly_rate"', false);
            $this->post(route('customer-care.update', $request), array_replace($input, ['caregiver_hourly_rate' => '20']))->assertSessionHasErrors('caregiver_hourly_rate');
            $this->assertSame(3525, $request->fresh()->caregiver_pay_override_cents);
        }
    }

    public static function pricingCases(): array
    {
        return ['normal blank' => [false, null, 2700, 6200], 'assistance blank' => [true, null, 2000, 4600],
            'normal custom' => [false, '35.25', 3525, 6200], 'assistance custom' => [true, '18.50', 1850, 4600]];
    }

    #[DataProvider('pricingCases')]
    public function test_creation_and_hiring_preserve_family_price_and_correct_fallback(bool $assistance, ?string $amount, int $rate, int $familyTotal): void
    {
        [$staff, $family, $caregiver] = $this->people();
        if ($assistance) {
            $this->assistance($staff, $family);
        }
        $input = $this->input(['caregiver_hourly_rate' => $amount, 'status' => 'draft']);
        $care = app(ManagedCareService::class);
        $request = $care->save($staff, $family, $input);
        $input['status'] = 'open';
        unset($input['caregiver_hourly_rate']);
        $request = $care->save($staff, $family, $input, $request);
        $quote = app(MarketplacePricing::class)->quoteForRequest($request, $caregiver->id, 120);
        $this->assertSame($rate, $quote['caregiver_gross_rate_cents']);
        $this->assertSame($familyTotal, $quote['total_charge_cents']);
        $this->assertSame($assistance ? 2000 : 2700, app(CaregiverPayService::class)->quote($request)['standard_rate_cents']);
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => $rate / 100]);
        $booking = CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_account_id' => $request->family_account_id, 'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id,
            'status' => 'scheduled', 'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at, 'expected_minutes' => 120]);
        $this->assertSame($rate, $booking->caregiver_gross_rate_cents);
        $this->assertSame($familyTotal, app(MarketplacePricing::class)->quoteForCurrentBooking($booking, 120)['total_charge_cents']);
        if ($amount === null) {
            $this->assertNull($request->caregiver_pay_override_cents);
            $this->assertDatabaseCount('caregiver_pay_changes', 0);
        } else {
            $this->assertDatabaseHas('caregiver_pay_changes', ['target_id' => $request->id, 'previous_rate_cents' => $assistance ? 2000 : 2700]);
        }
    }

    public function test_invalid_or_overflowing_rates_do_not_leave_a_published_request(): void
    {
        [$staff, $family] = $this->people();
        foreach (['0', '-1', '12.345', 'abc', '1e3', '10000000', '9999999.99'] as $amount) {
            $input = $this->input(['caregiver_hourly_rate' => $amount,
                'requested_end_at' => now()->addDays(4)->setTime(12, 0)->toDateTimeString()]);
            $this->actingAs($staff)->post(route('customer-care.store', $family), $input)->assertSessionHasErrors('caregiver_hourly_rate');
            $this->assertDatabaseMissing('care_requests', ['staff_request_key' => $input['request_key']]);
        }
        $this->assertDatabaseCount('caregiver_pay_changes', 0);
    }

    public function test_sdr_can_create_standard_requests_but_cannot_forge_custom_pay(): void
    {
        [$staff, $family] = $this->people('sdr');
        $this->actingAs($staff)->get(route('customer-care.create', $family))->assertOk()->assertDontSee('name="caregiver_hourly_rate"', false);
        $this->post(route('customer-care.store', $family), $this->input(['caregiver_hourly_rate' => '35']))->assertSessionHasErrors('caregiver_hourly_rate');
        $this->assertDatabaseCount('care_requests', 0);
        $this->post(route('customer-care.store', $family), $this->input())->assertSessionHasNoErrors();
        $this->assertNull(CareRequest::sole()->caregiver_pay_override_cents);
    }

    public static function recurringCases(): array
    {
        return ['regular' => [false, false], 'shared' => [true, false], 'assistance regular' => [false, true], 'assistance shared' => [true, true]];
    }

    #[DataProvider('recurringCases')]
    public function test_recurring_visits_inherit_starting_pay_but_not_another_visits_incentive(bool $shared, bool $assistance): void
    {
        [$staff, $family, $caregiver] = $this->people();
        if ($assistance) {
            $this->assistance($staff, $family);
        }
        $request = app(ManagedCareService::class)->save($staff, $family, $this->input([
            'caregiver_hourly_rate' => '35.25', 'request_type' => 'recurring', 'recurring_days' => [1, 3],
            'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00', 'recurring_starts_on' => '2026-12-07',
        ]));
        $attributes = ['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 35.25];
        if ($shared) {
            $service = app(SharedCareService::class);
            $attributes += ['selected_days' => [1], 'offered_schedule' => $service->offer($request, [1]), 'schedule_fingerprint' => $service->fingerprint($request)];
        }
        $application = $request->applications()->create($attributes);
        $plan = app(CarePlanService::class)->activateFromRecurringRequest($request, $application, $family, null, $staff);
        $visits = $plan->generatedBookings()->orderBy('scheduled_start_at')->get();
        $this->assertGreaterThan(1, $visits->count());
        $this->assertCount($visits->count(), $visits->pluck('caregiver_pay_key')->unique());
        foreach ($visits as $visit) {
            $this->assertSame(3525, $visit->caregiver_gross_rate_cents);
            $this->assertSame(3525, $visit->application->caregiver_accepted_rate_cents);
            $this->assertSame($assistance ? 4600 : 6200, app(MarketplacePricing::class)->quoteForCurrentBooking($visit, 120)['total_charge_cents']);
            $this->assertDatabaseHas('caregiver_pay_changes', ['caregiver_pay_key' => $visit->caregiver_pay_key, 'actor_user_id' => $staff->id, 'rate_cents' => 3525]);
        }
        $pay = app(CaregiverPayService::class);
        $pay->save($staff, $visits->first(), '40', $pay->version($visits->first()));
        $later = app(CarePlanOccurrenceService::class)->materialize($plan, through: now()->addWeeks(10))['created'];
        $this->assertNotEmpty($later);
        foreach ($later as $visit) {
            $this->assertSame(3525, $visit->caregiver_gross_rate_cents);
        }
        $this->assertSame(3525, $request->fresh()->caregiver_pay_override_cents);
        $this->assertSame(3525, $visits[1]->fresh()->caregiver_gross_rate_cents);
        $replacement = app(\App\Services\Booking\StaffCaregiverRemovalService::class)->remove($staff, $request, $visits->first()->id, 'upcoming', 'Replace the caregiver.');
        $this->assertSame(3525, $replacement->caregiver_pay_override_cents);
        $this->assertSame(3525, app(MarketplacePricing::class)->caregiverQuoteForRequest($replacement, User::factory()->create(['role' => 'caregiver'])->id)['caregiver_gross_rate_cents']);
    }

    private function people(string $role = 'customer_success'): array
    {
        $staff = User::factory()->create(['role' => $role]);
        $family = User::factory()->create(['role' => 'family']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'slug' => 'creation-pay-'.$caregiver->id, 'status' => 'active',
            'screening_initial_approved_at' => now(), 'identity_verified_at' => now(), 'platform_hourly_rate' => 28]);

        return [$staff, $family, $caregiver];
    }

    private function assistance(User $staff, User $family): void
    {
        CarePricingAgreement::create(['family_account_id' => app(FamilyAccountContext::class)->account($family)->id, 'all_caregivers' => true,
            'created_by_user_id' => $staff->id, 'reason' => 'Approved assistance', 'program' => 'care_assistance', 'active' => true,
            'family_care_rate_cents' => 2200, 'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2000,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction']);
    }

    private function input(array $overrides = []): array
    {
        return array_replace(['request_key' => (string) Str::uuid(), 'title' => 'Custom starting pay', 'scope_of_work' => 'Companionship and meal preparation.',
            'recipient_name' => 'Jamie', 'address_line1' => '100 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'request_type' => 'one_time', 'requested_start_at' => now()->addDays(2)->setTime(10, 0)->toDateTimeString(),
            'requested_end_at' => now()->addDays(2)->setTime(12, 0)->toDateTimeString(), 'status' => 'open',
            'tasks' => [CareTask::firstOrCreate(['name' => 'Companionship'])->id]], $overrides);
    }
}
