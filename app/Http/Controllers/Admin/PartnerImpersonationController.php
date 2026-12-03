<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PartnerProfile;
use App\Services\Admin\PartnerImpersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PartnerImpersonationController extends Controller
{
    public function start(Request $request, PartnerProfile $partner, PartnerImpersonation $service): RedirectResponse
    {
        $service->start($request, $partner);

        return redirect()->route('partner.dashboard');
    }

    public function stop(Request $request, PartnerImpersonation $service): RedirectResponse
    {
        $partnerId = $service->stop($request);

        return redirect()->route('admin.partners.index', $partnerId ? ['partner' => $partnerId] : [])
            ->with('partnerImpersonationEnded', 'You are back in your admin account.');
    }
}
