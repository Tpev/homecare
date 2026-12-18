<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FundraisingAccess
{
    public function handle(Request $request, Closure $next, string $scope = 'investor'): Response
    {
        abort_unless(config('fundraising.enabled') === true, 404);

        if ($scope === 'management') {
            $user = $request->user();
            if (! $user && $request->routeIs('fundraising.manage') && ! $request->expectsJson()) {
                return redirect()->guest(route('login'));
            }
            abort_unless($user?->isAdministrator()
                && in_array((string) $user->getKey(), config('fundraising.founder_ids'), true), 403);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://i.ytimg.com/vi_webp/_nve3ZnFsGM/; frame-src https://www.youtube-nocookie.com/embed/_nve3ZnFsGM; connect-src 'self'; font-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

        return $response;
    }
}
