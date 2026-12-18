<?php

namespace App\Http\Controllers\Fundraising;

use App\Http\Controllers\Controller;
use App\Mail\Fundraising\InvestorAccessCode;
use App\Services\Fundraising\FundraisingMailer;
use App\Services\Fundraising\FundraisingStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

final class InvestorAccessController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly FundraisingStore $store) {}

    public function send(Request $request, string $roundId): RedirectResponse
    {
        $status = $this->store->roundStatus($roundId);
        abort_if($status === 'draft', 404);
        $room = to_route('investors.room', ['roundId' => $roundId]);
        $validator = Validator::make($request->only(['name', 'email']), [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
        ]);
        if ($validator->fails()) {
            return $room->withErrors($validator);
        }

        $data = $validator->validated();
        $email = Str::lower(trim($data['email']));
        $recipient = 'investors:mail:'.hash_hmac('sha256', $email, config('app.key'));
        if (RateLimiter::hit($recipient, 900) > 3) {
            return $room->withErrors(['email' => 'Please wait before requesting another code.']);
        }

        $code = (string) random_int(100000, 999999);
        try {
            FundraisingMailer::send($email, new InvestorAccessCode($code));
        } catch (Throwable) {
            return $room->withErrors(['email' => 'We couldn’t send your code. Please try again later.']);
        }

        $request->session()->put("fundraising.challenges.{$roundId}", [
            'id' => Str::random(40),
            'hash' => Hash::make($code),
            'expires' => now()->addMinutes(InvestorAccessCode::MINUTES)->getTimestamp(),
            'email' => $email,
            'name' => $status === 'open' ? ($data['name'] ?? null) : null,
        ]);

        return $room;
    }

    public function verify(Request $request, string $roundId): RedirectResponse
    {
        abort_if($this->store->roundStatus($roundId) === 'draft', 404);
        $room = to_route('investors.room', ['roundId' => $roundId]);
        $session = $request->session();
        $key = "fundraising.challenges.{$roundId}";
        $challenge = $session->get($key);
        $expired = ['code' => 'Please request a new verification code.'];
        if (! $challenge || $challenge['expires'] <= now()->getTimestamp()) {
            $session->forget($key);

            return $room->withErrors($expired);
        }

        // Enforce the limit and single use even for concurrent posts with the same session.
        $attemptKey = 'investors:verify:'.$challenge['id'];
        $lifetime = InvestorAccessCode::MINUTES * 60;
        $attempts = RateLimiter::hit($attemptKey, $lifetime);
        $code = $request->input('code');
        if ($attempts > self::MAX_ATTEMPTS || ! is_string($code)
            || ! preg_match('/^[0-9]{6}$/D', $code) || ! Hash::check($code, $challenge['hash'])) {
            if ($attempts >= self::MAX_ATTEMPTS) {
                $session->forget($key);

                return $room->withErrors($expired);
            }

            return $room->withErrors(['code' => 'That code didn’t match. Check the latest email and try again.']);
        }

        $session->forget($key);
        if (! Cache::add($attemptKey.':used', true, $lifetime)) {
            return $room->withErrors($expired);
        }

        $id = $this->store->identify($roundId, $challenge['email'], $challenge['name']);
        if ($id === null) {
            return $room->withErrors(['email' => 'We couldn’t find an access request for that email and round.']);
        }

        $session->regenerate(true);
        $session->put("fundraising.investors.{$roundId}", $id);

        return $room;
    }

    public function logout(Request $request, string $roundId): RedirectResponse
    {
        $request->session()->forget(["fundraising.investors.{$roundId}", "fundraising.challenges.{$roundId}"]);
        $request->session()->regenerate(true);

        return to_route('investors.room', ['roundId' => $roundId]);
    }
}
