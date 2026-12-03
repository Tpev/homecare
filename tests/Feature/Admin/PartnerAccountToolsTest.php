<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\PartnerLeadsIndex;
use App\Livewire\Admin\PartnersIndex;
use App\Livewire\Partner\Dashboard;
use App\Models\Lead;
use App\Models\PartnerLeadCredit;
use App\Models\PartnerProfile;
use App\Models\User;
use App\Services\Partners\PartnerCreditGrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class PartnerAccountToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
    }

    public function test_admin_grants_credits_from_directory_and_partner_sees_balance_without_an_invoice(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->partner();
        $reason = 'Internal support adjustment <script>private</script>';
        Livewire::actingAs($admin)->test(PartnersIndex::class)->call('selectPartner', $partner->id)
            ->assertViewHas('availableLeadCredits', 0)
            ->set('creditQuantity', '25')->set('creditReason', $reason)->call('grantLeadCredits')
            ->assertHasNoErrors()->assertViewHas('availableLeadCredits', 25)
            ->assertViewHas('manualCreditGrants', fn ($grants) => $grants->count() === 1
                && $grants->first()->adminGrantedBy->is($admin))
            ->assertSee($reason)->assertDontSeeHtml('<script>private</script>')
            ->assertSet('creditReason', '');

        $grant = PartnerLeadCredit::sole();
        $this->assertSame('manual', $grant->source);
        $this->assertNull($grant->paid_at);
        $this->assertNull($grant->stripe_invoice_id);
        $this->assertDatabaseCount('partner_subscriptions', 0);
        Livewire::actingAs($partner->user)->test(Dashboard::class)
            ->assertViewHas('remainingCredits', 25)->assertDontSee($reason);
        $this->get(route('partner.billing.show'))->assertOk()
            ->assertViewHas('invoices', fn ($invoices) => $invoices->isEmpty());
        Mail::assertNothingSent();
    }

    public function test_directory_validates_positive_whole_quantity_and_nonempty_reason(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->partner();
        $component = Livewire::actingAs($admin)->test(PartnersIndex::class)->call('selectPartner', $partner->id);
        foreach (['0', '-1', '1.5', '100001', 'text'] as $quantity) {
            $component->set('creditQuantity', $quantity)->set('creditReason', 'Support adjustment')
                ->call('grantLeadCredits')->assertHasErrors(['creditQuantity']);
        }
        $component->set('creditQuantity', '25')->set('creditReason', '   ')
            ->call('grantLeadCredits')->assertHasErrors(['creditReason']);
        $this->assertDatabaseCount('partner_lead_credits', 0);
    }

    public function test_switching_partners_clears_grant_form_and_cannot_reuse_another_selection(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->partner();
        $second = $this->partner();
        $component = Livewire::actingAs($admin)->test(PartnersIndex::class)->call('selectPartner', $first->id);
        $key = $component->get('creditRequestKey');
        $component->set('creditQuantity', '99')->set('creditReason', 'Only for first business')
            ->call('selectPartner', $second->id)->assertSet('creditQuantity', '25')->assertSet('creditReason', '');
        $this->assertNotSame($key, $component->get('creditRequestKey'));
        $component->call('grantLeadCredits')->assertHasErrors(['creditReason']);
        $this->assertDatabaseCount('partner_lead_credits', 0);
    }

    public function test_grant_request_key_is_locked_and_new_grants_get_a_new_key(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->partner();
        $component = Livewire::actingAs($admin)->test(PartnersIndex::class)->call('selectPartner', $partner->id);
        $key = $component->get('creditRequestKey');
        $component->set('creditReason', 'Opening grant')->call('grantLeadCredits')->assertHasNoErrors();
        $this->assertNotSame($key, $component->get('creditRequestKey'));
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('creditRequestKey', (string) Str::uuid());
    }

    public function test_grant_action_rechecks_admin_and_target_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->partner();
        $component = Livewire::actingAs($admin)->test(PartnersIndex::class)->call('selectPartner', $partner->id)
            ->set('creditReason', 'Support');
        $partner->user->forceFill(['access_revoked_at' => now()])->save();
        $component->call('grantLeadCredits')->assertHasErrors(['creditGrant'])
            ->assertViewHas('canImpersonatePartner', false)->assertViewHas('canGrantLeadCredits', false);
        $this->assertDatabaseCount('partner_lead_credits', 0);

        $admin->update(['role' => 'family']);
        $component->call('grantLeadCredits')->assertForbidden();
        $this->assertDatabaseCount('partner_lead_credits', 0);
    }

    public function test_manual_grants_make_a_partner_eligible_and_deliver_exactly_one_credit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->partner();
        $grant = app(PartnerCreditGrantService::class)->grant($partner, $admin, 3, 'Trial introductions', (string) Str::uuid());
        $lead = Lead::create([
            'lead_type' => Lead::TYPE_FAMILY, 'name' => 'Example family', 'email' => 'sample-grant@example.test',
            'phone' => '9195550174', 'location' => 'Raleigh, NC', 'zip' => '27601', 'submitted_at' => now(),
            'data' => ['care_preferences' => ['additional_services' => ['Meal delivery']]],
        ]);
        Livewire::actingAs($admin)->test(PartnerLeadsIndex::class)->call('selectLead', $lead->id, 'meal_delivery')
            ->assertViewHas('eligiblePartners', fn ($partners) => $partners->modelKeys() === [$partner->id])
            ->set('assignmentPartnerId', (string) $partner->id)->assertViewHas('selectedPartnerCredits', 3)
            ->set('sharingConfirmed', true)->set('geographyConfirmed', true)->call('assignLead')->assertHasNoErrors();
        $this->assertSame(1, $grant->fresh()->used_quantity);
        $this->assertSame(2, $partner->remainingLeadCredits());
        $this->assertDatabaseHas('partner_leads', ['partner_profile_id' => $partner->id, 'partner_lead_credit_id' => $grant->id]);
    }

    public function test_directory_return_link_opens_the_partner_and_excludes_other_grant_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $first = $this->partner();
        $other = $this->partner();
        app(PartnerCreditGrantService::class)->grant($other, $admin, 2, 'Other partner private reason', (string) Str::uuid());
        $this->actingAs($admin)->get(route('admin.partners.index', ['partner' => $first->id]))
            ->assertOk()->assertSee('Sign in as partner')->assertDontSee('Other partner private reason');
    }

    private function partner(): PartnerProfile
    {
        $user = User::factory()->create(['role' => 'partner']);

        return PartnerProfile::create([
            'user_id' => $user->id, 'business_name' => 'Example Partner '.$user->id,
            'contact_name' => $user->name, 'contact_email' => $user->email, 'contact_phone' => '9195550100',
            'categories' => ['meal_delivery'], 'coverage_states' => ['NC'], 'coverage_type' => 'entire_states',
            'status' => 'approved', 'submitted_at' => now(), 'terms_accepted_at' => now(),
        ]);
    }
}
