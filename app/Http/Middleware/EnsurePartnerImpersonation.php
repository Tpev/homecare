<?php

namespace App\Http\Middleware;

use App\Models\PartnerProfile;
use App\Services\Admin\PartnerImpersonation;
use App\Support\StaffAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsurePartnerImpersonation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->session()->has(PartnerImpersonation::SESSION_KEY)) {
            return $next($request);
        }

        $service = app(PartnerImpersonation::class);
        $state = $request->session()->get(PartnerImpersonation::SESSION_KEY);
        if (! is_array($state) || ! $service->ownsCurrentSession($request, $state)
            || ! $service->administrator($state)) {
            $service->invalidate($request, 'original administrator or session identity no longer valid');

            return redirect()->route('login');
        }

        $target = $request->user()->fresh();
        $partner = PartnerProfile::query()->whereKey($state['partner_profile_id'])
            ->where('user_id', $state['partner_user_id'])->first();
        if (! $target || $target->role !== 'partner' || $target->isAdministrator()
            || ! StaffAccess::allowsUser($target) || ! $partner) {
            // Stop the pending request before it can act using stale partner access.
            $partnerId = $service->stop($request, 'partner account access changed');

            return redirect()->route('admin.partners.index', $partnerId ? ['partner' => $partnerId] : [])
                ->with('partnerImpersonationEnded', 'The partner account changed. You are back in your admin account.');
        }

        $request->attributes->set('impersonated_partner', $partner);
        if (! $request->isMethodSafe()) {
            Log::info('Partner impersonation request.', $service->context($state) + [
                'method' => $request->method(), 'route' => $request->route()?->getName(),
            ]);
        }

        return $next($request);
    }
}
