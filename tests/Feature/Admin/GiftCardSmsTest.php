<?php

namespace Tests\Feature\Admin;

use App\Models\Lead;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Messaging\GiftCardSmsAudience;
use App\Services\Messaging\LeadSmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

final class GiftCardSmsTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = 'Still looking for a Christmas gift? Give a LoLo Care gift card! Starting at just $31 for 1 hour of companionship, errands, housekeeping and more. Buy 10 hours and get 1 extra hour FREE! Reply GIFT for details.';

    private User $admin;

    private array $leads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $disk = Storage::fake('local');
        $disk->makeDirectory('framework');
        $this->app->useStoragePath($disk->path(''));
        Http::preventStrayRequests();
        Mail::fake();
        Sleep::fake(syncWithCarbon: true);
        $this->freezeTime();
        config()->set([
            'services.twilio.bypass' => false,
            'services.twilio.account_sid' => 'AC_fake',
            'services.twilio.auth_token' => 'fake',
            'services.twilio.sms_from' => '+19195550000',
            'services.twilio.messaging_service_sid' => null,
            'services.twilio.status_callback_url' => null,
        ]);
        $this->admin = User::factory()->create(['role' => 'admin', 'phone' => '+19195559001', 'email' => 'ops@example.test']);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    private function audience(int $count): void
    {
        $map = [];
        for ($i = 1; $i <= $count; $i++) {
            $phone = '+1919555'.(1000 + $i);
            $lead = Lead::create(['lead_type' => 'family', 'name' => 'Simulated '.$i, 'phone' => $phone, 'email' => "sim$i@example.test", 'status' => 'new', 'source' => 'manual_crm']);
            $this->leads[$i] = $lead;
            $map[$lead->id] = hash('sha256', $lead->id.'|'.$phone);
        }
        $json = json_encode($map, JSON_THROW_ON_ERROR);
        Storage::disk('local')->put(GiftCardSmsAudience::FILE, $json.PHP_EOL);
        $this->app->instance(GiftCardSmsAudience::class, new GiftCardSmsAudience(hash('sha256', $json)));
    }

    private function incoming(string $phone, string $body, ?int $lead = null, array $payload = []): void
    {
        SmsMessage::create(['lead_id' => $lead, 'direction' => 'incoming', 'status' => 'received', 'from_phone' => $phone,
            'to_phone' => '+19195550000', 'body' => $body, 'received_at' => now(), 'raw_payload' => $payload]);
    }

    private function send(int $count)
    {
        return $this->artisan('sms:gift-cards --send')
            ->expectsQuestion('Your LoLo administrator email', $this->admin->email)
            ->expectsQuestion("Type SEND $count to send this exact message", "SEND $count");
    }

    public function test_preview_cancellation_and_admin_only_test(): void
    {
        $this->audience(4);
        Http::fake(['*' => Http::response(['sid' => 'SM_test', 'status' => 'queued'])]);
        $this->artisan('sms:gift-cards')->expectsOutput(self::TEXT)->expectsOutputToContain('4 remaining after live checks')->assertSuccessful();
        $this->artisan('sms:gift-cards --send')->expectsQuestion('Your LoLo administrator email', $this->admin->email)
            ->expectsQuestion('Type SEND 4 to send this exact message', 'SEND 3')->assertFailed();
        $this->artisan('sms:gift-cards --test --send')->assertExitCode(2);
        $this->artisan('sms:gift-cards --send --no-interaction')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('sms_messages', 0);
        $this->artisan('sms:gift-cards --test')->expectsQuestion('Your LoLo administrator email', $this->admin->email)
            ->expectsQuestion('Type TEST to send only to your phone ending 9001', 'TEST')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['To'] === $this->admin->phone && $r['Body'] === self::TEXT);
    }

    public function test_missing_file_or_changed_file_and_non_admin_fail_closed(): void
    {
        $this->artisan('sms:gift-cards --send')->assertFailed();
        $this->audience(2);
        $this->admin->update(['role' => 'family']);
        $this->artisan('sms:gift-cards --send')->expectsQuestion('Your LoLo administrator email', $this->admin->email)->assertFailed();
        Storage::disk('local')->put(GiftCardSmsAudience::FILE, '{}');
        $this->artisan('sms:gift-cards --send')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_historical_stop_by_phone_or_id_dnc_changed_phone_and_prior_tinker_attempt_are_excluded(): void
    {
        $this->audience(10);
        Http::fake(['*' => Http::response(['sid' => 'SM_one', 'status' => 'queued'])]);
        $this->incoming('(919) 555-1001', " Stop! \n");
        $this->incoming($this->leads[1]->phone, 'START');
        $this->incoming('+19195557000', 'STOP', $this->leads[2]->id);
        $this->leads[3]->update(['do_not_contact_at' => now()]);
        $this->leads[4]->update(['phone' => '+19195558000']);
        $this->incoming($this->leads[5]->phone, 'out', null, ['OptOutType' => 'STOP']);
        $this->incoming($this->leads[6]->phone, 'Please do not text me');
        $this->leads[7]->update(['lead_type' => 'referral']);
        $this->incoming($this->leads[9]->phone, 'UNSUBSCRIBE');
        $prior = $this->leads[10];
        SmsMessage::create(['lead_id' => $prior->id, 'direction' => 'outgoing', 'status' => 'queued', 'from_phone' => '+19195550000',
            'to_phone' => $prior->phone, 'body' => 'Earlier copy', 'request_key' => Uuid::uuid5(Uuid::NAMESPACE_URL, "https://carelolo.com/gifts/christmas-2026/lead/$prior->id")->toString()]);
        $this->send(1)->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['To'] === $this->leads[8]->phone);
        $this->assertDatabaseHas('lead_activities', ['lead_id' => $this->leads[8]->id, 'type' => 'sms']);
        $this->incoming($this->leads[8]->phone, ' gift ');
        $this->artisan('sms:gift-cards --send')->expectsOutputToContain('GIFT replies 1')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_unknown_outcome_pauses_and_restart_never_retries_that_phone(): void
    {
        $this->audience(2);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('timeout');
            }

            return Http::response(['sid' => 'SM_second', 'status' => 'queued']);
        });
        $this->send(2)->expectsOutputToContain('Paused')->assertFailed();
        $this->assertDatabaseHas('sms_messages', ['status' => 'confirmation_pending']);
        $this->send(1)->assertSuccessful();
        $this->assertSame(2, $calls);
        $this->assertDatabaseHas('sms_messages', ['lead_id' => $this->leads[2]->id, 'status' => 'queued']);
        $this->assertDatabaseCount('sms_messages', 2);
    }

    public function test_full_schedule_rechecks_stop_and_skips_repeat_run(): void
    {
        $this->audience(222);
        $calls = [];
        $start = now()->timestamp;
        Http::fake(function ($r) use (&$calls, $start) {
            $calls[$r['To']] = now()->timestamp - $start;
            $this->assertSame(self::TEXT, $r['Body']);
            $this->assertStringContainsString('crm_message=', $r['StatusCallback']);

            return Http::response(['sid' => 'SM_'.count($calls), 'status' => 'queued']);
        });
        Sleep::whenFakingSleep(function () use (&$calls) {
            if (count($calls) === 22) {
                $this->incoming($this->leads[23]->phone, 'sToP');
            }
        });
        $this->send(222)->expectsOutputToContain('Batch 6/6')->assertSuccessful();
        $this->assertSame([0 => 22, 1200 => 39, 2400 => 40, 3600 => 40, 4800 => 40, 6000 => 40], array_count_values($calls));
        $this->assertArrayNotHasKey($this->leads[23]->phone, $calls);
        $this->artisan('sms:gift-cards --send')->expectsOutputToContain('0 remaining')->assertSuccessful();
        Http::assertSentCount(221);
    }

    public function test_service_cannot_redirect_to_a_new_phone_after_screening(): void
    {
        $this->audience(1);
        $lead = $this->leads[1];
        Lead::whereKey($lead->id)->update(['phone' => '+19195556666']);
        try {
            app(LeadSmsService::class)->send($lead, $this->admin, self::TEXT, (string) Str::uuid(), expectedPhone: $lead->phone);
            $this->fail('A changed phone should fail validation.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('send', $error->errors());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('sms_messages', 0);
    }
}
