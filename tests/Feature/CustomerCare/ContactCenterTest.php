<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\ContactCenter;
use App\Models\Lead;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\ContactCenter\ThreadHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ContactCenterTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+16175550142';

    private const LINE = '+16175550100';

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.twilio.sms_from' => self::LINE, 'services.twilio.bypass' => true]);
        $this->actor = User::factory()->create(['role' => 'customer_success', 'name' => 'Alex Rivera']);
        $this->actingAs($this->actor);
    }

    private function incoming(string $body = 'Hello', string $from = self::PHONE): SmsMessage
    {
        return SmsMessage::create(['from_phone' => $from, 'to_phone' => self::LINE,
            'direction' => 'incoming', 'status' => 'received', 'body' => $body]);
    }

    public function test_navigation_and_empty_inbox_are_restricted_to_active_success_and_admin_staff(): void
    {
        $route = route('customer-care.contact-center');
        $this->get(route('customer-care.index'))->assertOk()->assertSee($route);
        $this->get($route)->assertOk()->assertSee('No texts yet')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get(route('admin.sms.index'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get($route)->assertOk();
        foreach (['sdr', 'sales', 'family', 'caregiver', 'partner'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get($route)->assertForbidden();
        }
    }

    public function test_revocation_prevents_open_component_from_reading_and_changing_status(): void
    {
        $this->incoming();
        $page = Livewire::test(ContactCenter::class);
        $this->actor->forceFill(['access_revoked_at' => now()])->save();
        $page->call('setNeedsReply', false)->assertForbidden();
        $this->assertDatabaseCount('contact_center_threads', 0);
    }

    public function test_shared_status_is_explicit_and_never_resolves_a_new_unseen_message(): void
    {
        $first = $this->incoming();
        $page = Livewire::test(ContactCenter::class)->assertSet('anchorId', $first->id)
            ->call('openThread', $first->id)->assertSee('Mark resolved')
            ->set('smsBody', 'Following up')->call('sendMessage')->assertHasNoErrors()
            ->assertSet('smsBody', '')->assertSee('Alex Rivera')->assertSee('Mark resolved');
        $this->assertDatabaseCount('contact_center_threads', 0);
        $this->assertDatabaseHas('sms_messages', ['body' => 'Following up', 'direction' => 'outgoing',
            'to_phone' => self::PHONE, 'from_phone' => self::LINE, 'sent_by_user_id' => $this->actor->id]);
        $second = $this->incoming('One more thing');
        $page->call('setNeedsReply', false)->assertSee('Mark resolved')->assertSee('One more thing');
        $this->assertDatabaseHas('contact_center_threads', ['resolved_through_id' => $first->id]);
        $page->call('setNeedsReply', false)->call('filter', true)->assertSee('All caught up');
        $this->assertDatabaseHas('contact_center_threads', ['resolved_through_id' => $second->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        Livewire::actingAs($admin)->test(ContactCenter::class)->assertSee('Mark needs reply')
            ->call('setNeedsReply', true)->assertSee('Mark resolved')->call('setNeedsReply', false);
        $this->incoming('Back again');
        $this->assertSame(1, app(ThreadHistory::class)->inbox(needsReply: true)->total());
        Http::assertNothingSent();
    }

    public function test_contact_tags_and_links_are_shared_without_modifying_profile_or_sms_records(): void
    {
        $client = User::factory()->create(['name' => 'Maya Chen', 'role' => 'family', 'phone' => '(617) 555-0142']);
        $anchor = $this->incoming();
        $page = Livewire::test(ContactCenter::class)->assertSee(route('customer-care.customer', $client->id))
            ->call('editContact')->set('matchKey', 'client:999')->call('saveContact')->assertHasErrors('matchKey')
            ->set('matchKey', '')->set('contactType', 'invalid')->call('saveContact')->assertHasErrors('contactType')
            ->set('contactType', 'other')->set('contactName', 'Family liaison')->call('saveContact')
            ->assertSet('editing', false)->assertSee('Family liaison');
        $this->assertSame('Maya Chen', $client->fresh()->name);
        $this->assertNull($anchor->fresh()->lead_id);
        $this->assertDatabaseHas('contact_center_contacts', ['phone' => self::PHONE, 'type' => 'other']);
        $page->set('search', 'liaison')->assertViewHas('threads', fn ($list) => $list->total() === 1)
            ->set('search', '%')->assertViewHas('threads', fn ($list) => $list->isEmpty())
            ->set('search', '')->call('editContact')->call('resetContact')->assertSee('Maya Chen')->assertDontSee('Family liaison');
        $this->assertDatabaseCount('contact_center_contacts', 0);
    }

    public function test_editing_and_stale_clicks_do_not_handle_hidden_incoming_texts(): void
    {
        $first = $this->incoming();
        $page = Livewire::test(ContactCenter::class)->call('editContact')->set('contactName', 'Unfinished');
        $next = $this->incoming('A new question');
        $page->call('refreshInbox')->assertSet('seenIncomingId', $first->id)->call('setNeedsReply', false);
        $this->assertDatabaseCount('contact_center_threads', 0);
        $page->call('cancelEdit')->assertSet('seenIncomingId', $next->id)
            ->call('setNeedsReply', false, $first->id)->assertSee('Mark resolved');
        $this->assertDatabaseHas('contact_center_threads', ['resolved_through_id' => $first->id]);
        $other = $this->incoming('Different person', '+16175550150');
        $page->call('editContact')->set('contactName', 'Wrong contact')->call('openThread', $other->id)
            ->assertSet('contactName', '')->assertSet('editing', false)->call('saveContact')->assertStatus(409);
        $this->assertDatabaseCount('contact_center_contacts', 0);
    }

    public function test_ambiguous_numbers_require_a_choice_and_saved_record_links_are_rechecked(): void
    {
        $a = User::factory()->create(['role' => 'family', 'name' => 'One', 'phone' => '617.555.0142']);
        $b = User::factory()->create(['role' => 'caregiver', 'name' => 'Two', 'phone' => '1 617 555 0142']);
        $this->incoming();
        $page = Livewire::test(ContactCenter::class)->assertSee('Shared number')
            ->assertViewHas('contact', fn ($item) => $item['url'] === null)
            ->call('editContact')->set('matchKey', 'client:'.$a->id)->call('saveContact')
            ->assertViewHas('contact', fn ($item) => $item['url'] === route('customer-care.customer', $a->id));
        $a->update(['phone' => '6175550111']);
        $page->call('refreshInbox')->assertSee('no longer matches')
            ->assertViewHas('contact', fn ($item) => $item['url'] === null && $item['stale']);
        $page->call('editContact')->call('resetContact')->assertViewHas('contact', fn ($item) => $item['key'] === 'caregiver:'.$b->id);
    }

    public function test_read_only_cards_require_a_matching_conversation_and_never_grant_crm_access(): void
    {
        $lead = Lead::create(['lead_type' => Lead::TYPE_FAMILY, 'name' => 'Chris Lane', 'phone' => '6175550142']);
        $route = route('customer-care.contact-center.card', ['type' => 'lead', 'id' => $lead->id]);
        $this->get($route)->assertNotFound();
        $this->incoming();
        $this->get($route)->assertOk()->assertSee('Chris Lane')->assertDontSee('raw_payload');
        $this->get(route('admin.crm.index'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'sdr']))->get($route)->assertForbidden();
    }

    public function test_polling_and_search_never_retarget_drafts_and_thread_changes_clear_them(): void
    {
        $first = $this->incoming('First');
        $page = Livewire::test(ContactCenter::class)->set('smsBody', 'Private reply');
        $other = $this->incoming('Other person', '6175550150');
        $page->call('refreshInbox')->set('search', 'Other person')->assertSet('anchorId', $first->id)
            ->assertSet('smsBody', 'Private reply')->call('openThread', $other->id)->assertSet('smsBody', '')
            ->assertSet('attachments', [])->call('sendMessage')->assertHasErrors();
        $this->assertDatabaseCount('sms_messages', 2);
    }

    public function test_confirmation_pending_does_not_duplicate_a_reply_and_recovers_on_refresh(): void
    {
        $this->incoming();
        config(['services.twilio.bypass' => false, 'services.twilio.account_sid' => 'AC_test', 'services.twilio.auth_token' => 'fake']);
        Http::fake(['api.twilio.com/*' => Http::response([], 503)]);
        $page = Livewire::test(ContactCenter::class)->set('smsBody', 'Check this')
            ->call('sendMessage')->assertSee('Awaiting confirmation')->call('sendMessage');
        Http::assertSentCount(1);
        $pending = SmsMessage::where('direction', 'outgoing')->sole();
        $pending->update(['twilio_sid' => 'SM_TEST', 'status' => 'delivered']);
        $page->call('refreshInbox')->assertSet('pendingMessageId', null)->assertSet('smsBody', '')->assertSee('Delivered');
    }
}
