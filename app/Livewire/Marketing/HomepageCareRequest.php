<?php

namespace App\Livewire\Marketing;

use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\User;
use App\Services\Family\HomepageCareRequestService;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Services\FamilyAccounts\FamilyAccountProvisioner;
use App\Services\FamilyAcquisition\FamilySignupAttribution;
use App\Support\FunnelTracker;
use App\Support\WeeklySchedule;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class HomepageCareRequest extends Component
{
    public const SESSION_KEY = 'family.homepage_care_request';

    #[Locked]
    public string $draftKey;

    #[Locked]
    public int $revision = 0;

    #[Locked]
    public int $step = 1;

    #[Locked]
    public int $furthestStep = 1;

    public array $form = [];

    public string $authMode = 'create';

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $password = '';

    public bool $accept_terms = false;

    public bool $sms_opt_in = false;

    public function mount(?string $initialType = null): void
    {
        abort_unless($initialType === null || in_array($initialType, ['one_time', 'recurring'], true), 422);
        $draft = session(self::SESSION_KEY);
        if (! is_array($draft) || ($draft['expires_at'] ?? 0) < now()->timestamp || isset($draft['completed_request_id'])) {
            $this->startOver();
        } else {
            $this->draftKey = $draft['key'];
            $this->revision = $draft['revision'];
            $this->step = $draft['step'];
            $this->furthestStep = $draft['furthest_step'];
            $this->form = array_replace(HomepageCareRequestService::defaults(), $draft['form']);
        }
        if ($initialType !== null) {
            $this->form['request_type'] = $initialType;
            $this->step = $this->furthestStep = 1;
            $this->storeDraft();
        }
        if (! Auth::check()) {
            app(FamilySignupAttribution::class)->capture(request());
        }
    }

    public function startOver(): void
    {
        $this->draftKey = (string) Str::uuid();
        $this->revision = 0;
        $this->step = $this->furthestStep = 1;
        $this->form = HomepageCareRequestService::defaults();
        $this->reset('password', 'accept_terms', 'sms_opt_in');
        $this->resetValidation();
        $this->storeDraft();
    }

    public function nextStep(): void
    {
        $this->assertDraft();
        if ($this->step >= 4) {
            return;
        }
        $this->form = app(HomepageCareRequestService::class)->validate($this->form, $this->step);
        if ($this->step === 3) {
            $this->form = app(HomepageCareRequestService::class)->validate($this->form);
        }
        $this->step++;
        $this->furthestStep = max($this->step, $this->furthestStep);
        $this->resetValidation();
        $this->storeDraft();
        $this->dispatch('homepage-request-step');
        FunnelTracker::track('homepage_request_step_completed', Auth::user(), metadata: ['step' => $this->step - 1]);
    }

    public function goToStep(int $step): void
    {
        $this->assertDraft();
        abort_unless($step >= 1 && $step < $this->step, 422);
        $this->step = $step;
        $this->resetValidation();
        $this->storeDraft();
        $this->dispatch('homepage-request-step');
    }

    public function setAuthMode(string $mode): void
    {
        abort_unless(in_array($mode, ['create', 'login'], true), 422);
        $this->authMode = $mode;
        $this->password = '';
        $this->resetValidation();
    }

    public function switchAccount(): void
    {
        $this->assertDraft();
        $draft = session(self::SESSION_KEY);
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();
        session()->put(self::SESSION_KEY, $draft);
        $this->reset('password');
    }

    public function submit(): void
    {
        $this->assertDraft(allowCompleted: true);
        abort_unless($this->step === 4, 422);
        $result = Cache::lock('homepage-care-request:'.$this->draftKey, 30)->block(5, function () {
            $existing = CareRequest::where('homepage_submission_key', $this->draftKey)->first();
            if ($existing) {
                abort_unless(Auth::user() && $existing->created_by_user_id === Auth::id()
                    && app(FamilyAccountContext::class)->canAccessRecord(Auth::user(), $existing), 403);

                return [$existing, false];
            }
            $this->form = app(HomepageCareRequestService::class)->validate($this->form);
            $this->validate(['authMode' => ['required', 'in:create,login']]);
            $newAccount = ! Auth::check() && $this->authMode === 'create';
            if (! Auth::check()) {
                $this->email = strtolower(trim($this->email));
                $this->phone = trim($this->phone);
                $this->validate([
                    'email' => ['required', 'email', 'max:255', ...($newAccount ? ['unique:users,email'] : [])],
                    'password' => ['required', 'string', 'max:255', ...($newAccount ? [Password::defaults()] : [])],
                    ...($newAccount ? ['name' => ['required', 'string', 'min:2', 'max:255'],
                        'phone' => ['required', 'string', 'min:7', 'max:30', 'regex:/^\+?[0-9(). -]+$/',
                            function ($attribute, $value, $fail) {
                                if (! \App\Services\Messaging\TwilioSmsClient::validPhone($value)) {
                                    $fail('Enter a valid phone number.');
                                }
                            }], 'accept_terms' => ['accepted'], 'sms_opt_in' => ['boolean']] : []),
                ], ['email.unique' => 'An account already uses this email. Choose Sign in to post your saved request.',
                    'phone.required' => 'Enter your phone number so we can coordinate your care request.',
                    'phone.regex' => 'Enter a valid phone number.',
                    'accept_terms.accepted' => 'Please agree to the terms before creating your account.']);
                $loginKey = 'homepage-login:'.hash('sha256', $this->email.'|'.request()->ip());
                $this->limit($loginKey, 5);
                RateLimiter::hit($loginKey, 60);
                if (! $newAccount && ! Auth::attempt(['email' => $this->email, 'password' => $this->password, 'role' => 'family', 'access_revoked_at' => null])) {
                    throw ValidationException::withMessages(['email' => 'We could not sign you in. Check your email and password and use a family account.']);
                }
                if (! $newAccount) {
                    session()->regenerate();
                    RateLimiter::clear($loginKey);
                }
            }
            $rateKey = 'homepage-request-publish:'.(Auth::id() ?: hash('sha256', request()->ip()));
            $this->limit($rateKey, 10);
            RateLimiter::hit($rateKey, 3600);

            return DB::transaction(function () use ($newAccount) {
                $user = Auth::user();
                if ($newAccount) {
                    $phone = trim($this->phone) ?: null;
                    $optIn = $phone && $this->sms_opt_in;
                    $user = User::create(['name' => trim($this->name), 'email' => $this->email, 'password' => $this->password,
                        'phone' => $phone, 'role' => 'family', 'sms_opt_in' => $optIn,
                        'sms_opted_in_at' => $optIn ? now() : null, 'sms_opt_in_phone' => $optIn ? $phone : null]);
                    app(FamilyAccountProvisioner::class)->provisionOwner($user, 'homepage_request');
                }
                abort_unless($user, 403);
                $request = app(HomepageCareRequestService::class)->publish($user, $this->form, $this->draftKey);

                return [$request, $newAccount];
            }, 3);
        });
        [$request, $newAccount] = $result;
        if ($newAccount) {
            $user = User::findOrFail($request->created_by_user_id);
            Auth::login($user);
            session()->regenerate();
            event(new Registered($user));
            session()->flash('google_ads_family_signup_conversion', true);
            session()->forget(FamilySignupAttribution::SESSION_KEY);
        }
        $this->password = '';
        session()->put(self::SESSION_KEY.'.completed_request_id', $request->id);
        session()->flash('status', 'Your care request is posted. You can now review and invite caregivers.');
        $this->redirect(route('family.requests.show', ['careRequest' => $request->id, 'tab' => 'invite'], false));
    }

    private function limit(string $key, int $attempts): void
    {
        if (RateLimiter::tooManyAttempts($key, $attempts)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages(['submit' => "Please try again in {$minutes} minute(s). Your request details are saved."]);
        }
    }

    private function assertDraft(bool $allowCompleted = false): void
    {
        $draft = session(self::SESSION_KEY);
        if (! is_array($draft) || ! hash_equals($draft['key'] ?? '', $this->draftKey) || ($draft['expires_at'] ?? 0) < now()->timestamp) {
            throw ValidationException::withMessages(['draft' => 'This draft has expired or was restarted. Reload the page to continue.']);
        }
        if ((! $allowCompleted || ! isset($draft['completed_request_id'])) && $draft['revision'] !== $this->revision) {
            throw ValidationException::withMessages(['draft' => 'Your draft changed in another tab. Reload this page to see the latest saved answers.']);
        }
    }

    private function storeDraft(): void
    {
        $this->form = Arr::only($this->form, array_keys(HomepageCareRequestService::defaults()));
        abort_if(strlen(json_encode($this->form)) > 16000, 422);
        $this->revision++;
        session()->put(self::SESSION_KEY, ['key' => $this->draftKey, 'revision' => $this->revision, 'step' => $this->step,
            'furthest_step' => $this->furthestStep, 'form' => $this->form, 'expires_at' => now()->addDay()->timestamp]);
    }

    public function render()
    {
        $summary = null;
        if ($this->step === 4) {
            try {
                $service = app(HomepageCareRequestService::class);
                $form = $service->validate($this->form);
                $schedule = $service->schedule($form);
                $summary = $form['request_type'] === 'recurring'
                    ? ['when' => WeeklySchedule::label($schedule['recurring_schedule']), 'date' => \Carbon\Carbon::parse($schedule['recurring_starts_on'])->format('M j, Y'),
                        'end' => $form['end_date'] ? \Carbon\Carbon::parse($form['end_date'])->format('M j, Y') : null]
                    : ['when' => $schedule['requested_start_at']->format('g:i A').' – '.$schedule['requested_end_at']->format($schedule['requested_start_at']->isSameDay($schedule['requested_end_at']) ? 'g:i A' : 'M j, g:i A'),
                        'date' => $schedule['requested_start_at']->format('D, M j, Y'), 'end' => null];
            } catch (ValidationException) {
                // Validation errors are shown beside the fields after submit; never publish stale dates.
            }
        }

        return view('livewire.marketing.homepage-care-request', ['tasks' => CareTask::orderBy('id')->get(), 'summary' => $summary,
            'steps' => HomepageCareRequestService::STEPS, 'relationships' => \App\Services\Family\FamilyOnboardingService::RELATIONSHIPS]);
    }
}
