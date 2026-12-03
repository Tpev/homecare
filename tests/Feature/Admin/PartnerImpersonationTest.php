<?php

namespace Tests\Feature\Admin;

use App\Livewire\Actions\Logout;
use App\Models\PartnerProfile;
use App\Models\User;
use App\Services\Admin\PartnerImpersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PartnerImpersonationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
    }

    public function test_only_an_active_administrator_can_start_impersonation(): void
    {
        $partner = $this->partner();
        $this->post($this->startUrl($partner))->assertRedirect(route('login'));
        $family = User::factory()->create(['role' => 'family']);
        $this->actingAs($family)->post($this->startUrl($partner))->assertForbidden();
        $this->assertAuthenticatedAs($family);
        $this->assertFalse(session()->has(PartnerImpersonation::SESSION_KEY));

        $admin = User::factory()->create(['role' => 'offboarded', 'access_revoked_at' => now(), 'content_role' => null]);
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_start_switches_identity_clears_admin_state_and_shows_return_banner(): void
    {
        $admin = $this->admin();
        $partner = $this->partner(['status' => 'paused']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time(), 'private_admin_state' => 'not for partner']);
        $before = session()->getId();
        $this->post($this->startUrl($partner))
            ->assertRedirect(route('partner.dashboard'))
            ->assertCookieExpired(Auth::guard('web')->getRecallerName())
            ->assertSessionHas(PartnerImpersonation::SESSION_KEY.'.admin_id', $admin->id)
            ->assertSessionHas(PartnerImpersonation::SESSION_KEY.'.partner_user_id', $partner->user_id)
            ->assertSessionMissing('private_admin_state')
            ->assertSessionMissing('auth.password_confirmed_at');
        $this->assertNotSame($before, session()->getId());
        $this->assertAuthenticatedAs($partner->user);
        $this->get(route('partner.dashboard'))->assertOk()
            ->assertSee('Signed in as '.$partner->business_name)
            ->assertSee('Actions apply to this partner account.')
            ->assertSee('Return to admin')
            ->assertSee(route('partner.impersonation.leave'), false);
        $this->get(route('admin.partners.index'))->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_return_restores_only_original_admin_and_discards_partner_session_state(): void
    {
        $admin = $this->admin();
        $anotherAdmin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        $before = session()->getId();
        session()->put('private_partner_state', 'not for admin');
        session()->put('auth.password_confirmed_at', time());

        $this->post(route('partner.impersonation.leave'), [
            'admin_id' => $anotherAdmin->id, 'return_to' => 'https://example.test/unsafe',
        ])->assertRedirect(route('admin.partners.index', ['partner' => $partner->id]))
            ->assertSessionMissing(PartnerImpersonation::SESSION_KEY)
            ->assertSessionMissing('private_partner_state')
            ->assertSessionMissing('auth.password_confirmed_at')
            ->assertCookieExpired(Auth::guard('web')->getRecallerName());
        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($before, session()->getId());
        $this->get(route('admin.partners.index'))->assertOk()->assertDontSee('Actions apply to this partner account.');
    }

    public function test_impersonation_actions_are_post_only_and_return_requires_a_real_session(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->get($this->startUrl($partner))->assertStatus(405);
        $this->get(route('partner.impersonation.leave'))->assertStatus(405);
        $this->actingAs($partner->user)->post(route('partner.impersonation.leave'), ['admin_id' => $admin->id])->assertForbidden();
        $this->assertAuthenticatedAs($partner->user);
    }

    #[DataProvider('invalidTargets')]
    public function test_target_must_be_an_active_non_admin_partner(string $case): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        if ($case === 'family' || $case === 'admin') {
            $partner->user->update(['role' => $case]);
        } elseif ($case === 'revoked') {
            $partner->user->forceFill(['access_revoked_at' => now(), 'role' => 'offboarded', 'content_role' => null])->save();
        } elseif ($case === 'blocked') {
            $this->block($partner->user);
        } else {
            $partner->update(['user_id' => $admin->id]);
        }
        $this->actingAs($admin)->post($this->startUrl($partner))->assertForbidden();
        $this->assertAuthenticatedAs($admin);
        $this->assertFalse(session()->has(PartnerImpersonation::SESSION_KEY));
    }

    public static function invalidTargets(): array
    {
        return array_map(fn ($case) => [$case], ['family', 'admin', 'revoked', 'blocked', 'self']);
    }

    public function test_nested_impersonation_is_denied_without_losing_original_admin(): void
    {
        $admin = $this->admin();
        $first = $this->partner();
        $second = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($first))->assertRedirect();
        $this->post($this->startUrl($second))->assertForbidden();
        $this->assertAuthenticatedAs($first->user);
        $this->assertSame($admin->id, session(PartnerImpersonation::SESSION_KEY.'.admin_id'));
        $this->post(route('partner.impersonation.leave'))->assertRedirect();
        $this->assertAuthenticatedAs($admin);
    }

    #[DataProvider('invalidAdministrators')]
    public function test_original_admin_must_remain_authorized_on_every_request(string $case): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        if ($case === 'revoked') {
            $admin->forceFill(['access_revoked_at' => now(), 'role' => 'offboarded', 'content_role' => null])->save();
        } elseif ($case === 'demoted') {
            $admin->update(['role' => 'family']);
        } elseif ($case === 'blocked') {
            $this->block($admin);
        } else {
            $admin->update(['password' => Hash::make('A different administrator password')]);
        }

        $this->post(route('partner.impersonation.leave'))->assertRedirect(route('login'))
            ->assertSessionMissing(PartnerImpersonation::SESSION_KEY);
        $this->assertGuest();
        $this->post(route('partner.impersonation.leave'), ['admin_id' => $admin->id])->assertRedirect(route('login'));
    }

    public static function invalidAdministrators(): array
    {
        return array_map(fn ($case) => [$case], ['revoked', 'demoted', 'blocked', 'password_changed']);
    }

    public function test_partner_access_change_returns_valid_admin_before_pending_action_runs(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        $partner->user->forceFill(['access_revoked_at' => now(), 'role' => 'offboarded', 'content_role' => null])->save();

        $this->post(route('partner.billing.subscribe'), ['plan' => 'annual'])
            ->assertRedirect(route('admin.partners.index', ['partner' => $partner->id]))
            ->assertSessionMissing(PartnerImpersonation::SESSION_KEY);
        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseCount('partner_subscriptions', 0);
    }

    public function test_partner_losing_role_can_still_return_to_admin(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        $partner->user->update(['role' => 'family']);
        $this->post(route('partner.impersonation.leave'))->assertRedirect(route('admin.partners.index', ['partner' => $partner->id]));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_session_identity_mismatch_never_restores_a_stale_administrator(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        $other = User::factory()->create(['role' => 'partner']);
        $this->actingAs($other)->post(route('partner.impersonation.leave'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertFalse(session()->has(PartnerImpersonation::SESSION_KEY));
    }

    public function test_malformed_or_forged_session_state_cannot_restore_an_admin(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($partner->user)->withSession([PartnerImpersonation::SESSION_KEY => [
            'admin_id' => $admin->id, 'partner_user_id' => $partner->user_id,
            'partner_profile_id' => $partner->id, 'admin_password_fingerprint' => 'incorrect',
        ]])->post(route('partner.impersonation.leave'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertFalse(session()->has(PartnerImpersonation::SESSION_KEY));
    }

    public function test_logout_discards_return_identity_and_normal_partner_login_has_no_banner(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $partnerRememberToken = $partner->user->getRememberToken();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        app(Logout::class)();
        $this->assertGuest();
        $this->assertSame($partnerRememberToken, $partner->user->fresh()->getRememberToken());
        $this->assertFalse(session()->has(PartnerImpersonation::SESSION_KEY));
        $this->actingAs($partner->user)->get(route('partner.dashboard'))->assertOk()
            ->assertDontSee('Actions apply to this partner account.')
            ->assertDontSee('Return to admin');
        $this->post(route('partner.impersonation.leave'), ['admin_id' => $admin->id])->assertForbidden();
    }

    public function test_revoked_original_admin_is_rechecked_before_livewire_updates(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $this->actingAs($admin)->post($this->startUrl($partner))->assertRedirect();
        $this->block($admin);
        $this->post(\Livewire\Livewire::getUpdateUri(), ['components' => []], ['X-Livewire' => ''])
            ->assertRedirect(route('login'))->assertSessionMissing(PartnerImpersonation::SESSION_KEY);
        $this->assertGuest();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function partner(array $overrides = []): PartnerProfile
    {
        $user = User::factory()->create(['role' => 'partner']);

        return PartnerProfile::create(array_replace([
            'user_id' => $user->id, 'business_name' => 'Partner Preview '.$user->id,
            'contact_name' => $user->name, 'contact_email' => $user->email, 'contact_phone' => '9195550101',
            'categories' => ['meal_delivery'], 'coverage_states' => ['NC'], 'coverage_type' => 'entire_states',
            'status' => 'approved', 'submitted_at' => now(), 'terms_accepted_at' => now(),
        ], $overrides));
    }

    private function startUrl(PartnerProfile $partner): string
    {
        return route('admin.partners.impersonate', $partner);
    }

    private function block(User $user): void
    {
        DB::table('staff_access_blocks')->insert([
            'kind' => 'email', 'value' => strtolower($user->email), 'reason' => 'Impersonation access test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
