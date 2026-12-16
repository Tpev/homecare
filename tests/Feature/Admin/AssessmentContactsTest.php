<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\LeadsIndex;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssessmentContactsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function contact(string $name, bool $followUp = false, string $zip = '27601'): Lead
    {
        return Lead::create([
            'lead_type' => Lead::TYPE_ASSESSMENT, 'source' => 'home_care_assessment',
            'name' => $name, 'email' => strtolower($name).'@example.test', 'zip' => $zip,
            'data' => ['consent_to_contact' => $followUp, 'internal' => 'hidden-value'],
            'status' => 'closed', 'submitted_at' => now(),
        ]);
    }

    public function test_report_contacts_are_read_only_and_separate_from_existing_pipelines(): void
    {
        $this->contact('Jo');
        $this->contact('Charlie', true, '02110');
        $this->contact('Alex', true)->update(['do_not_contact_at' => now()]);
        Lead::create(['lead_type' => Lead::TYPE_FAMILY, 'name' => 'Family Demo']);
        Livewire::actingAs($this->admin)->test(LeadsIndex::class)
            ->assertSee('Family Demo')->assertDontSee('jo@example.test')
            ->call('setPipeline', Lead::TYPE_ASSESSMENT)
            ->assertSee('Home care assessment contacts')->assertDontSee('Family Demo')
            ->assertSee('jo@example.test')->assertSee('Report only')
            ->assertSee('charlie@example.test')->assertSee('02110')->assertSee('Email follow-up requested')
            ->assertSee('alex@example.test')->assertSee('Do not contact')
            ->assertDontSee('hidden-value')->assertDontSee('Add family lead')
            ->assertDontSee('Pipeline board')->assertDontSee('exportStage')->assertDontSee('openLead(')
            ->set('assessmentFollowUpsOnly', true)
            ->assertSee('charlie@example.test')->assertDontSee('jo@example.test')->assertDontSee('alex@example.test')
            ->call('setPipeline', Lead::TYPE_REFERRAL)
            ->assertSee('Add referral source')->assertDontSee('charlie@example.test');
        Mail::assertNothingSent();
    }

    public function test_contacts_are_paginated_and_searchable_by_name_email_and_zip(): void
    {
        $this->contact('Jordan', true, '02110');
        foreach (range(1, 25) as $index) {
            $this->contact('Sample'.$index);
        }
        Livewire::actingAs($this->admin)->test(LeadsIndex::class, ['pipeline' => Lead::TYPE_ASSESSMENT])
            ->assertSee('sample25@example.test')->assertDontSee('jordan@example.test')
            ->call('nextPage')->assertSee('jordan@example.test')
            ->set('assessmentSearch', 'Sample25')->assertSee('sample25@example.test')->assertDontSee('jordan@example.test')
            ->set('assessmentSearch', 'JORDAN@example.test')->assertSee('jordan@example.test')->assertDontSee('sample25@example.test')
            ->set('assessmentSearch', '02110')->assertSee('jordan@example.test')->assertDontSee('sample25@example.test')
            ->set('assessmentSearch', 'missing')->assertSee('No assessment contacts found.');
    }

    public function test_assessment_contacts_cannot_be_edited_from_other_tabs_or_exported(): void
    {
        $contact = $this->contact('Taylor');
        $crm = Livewire::actingAs($this->admin);
        $crm->test(LeadsIndex::class, ['pipeline' => Lead::TYPE_ASSESSMENT])
            ->call('exportStage', 'closed')->assertForbidden();
        $crm->test(LeadsIndex::class, ['pipeline' => Lead::TYPE_ASSESSMENT])
            ->call('createLead')->assertForbidden();
        $crm->test(LeadsIndex::class, ['pipeline' => Lead::TYPE_REFERRAL])
            ->set('selectedLeadId', $contact->id)->assertDontSee('taylor@example.test')
            ->set('leadForm.name', 'Changed')->call('saveLead')->call('deleteLead', $contact->id);
        $this->assertDatabaseHas('leads', ['id' => $contact->id, 'name' => 'Taylor', 'status' => 'closed', 'assigned_admin_id' => null]);
    }

    public static function directActions(): array
    {
        return [['openLead', []], ['assignToMe', []], ['updateStatus', ['new']], ['moveLeadToStage', ['new']]];
    }

    #[DataProvider('directActions')]
    public function test_family_lead_actions_cannot_find_assessment_contacts(string $action, array $arguments): void
    {
        $contact = $this->contact('Taylor');
        $component = Livewire::actingAs($this->admin)->test(LeadsIndex::class);
        $this->expectException(ModelNotFoundException::class);
        $component->call($action, $contact->id, ...$arguments);
    }

    public function test_direct_assessment_links_and_live_updates_require_crm_access(): void
    {
        $this->contact('Avery');
        $link = route('admin.crm.index', ['pipeline' => Lead::TYPE_ASSESSMENT]);
        $this->actingAs(User::factory()->create(['role' => 'family']))->get($link)->assertForbidden();
        $this->actingAs($this->admin)->get($link)->assertOk()->assertSee('avery@example.test');
        $component = Livewire::actingAs($this->admin)->test(LeadsIndex::class, ['pipeline' => Lead::TYPE_ASSESSMENT]);
        $this->admin->forceFill(['access_revoked_at' => now()])->save();
        $component->set('assessmentSearch', 'Avery')->assertForbidden();
    }
}
