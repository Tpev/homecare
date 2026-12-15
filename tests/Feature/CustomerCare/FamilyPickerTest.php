<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\FamilyPicker;
use App\Models\CareAssistanceApplication;
use App\Models\CarePricingAgreement;
use App\Models\FamilyAccount;
use App\Models\FamilyAccountMember;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FamilyPickerTest extends TestCase
{
    use RefreshDatabase;

    public function test_care_assistance_links_find_a_family_before_their_first_request(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $family = User::factory()->create(['role' => 'family', 'email' => 'case_one+care@example.test']);
        $other = User::factory()->create(['role' => 'family', 'email' => 'caseXone+care@example.test']);
        $application = CareAssistanceApplication::create([
            'name' => $family->name, 'email' => $family->email, 'phone' => '9195550100',
            'relationship' => 'self', 'city' => 'Raleigh', 'zip' => '27601', 'care_needs' => ['companionship'],
            'weekly_hours' => '5_10', 'start_timeframe' => 'asap', 'hardship_details' => 'Temporary loss of income.',
            'status' => 'approved', 'consented_at' => now(), 'reviewed_at' => now(),
        ]);
        $this->actingAs($staff)->get(route('admin.care-assistance.show', $application))
            ->assertOk()->assertSeeHtml(route('customer-care.index', ['family' => $family->email]));

        foreach (['family', 'search'] as $key) {
            $this->get(route('customer-care.index', [$key => $family->email]))->assertOk()
                ->assertSeeHtml(route('customer-care.customer', $family))
                ->assertDontSeeHtml(route('customer-care.customer', $other));
        }

        $this->get(route('customer-care.index', ['status' => 'open', 'search' => $family->email]))
            ->assertOk()->assertDontSeeHtml(route('customer-care.customer', $family));
    }

    public function test_results_load_on_open_and_match_the_selected_workflow(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $family = User::factory()->create([
            'role' => 'family', 'name' => 'Aline Grant', 'email' => 'aline@example.test', 'phone' => '(919) 555-0161',
        ]);
        User::factory()->create(['role' => 'caregiver', 'name' => 'Other Grant']);
        User::factory()->create(['role' => 'family', 'name' => 'Revoked Grant', 'access_revoked_at' => now()]);
        $closed = User::factory()->create(['role' => 'family', 'name' => 'Closed Grant']);
        app(FamilyAccountProvisioner::class)->provisionOwner($closed)->update(['status' => FamilyAccount::STATUS_CLOSED]);

        Livewire::actingAs($staff)->test(FamilyPicker::class)
            ->assertDontSee($family->email)
            ->call('open', false)
            ->assertSeeHtml(route('customer-care.customer', $family))
            ->assertDontSeeHtml(route('customer-care.create', $family))
            ->assertDontSee('Other Grant')->assertDontSee('Revoked Grant')->assertDontSee('Closed Grant')
            ->set('search', 'missing')->assertSee('No matching families.')
            ->call('open', true)->assertSet('search', '')
            ->assertSeeHtml(route('customer-care.create', $family))
            ->assertSeeHtml(route('customer-care.customers.store'))
            ->set('search', 'grant')->assertSee($family->email)
            ->set('search', 'aline@')->assertSee($family->name)
            ->set('search', '919-555-0161')->assertSee($family->name);
    }

    public function test_search_resets_family_pagination(): void
    {
        $staff = User::factory()->create(['role' => 'admin']);
        User::factory()->count(6)->create(['role' => 'family', 'name' => 'Anderson']);
        User::factory()->create(['role' => 'family', 'name' => 'Walker']);

        Livewire::actingAs($staff)->test(FamilyPicker::class)
            ->call('open', true)->assertDontSee('Walker')
            ->call('nextPage', 'families')->assertSee('Walker')->assertDontSee('Anderson')
            ->set('search', 'Anderson')->assertSee('Anderson')->assertDontSee('Walker');
    }

    public function test_care_assistance_badge_follows_the_active_membership_for_non_owners(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $owner = User::factory()->create(['role' => 'family']);
        $member = User::factory()->create(['role' => 'family', 'email' => 'member@example.test']);
        $account = app(FamilyAccountProvisioner::class)->provisionOwner($owner);
        $account->memberships()->create([
            'user_id' => $member->id, 'access_level' => FamilyAccountMember::ACCESS_MEMBER,
            'status' => FamilyAccountMember::STATUS_ACTIVE, 'joined_at' => now(),
        ]);
        $agreement = CarePricingAgreement::create([
            'family_account_id' => $account->id, 'all_caregivers' => true, 'created_by_user_id' => $staff->id,
            'reason' => 'Approved assistance', 'program' => CarePricingAgreement::CARE_ASSISTANCE, 'active' => true,
            'family_care_rate_cents' => 2200, 'family_processing_fee_rate_cents' => 100, 'caregiver_gross_rate_cents' => 2000,
            'caregiver_fee_policy' => 'successful_charge_balance_transaction',
        ]);

        $picker = Livewire::actingAs($staff)->test(FamilyPicker::class)->call('open', true)
            ->set('search', $member->email)->assertDontSee($owner->email)->assertSee($member->email)
            ->assertSee('Care Assistance');
        $agreement->update(['active' => false]);
        $picker->call('$refresh')->assertDontSee('Care Assistance');
    }

    public function test_access_is_checked_again_on_livewire_updates(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $picker = Livewire::actingAs($staff)->test(FamilyPicker::class)->call('open', false);
        User::whereKey($staff)->update(['access_revoked_at' => now()]);
        $picker->set('search', 'grant')->assertForbidden();

        Livewire::actingAs(User::factory()->create(['role' => 'family']))->test(FamilyPicker::class)->assertForbidden();
    }

    public function test_account_form_reopens_with_input_after_a_validation_error(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $index = route('customer-care.index');
        $this->actingAs($staff)->from($index)->post(route('customer-care.customers.store'), [
            'family_picker' => '1', 'family_picker_create' => '1', 'email' => $staff->email, 'name' => 'Aline Grant',
        ])->assertRedirect($index)->assertSessionHasErrors('email');

        $this->get($index)->assertOk()->assertSeeLivewire(FamilyPicker::class)
            ->assertSeeHtml('adding: true, creating: true')->assertSeeHtml('value="Aline Grant"')
            ->assertSee('This email belongs to another type of account.');
    }
}
