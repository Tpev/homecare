<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\InviteSms;
use App\Livewire\CustomerCare\ManageCareRequest;
use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\Language;
use App\Models\Skill;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\CustomerCare\CareRequestSmsInvitation;
use App\Services\CustomerCare\ManagedCareService;
use App\Services\Messaging\LeadSmsService;
use App\Services\Messaging\TwilioSmsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InviteSmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(10, 0));
        config(['marketplace.caregiver_prelaunch_mode' => false, 'services.twilio.sms_from' => '+19845550100']);
        Queue::fake();
        Notification::fake();
        Http::preventStrayRequests();
    }

    public function test_preview_uses_varying_recurring_hours_tasks_and_caregiver_pay_override(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $request->forceFill(['request_type' => 'recurring', 'recurring_starts_on' => '2026-12-14', 'recurring_ends_on' => '2027-01-31',
            'recurring_schedule' => [['day' => 1, 'start_time' => '08:00', 'end_time' => '10:00'], ['day' => 3, 'start_time' => '13:00', 'end_time' => '16:30']],
            'caregiver_pay_override_cents' => 3550, 'caregiver_pay_key' => (string) Str::uuid(), 'budget_max' => 90])->save();
        $preview = app(CareRequestSmsInvitation::class)->preview($actor, $request->id, $caregiver->id);
        foreach (['Hi Morgan', 'Durham, NC', 'Mon 8:00 AM-10:00 AM', 'Wed 1:00 PM-4:30 PM', '5.5 hours/week',
            'Dec 14, 2026', 'Jan 31, 2027', 'Tasks: Bathing', '$35.50/hour', '$195.25/week', 'Reply YES', 'or NO'] as $text) {
            $this->assertStringContainsString($text, $preview['body']);
        }
        $this->assertStringNotContainsString('Private recipient', $preview['body']);
        $this->assertStringNotContainsString('100 Test Street', $preview['body']);
        $this->assertStringNotContainsString('$90', $preview['body']);
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_legacy_recurring_schedule_and_missing_tasks_are_explicit(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $request->update(['request_type' => 'recurring', 'recurring_starts_on' => '2026-12-01', 'recurring_days' => [1, 3, 5],
            'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00']);
        $request->tasks()->detach();
        $preview = app(CareRequestSmsInvitation::class)->preview($actor, $request->id, $caregiver->id);
        $this->assertStringContainsString('Mon, Wed, Fri 8:00 AM-10:00 AM (6 hours/week)', $preview['body']);
        $this->assertStringContainsString('Dec 1, 2026 (ongoing care)', $preview['body']);
        $this->assertStringContainsString('Tasks: To be confirmed with the family', $preview['body']);
    }

    public function test_one_time_overnight_preview_has_both_dates_and_total_earnings(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $request->forceFill(['requested_start_at' => '2026-12-14 22:00', 'requested_end_at' => '2026-12-15 02:00',
            'caregiver_pay_override_cents' => 3000])->save();
        $text = app(CareRequestSmsInvitation::class)->preview($actor, $request->id, $caregiver->id)['body'];
        $this->assertStringContainsString('Mon, Dec 14, 10:00 PM - Tue, Dec 15, 2:00 AM (4 hours)', $text);
        $this->assertStringContainsString('$120.00 for this visit', $text);
        $this->assertStringNotContainsString('/week', $text);
    }

    public function test_staff_can_send_edited_text_despite_existing_shift_and_retry_does_not_duplicate(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        CareBooking::create(['care_request_id' => $request->id, 'family_user_id' => $request->family_user_id,
            'caregiver_user_id' => $caregiver->id, 'status' => 'confirmed',
            'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at, 'hourly_rate' => 28]);
        $edited = 'Hi Morgan, bathing in Durham on Dec 14, 8-10 AM. $30/hr. Reply YES or NO.';
        $this->mock(TwilioSmsClient::class)->shouldReceive('sendMessage')->once()
            ->withArgs(fn ($to, $body) => $to === $caregiver->phone && $body === $edited)
            ->andReturn(['sid' => 'SM_invite_test', 'status' => 'queued']);
        $component = $this->smsComponent($actor, $request)->call('open', $caregiver->id)->assertSee('Message preview')
            ->set('smsBody', $edited)->call('send')->assertHasNoErrors()->assertSee('SMS Queued');
        $component->call('send')->assertHasNoErrors();
        $message = SmsMessage::sole();
        $this->assertSame($edited, $message->body);
        $this->assertSame($caregiver->id, $message->caregiver_user_id);
        $this->assertDatabaseCount('care_request_invitations', 0);
        $this->assertDatabaseCount('care_request_applications', 0);
        $this->assertSame(1, DB::table('customer_care_actions')->where('action', 'caregiver_sms_invitation')->count());
        $this->smsComponent($actor, $request)->call('open', $caregiver->id)->assertSee('Previous SMS for this request');
        Notification::assertNothingSent();
    }

    public function test_timeout_survives_reopen_without_another_send_and_status_refreshes(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $this->mock(TwilioSmsClient::class)->shouldReceive('sendMessage')->once()->andThrow(new \RuntimeException('Timeout'));
        $this->smsComponent($actor, $request)->call('open', $caregiver->id)->call('send')->assertSee('Awaiting confirmation');
        $message = SmsMessage::sole();
        $reopened = $this->smsComponent($actor, $request)->call('open', $caregiver->id)
            ->assertSet('messageId', $message->id)->assertSee('Awaiting confirmation')->call('send')->assertHasNoErrors();
        $message->update(['twilio_sid' => 'SM_late', 'status' => 'delivered']);
        $reopened->call('$refresh')->assertSee('SMS Delivered');
        $this->assertDatabaseCount('sms_messages', 1);
    }

    public function test_same_recorded_request_key_recovers_the_attempt_after_response_loss(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $this->mock(TwilioSmsClient::class)->shouldReceive('sendMessage')->once()->andReturn(['sid' => 'SM_once', 'status' => 'queued']);
        $draft = app(CareRequestSmsInvitation::class)->preview($actor, $request->id, $caregiver->id);
        $key = (string) Str::uuid();
        $first = app(LeadSmsService::class)->sendForCareRequestInvitation($actor, $request->id, $caregiver->id, $draft['body'], $key, $draft['fingerprint']);
        $retry = app(LeadSmsService::class)->sendForCareRequestInvitation($actor, $request->id, $caregiver->id, $draft['body'], $key, $draft['fingerprint']);
        $this->assertSame($first->id, $retry->id);
        $this->assertSame(1, DB::table('customer_care_actions')->where('action', 'caregiver_sms_invitation')->count());
    }

    public function test_invite_sms_opens_and_sends_without_checking_stored_consent_flags_or_history(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $caregiver->update(['sms_opt_in' => false, 'sms_opt_in_phone' => '+19845550999']);
        SmsMessage::create(['caregiver_user_id' => $caregiver->id, 'direction' => 'incoming', 'status' => 'received',
            'body' => 'STOP', 'from_phone' => $caregiver->phone, 'to_phone' => '+19845550100']);
        $edited = 'Hi Morgan, care in Durham on Dec 14, 8-10 AM. Reply YES or NO.';
        $this->mock(TwilioSmsClient::class)->shouldReceive('sendMessage')->once()
            ->withArgs(fn ($to, $body) => $to === $caregiver->phone && $body === $edited)
            ->andReturn(['sid' => 'SM_cs_invite', 'status' => 'queued']);

        $this->smsComponent($actor, $request)->call('open', $caregiver->id)->assertHasNoErrors()
            ->assertSee('Message preview')->assertDontSee('does not have current SMS consent')
            ->set('smsBody', $edited)->call('send')->assertHasNoErrors()->assertSee('SMS Queued');

        $this->assertSame(1, SmsMessage::where('direction', 'outgoing')->count());
        $this->assertFalse($caregiver->fresh()->sms_opt_in);
        $this->assertSame('+19845550999', $caregiver->fresh()->sms_opt_in_phone);
    }

    public static function changedDetails(): array
    {
        return array_map(fn ($value) => [$value], ['schedule', 'pay', 'tasks', 'phone', 'suspension', 'closed']);
    }

    #[DataProvider('changedDetails')]
    public function test_send_rechecks_details_and_eligibility(string $change): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $component = $this->smsComponent($actor, $request)->call('open', $caregiver->id);
        match ($change) {
            'schedule' => $request->update(['requested_end_at' => '2026-12-14 12:00']),
            'pay' => $request->forceFill(['caregiver_pay_override_cents' => 4150])->save(),
            'tasks' => $request->tasks()->detach(),
            'phone' => $caregiver->update(['phone' => '+19845551234']),
            'suspension' => $caregiver->caregiverProfile->update(['screening_suspended_at' => now()]),
            'closed' => $request->update(['status' => 'cancelled']),
        };
        $component->call('send')->assertHasErrors('smsBody');
        $this->assertSame(0, SmsMessage::where('direction', 'outgoing')->count());
        if (in_array($change, ['schedule', 'pay', 'tasks', 'phone'])) {
            $this->mock(TwilioSmsClient::class)->shouldReceive('sendMessage')->once()->andReturn(['sid' => 'SM_fresh', 'status' => 'queued']);
            $component->call('refreshPreview')->assertHasNoErrors()->call('send')->assertHasNoErrors();
        }
    }

    public function test_empty_and_overlong_edits_cannot_send(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $component = $this->smsComponent($actor, $request)->call('open', $caregiver->id);
        $component->set('smsBody', '')->call('send')->assertHasErrors('smsBody');
        $component->set('smsBody', str_repeat('a', 1601))->call('send')->assertHasErrors('smsBody');
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_missing_phone_or_expired_recurring_request_explains_why_send_is_unavailable(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        $caregiver->update(['phone' => null]);
        $this->smsComponent($actor, $request)->call('open', $caregiver->id)->assertSee('Add a valid phone number')->assertSet('preview', []);
        $request->update(['request_type' => 'recurring', 'recurring_ends_on' => '2026-12-07']);
        $this->smsComponent($actor, $request)->call('open', $caregiver->id)->assertSee('no longer accepting caregivers');
    }

    public function test_only_authorized_staff_can_use_sms_and_permissions_are_rechecked(): void
    {
        [$actor, $request] = $this->fixture();
        foreach (['family', 'caregiver', 'sales'] as $role) {
            $this->smsComponent(User::factory()->create(['role' => $role]), $request)->assertForbidden();
        }
        $component = $this->smsComponent($actor, $request);
        $actor->update(['role' => 'family']);
        $component->call('$refresh')->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->smsComponent($admin, $request)->assertOk();
        $this->smsComponent(User::factory()->create(['role' => 'sdr']), $request)->assertOk();
        $request->update(['staff_archived_at' => now()]);
        $this->smsComponent($admin, $request)->assertForbidden();
        $request->update(['staff_archived_at' => null, 'staff_managed' => false]);
        $this->smsComponent($admin, $request)->assertForbidden();
    }

    public function test_invite_sms_button_is_visible_only_in_customer_success(): void
    {
        [$actor, $request, $caregiver] = $this->fixture();
        Livewire::actingAs($actor)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('setCaregiverView', 'search')->set('caregiverSearch', 'Morgan')->assertSee('Invite SMS')
            ->call('beginCaregiverInvitation', $caregiver->id)->call('sendCaregiverInvitation')->assertHasNoErrors()
            ->call('setCaregiverView', 'invited')->assertSee('Invite SMS');
        Livewire::actingAs($request->family)->test(\App\Livewire\Family\ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('setCaregiverView', 'search')->set('caregiverSearch', 'Morgan')->assertDontSee('Invite SMS');
    }

    private function smsComponent(User $actor, CareRequest $request)
    {
        return Livewire::actingAs($actor)->test(InviteSms::class, ['careRequestId' => $request->id]);
    }

    private function fixture(): array
    {
        $actor = User::factory()->create(['role' => 'customer_success']);
        $family = User::factory()->create(['role' => 'family']);
        $request = app(ManagedCareService::class)->save($actor, $family, [
            'request_key' => (string) Str::uuid(), 'title' => 'Bathing assistance', 'scope_of_work' => 'Private scope notes',
            'recipient_name' => 'Private recipient', 'address_line1' => '100 Test Street', 'city' => 'Durham', 'state' => 'NC', 'zip' => '27704',
            'request_type' => 'one_time', 'requested_start_at' => '2026-12-14 08:00', 'requested_end_at' => '2026-12-14 10:00', 'status' => 'open',
            'tasks' => [CareTask::firstOrCreate(['name' => 'Bathing'])->id],
        ]);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Morgan Caregiver', 'city' => 'Durham', 'state' => 'NC',
            'phone' => '+19845550123', 'sms_opt_in' => true]);
        $profile = CaregiverProfile::create(['user_id' => $caregiver->id, 'slug' => 'invite-sms-'.$caregiver->id,
            'status' => 'active', 'screening_initial_approved_at' => now(), 'bio' => 'Experienced with bathing and transfers.',
            'years_experience' => 5, 'service_area_zip' => '27704', 'service_radius_miles' => 20,
            'is_accepting_new_clients' => true, 'identity_verified_at' => now()]);
        $profile->skills()->sync([Skill::firstOrCreate(['name' => 'Personal care'])->id]);
        $profile->languages()->sync([Language::firstOrCreate(['name' => 'English'])->id]);

        return [$actor, $request, $caregiver];
    }
}
