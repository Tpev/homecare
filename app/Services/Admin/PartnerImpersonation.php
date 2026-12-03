<?php

namespace App\Services\Admin;

use App\Models\PartnerProfile;
use App\Models\User;
use App\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;

class PartnerImpersonation
{
    public const SESSION_KEY = 'partner_impersonation';

    public function start(Request $request, PartnerProfile $partner): void
    {
        $admin = $request->user()?->fresh();
        abort_unless($admin?->isAdministrator() && StaffAccess::allowsUser($admin), 403);
        abort_if($request->session()->has(self::SESSION_KEY), 403);

        $partner = $partner->fresh();
        $target = $partner?->user?->fresh();
        abort_unless($target && $target->role === 'partner' && ! $target->isAdministrator()
            && $target->id !== $admin->id && StaffAccess::allowsUser($target), 403);

        $state = [
            'admin_id' => $admin->id,
            'admin_password_fingerprint' => hash('sha256', $admin->getAuthPassword()),
            'partner_user_id' => $target->id,
            'partner_profile_id' => $partner->id,
        ];
        $this->switchUser($request, $target);
        $request->session()->put(self::SESSION_KEY, $state);
        Log::info('Partner impersonation started.', $this->context($state));
    }

    /** Re-read the original administrator; never restore an identity from request input. */
    public function administrator(array $state): ?User
    {
        if (! isset($state['admin_id'], $state['admin_password_fingerprint'])
            || ! is_int($state['admin_id']) || ! is_string($state['admin_password_fingerprint'])) {
            return null;
        }
        $admin = User::query()->find($state['admin_id']);
        if (! $admin?->isAdministrator() || ! StaffAccess::allowsUser($admin)
            || ! hash_equals($state['admin_password_fingerprint'], hash('sha256', $admin->getAuthPassword()))) {
            return null;
        }

        return $admin;
    }

    public function ownsCurrentSession(Request $request, array $state): bool
    {
        return isset($state['partner_user_id'], $state['partner_profile_id'])
            && is_int($state['partner_user_id']) && is_int($state['partner_profile_id'])
            && $request->user()?->id === $state['partner_user_id'];
    }

    public function stop(Request $request, string $reason = 'returned'): ?int
    {
        $state = $request->session()->get(self::SESSION_KEY);
        abort_unless(is_array($state) && $this->ownsCurrentSession($request, $state), 403);
        $admin = $this->administrator($state);
        abort_unless($admin, 403);

        $this->switchUser($request, $admin);
        Log::info('Partner impersonation ended.', $this->context($state) + ['reason' => $reason]);

        return PartnerProfile::query()->whereKey($state['partner_profile_id'])->exists()
            ? $state['partner_profile_id'] : null;
    }

    public function invalidate(Request $request, string $reason): void
    {
        $state = $request->session()->get(self::SESSION_KEY);
        Log::notice('Partner impersonation invalidated.', $this->context(is_array($state) ? $state : []) + ['reason' => $reason]);
        Auth::guard('web')->logoutCurrentDevice();
        Cookie::queue(Cookie::forget(Auth::guard('web')->getRecallerName()));
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public function context(array $state): array
    {
        return [
            'impersonating_admin_id' => $state['admin_id'] ?? null,
            'impersonated_user_id' => $state['partner_user_id'] ?? null,
            'impersonated_partner_id' => $state['partner_profile_id'] ?? null,
        ];
    }

    private function switchUser(Request $request, User $user): void
    {
        // Clear identity-specific state (including password confirmation) and this
        // browser's remember cookie, without signing out the partner's own devices.
        $guard = Auth::guard('web');
        $guard->logoutCurrentDevice();
        Cookie::queue(Cookie::forget($guard->getRecallerName()));
        $request->session()->invalidate();
        $guard->login($user, false);
        $request->session()->regenerateToken();
    }
}
