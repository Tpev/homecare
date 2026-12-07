<?php

namespace Tests\Feature\Screening;

use App\Models\CaregiverIdentityVerification;
use App\Models\CaregiverProfile;
use App\Models\CaregiverScreeningCase;
use App\Models\ScreeningAuditEvent;
use App\Models\User;
use App\Services\Screening\DiditVerifiedIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IdentitySessionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public static function attemptOrders(): array
    {
        return ['approved before expired' => [true], 'approved after expired' => [false]];
    }

    /** @return array{CaregiverProfile, CaregiverIdentityVerification, CaregiverIdentityVerification} */
    private function historicalAttempts(bool $approvedFirst = true, bool $withName = true): array
    {
        $profile = CaregiverProfile::create([
            'user_id' => User::factory()->create(['role' => 'caregiver'])->id,
            'status' => 'active', 'screening_legacy_at' => now()->subMonths(2), 'screening_legacy_access' => true,
            'identity_verification_status' => 'expired', 'identity_verification_session_id' => 'unfinished-session',
            'identity_verified_at' => now()->subMonths(3),
        ]);
        $decision = $withName ? ['id_verification' => ['status' => 'Approved', 'first_name' => 'Alex', 'last_name' => 'Example']] : [];
        $approvedData = [
            'user_id' => $profile->user_id, 'didit_session_id' => 'approved-session', 'status' => 'approved',
            'approved_at' => now()->subMonths(3), 'last_webhook_at' => now()->subMonths(3),
            'webhook_payload' => ['session_id' => 'approved-session', 'status' => 'Approved', 'decision' => $decision],
            'decision_payload' => $decision,
        ];
        $expiredData = [
            'user_id' => $profile->user_id, 'didit_session_id' => 'unfinished-session', 'status' => 'expired',
            'provider_confirmed_at' => now()->subMonth(), 'provider_decision_payload' => ['status' => 'Expired'],
        ];
        if ($approvedFirst) {
            $approved = $profile->identityVerifications()->create($approvedData);
            $expired = $profile->identityVerifications()->create($expiredData);
        } else {
            $expired = $profile->identityVerifications()->create($expiredData);
            $approved = $profile->identityVerifications()->create($approvedData);
        }

        return [$profile, $approved, $expired];
    }

    #[DataProvider('attemptOrders')]
    public function test_sync_restores_a_trusted_approved_session_and_preserves_every_attempt(bool $approvedFirst): void
    {
        [$profile, $approved, $expired] = $this->historicalAttempts($approvedFirst);
        $approvedBefore = $approved->fresh()->getAttributes();
        $expiredBefore = $expired->fresh()->getAttributes();
        $verifiedAt = $profile->identity_verified_at;

        $this->artisan('screening:sync', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('expired', $profile->fresh()->identity_verification_status);
        $this->assertSame($expired->didit_session_id, $profile->fresh()->identity_verification_session_id);
        $this->assertDatabaseCount('screening_audit_events', 0);

        $this->artisan('screening:sync')->assertSuccessful();
        $profile->refresh();
        $this->assertSame('approved', $profile->identity_verification_status);
        $this->assertSame($approved->didit_session_id, $profile->identity_verification_session_id);
        $this->assertTrue($verifiedAt->equalTo($profile->identity_verified_at));
        $this->assertSame('active', $profile->status);
        $this->assertTrue($profile->screening_legacy_access);
        $this->assertNull($profile->screening_initial_approved_at);
        $this->assertNull($profile->background_check_verified_at);
        $this->assertNull($profile->screening_next_due_at);
        $this->assertSame($approvedBefore, $approved->fresh()->getAttributes());
        $this->assertSame($expiredBefore, $expired->fresh()->getAttributes());
        $this->assertSame($approved->id, app(DiditVerifiedIdentityService::class)->snapshot($profile)['verification_id']);
        $case = CaregiverScreeningCase::where('open_profile_id', $profile->id)->sole();
        $this->assertSame('queued', $case->status);
        $event = ScreeningAuditEvent::where('event_type', 'identity_session_restored')->sole();
        $this->assertSame($expired->id, $event->payload['previous_verification_id']);
        $this->assertSame($approved->id, $event->payload['verification_id']);

        $this->artisan('screening:sync')->assertSuccessful();
        $this->assertSame(1, ScreeningAuditEvent::where('event_type', 'identity_session_restored')->count());
        Http::assertNothingSent();
    }

    public function test_missing_legal_name_does_not_expire_identity_or_approve_background_screening(): void
    {
        [$profile, $approved] = $this->historicalAttempts(withName: false);

        $this->artisan('screening:sync')->assertSuccessful();

        $this->assertSame('approved', $profile->fresh()->identity_verification_status);
        $this->assertSame($approved->didit_session_id, $profile->fresh()->identity_verification_session_id);
        $this->assertNull(app(DiditVerifiedIdentityService::class)->snapshot($profile->fresh()));
        $this->assertSame('awaiting_kyc', CaregiverScreeningCase::where('open_profile_id', $profile->id)->sole()->status);
        $this->assertNull($profile->fresh()->screening_initial_approved_at);
    }

    public function test_refresh_fetches_missing_evidence_from_the_restored_approved_session(): void
    {
        [$profile, $approved, $expired] = $this->historicalAttempts(withName: false);
        config(['services.didit.api_key' => 'synthetic-key', 'services.didit.base_url' => 'https://didit.example.test']);
        Http::fake(['https://didit.example.test/v3/session/approved-session/decision/' => Http::response([
            'session_id' => 'approved-session', 'status' => 'Approved',
            'id_verification' => ['status' => 'Approved', 'first_name' => 'Alex', 'last_name' => 'Example'],
        ])]);

        $this->artisan('screening:sync', ['--refresh-identities' => true])->assertSuccessful();

        $this->assertSame($approved->didit_session_id, $profile->fresh()->identity_verification_session_id);
        $this->assertSame('Alex Example', app(DiditVerifiedIdentityService::class)->snapshot($profile->fresh())['full_name']);
        $this->assertSame('expired', $expired->fresh()->status);
        Http::assertSentCount(1);
    }

    public static function unsafeEvidence(): array
    {
        return array_map(fn ($reason) => [$reason], ['later_decline', 'current_in_progress', 'current_declined', 'missing_current', 'no_provenance', 'admin_override', 'bypass', 'no_approval_date']);
    }

    public function test_a_real_decline_of_the_restored_session_is_not_hidden_by_a_newer_expired_attempt(): void
    {
        [$profile, $approved, $expired] = $this->historicalAttempts(withName: false);
        config(['services.didit.api_key' => 'synthetic-key', 'services.didit.base_url' => 'https://didit.example.test']);
        Http::fake(['https://didit.example.test/v3/session/approved-session/decision/' => Http::response([
            'session_id' => 'approved-session', 'status' => 'Declined',
        ])]);

        app(DiditVerifiedIdentityService::class)->reconcile($profile);

        $this->assertSame($approved->didit_session_id, $profile->fresh()->identity_verification_session_id);
        $this->assertSame('declined', $profile->fresh()->identity_verification_status);
        $this->assertSame('declined', $approved->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertNull(app(DiditVerifiedIdentityService::class)->snapshot($profile->fresh()));
    }

    public function test_reconciliation_cannot_replace_an_identity_session_changed_during_the_fetch(): void
    {
        [$profile] = $this->historicalAttempts(withName: false);
        config(['services.didit.api_key' => 'synthetic-key', 'services.didit.base_url' => 'https://didit.example.test']);
        Http::fake(function () use ($profile) {
            $profile->identityVerifications()->create([
                'user_id' => $profile->user_id, 'didit_session_id' => 'new-current-session', 'status' => 'in_progress',
            ]);
            $profile->update(['identity_verification_session_id' => 'new-current-session', 'identity_verification_status' => 'in_progress']);

            return Http::response(['session_id' => 'approved-session', 'status' => 'Approved']);
        });

        app(DiditVerifiedIdentityService::class)->reconcile($profile);

        $this->assertSame('new-current-session', $profile->fresh()->identity_verification_session_id);
        $this->assertSame('in_progress', $profile->fresh()->identity_verification_status);
        $this->assertNull(app(DiditVerifiedIdentityService::class)->snapshot($profile->fresh()));
    }

    #[DataProvider('unsafeEvidence')]
    public function test_recovery_does_not_bypass_identity_evidence_or_a_later_decline(string $reason): void
    {
        [$profile, $approved, $expired] = $this->historicalAttempts();
        match ($reason) {
            'later_decline' => $profile->identityVerifications()->create([
                'user_id' => $profile->user_id, 'didit_session_id' => 'later-declined',
                'status' => 'declined', 'declined_at' => now()->subDay(),
            ]),
            'current_in_progress' => $expired->update(['status' => 'in_progress']),
            'current_declined' => $expired->update(['status' => 'declined', 'declined_at' => now()->subDay()]),
            'missing_current' => $profile->update(['identity_verification_session_id' => 'missing-session']),
            'no_provenance' => $approved->update(['last_webhook_at' => null]),
            'admin_override' => $approved->update(['webhook_payload' => ['session_id' => 'approved-session', 'status' => 'Approved', 'source' => 'admin_override']]),
            'bypass' => $approved->update(['vendor_data' => 'didit_bypass']),
            'no_approval_date' => $approved->update(['approved_at' => null]),
        };

        $this->assertFalse(app(DiditVerifiedIdentityService::class)->restoreApprovedSession($profile));
        $this->assertSame('expired', $profile->fresh()->identity_verification_status);
        $this->assertDatabaseCount('screening_audit_events', 0);
    }

    public function test_expiry_webhook_restores_prior_approval_and_delayed_expiry_cannot_replace_it(): void
    {
        [$profile, $approved, $expired] = $this->historicalAttempts();
        config(['services.didit.webhook_secret' => 'synthetic-secret']);
        $expired->update(['status' => 'not_started']);
        $profile->update(['identity_verification_status' => 'not_started']);
        foreach ([1, 2] as $timestamp) {
            $payload = ['session_id' => $expired->didit_session_id, 'status' => 'Expired', 'timestamp' => $timestamp];
            $signature = hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES), 'synthetic-secret');
            $this->postJson(route('webhooks.didit.identity'), $payload, ['X-Signature-V2' => $signature])->assertOk();
            $this->assertSame('approved', $profile->fresh()->identity_verification_status);
            $this->assertSame($approved->didit_session_id, $profile->fresh()->identity_verification_session_id);
        }
        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertSame(1, ScreeningAuditEvent::where('event_type', 'identity_session_restored')->count());
        $this->assertNull($profile->fresh()->screening_initial_approved_at);
        Http::assertNothingSent();
    }
}
