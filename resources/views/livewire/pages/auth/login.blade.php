<?php

use App\Livewire\Forms\LoginForm;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Support\CareHourGiftClaimIntent;
use App\Support\FamilyQuickRequestDraft;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public LoginForm $form;

    public function mount(): void
    {
        if (CareHourGiftClaimIntent::active()) {
            return;
        }
        $welcome = app(\App\Services\FamilyAcquisition\LeadWelcomeService::class)->sessionMessage();
        if ($welcome) {
            $this->form->email = (string) $welcome->email;
        }
    }

    public function login(): void
    {
        $this->validate();

        $this->form->authenticate();

        Session::regenerate();

        $user = auth()->user();
        if ($user?->role === 'family'
            && ! $user->isAdministrator()
            && ! app(FamilyAccountContext::class)->membershipFor($user, false)
            && $user->familyAccountMemberships()->exists()) {
            $this->redirect(route('family.access.ended', absolute: false), navigate: true);

            return;
        }
        if ($user?->role !== 'family' || $user->isAdministrator()) {
            CareHourGiftClaimIntent::clear();
        }

        $intendedPath = (string) parse_url((string) Session::get('url.intended', ''), PHP_URL_PATH);
        if ($user?->role === 'family' && str_starts_with($intendedPath, '/family/invitations/')) {
            $this->redirectIntended(default: route('family.requests.index', absolute: false), navigate: true);

            return;
        }
        if ($user?->role === 'family' && CareHourGiftClaimIntent::active()
            && app(FamilyAccountContext::class)->membershipFor($user)) {
            $this->redirect(route('family.care-hours.claim', absolute: false), navigate: true);

            return;
        }
        if ($user && app(\App\Services\Family\FamilyOnboardingService::class)->pending($user)) {
            $this->redirect(route('family.onboarding', absolute: false), navigate: true);

            return;
        }

        if (FamilyQuickRequestDraft::has() && $user?->role === 'family') {
            session()->flash('status', 'Your quick request draft is ready. Finish review and publish it now.');
            $this->redirect(route('family.requests.create', absolute: false), navigate: true);

            return;
        }

        if ($user && app(\App\Services\FamilyAcquisition\LeadWelcomeService::class)->continueFor($user)) {
            $this->redirect(route('family.requests.create', absolute: false), navigate: true);
            return;
        }

        if ($user?->role === 'family') {
            $intendedPath = (string) parse_url((string) Session::get('url.intended', ''), PHP_URL_PATH);
            $retiredDashboardPath = (string) parse_url(route('dashboard'), PHP_URL_PATH);

            if (rtrim($intendedPath, '/') === rtrim($retiredDashboardPath, '/')) {
                Session::forget('url.intended');
            }
        }

        $default = match (true) {
            auth()->user()?->isAdministrator() => route('admin.crm.index', absolute: false),
            auth()->user()?->role === 'family' => route('family.requests.index', absolute: false),
            auth()->user()?->role === 'partner' => route('partner.dashboard', absolute: false),
            default => route('dashboard', absolute: false),
        };
        // Load the private review as its own document so the login page’s
        // analytics scripts cannot follow an administrator into the tool.
        $openReview = $user?->isAdministrator()
            && parse_url((string) Session::get('url.intended'), PHP_URL_PATH) === route('admin.aging-well.index', absolute: false);
        $this->redirectIntended(default: $default, navigate: ! $openReview);
    }
}; ?>

<div class="space-y-7">
    @php($giftClaim = \App\Support\CareHourGiftClaimIntent::active())
    <div class="space-y-2">
        <p class="mb-3 text-xs font-bold uppercase tracking-[0.18em] text-[#B95745]">{{ request()->routeIs('partner.login') ? 'Your partner account' : 'Your LoLo account' }}</p>
        <h1 class="font-semibold tracking-tight">{{ $giftClaim ? 'Sign in to claim your gift' : 'Welcome back' }}</h1>
        <p class="text-sm leading-6 text-[#68756F]">{{ $giftClaim ? 'Your gift is saved. No card needed.' : 'Sign in with the email and password you used to create your account.' }}</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    @if (! $giftClaim && \App\Support\FamilyQuickRequestDraft::has())
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
            Your quick care request is saved. Sign in and we’ll open the final review so you can publish it.
        </div>
    @endif

    <form wire:submit="login" class="space-y-5">
        <div class="grid grid-cols-1 gap-5">
            <x-input wire:model="form.email" id="email" type="email" name="email" label="Email" required autofocus autocomplete="username" />
            <x-password wire:model="form.password" id="password" name="password" label="Password" required autocomplete="current-password" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <label for="remember" class="inline-flex min-h-10 cursor-pointer items-center">
                <input wire:model="form.remember" id="remember" type="checkbox" name="remember">
                <span class="ms-2 text-sm font-medium text-[#586861]">{{ __('Remember me') }}</span>
            </label>

            @if (Route::has('password.request'))
                <a class="rounded-md text-sm underline" href="{{ route('password.request') }}" wire:navigate>
                    {{ __('Forgot your password?') }}
                </a>
            @endif
        </div>

        <div class="pt-1">
            <x-button type="submit" color="blue" class="auth-primary w-full justify-center">{{ __('Log in') }}</x-button>
        </div>
    </form>
</div>
