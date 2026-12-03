<?php

namespace App\Livewire\Actions;

use App\Services\Admin\PartnerImpersonation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

class Logout
{
    /**
     * Log the current user out of the application.
     */
    public function __invoke(): void
    {
        if (Session::has(PartnerImpersonation::SESSION_KEY)) {
            app(PartnerImpersonation::class)->invalidate(request(), 'signed out');

            return;
        }
        Auth::guard('web')->logout();

        Session::invalidate();
        Session::regenerateToken();
    }
}
