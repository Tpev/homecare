<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendIncomingSmsAlert;
use App\Livewire\Admin\CaregiverCrm;
use App\Livewire\Admin\FamilyLeadsIndex;
use App\Livewire\Admin\LeadsIndex;
use App\Livewire\Admin\LeadSmsComposer;
use App\Mail\Ops\IncomingSmsMail;
use App\Models\CaregiverProfile;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\SmsMessage;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Messaging\LeadSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CrmSmsMessagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config()->set([
            'services.twilio.bypass' => false,
            'services.twilio.account_sid' => 'AC_test',
            'services.twilio.auth_token' => 'test-secret',
            'services.twilio.sms_from' => '+19195550000',
            'services.twilio.messaging_service_sid' => 'MG_test',
            'services.twilio.status_callback_url' => null,
            'services.twilio.webhook_base_url' => null,
        ]);
    }

    public function test_signed_incoming_sms_preserves_whitespace_and_rejects_tampered_content(): void
    {
        Queue::fake();
        $payload = $this->incoming(['Body' => "  Please call me.\n", 'ProfileName' => ' Customer ']);
        $url = route('webhooks.twilio.sms');
        $signature = $this->signature($url, $payload);

        $this->post($url, $payload, ['X-Twilio-Signature' => $signature])->assertOk();
        $this->assertSame($payload['Body'], SmsMessage::sole()->body);
        $this->assertSame($payload['ProfileName'], SmsMessage::sole()->raw_payload['ProfileName']);
        $this->post($url, array_merge($payload, ['Body' => 'Changed content']), ['X-Twilio-Signature' => $signature])->assertUnauthorized();
        $this->assertDatabaseCount('sms_messages', 1);
    }

    public static function crmRoles(): array
    {
        return [['admin'], ['sdr'], ['sales']];
    }

    public function test_signed_webhook_keeps_query_encoding_and_supports_public_url_behind_proxy(): void
    {
        Queue::fake();
        $payload = $this->incoming();
        $url = route('webhooks.twilio.sms').'?z=a+b&a=%2f';
        $this->post($url, $payload, ['X-Twilio-Signature' => $this->signature($url, $payload)])->assertOk();

        config(['services.twilio.webhook_base_url' => 'https://care.example.test']);
        $payload['MessageSid'] = 'SM_proxy';
        $publicUrl = 'https://care.example.test/webhooks/twilio/sms?z=a+b&a=%2f';
        $this->post($url, $payload, ['X-Twilio-Signature' => $this->signature($publicUrl, $payload)])->assertOk();
        $this->assertDatabaseCount('sms_messages', 2);
    }

    public function test_signed_mms_preserves_empty_body_and_empty_form_fields(): void
    {
        Queue::fake();
        $payload = $this->incoming(['Body' => '', 'ToCity' => '', 'NumMedia' => '1',
            'MediaUrl0' => 'https://api.twilio.com/media/example', 'MediaContentType0' => 'image/jpeg']);
        $this->signedPost('webhooks.twilio.sms', $payload)->assertOk();
        $this->assertSame('', SmsMessage::sole()->raw_payload['ToCity']);
        $this->assertSame(1, SmsMessage::sole()->num_media);
    }

    #[DataProvider('crmRoles')]
    public function test_crm_users_send_to_saved_lead_phone_from_configured_sender(string $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $lead = $this->lead();
        $this->fakeSend();
        $composer = Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $lead->id])
            ->call('startMessage')->set('smsBody', 'Hi, when can we call?');
        $lead->update(['phone' => '(984) 555-0123']);

        $composer->call('sendMessage')->assertHasNoErrors()->assertDispatched('lead-sms-updated');
        Http::assertSent(fn ($request) => $request['To'] === '+19845550123'
            && $request['From'] === '+19195550000' && $request['MessagingServiceSid'] === 'MG_test'
            && str_contains($request['StatusCallback'], 'crm_message='));
        $message = SmsMessage::sole();
        $this->assertSame($actor->id, $message->sent_by_user_id);
        $this->assertSame($lead->id, $message->lead_id);
        $this->assertSame('queued', $message->status);
        $this->assertNotNull($lead->fresh()->last_contacted_at);
        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $lead->id, 'sms_message_id' => $message->id, 'body' => 'Hi, when can we call?', 'type' => 'sms',
        ]);
    }

    public function test_templates_can_be_created_edited_selected_personalized_and_deleted(): void
    {
        $actor = User::factory()->create(['role' => 'sdr']);
        $lead = $this->lead();
        $this->fakeSend();
        $component = Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $lead->id])
            ->call('newTemplate')->set('templateName', 'Callback')->set('templateBody', 'Can we call today?')
            ->call('saveTemplate')->assertHasNoErrors();
        $template = SmsTemplate::sole();
        $component->call('editTemplate', $template->id)->set('templateBody', 'What time works for a call?')
            ->call('saveTemplate')->call('startMessage')->set('selectedTemplateId', (string) $template->id)
            ->assertSet('smsBody', 'What time works for a call?')
            ->set('smsBody', 'Hi Sam, what time works for a call?')->call('sendMessage')->assertHasNoErrors()
            ->call('deleteTemplate', $template->id);
        $this->assertDatabaseCount('sms_templates', 0);
        $this->assertSame('Hi Sam, what time works for a call?', SmsMessage::sole()->body);
        $this->assertDatabaseHas('lead_activities', ['body' => 'Hi Sam, what time works for a call?']);
    }

    public function test_invalid_and_blank_templates_and_messages_are_rejected(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead(['phone' => 'not a phone']);
        $component = Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $lead->id]);
        $component->set('smsBody', 'Hello')->call('sendMessage')->assertHasErrors('phone');
        $lead->update(['phone' => '9195551234']);
        $component->set('smsBody', '   ')->call('sendMessage')->assertHasErrors('smsBody');
        $component->set('smsBody', str_repeat('a', 1601))->call('sendMessage')->assertHasErrors('smsBody');
        $component->set('templateName', '   ')->set('templateBody', '   ')->call('saveTemplate')
            ->assertHasErrors(['templateName', 'templateBody']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_do_not_contact_and_missing_sender_block_sms(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead(['do_not_contact_at' => now()]);
        $component = Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $lead->id])
            ->set('smsBody', 'Hello')->call('sendMessage')->assertHasErrors('send');
        $lead->update(['do_not_contact_at' => null]);
        config()->set('services.twilio.sms_from', '');
        $component->call('sendMessage')->assertHasErrors('send');
        Http::assertNothingSent();
    }

    public function test_only_current_crm_users_can_access_messaging_and_templates(): void
    {
        $lead = $this->lead();
        foreach (['family', 'caregiver'] as $role) {
            Livewire::actingAs(User::factory()->create(['role' => $role]))
                ->test(LeadSmsComposer::class, ['leadId' => $lead->id])->assertForbidden();
        }
        $sdr = User::factory()->create(['role' => 'sdr']);
        $component = Livewire::actingAs($sdr)->test(LeadSmsComposer::class, ['leadId' => $lead->id]);
        $sdr->update(['role' => 'family']);
        $component->call('newTemplate')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_duplicate_send_requests_submit_only_once(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        $this->fakeSend();
        $key = (string) Str::uuid();
        $service = app(LeadSmsService::class);
        $one = $service->send($lead, $actor, 'Hello', $key);
        $two = $service->send($lead, $actor, 'Hello', $key);
        $this->assertSame($one->id, $two->id);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('sms_messages', 1);
        $this->assertSame(1, LeadActivity::whereNotNull('sms_message_id')->count());
    }

    public function test_provider_failure_is_visible_in_lead_timeline(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        Http::fake(['api.twilio.com/*' => Http::response(['message' => 'Recipient is blocked'], 400)]);
        Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $lead->id])
            ->call('startMessage')->set('smsBody', 'Hello')->call('sendMessage')->assertHasErrors('send');
        $this->assertSame('failed', SmsMessage::sole()->status);
        Livewire::actingAs($actor)->test(LeadsIndex::class)->call('openLead', $lead->id)
            ->assertSee('Delivery: Failed')->assertSee('Recipient is blocked')->assertSee('Hello');
        $this->assertNull($lead->fresh()->last_contacted_at);
    }

    public function test_incoming_sms_links_normalized_phone_notifies_admins_and_sdr_once_and_keeps_timestamp(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $secondAdmin = User::factory()->create(['role' => 'admin']);
        $johnny = User::factory()->create(['role' => 'sdr', 'name' => 'Johnny']);
        $sales = User::factory()->create(['role' => 'sales']);
        $family = User::factory()->create(['role' => 'family']);
        $lead = $this->lead(['phone' => '(919) 555-1234']);
        $payload = $this->incoming(['Body' => 'Please call <script>alert(1)</script> tomorrow.']);
        $this->signedPost('webhooks.twilio.sms', $payload)->assertOk();
        $receivedAt = SmsMessage::sole()->received_at->toISOString();
        $this->travel(2)->minutes();
        $this->signedPost('webhooks.twilio.sms', $payload)->assertOk();
        $message = SmsMessage::sole();
        $this->assertSame($lead->id, $message->lead_id);
        $this->assertSame($receivedAt, $message->received_at->toISOString());
        $this->assertSame(1, LeadActivity::where('sms_message_id', $message->id)->count());
        Mail::assertSent(IncomingSmsMail::class, function ($mail) use ($admin, $secondAdmin, $johnny, $sales, $family, $lead) {
            $html = $mail->render();
            $this->assertStringContainsString('lead='.$lead->id, $html);
            $this->assertStringContainsString('&lt;script&gt;', $html);
            $this->assertStringNotContainsString('<script>', $html);

            return $mail->hasTo($admin->email) && $mail->hasTo($secondAdmin->email) && $mail->hasTo($johnny->email)
                && ! $mail->hasTo('peverelli.t@gmail.com') && count($mail->to) === 3
                && ! $mail->hasTo($sales->email) && ! $mail->hasTo($family->email);
        });
        Mail::assertSent(IncomingSmsMail::class, 1);
        $this->assertNotNull($message->inbound_notified_at);
    }

    public function test_personal_email_is_excluded_from_incoming_sms_with_or_without_an_admin_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();

        User::factory()->create(['role' => 'admin', 'email' => 'Peverelli.T@gmail.com']);
        $this->signedPost('webhooks.twilio.sms', $this->incoming(['MessageSid' => 'SM_second_incoming']))->assertOk();

        $this->assertCount(2, Mail::sent(IncomingSmsMail::class, fn ($mail) => ! $mail->hasTo('peverelli.t@gmail.com') && $mail->hasTo($admin->email) && count($mail->to) === 1
        ));
        Mail::assertSent(IncomingSmsMail::class, 2);
        $this->assertSame(2, SmsMessage::whereNotNull('inbound_notified_at')->count());
    }

    public function test_excluded_incoming_sms_recipients_are_filtered_for_matched_and_unmatched_numbers(): void
    {
        foreach ([' Test@Test.com ', 'CharlesPP42@gmail.com', 'caller@example.com', 'sdr1@carelolo.com', ' Peverelli.T@gmail.com '] as $email) {
            User::factory()->create(['role' => 'sdr', 'email' => $email]);
        }
        $admin = User::factory()->create(['role' => 'admin']);
        $this->caregiver();
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();
        $this->signedPost('webhooks.twilio.sms', $this->incoming(['MessageSid' => 'SM_other', 'From' => '+19195559998']))->assertOk();
        Mail::assertSent(IncomingSmsMail::class, 2);
        foreach (Mail::sent(IncomingSmsMail::class) as $mail) {
            $this->assertEqualsCanonicalizing([$admin->email], array_column($mail->to, 'address'));
        }
    }

    public function test_caregiver_can_text_first_and_staff_can_reply_without_opt_in_on_the_same_timeline(): void
    {
        $actor = User::factory()->create(['role' => 'sdr']);
        $caregiver = $this->caregiver();
        $caregiver->update(['phone' => 'invalid']);
        $composer = Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['caregiverUserId' => $caregiver->id]);
        $composer->call('startMessage')->set('smsBody', 'Can you work Friday?')->call('sendMessage')->assertHasErrors('phone');
        $caregiver->update(['phone' => ' (919) 555-1234 ']);

        $inbound = $this->incoming(['Body' => 'Is the Friday shift available?']);
        $this->signedPost('webhooks.twilio.sms', $inbound)->assertOk();
        $this->signedPost('webhooks.twilio.sms', $inbound)->assertOk();
        $this->assertSame($caregiver->id, SmsMessage::sole()->caregiver_user_id);
        $this->assertDatabaseCount('caregiver_crm_activities', 1);
        Mail::assertSent(IncomingSmsMail::class, function ($mail) use ($caregiver) {
            return str_contains($mail->render(), 'caregiver='.$caregiver->id)
                && str_contains($mail->envelope()->subject, $caregiver->name);
        });
        $this->fakeSend();
        $composer->call('sendMessage')->assertHasNoErrors()->assertDispatched('caregiver-sms-updated');
        $sent = SmsMessage::where('direction', 'outgoing')->sole();
        app(LeadSmsService::class)->send($caregiver, $actor, $sent->body, $sent->request_key);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['To'] === '+19195551234' && $request['From'] === '+19195550000');
        $this->signedPost('webhooks.twilio.sms.status', ['MessageSid' => $sent->twilio_sid, 'MessageStatus' => 'delivered'])->assertOk();

        Livewire::actingAs($actor)->test(CaregiverCrm::class)->call('openCaregiver', $caregiver->id)
            ->assertSee('Send SMS')->assertSee('Is the Friday shift available?')->assertSee('Status: Received')
            ->assertSee('Can you work Friday?')->assertSee('Delivery: Delivered');
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('lead_activities', 0);
        $this->assertDatabaseCount('caregiver_crm_activities', 2);
    }

    public function test_shared_caregiver_and_family_phone_follows_only_the_last_confirmed_conversation(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $family = $this->lead();
        $caregiver = $this->caregiver();
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();
        $this->assertNull(SmsMessage::sole()->lead_id);
        $this->assertNull(SmsMessage::sole()->caregiver_user_id);

        Http::fakeSequence()->push(['sid' => 'SM_cg', 'status' => 'queued'], 201)
            ->push(['sid' => 'SM_family', 'status' => 'queued'], 201);
        app(LeadSmsService::class)->send($caregiver, $actor, 'Caregiver question', (string) Str::uuid());
        $this->signedPost('webhooks.twilio.sms', $this->incoming(['MessageSid' => 'SM_cg_reply']))->assertOk();
        $this->assertDatabaseHas('sms_messages', ['twilio_sid' => 'SM_cg_reply', 'lead_id' => null, 'caregiver_user_id' => $caregiver->id]);
        app(LeadSmsService::class)->send($family, $actor, 'Family question', (string) Str::uuid());
        $this->signedPost('webhooks.twilio.sms', $this->incoming(['MessageSid' => 'SM_family_reply']))->assertOk();
        $this->assertDatabaseHas('sms_messages', ['twilio_sid' => 'SM_family_reply', 'lead_id' => $family->id, 'caregiver_user_id' => null]);
        Mail::assertSent(IncomingSmsMail::class, function ($mail) {
            return $mail->sms->twilio_sid === 'SM_family_reply' && ! str_contains($mail->render(), 'Caregiver question');
        });
    }

    public function test_caregiver_composer_rechecks_staff_access_and_current_caregiver_eligibility(): void
    {
        $actor = User::factory()->create(['role' => 'sdr']);
        $caregiver = $this->caregiver();
        $params = ['caregiverUserId' => $caregiver->id];
        $composer = Livewire::actingAs($actor)->test(LeadSmsComposer::class, $params)->set('smsBody', 'Hello');
        $actor->update(['role' => 'sales']);
        $composer->call('sendMessage')->assertForbidden();
        Livewire::actingAs($actor)->test(LeadSmsComposer::class, $params)->assertForbidden();
        $actor->update(['role' => 'admin']);
        $composer = Livewire::actingAs($actor)->test(LeadSmsComposer::class, $params)->set('smsBody', 'Hello');
        $caregiver->caregiverProfile->update(['screening_suspended_at' => now()]);
        $composer->call('sendMessage')->assertStatus(404);
        Http::assertNothingSent();
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_migration_links_existing_caregiver_inbox_history_without_sending_alerts(): void
    {
        $caregiver = $this->caregiver();
        $migration = require database_path('migrations/2026_11_06_120000_link_caregiver_crm_sms.php');
        $migration->down();
        $message = SmsMessage::create(['direction' => 'incoming', 'from_phone' => '+19195551234',
            'to_phone' => '+19195550000', 'body' => 'Previous text', 'received_at' => now()]);
        $migration->up();
        $this->assertSame('+19195551234', $caregiver->fresh()->sms_phone);
        $this->assertSame($caregiver->id, $message->fresh()->caregiver_user_id);
        $this->assertDatabaseHas('caregiver_crm_activities', ['sms_message_id' => $message->id, 'body' => $message->body]);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_incoming_email_contains_conversation_and_attachment_details(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        $this->fakeSend();
        app(LeadSmsService::class)->send($lead, $actor, 'Could you send the schedule?', (string) Str::uuid());
        $this->signedPost('webhooks.twilio.sms', $this->incoming([
            'NumMedia' => '1', 'MediaUrl0' => 'https://api.twilio.com/media/example', 'MediaContentType0' => 'image/jpeg',
        ]))->assertOk();
        Mail::assertSent(IncomingSmsMail::class, function ($mail) {
            $html = $mail->render();
            $this->assertStringContainsString('Could you send the schedule?', $html);
            $this->assertStringContainsString(route('sms.media.show', ['message' => $mail->sms->id, 'index' => 0, 'download' => 1]), html_entity_decode($html));
            $this->assertStringNotContainsString('https://api.twilio.com/media/example', $html);
            $this->assertStringContainsString('+19195551234', $html);

            return true;
        });
    }

    public function test_unknown_and_ambiguous_senders_are_not_attached_to_arbitrary_leads_but_are_emailed(): void
    {
        User::factory()->create(['role' => 'admin']);
        $this->lead();
        $this->lead(['lead_type' => Lead::TYPE_REFERRAL]);
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();
        $this->signedPost('webhooks.twilio.sms', $this->incoming(['MessageSid' => 'SM_unknown', 'From' => '+19195559999']))->assertOk();
        $this->assertSame(0, SmsMessage::whereNotNull('lead_id')->count());
        $this->assertSame(0, LeadActivity::whereNotNull('sms_message_id')->count());
        Mail::assertSent(IncomingSmsMail::class, 2);
    }

    public function test_shared_phone_reply_uses_most_recent_crm_conversation(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $first = $this->lead();
        $second = $this->lead(['lead_type' => Lead::TYPE_REFERRAL]);
        Http::fakeSequence()->push(['sid' => 'SM_first', 'status' => 'queued'], 201)
            ->push(['sid' => 'SM_second', 'status' => 'queued'], 201);
        app(LeadSmsService::class)->send($first, $actor, 'First', (string) Str::uuid());
        app(LeadSmsService::class)->send($second, $actor, 'Second', (string) Str::uuid());
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();
        $this->assertSame($second->id, SmsMessage::where('direction', 'incoming')->sole()->lead_id);
    }

    public function test_delivery_callbacks_update_both_crm_timelines_without_duplicate_notes_or_status_regression(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        $this->fakeSend();
        $sms = app(LeadSmsService::class)->send($lead, $actor, 'Hello from CRM', (string) Str::uuid());
        $payload = ['MessageSid' => $sms->twilio_sid, 'MessageStatus' => 'delivered'];
        $this->post(route('webhooks.twilio.sms.status'), $payload, ['X-Twilio-Signature' => 'bad'])->assertUnauthorized();
        $this->assertSame('queued', $sms->fresh()->status);
        $this->signedPost('webhooks.twilio.sms.status', $payload)->assertOk();
        $this->signedPost('webhooks.twilio.sms.status', array_merge($payload, ['MessageStatus' => 'sent']))->assertOk();
        $this->signedPost('webhooks.twilio.sms.status', $payload)->assertOk();
        $this->assertSame('delivered', $sms->fresh()->status);
        $this->assertSame(1, LeadActivity::where('sms_message_id', $sms->id)->count());
        foreach ([LeadsIndex::class, FamilyLeadsIndex::class] as $component) {
            Livewire::actingAs($actor)->test($component)->call('openLead', $lead->id)
                ->assertSee('Send SMS')->assertSee('Hello from CRM')->assertSee('Delivery: Delivered');
        }
    }

    public function test_callback_arriving_before_send_response_is_correlated_and_not_overwritten(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        Http::fake(function ($request) {
            $payload = ['MessageSid' => 'SM_early', 'MessageStatus' => 'undelivered',
                'From' => $request['From'], 'To' => $request['To'], 'ErrorCode' => '30003', 'ErrorMessage' => 'Unreachable'];
            $url = $request['StatusCallback'];
            $this->post($url, $payload, ['X-Twilio-Signature' => $this->signature($url, $payload)])->assertOk();

            return Http::response(['sid' => 'SM_early', 'status' => 'queued'], 201);
        });
        $sms = app(LeadSmsService::class)->send($lead, $actor, 'Hello', (string) Str::uuid());
        $this->assertSame('undelivered', $sms->status);
        $this->assertSame('30003', $sms->error_code);
        $this->assertSame('Unreachable', $sms->error_message);
    }

    public function test_email_job_is_queued_and_a_completed_job_does_not_send_twice(): void
    {
        User::factory()->create(['role' => 'sdr']);
        Queue::fake();
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();
        Queue::assertPushed(SendIncomingSmsAlert::class);
        $job = new SendIncomingSmsAlert(SmsMessage::sole()->id);
        $job->handle();
        $job->handle();
        Mail::assertSent(IncomingSmsMail::class, 1);
    }

    public function test_lead_phone_index_tracks_edits_and_crm_email_link_opens_selected_lead(): void
    {
        $actor = User::factory()->create(['role' => 'sdr']);
        $lead = $this->lead(['lead_type' => Lead::TYPE_REFERRAL]);
        $lead->update(['phone' => '984-555-9876']);
        $this->assertSame('+19845559876', $lead->fresh()->sms_phone);
        $this->actingAs($actor)->get(route('admin.crm.index', ['pipeline' => 'referral', 'lead' => $lead->id]))
            ->assertOk()->assertSee('Send SMS')->assertSee('Manage SMS templates');
    }

    public function test_phone_matching_also_works_for_quiet_imports_and_ignores_invalid_long_numbers(): void
    {
        $lead = Lead::withoutEvents(fn () => $this->lead());
        $this->assertSame('+19195551234', $lead->sms_phone);
        $lead->phone = '(984) 555-9876';
        $lead->saveQuietly();
        $this->assertSame('+19845559876', $lead->fresh()->sms_phone);
        $lead->update(['phone' => str_repeat('9', 40)]);
        $this->assertNull($lead->fresh()->sms_phone);
    }

    public function test_failed_notification_can_retry_without_losing_incoming_text_or_duplicating_notes(): void
    {
        User::factory()->create(['role' => 'admin']);
        $this->lead();
        Queue::fake();
        $this->signedPost('webhooks.twilio.sms', $this->incoming())->assertOk();
        $message = SmsMessage::sole();
        $job = new SendIncomingSmsAlert($message->id);
        $mailFake = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Mail unavailable'));
        try {
            $job->handle();
            $this->fail('The queue should retry a mail failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Mail unavailable', $exception->getMessage());
        }
        $this->assertNull($message->fresh()->inbound_notified_at);
        Mail::swap($mailFake);
        $job->handle();
        $job->handle();
        Mail::assertSent(IncomingSmsMail::class, 1);
        $this->assertSame(1, LeadActivity::where('sms_message_id', $message->id)->count());
    }

    public function test_migration_can_roll_back_and_backfill_existing_lead_phone_numbers(): void
    {
        $lead = $this->lead();
        $migration = require database_path('migrations/2026_10_23_120000_add_crm_sms_messaging.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('leads', 'sms_phone'));
        $migration->up();
        $this->assertSame('+19195551234', $lead->fresh()->sms_phone);
    }

    private function caregiver(): User
    {
        $caregiver = User::factory()->create(['role' => 'caregiver', 'phone' => '(919) 555-1234', 'sms_opt_in' => false]);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'screening_initial_approved_at' => now()]);

        return $caregiver;
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::create(array_merge(['lead_type' => Lead::TYPE_FAMILY, 'name' => 'Sam Example',
            'phone' => '919-555-1234', 'email' => 'sam@example.test', 'status' => 'new', 'source' => 'manual_crm'], $attributes));
    }

    private function fakeSend(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM_outgoing', 'status' => 'queued', 'account_sid' => 'AC_test'], 201)]);
    }

    private function incoming(array $overrides = []): array
    {
        return array_merge(['MessageSid' => 'SM_incoming', 'AccountSid' => 'AC_test', 'From' => '+19195551234',
            'To' => '+19195550000', 'Body' => 'Tomorrow works.', 'NumMedia' => '0', 'SmsStatus' => 'received'], $overrides);
    }

    private function signedPost(string $route, array $payload)
    {
        $url = route($route);

        return $this->post($url, $payload, ['X-Twilio-Signature' => $this->signature($url, $payload)]);
    }

    private function signature(string $url, array $payload): string
    {
        ksort($payload, SORT_STRING);
        foreach ($payload as $key => $value) {
            $url .= $key.$value;
        }

        return base64_encode(hash_hmac('sha1', $url, 'test-secret', true));
    }
}
