<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\LeadSmsComposer;
use App\Livewire\Admin\SmsInbox;
use App\Models\Lead;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Messaging\LeadSmsService;
use App\Services\Messaging\SmsMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CrmSmsMediaTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SID = 'MMbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const MEDIA = 'MEcccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'services.twilio.account_sid' => self::ACCOUNT,
            'services.twilio.auth_token' => 'media-test-token',
            'services.twilio.sms_from' => '+19195550000',
            'services.twilio.bypass' => false,
            'services.twilio.messaging_service_sid' => null,
            'services.twilio.status_callback_url' => null,
        ]);
    }

    public function test_attachment_only_webhook_is_visible_and_privately_downloadable_with_cached_authenticated_fetch(): void
    {
        $lead = $this->lead();
        $actor = User::factory()->create(['role' => 'sdr']);
        $payload = ['AccountSid' => self::ACCOUNT, 'MessageSid' => self::SID, 'From' => $lead->sms_phone,
            'To' => '+19195550000', 'Body' => '', 'NumMedia' => '1', 'MediaUrl0' => $this->remoteUrl(), 'MediaContentType0' => 'image/png'];
        $signed = $payload;
        ksort($signed);
        $signatureBase = route('webhooks.twilio.sms');
        foreach ($signed as $key => $value) {
            $signatureBase .= $key.$value;
        }
        $headers = ['X-Twilio-Signature' => base64_encode(hash_hmac('sha1', $signatureBase, 'media-test-token', true))];
        $this->post(route('webhooks.twilio.sms'), $payload, $headers)->assertOk();
        $this->post(route('webhooks.twilio.sms'), $payload, $headers)->assertOk();
        $message = SmsMessage::sole();
        $this->assertSame($lead->id, $message->lead_id);
        $this->assertSame('', $message->body);
        $this->assertDatabaseCount('lead_activities', 1);
        Http::assertNothingSent(); // Fast webhook; media retrieval does not delay acknowledgement.

        $image = UploadedFile::fake()->image('photo.png');
        $png = file_get_contents($image->getRealPath());
        Http::fake([$this->remoteUrl() => Http::response($png, 200, ['Content-Type' => 'image/png'])]);
        $url = route('sms.media.show', [$message, 0]);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => 'family']))->get($url)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($actor)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode(self::ACCOUNT.':media-test-token')));
        $this->get($url.'?download=1')->assertDownload('Attachment-1.png');
        Http::assertSentCount(1);
        $this->get(route('sms.media.show', [$message, 1]))->assertNotFound();
        $html = view('components.sms-attachments', ['sms' => $message])->render();
        $this->assertStringContainsString('Open Photo 1', $html);
        $this->assertStringNotContainsString('api.twilio.com', $html);
        $actor->forceFill(['access_revoked_at' => now()])->save();
        $this->get($url)->assertRedirect()->assertSessionHasErrors();
    }

    public function test_caregiver_and_unmatched_media_follow_existing_staff_permissions(): void
    {
        $message = $this->incoming(['caregiver_user_id' => User::factory()->create(['role' => 'caregiver'])->id]);
        $url = route('sms.media.show', [$message, 0]);
        $this->actingAs(User::factory()->create(['role' => 'sales']))->get($url)->assertForbidden();
        Http::fake([$this->remoteUrl() => Http::response('%PDF-1.4 example')]);
        $this->actingAs(User::factory()->create(['role' => 'sdr']))->get($url)->assertOk();
        $message->update(['caregiver_user_id' => null]);
        $this->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get($url)->assertOk();
    }

    public function test_two_photos_are_encoded_as_repeated_media_fields_and_only_sent_once(): void
    {
        $actor = User::factory()->create(['role' => 'sdr']);
        $lead = $this->lead();
        $this->fakeSend();
        $files = [UploadedFile::fake()->image('schedule.png'), UploadedFile::fake()->image('door.jpg')];
        $key = (string) Str::uuid();
        $service = app(LeadSmsService::class);
        $message = $service->send($lead, $actor, '', $key, $files);
        $this->assertSame(2, $message->num_media);
        $this->assertSame('', $message->body);
        $this->assertSame('mms', $message->media[0]['delivery']);
        Http::assertSent(function ($request) use ($message) {
            $this->assertSame(2, substr_count($request->body(), '&MediaUrl='));
            $this->assertStringNotContainsString('MediaUrl%5B', $request->body());
            $this->assertStringContainsString(rawurlencode(app(SmsMediaService::class)->sharedUrl($message, 0)), $request->body());

            return str_contains($request->body(), 'Body=') && str_contains($request->body(), 'crm_message');
        });
        $service->send($lead, $actor, '', $key, $files);
        Http::assertSentCount(1);
        $this->assertCount(2, Storage::disk('local')->allFiles('crm-sms/outgoing'));
        $url = app(SmsMediaService::class)->sharedUrl($message, 0);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->head($url)->assertOk();
        $this->get(route('sms.media.shared', [$message, 0]))->assertForbidden();
        $this->travel(3)->days();
        $this->get($url)->assertForbidden();
    }

    public function test_pdf_is_sent_as_an_expiring_link_while_crm_keeps_the_original_text_and_private_download(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $this->fakeSend();
        $message = app(LeadSmsService::class)->send($this->lead(), $actor, 'Here is your schedule.', (string) Str::uuid(), [$this->pdf()]);
        $this->assertSame('Here is your schedule.', $message->body);
        $this->assertSame('link', $message->media[0]['delivery']);
        $url = app(SmsMediaService::class)->sharedUrl($message, 0);
        Http::assertSent(fn ($request) => ! isset($request['MediaUrl']) && str_contains($request['Body'], $url));
        $this->get($url)->assertDownload('schedule.pdf');
        $this->travel(31)->days();
        $this->get($url)->assertForbidden();
        $this->actingAs($actor)->get(route('sms.media.show', [$message, 0]))->assertDownload('schedule.pdf');
    }

    public function test_incoming_files_cannot_be_exposed_using_a_signed_share_url(): void
    {
        $message = $this->incoming();
        $this->get(URL::temporarySignedRoute('sms.media.shared', now()->addHour(), ['message' => $message->id, 'index' => 0]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_attachment_validation_blocks_disguised_files_limits_and_blank_messages(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        $component = Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $lead->id])->call('startMessage');
        $component->set('attachments', [UploadedFile::fake()->createWithContent('fake.png', '<script>alert(1)</script>')])
            ->call('sendMessage')->assertHasErrors('attachments.0');
        $component->set('attachments', [UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf')])
            ->call('sendMessage')->assertHasErrors('attachments.0');
        $component->set('attachments', array_map(fn () => $this->pdf(), range(1, 6)))
            ->call('sendMessage')->assertHasErrors('attachments');
        $component->set('attachments', [UploadedFile::fake()->create('a.pdf', 8000, 'application/pdf'), UploadedFile::fake()->create('b.pdf', 8000, 'application/pdf'), UploadedFile::fake()->create('c.pdf', 8000, 'application/pdf')])
            ->call('sendMessage')->assertHasErrors('attachments');
        $component->set('attachments', [UploadedFile::fake()->create('empty.pdf', 0, 'application/pdf')])
            ->call('sendMessage')->assertHasErrors('attachments.0');
        $component->set('attachments', [])->set('smsBody', '  ')->call('sendMessage')->assertHasErrors('smsBody');
        Http::assertNothingSent();
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_composer_adds_removes_and_sends_files_without_text(): void
    {
        config(['services.twilio.bypass' => true]);
        $actor = User::factory()->create(['role' => 'admin']);
        Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['leadId' => $this->lead()->id])->call('startMessage')
            ->set('newAttachments', [UploadedFile::fake()->image('photo.jpg')])->assertSee('Picture message')
            ->set('newAttachments', [$this->pdf()])->assertSee('Download link')
            ->call('removeAttachment', 0)->assertDontSee('photo.jpg')->call('sendMessage')->assertHasNoErrors()
            ->assertSet('attachments', [])->assertSet('showComposer', false);
        $this->assertSame('schedule.pdf', SmsMessage::sole()->media[0]['name']);
    }

    public function test_timeout_blocks_duplicate_media_after_reload_and_does_not_store_extra_copies(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        Http::fake(fn () => throw new ConnectionException('Unknown provider outcome'));
        $first = app(LeadSmsService::class)->send($lead, $actor, '', (string) Str::uuid(), [$this->pdf()]);
        $second = app(LeadSmsService::class)->send($lead, $actor, '', (string) Str::uuid(), [$this->pdf()]);
        $this->assertSame($first->id, $second->id);
        $this->assertTrue($second->awaitingProviderConfirmation());
        $this->assertCount(1, Storage::disk('local')->allFiles('crm-sms/outgoing'));
        $this->assertDatabaseCount('sms_messages', 1);
    }

    public function test_same_request_key_cannot_replace_the_attachment(): void
    {
        config(['services.twilio.bypass' => true]);
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        $key = (string) Str::uuid();
        app(LeadSmsService::class)->send($lead, $actor, '', $key, [$this->pdf()]);
        $this->expectException(ValidationException::class);
        app(LeadSmsService::class)->send($lead, $actor, '', $key, [UploadedFile::fake()->image('different.png')]);
    }

    public function test_links_that_exceed_the_message_limit_roll_back_files_and_message(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        try {
            app(LeadSmsService::class)->send($this->lead(), $actor, str_repeat('x', 1590), (string) Str::uuid(), [$this->pdf()]);
            $this->fail('The transport text must fit including links.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('smsBody', $exception->errors());
        }
        $this->assertDatabaseCount('sms_messages', 0);
        $this->assertEmpty(Storage::disk('local')->allFiles('crm-sms/outgoing'));
        Http::assertNothingSent();
    }

    public function test_large_photos_automatically_use_download_links(): void
    {
        $files = [UploadedFile::fake()->image('photo.jpg')->size(5000)];
        $description = app(SmsMediaService::class)->describeUploads($files);
        $this->assertSame('link', $description[0]['delivery']);
    }

    public function test_inbox_can_send_media_and_rechecks_do_not_contact(): void
    {
        config(['services.twilio.bypass' => true]);
        $actor = User::factory()->create(['role' => 'admin']);
        $lead = $this->lead();
        $inbox = Livewire::actingAs($actor)->test(SmsInbox::class)->set('toPhone', $lead->phone)
            ->set('newAttachments', [$this->pdf()])->call('sendMessage')->assertHasNoErrors()->assertSet('attachments', []);
        $this->assertSame(1, SmsMessage::sole()->num_media);
        $lead->update(['do_not_contact_at' => now()]);
        $inbox->set('newAttachments', [$this->pdf()])->call('sendMessage')->assertHasErrors('send');
        $this->assertDatabaseCount('sms_messages', 1);
    }

    public function test_caregiver_crm_sends_attachments_into_the_caregiver_timeline(): void
    {
        config(['services.twilio.bypass' => true]);
        $actor = User::factory()->create(['role' => 'sdr']);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'phone' => '+19195551234']);
        \App\Models\CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'screening_initial_approved_at' => now()]);
        Livewire::actingAs($actor)->test(LeadSmsComposer::class, ['caregiverUserId' => $caregiver->id])
            ->call('startMessage')->set('newAttachments', [UploadedFile::fake()->image('visit.png')])
            ->call('sendMessage')->assertHasNoErrors()->assertDispatched('caregiver-sms-updated');
        $message = SmsMessage::sole();
        $this->assertSame($caregiver->id, $message->caregiver_user_id);
        $this->assertDatabaseHas('caregiver_crm_activities', ['sms_message_id' => $message->id, 'caregiver_user_id' => $caregiver->id]);
        $this->actingAs($actor)->get(route('sms.media.show', [$message, 0]))->assertOk();
    }

    public function test_inbox_media_timeout_waits_for_confirmation_without_resending(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Unknown provider outcome');
        });
        Livewire::actingAs($actor)->test(SmsInbox::class)->set('toPhone', '+19195551234')
            ->set('newAttachments', [$this->pdf()])->call('sendMessage')->assertHasNoErrors()
            ->assertSee('Awaiting confirmation.')->call('sendMessage')->assertHasNoErrors();
        $this->assertSame(1, $attempts);
        $this->assertTrue(SmsMessage::sole()->awaitingProviderConfirmation());
    }

    public function test_invalid_remote_sources_are_never_requested_and_fail_with_a_clear_page(): void
    {
        $message = $this->incoming(['media' => [['url' => 'https://attacker.example/file', 'content_type' => 'image/png']]]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('sms.media.show', [$message, 0]))
            ->assertStatus(503)->assertSee('We couldn’t open this attachment');
        Http::assertNothingSent();
    }

    public function test_media_redirect_does_not_leak_credentials_and_untrusted_redirects_are_rejected(): void
    {
        $message = $this->incoming();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        Http::fake([
            $this->remoteUrl() => Http::sequence()->push('', 302, ['Location' => 'https://attacker.example/private'])->push('', 302, ['Location' => 'https://media.twiliocdn.com/example']),
            'https://media.twiliocdn.com/example' => Http::response('%PDF-1.4 example'),
        ]);
        $this->get(route('sms.media.show', [$message, 0]))->assertStatus(503);
        Http::assertSentCount(1);
        $this->get(route('sms.media.show', [$message, 0]))->assertOk();
        Http::assertSent(fn ($request) => $request->url() === 'https://media.twiliocdn.com/example' && ! $request->hasHeader('Authorization'));
    }

    public function test_active_content_received_from_a_provider_is_downloaded_never_rendered_inline(): void
    {
        $message = $this->incoming();
        Http::fake([$this->remoteUrl() => Http::response('<!doctype html><script>alert(1)</script>', 200, ['Content-Type' => 'image/png'])]);
        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('sms.media.show', [$message, 0]));
        $response->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8')->assertDownload('Attachment-1.bin');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    }

    private function lead(): Lead
    {
        return Lead::create(['lead_type' => 'family', 'name' => 'Media Test', 'phone' => '+19195551234', 'status' => 'new', 'source' => 'manual_crm']);
    }

    private function incoming(array $attributes = []): SmsMessage
    {
        return SmsMessage::create(array_merge(['direction' => 'incoming', 'status' => 'received', 'body' => '',
            'from_phone' => '+19195551234', 'to_phone' => '+19195550000', 'twilio_sid' => self::SID,
            'twilio_account_sid' => self::ACCOUNT, 'num_media' => 1,
            'media' => [['url' => $this->remoteUrl(), 'content_type' => 'image/png']]], $attributes));
    }

    private function remoteUrl(): string
    {
        return 'https://api.twilio.com/2010-04-01/Accounts/'.self::ACCOUNT.'/Messages/'.self::SID.'/Media/'.self::MEDIA;
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('schedule.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
    }

    private function fakeSend(): void
    {
        Http::fake(['api.twilio.com/*/Messages.json' => Http::response(['sid' => 'SM_outgoing_media', 'status' => 'queued'], 201)]);
    }
}
