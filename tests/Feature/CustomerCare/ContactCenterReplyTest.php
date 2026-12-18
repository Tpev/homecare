<?php

namespace Tests\Feature\CustomerCare;

use App\Models\CaregiverProfile;
use App\Models\Lead;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Messaging\LeadSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ContactCenterReplyTest extends TestCase
{
    use RefreshDatabase;

    private const LINE = '+19195550000';

    private const CONTACT = '+19195551234';

    private LeadSmsService $sms;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'services.twilio.account_sid' => 'AC_test',
            'services.twilio.auth_token' => 'test-only',
            'services.twilio.sms_from' => self::LINE,
            'services.twilio.status_callback_url' => null,
            'services.twilio.bypass' => false,
        ]);
        $this->sms = app(LeadSmsService::class);
        $this->actor = User::factory()->create(['role' => 'customer_success']);
    }

    public function test_reply_uses_the_thread_endpoints_and_records_staff_delivery_and_crm_history_once(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM_reply', 'status' => 'queued'], 201)]);
        $lead = $this->lead();
        $anchor = $this->incoming(['from_phone' => '(919) 555-1234']);
        $key = (string) Str::uuid();
        $this->assertTrue($this->sms->canReplyTo($anchor));
        $reply = $this->sms->sendFromContactCenter($this->actor, $anchor, ' Hello ', $key);
        $this->assertSame($reply->id, $this->sms->sendFromContactCenter($this->actor, $anchor, 'Hello', $key)->id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['From'] === self::LINE && $request['To'] === self::CONTACT
            && $request['Body'] === 'Hello' && str_contains($request['StatusCallback'], 'crm_message='.$reply->id));
        $this->assertSame($this->actor->id, $reply->sent_by_user_id);
        $this->assertSame($lead->id, $reply->lead_id);
        $this->assertNotNull($lead->fresh()->last_contacted_at);
        $this->assertSame('queued', $reply->status);
        $this->assertDatabaseHas('lead_activities', ['sms_message_id' => $reply->id, 'actor_user_id' => $this->actor->id]);
        $this->assertDatabaseCount('lead_activities', 1);
    }

    public function test_an_outgoing_anchor_preserves_the_line_and_an_uncertain_reply_is_never_sent_twice(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response([], 503)]);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'phone' => self::CONTACT]);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'screening_initial_approved_at' => now()]);
        $anchor = $this->incoming(['direction' => 'outgoing', 'status' => 'sent', 'from_phone' => self::LINE, 'to_phone' => self::CONTACT]);
        $send = fn (User $actor) => $this->sms->sendFromContactCenter($actor, $anchor, 'Following up', (string) Str::uuid());
        $reply = $send($this->actor);
        $this->assertTrue($reply->awaitingProviderConfirmation());
        $this->assertSame($reply->id, $send($this->actor)->id);
        $this->assertThrows(fn () => $send(User::factory()->create(['role' => 'admin'])), ValidationException::class);
        $this->assertDatabaseHas('caregiver_crm_activities', ['sms_message_id' => $reply->id, 'caregiver_user_id' => $caregiver->id]);
        Http::assertSentCount(1);
    }

    public function test_other_lines_invalid_senders_and_modified_anchors_cannot_be_used_to_send(): void
    {
        $send = fn ($anchor) => $this->sms->sendFromContactCenter($this->actor, $anchor, 'Hello', (string) Str::uuid());
        foreach ([['to_phone' => '+19195559876'], ['from_phone' => '12345'], ['direction' => 'other'],
            ['from_phone' => 'whatsapp:'.self::CONTACT]] as $overrides) {
            $anchor = $this->incoming($overrides);
            $this->assertFalse($this->sms->canReplyTo($anchor));
            $this->assertThrows(fn () => $send($anchor), ValidationException::class);
        }
        $anchor = $this->incoming();
        $anchor->from_phone = '+19195559876';
        $this->assertThrows(fn () => $send($anchor), ValidationException::class);
        $this->assertDatabaseMissing('sms_messages', ['direction' => 'outgoing']);
        Http::assertNothingSent();
    }

    public function test_opt_out_and_do_not_contact_are_checked_at_send_even_for_unlinked_conversations(): void
    {
        config(['services.twilio.bypass' => true]);
        $anchor = $this->incoming();
        $send = fn () => $this->sms->sendFromContactCenter($this->actor, $anchor, 'Hello', (string) Str::uuid());
        $this->incoming(['body' => ' stop ', 'from_phone' => '(919) 555-1234']);
        $this->incoming(['body' => 'START', 'to_phone' => '+19195559876']);
        $this->assertThrows($send, ValidationException::class, 'This number has opted out of text messages.');
        $this->incoming(['body' => 'START']);
        $this->assertSame('queued', $send()->status);
        $this->lead()->update(['do_not_contact_at' => now()]);
        $this->assertThrows($send, ValidationException::class, 'This contact is marked do not contact.');
        $this->assertSame(1, SmsMessage::where('direction', 'outgoing')->count());
    }

    public function test_customer_success_can_open_unmatched_attachments_and_reply_but_sdr_and_revoked_staff_cannot(): void
    {
        config(['services.twilio.bypass' => true]);
        Storage::set('local', Storage::fake('contact_center'));
        $admin = User::factory()->create(['role' => 'admin']);
        $file = UploadedFile::fake()->createWithContent('visit.pdf', "%PDF-1.4\n%%EOF");
        $message = $this->sms->sendFromContactCenter($admin, $this->incoming(), '', (string) Str::uuid(), [$file]);
        $url = route('sms.media.show', [$message, 0]);
        $this->actingAs($this->actor)->get($url)->assertDownload('visit.pdf');
        $sdr = User::factory()->create(['role' => 'sdr']);
        $this->actingAs($sdr)->get($url)->assertForbidden();
        User::whereKey($this->actor->id)->update(['access_revoked_at' => now()]);
        foreach ([$sdr, $this->actor] as $actor) {
            $this->assertThrows(fn () => $this->sms->sendFromContactCenter($actor, $message, 'Hi', (string) Str::uuid()),
                fn (HttpException $e) => $e->getStatusCode() === 403);
        }
        $this->assertDatabaseCount('sms_messages', 2);
    }

    public function test_legacy_leads_still_enforce_do_not_contact_before_a_reply(): void
    {
        $lead = $this->lead();
        Lead::whereKey($lead->id)->update(['sms_phone' => null, 'phone' => '(919) 555-1234', 'do_not_contact_at' => now()]);
        $this->assertThrows(fn () => $this->sms->sendFromContactCenter($this->actor, $this->incoming(), 'Hello', (string) Str::uuid()),
            ValidationException::class, 'This contact is marked do not contact.');
        Http::assertNothingSent();
    }

    private function incoming(array $overrides = []): SmsMessage
    {
        return SmsMessage::create([
            'direction' => 'incoming', 'status' => 'received', 'body' => 'Hello',
            'from_phone' => self::CONTACT, 'to_phone' => self::LINE, ...$overrides,
        ]);
    }

    private function lead(): Lead
    {
        return Lead::create(['lead_type' => 'family', 'name' => 'Test Family', 'phone' => self::CONTACT, 'status' => 'new', 'source' => 'manual_crm']);
    }
}
