<?php

namespace App\Http\Controllers;

use App\Http\Middleware\MemoryIdentity;
use App\Mail\MemorySignInCode;
use App\Models\MemoryPlayer;
use App\Services\MemoryCompetition;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class MemoryAccountController extends Controller
{
    public function code(Request $request): JsonResponse
    {
        $this->guest($request);
        $email = $this->email($request);
        $inbox = hash('sha256', $email);
        if (RateLimiter::hit('memories:inbox:'.$inbox, 600) > 3) {
            return response()->json(['message' => 'Please wait ten minutes before requesting another code.'], 429);
        }

        $code = (string) random_int(100000, 999999);
        $hash = Hash::make($code);
        $session = DB::table('memory_sessions')->where('token_hash', $request->attributes->get('memoryTokenHash'));
        $issued = $session->update([
            'inbox_hash' => $inbox,
            'code_hash' => $hash,
            'code_expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);
        abort_unless($issued, 409, 'Refresh the page and try again.');

        try {
            Mail::to($email)->send(new MemorySignInCode($code));
        } catch (Throwable $exception) {
            $session->where('code_hash', $hash)->update(['code_hash' => null, 'inbox_hash' => null]);
            report($exception);

            return response()->json(['message' => 'We couldn’t send the code. Please try again later.'], 503);
        }

        if (app()->environment('local', 'playwright') && config('memories.preview_codes') === true
            && config('mail.default') === 'array') {
            return response()->json(['ok' => true, 'preview_code' => $code]);
        }

        return response()->json(['ok' => true]);
    }

    public function verify(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $email = $this->email($request);
        $code = $request->validate(['code' => ['required', 'string', 'digits:6']])['code'];
        $verified = DB::transaction(function () use ($request, $guest, $email, $code): bool {
            $query = DB::table('memory_sessions')
                ->where('token_hash', $request->attributes->get('memoryTokenHash'))
                ->where('player_id', $guest->id)
                ->where('expires_at', '>', now())
                ->where('code_expires_at', '>', now())
                ->where('attempts', '<', 5);
            $session = $query->lockForUpdate()->first();
            if (! $session || ! $session->code_hash) {
                return false;
            }

            if (! hash_equals($session->inbox_hash, hash('sha256', $email)) || ! Hash::check($code, $session->code_hash)) {
                // Return before raising a validation error so the failed attempt commits.
                $query->increment('attempts');

                return false;
            }

            $account = MemoryPlayer::where('email', $email)->lockForUpdate()->first();
            // Some MySQL collations treat accented and plain letters as equal.
            if ($account && $account->email !== $email) {
                throw ValidationException::withMessages(['email' => 'Please use the exact email address you signed up with.']);
            }

            // Consume the proof and rotate the guest credential in the same transaction.
            $query->delete();
            if ($account) {
                app(MemoryCompetition::class)->claimToday($guest, $account);
            } else {
                $guest->update(['email' => $email, 'registered_at' => now()]);
                $account = $guest;
            }
            MemoryIdentity::issue($request, $account);

            return true;
        });

        if (! $verified) {
            throw ValidationException::withMessages([
                'code' => 'This code is incorrect or expired. Check your latest email or request a new code.',
            ]);
        }

        return response()->json(['ok' => true]);
    }

    public function update(Request $request): JsonResponse
    {
        $player = $this->account($request);
        $profile = $request->validate([
            'name' => ['bail', 'required', 'string', 'max:24', "regex:/^[\p{L}\p{N}][\p{L}\p{M}\p{N} .’'-]*$/uD"],
            'avatar' => ['required', Rule::in(MemoryPlayer::AVATARS)],
            'listed' => ['required', 'boolean:strict'],
        ], [
            'name.regex' => 'Start with a letter or number. You can also use spaces, periods, hyphens and apostrophes.',
        ]);
        try {
            $player->update($profile);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'That nickname is in use. Try adding a number.']);
        }

        return response()->json(['ok' => true]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->account($request);
        MemoryIdentity::forget($request);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->account($request)->delete();
        MemoryIdentity::forget($request);

        return response()->json(['ok' => true]);
    }

    private function email(Request $request): string
    {
        $email = $request->validate(['email' => ['bail', 'required', 'string', 'max:254', 'email:rfc']])['email'];

        return Str::lower($email);
    }

    private function guest(Request $request): MemoryPlayer
    {
        $player = $request->attributes->get('memoryPlayer');
        abort_if($player->registered(), 409, 'You’re already signed in. Refresh to see your profile.');

        return $player;
    }

    private function account(Request $request): MemoryPlayer
    {
        $player = $request->attributes->get('memoryPlayer');
        abort_unless($player->registered(), 401, 'Please sign in first.');

        return $player;
    }
}
