<?php

namespace App\Http\Controllers;

use App\Exceptions\Payments\PaymentException;
use App\Services\Payments\PaymentRecoveryService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublicPaymentRecoveryController extends Controller
{
    public function show(string $token, PaymentRecoveryService $service): Response
    {
        $link = $service->find($token);
        $state = $link ? $service->state($link) : 'unavailable';

        return $this->privateResponse(response()->view('public.payment-recovery', [
            'link' => $state === 'unavailable' ? null : $link, 'state' => $state,
            'startUrl' => route('public.payment-recovery.start', $token),
            'syncUrl' => route('public.payment-recovery.sync', $token),
            'returnUrl' => route('public.payment-recovery.show', $token).'?return=1',
        ], $state === 'unavailable' ? 410 : 200));
    }

    public function start(Request $request, string $token, PaymentRecoveryService $service): Response
    {
        $request->validate(['consent' => 'accepted', 'save_default' => 'accepted', 'new_card' => 'sometimes|boolean']);

        return $this->action($token, $service, 'start', $request->boolean('new_card'));
    }

    public function sync(string $token, PaymentRecoveryService $service): Response
    {
        return $this->action($token, $service, 'sync');
    }

    private function action(string $token, PaymentRecoveryService $service, string $method, bool $newCard = false): Response
    {
        $link = $service->find($token);
        if (! $link || $service->state($link) === 'unavailable') {
            return $this->privateResponse(response()->json(['message' => 'This link is no longer available. Please ask your LoLo contact for a new link.'], 410));
        }
        try {
            return $this->privateResponse(response()->json($method === 'start' ? $service->start($link, $newCard) : $service->sync($link)));
        } catch (PaymentException $e) {
            return $this->privateResponse(response()->json(['message' => $e->userMessage], 422));
        }
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline' https://js.stripe.com; style-src 'self' 'unsafe-inline'; frame-src https://*.stripe.com https://*.link.com; connect-src 'self' https://*.stripe.com https://*.link.com; img-src 'self' data: https://*.stripe.com; base-uri 'none'; frame-ancestors 'none'; form-action 'self' https://*.stripe.com");

        return $response;
    }
}
