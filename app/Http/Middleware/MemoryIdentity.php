<?php

namespace App\Http\Middleware;

use App\Models\MemoryPlayer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

class MemoryIdentity
{
    public const COOKIE = 'memories_identity';

    private const PATH = '/play-for-memories';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookie(self::COOKIE);
        $player = null;
        if (is_string($token) && strlen($token) === 64) {
            $hash = hash('sha256', $token);
            $player = MemoryPlayer::query()->join('memory_sessions', 'memory_sessions.player_id', '=', 'memory_players.id')
                ->where('token_hash', $hash)->where('expires_at', '>', now())
                ->first(['memory_players.*', 'memory_sessions.expires_at']);
            $request->attributes->set('memoryTokenHash', $hash);
            if ($player) {
                // Refresh occasionally so a regular guest never loses a year-long streak.
                if ($player->expires_at < now()->addDays(150)->toDateTimeString()) {
                    $expires = now()->addDays(180);
                    DB::table('memory_sessions')->where('token_hash', $hash)->update(['expires_at' => $expires]);
                    self::cookie($request, $token, $expires);
                }
                unset($player->expires_at);
            }
        }

        if (! $player) {
            $player = DB::transaction(function () use ($request): MemoryPlayer {
                $guest = MemoryPlayer::create();
                self::issue($request, $guest);

                return $guest;
            });
        }

        $request->attributes->set('memoryPlayer', $player);
        $response = $next($request);
        if ($cookie = $request->attributes->get('memoryCookie')) {
            $response->headers->setCookie($cookie);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        if (! $request->routeIs('play-for-memories') || ! config('memories.discoverable')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    // The web middleware encrypts the scoped cookie. Each browser has an independent,
    // revocable token and signing in never changes the main LoLo session.
    public static function issue(Request $request, MemoryPlayer $player): void
    {
        $token = Str::random(64);
        $hash = hash('sha256', $token);
        $expires = now()->addDays(180);
        DB::table('memory_sessions')->insert([
            'token_hash' => $hash,
            'player_id' => $player->id,
            'expires_at' => $expires,
        ]);
        $request->attributes->set('memoryTokenHash', $hash);
        self::cookie($request, $token, $expires);
    }

    private static function cookie(Request $request, string $token, \DateTimeInterface $expires): void
    {
        $request->attributes->set('memoryCookie', Cookie::create(
            self::COOKIE, $token, $expires, self::PATH, null, $request->isSecure(), true, false, 'lax'
        ));
    }

    public static function forget(Request $request): void
    {
        DB::table('memory_sessions')->where('token_hash', $request->attributes->get('memoryTokenHash'))->delete();
        self::cookie($request, '', now()->subDay());
    }
}
