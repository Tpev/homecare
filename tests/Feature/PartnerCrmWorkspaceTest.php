<?php

namespace Tests\Feature;

use App\Livewire\Partner\Dashboard;
use App\Livewire\Partner\Leads;
use App\Models\PartnerLead;
use App\Models\PartnerLeadCredit;
use App\Models\PartnerProfile;
use App\Models\PartnerSubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PartnerCrmWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
    }

    public function test_partner_adds_and_edits_own_lead_without_a_delivery_charge_or_source_record(): void
    {
        $partner = $this->partner(['status' => 'paused']);
        $other = $this->partner();
        $credit = $this->credit($partner);
        $component = Livewire::actingAs($partner->user)->test(Leads::class)
            ->call('openCreate')->assertSet('showLeadForm', true)
            ->set('manualForm', $this->manualFields([
                'partner_profile_id' => $other->id, 'origin' => 'lolo', 'source_lead_id' => 999,
                'partner_lead_credit_id' => $credit->id, 'sales_status' => 'won',
            ]))->call('saveManualLead')->assertHasNoErrors();

        $lead = $partner->leads()->sole();
        $this->assertSame('manual', $lead->origin);
        $this->assertSame('new', $lead->sales_status);
        $this->assertNull($lead->source_lead_id);
        $this->assertNull($lead->lead_id);
        $this->assertNull($lead->partner_lead_credit_id);
        $this->assertNull($lead->sharing_confirmed_at);
        $this->assertNull($lead->geography_confirmed_at);
        $this->assertSame(0, $credit->fresh()->used_quantity);
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('partner_lead_claims', 0);
        $this->assertSame(0, $other->leads()->count());

        $component->call('selectLead', $lead->id)->call('openEditManual')
            ->set('manualForm.contact_name', 'Updated own contact')
            ->set('manualForm.category', 'other')
            ->set('manualForm.service_context', 'Needs occasional garden assistance.')
            ->call('saveManualLead')->assertHasNoErrors();
        $this->assertSame('Updated own contact', $lead->fresh()->contact_name);
        $this->assertSame('other', $lead->fresh()->category);
        $this->assertSame('manual', $lead->fresh()->origin);
        $this->assertSame(0, $credit->fresh()->used_quantity);
        Mail::assertNothingSent();
    }

    public function test_manual_form_validates_contact_information_and_supported_categories(): void
    {
        $partner = $this->partner();
        $component = Livewire::actingAs($partner->user)->test(Leads::class)->call('openCreate')
            ->set('manualForm', $this->manualFields([
                'contact_name' => '', 'contact_email' => 'invalid email', 'contact_phone' => 'abc',
                'category' => 'unrecognized',
            ]))->call('saveManualLead')
            ->assertHasErrors(['manualForm.contact_name', 'manualForm.contact_email', 'manualForm.contact_phone', 'manualForm.category']);
        $this->assertDatabaseCount('partner_leads', 0);

        $component->set('manualForm', $this->manualFields(['contact_email' => '', 'contact_phone' => '']))
            ->call('saveManualLead')->assertHasErrors();
        $this->assertDatabaseCount('partner_leads', 0);
    }

    public function test_partner_cannot_open_or_move_another_partners_lead(): void
    {
        $own = $this->partner();
        $other = $this->partner();
        $lead = $this->lead($other, ['contact_name' => 'Private other contact']);
        $this->assertMissingLead(fn () => Livewire::actingAs($own->user)->test(Leads::class)
            ->assertDontSee('Private other contact')->call('selectLead', $lead->id));
        $this->assertMissingLead(fn () => Livewire::actingAs($own->user)->test(Leads::class)
            ->call('changeStatus', $lead->id, 'won'));
        $this->assertSame('new', $lead->fresh()->sales_status);
        $this->assertSame(0, $lead->activities()->count());
    }

    #[DataProvider('lockedSelectionProperties')]
    public function test_client_cannot_replace_the_selected_lead_identifier(string $property): void
    {
        $own = $this->partner();
        $other = $this->partner();
        $lead = $this->lead($own, ['origin' => 'manual']);
        $foreign = $this->lead($other, ['origin' => 'manual']);
        $component = Livewire::actingAs($own->user)->test(Leads::class)->call('selectLead', $lead->id);
        if ($property === 'editingManualId') {
            $component->call('openEditManual');
        }

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set($property, $foreign->id);
    }

    public static function lockedSelectionProperties(): array
    {
        return [['selectedId'], ['editingManualId']];
    }

    public function test_status_changes_recheck_current_role_and_access_on_later_requests(): void
    {
        foreach ([['role' => 'family'], ['access_revoked_at' => now()]] as $change) {
            $partner = $this->partner();
            $lead = $this->lead($partner);
            $component = Livewire::actingAs($partner->user)->test(Leads::class)->call('selectLead', $lead->id);
            $partner->user->forceFill($change)->save();
            $component->call('changeStatus', $lead->id, 'won')->assertForbidden();
            $this->assertSame('new', $lead->fresh()->sales_status);
        }
    }

    public function test_board_and_detail_status_actions_record_changes_without_duplicate_history(): void
    {
        $partner = $this->partner();
        $lead = $this->lead($partner);
        $component = Livewire::actingAs($partner->user)->test(Leads::class)
            ->call('changeStatus', $lead->id, 'contacted')->assertHasNoErrors()
            ->call('changeStatus', $lead->id, 'contacted')->assertHasNoErrors()
            ->call('selectLead', $lead->id)->assertSet('statusDraft', 'contacted')
            ->set('statusDraft', 'won')->call('saveStatus')->assertHasNoErrors();

        $this->assertSame('won', $lead->fresh()->sales_status);
        $this->assertSame(2, $lead->activities()->where('type', 'status')->count());
        $component->assertViewHas('crmStats', fn ($stats) => $stats['new'] === 0 && $stats['won'] === 1)
            ->call('changeStatus', $lead->id, 'invalid')->assertHasErrors(['statusDraft']);
        $this->assertSame('won', $lead->fresh()->sales_status);
        $this->assertSame(2, $lead->activities()->where('type', 'status')->count());
    }

    public function test_follow_up_dates_are_saved_and_only_active_leads_are_due(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(12, 0));
        $partner = $this->partner();
        $today = $this->lead($partner, ['contact_name' => 'Today contact']);
        $overdue = $this->lead($partner, ['contact_name' => 'Overdue contact', 'follow_up_on' => '2026-12-02']);
        $this->lead($partner, ['contact_name' => 'Future contact', 'follow_up_on' => '2026-12-04']);
        $this->lead($partner, ['contact_name' => 'Won contact', 'sales_status' => 'won', 'follow_up_on' => '2026-12-01']);
        $this->lead($partner, ['contact_name' => 'Lost contact', 'sales_status' => 'lost', 'follow_up_on' => '2026-12-03']);

        $component = Livewire::actingAs($partner->user)->test(Leads::class)->call('selectLead', $today->id)
            ->set('followUpOn', 'not-a-date')->call('saveFollowUp')->assertHasErrors(['followUpOn'])
            ->set('followUpOn', '2026-12-03')->call('saveFollowUp')->assertHasNoErrors()
            ->call('closeLead')->set('followUpFilter', 'due')
            ->assertViewHas('leads', fn ($rows) => $rows->getCollection()->modelKeys() === [$today->id, $overdue->id]
                || $rows->getCollection()->modelKeys() === [$overdue->id, $today->id])
            ->assertViewHas('crmStats', fn ($stats) => $stats['due'] === 2)
            ->set('followUpFilter', 'today')->assertSee('Today contact')->assertDontSee('Overdue contact')
            ->set('followUpFilter', 'overdue')->assertSee('Overdue contact')->assertDontSee('Today contact')
            ->call('selectLead', $today->id)->set('followUpOn', '')->call('saveFollowUp')->assertHasNoErrors();

        $this->assertNull($today->fresh()->follow_up_on);
        $this->assertSame(2, $today->activities()->where('type', 'follow_up')->count());
        $component->call('clearFilters')->assertSet('followUpFilter', '');
    }

    public function test_notes_are_private_escaped_and_attributed_to_the_current_partner(): void
    {
        $partner = $this->partner();
        $other = $this->partner();
        $lead = $this->lead($partner);
        $component = Livewire::actingAs($partner->user)->test(Leads::class)->call('selectLead', $lead->id)
            ->set('noteBody', '   ')->call('addNote')->assertHasErrors(['noteBody'])
            ->set('noteBody', '<script>alert("unsafe")</script> Call daughter Friday.')
            ->call('addNote')->assertHasNoErrors()->assertSet('noteBody', '')
            ->assertSee('&lt;script&gt;alert(&quot;unsafe&quot;)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert("unsafe")</script>', false);

        $note = $lead->activities()->where('type', 'note')->sole();
        $this->assertSame($partner->user_id, $note->user_id);
        $this->assertSame('<script>alert("unsafe")</script> Call daughter Friday.', $note->body);
        $this->assertMissingLead(fn () => Livewire::actingAs($other->user)->test(Leads::class)
            ->assertDontSee('Call daughter Friday.')->call('selectLead', $lead->id));
    }

    public function test_search_and_filters_use_the_same_owned_leads_in_list_and_board(): void
    {
        $partner = $this->partner();
        $other = $this->partner();
        $match = $this->lead($partner, ['contact_name' => 'Taylor contact', 'category' => 'home_safety', 'sales_status' => 'contacted', 'origin' => 'manual']);
        $this->lead($partner, ['contact_name' => 'Other category', 'sales_status' => 'contacted', 'origin' => 'manual']);
        $this->lead($partner, ['contact_name' => 'Other source', 'category' => 'home_safety', 'sales_status' => 'contacted']);
        $this->lead($partner, ['contact_name' => 'Other status', 'category' => 'home_safety', 'origin' => 'manual']);
        $this->lead($other, ['contact_name' => 'Taylor private', 'category' => 'home_safety', 'sales_status' => 'contacted', 'origin' => 'manual']);

        $component = Livewire::actingAs($partner->user)->test(Leads::class)
            ->set('search', 'Taylor')->set('categoryFilter', 'home_safety')
            ->set('statusFilter', 'contacted')->set('sourceFilter', 'manual')
            ->assertViewHas('leads', fn ($rows) => $rows->getCollection()->modelKeys() === [$match->id])
            ->set('viewMode', 'board')
            ->assertViewHas('boardColumns', fn ($columns) => $columns['contacted']->modelKeys() === [$match->id])
            ->assertViewHas('boardCounts', fn ($counts) => array_sum($counts) === 1)
            ->assertDontSee('Taylor private')->call('clearFilters');
        $component->assertSet('search', '')->assertSet('categoryFilter', '')
            ->assertSet('statusFilter', '')->assertSet('sourceFilter', '')
            ->assertViewHas('totalCount', 4);
    }

    public function test_board_can_load_all_cards_in_a_column_and_keeps_full_column_counts(): void
    {
        $partner = $this->partner();
        for ($i = 1; $i <= 23; $i++) {
            $this->lead($partner, ['contact_name' => 'New contact '.$i]);
        }
        $this->lead($partner, ['contact_name' => 'Already won', 'sales_status' => 'won']);
        Livewire::actingAs($partner->user)->test(Leads::class)->set('viewMode', 'board')
            ->assertViewHas('boardCounts', fn ($counts) => $counts['new'] === 23 && $counts['won'] === 1)
            ->assertViewHas('boardColumns', fn ($columns) => $columns['new']->count() === 20 && $columns['won']->count() === 1)
            ->call('loadMoreColumn', 'new')
            ->assertViewHas('boardColumns', fn ($columns) => $columns['new']->count() === 23)
            ->assertViewHas('boardCounts', fn ($counts) => $counts['new'] === 23);
    }

    public function test_moving_the_last_filtered_page_card_returns_to_a_nonempty_page_and_active_excludes_closed_leads(): void
    {
        $partner = $this->partner();
        $oldest = $this->lead($partner, ['contact_name' => 'Oldest new contact']);
        for ($i = 1; $i <= 20; $i++) {
            $this->lead($partner, ['contact_name' => 'New contact '.$i]);
        }
        $this->lead($partner, ['contact_name' => 'Closed won contact', 'sales_status' => 'won']);
        $this->lead($partner, ['contact_name' => 'Closed lost contact', 'sales_status' => 'lost']);

        Livewire::actingAs($partner->user)->test(Leads::class)->set('statusFilter', 'new')->call('gotoPage', 2)
            ->assertViewHas('leads', fn ($rows) => $rows->currentPage() === 2 && $rows->getCollection()->modelKeys() === [$oldest->id])
            ->call('changeStatus', $oldest->id, 'contacted')
            ->assertViewHas('leads', fn ($rows) => $rows->currentPage() === 1 && $rows->count() === 20 && $rows->total() === 20)
            ->set('statusFilter', 'active')
            ->assertViewHas('leads', fn ($rows) => $rows->total() === 21
                && $rows->getCollection()->every(fn ($lead) => ! in_array($lead->sales_status, ['won', 'lost'], true)))
            ->assertDontSee('Closed won contact')->assertDontSee('Closed lost contact');
    }

    public function test_owned_deep_link_opens_detail_even_when_the_lead_is_not_on_the_first_page(): void
    {
        $partner = $this->partner();
        $other = $this->partner();
        $lead = $this->lead($partner, ['assigned_at' => now()->subYear(), 'service_context' => 'Unique old request detail.']);
        for ($i = 1; $i <= 21; $i++) {
            $this->lead($partner, ['contact_name' => 'Recent contact '.$i]);
        }
        $foreign = $this->lead($other, ['service_context' => 'Private foreign request.']);
        $this->actingAs($partner->user)->get(route('partner.leads.index', ['lead' => $lead->id]))
            ->assertOk()->assertSee('Unique old request detail.');
        $this->get(route('partner.leads.index', ['lead' => $foreign->id]))->assertNotFound();
    }

    public function test_dashboard_crm_counts_include_manual_leads_but_delivery_counts_do_not(): void
    {
        $partner = $this->partner();
        $other = $this->partner();
        $delivery = $this->lead($partner, ['contact_name' => 'LoLo delivered contact']);
        $this->lead($partner, ['origin' => 'manual', 'contact_name' => 'Own followup', 'sales_status' => 'contacted', 'follow_up_on' => today()]);
        $this->lead($partner, ['origin' => 'manual', 'contact_name' => 'Own won', 'sales_status' => 'won']);
        $this->lead($other, ['contact_name' => 'Other account delivery', 'follow_up_on' => today()]);

        Livewire::actingAs($partner->user)->test(Dashboard::class)
            ->assertViewHas('deliveredCount', 1)
            ->assertViewHas('latestLeads', fn ($rows) => $rows->modelKeys() === [$delivery->id])
            ->assertViewHas('crmStats', ['new' => 1, 'active' => 2, 'due' => 1, 'won' => 1])
            ->assertDontSee('Other account delivery');
    }

    public function test_delivered_contact_snapshot_cannot_be_edited_as_a_manual_lead(): void
    {
        $partner = $this->partner();
        $lead = $this->lead($partner, ['contact_name' => 'Original delivered contact']);
        Livewire::actingAs($partner->user)->test(Leads::class)->call('selectLead', $lead->id)
            ->call('openEditManual')->assertForbidden();
        $this->assertSame('Original delivered contact', $lead->fresh()->contact_name);
        $this->assertSame('lolo', $lead->fresh()->origin);
        $this->assertSame('new', $lead->fresh()->sales_status);
    }

    public function test_notes_recheck_ownership_after_a_lead_was_selected(): void
    {
        $partner = $this->partner();
        $other = $this->partner();
        $lead = $this->lead($partner);
        $component = Livewire::actingAs($partner->user)->test(Leads::class)->call('selectLead', $lead->id)
            ->set('noteBody', 'Should never be saved.');
        $lead->update(['partner_profile_id' => $other->id]);
        $this->assertMissingLead(fn () => $component->call('addNote'));
        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_older_notes_remain_accessible_beyond_the_initial_activity_page(): void
    {
        $partner = $this->partner();
        $lead = $this->lead($partner);
        for ($i = 0; $i < 51; $i++) {
            $lead->activities()->make([
                'user_id' => $partner->user_id, 'type' => 'note', 'body' => $i === 0 ? 'Oldest retained note' : 'Follow-up note '.$i,
            ])->forceFill(['created_at' => now()->subMinutes(51 - $i)])->save();
        }
        Livewire::actingAs($partner->user)->test(Leads::class)->call('selectLead', $lead->id)
            ->assertViewHas('activities', fn ($rows) => $rows->count() === 50)
            ->assertViewHas('activitiesTruncated', true)->assertDontSee('Oldest retained note')
            ->call('loadMoreActivities')->assertViewHas('activitiesTruncated', false)->assertSee('Oldest retained note');
    }

    private function partner(array $overrides = []): PartnerProfile
    {
        $user = User::factory()->create(['role' => 'partner']);

        return PartnerProfile::create(array_replace([
            'user_id' => $user->id, 'business_name' => 'Partner '.$user->id,
            'contact_name' => $user->name, 'contact_email' => $user->email,
            'contact_phone' => '9195550100', 'categories' => ['meal_delivery', 'home_safety'],
            'coverage_states' => ['NC'], 'coverage_type' => 'entire_states',
            'status' => 'approved', 'submitted_at' => now(), 'terms_accepted_at' => now(),
        ], $overrides));
    }

    private function assertMissingLead(callable $action): void
    {
        try {
            $action();
            $this->fail('A foreign or reassigned lead must not be accessible.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(PartnerLead::class, $exception->getModel());
        }
    }

    private function lead(PartnerProfile $profile, array $overrides = []): PartnerLead
    {
        $manual = ($overrides['origin'] ?? 'lolo') === 'manual';

        return PartnerLead::create(array_replace([
            'partner_profile_id' => $profile->id,
            'source_lead_id' => $manual ? null : (PartnerLead::query()->max('source_lead_id') ?? 100000) + 1,
            'category' => 'meal_delivery', 'contact_name' => 'Example contact',
            'contact_email' => 'contact@example.test', 'contact_phone' => '9195550101',
            'location' => 'Raleigh, NC', 'zip' => '27601', 'service_context' => 'Requested this service.',
            'assigned_at' => now(), 'sharing_confirmed_at' => $manual ? null : now(),
            'geography_confirmed_at' => $manual ? null : now(),
        ], $overrides));
    }

    private function manualFields(array $overrides = []): array
    {
        return array_replace([
            'contact_name' => 'Partner own contact', 'contact_email' => 'own@example.test',
            'contact_phone' => '9195550123', 'category' => 'meal_delivery',
            'location' => 'Durham, NC', 'zip' => '27701', 'service_context' => 'Met at a community event.',
        ], $overrides);
    }

    private function credit(PartnerProfile $profile): PartnerLeadCredit
    {
        $order = PartnerSubscription::create([
            'public_id' => (string) Str::uuid(), 'partner_profile_id' => $profile->id,
            'plan' => 'one_time', 'stripe_customer_id' => 'cus_crm_'.$profile->id,
            'quantity' => 25, 'unit_price_cents' => 4000, 'currency' => 'usd', 'status' => 'paid',
        ]);

        return PartnerLeadCredit::create([
            'partner_profile_id' => $profile->id, 'partner_subscription_id' => $order->id,
            'stripe_invoice_id' => 'in_crm_'.$profile->id, 'quantity' => 25, 'used_quantity' => 0,
            'amount_cents' => 100000, 'currency' => 'usd', 'paid_at' => now(),
            'period_start' => now(), 'period_end' => now()->addMonth(),
        ]);
    }
}
