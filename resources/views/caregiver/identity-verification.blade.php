<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <div>
                <h2 class="font-display text-2xl font-semibold text-slate-900">Identity Verification</h2>
                <p class="text-sm text-slate-600 mt-1">Verify your ID and selfie through Didit to unlock activation.</p>
            </div>
            <a href="{{ route('caregiver.setup.index') }}">
                <x-button color="slate" light sm>Back to setup</x-button>
            </a>
        </div>
    </x-slot>

    @php
        $identityStatus = $profile->identity_verification_status;
        if ($currentAttempt?->identityStatus() === 'approved' && in_array($identityStatus, ['expired', 'kyc_expired'], true)) {
            $identityStatus = 'approved';
        }
        $statusLabel = match ($identityStatus) {
            'approved' => 'Approved',
            'in_review' => 'In review',
            'in_progress' => 'In progress',
            'declined' => 'Declined',
            'abandoned' => 'Abandoned',
            'expired' => 'Verification link expired',
            'kyc_expired' => 'Verification needed',
            'error' => 'Error',
            default => 'Not started',
        };

        $statusColor = match ($identityStatus) {
            'approved' => 'green',
            'in_review' => 'yellow',
            'kyc_expired' => 'yellow',
            'in_progress' => 'blue',
            'declined', 'abandoned', 'expired', 'error' => 'red',
            default => 'slate',
        };
    @endphp

    <div class="hc-page py-8 space-y-6">
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
            <div class="flex items-center justify-between gap-3">
                <p class="text-xs uppercase tracking-[0.12em] text-slate-500">Required progress</p>
                <p class="text-sm font-semibold text-slate-900">{{ $onboarding['required_completed'] }}/{{ $onboarding['required_total'] }}</p>
            </div>
            <div class="mt-2 h-2 rounded-full bg-slate-100">
                <div class="h-2 rounded-full bg-cyan-500 transition-all duration-300" style="width: {{ $onboarding['progress_percent'] }}%"></div>
            </div>
        </div>

        @if (session('status'))
            <x-alert color="green">{{ session('status') }}</x-alert>
        @endif

        @if ($errors->has('verification'))
            <x-alert color="red">{{ $errors->first('verification') }}</x-alert>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="text-sm text-slate-500">Current verification status</p>
                    <div class="mt-1 flex items-center gap-2">
                        <x-badge :color="$statusColor" :text="$statusLabel" />
                        @if ($profile->identity_verified_at)
                            <span class="text-xs text-slate-500">Verified on {{ $profile->identity_verified_at->format('M d, Y H:i') }}</span>
                        @endif
                    </div>
                </div>

                @if ($identityStatus !== 'approved')
                    <form method="POST" action="{{ route('caregiver.verification.session') }}">
                        @csrf
                        <x-button color="blue" type="submit">
                            Start verification
                        </x-button>
                    </form>
                @endif
            </div>

            @if ($identityStatus === 'approved')
                <x-alert color="green">Your identity is verified. Identity verification does not expire. Background checks are reviewed separately.</x-alert>
            @else
                <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                    You will be redirected to Didit to scan your ID and take a selfie. Results are synced automatically in a few seconds.
                </div>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-700">
            <p class="font-semibold text-slate-900">Next step</p>
            <p class="mt-1">Once approved, continue setup and submit for review from your setup hub.</p>
            <a href="{{ route('caregiver.setup.index') }}" class="mt-2 inline-block font-semibold text-cyan-700 underline underline-offset-2">Open setup hub</a>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold text-slate-900">Recent attempts</h3>

            <div class="mt-4 space-y-3">
                @forelse ($recentAttempts as $attempt)
                    <div class="rounded-xl border border-slate-200 p-3 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-medium text-slate-900">Provider session {{ $attempt->didit_session_id }}</p>
                            <p class="text-xs text-slate-500">
                                Started {{ optional($attempt->started_at)->format('M d, Y H:i') ?? '-' }}
                                @if ($attempt->last_webhook_at)
                                    • Last update {{ $attempt->last_webhook_at->format('M d, Y H:i') }}
                                @endif
                            </p>
                        </div>
                        <x-badge
                            :text="strtoupper(str_replace('_', ' ', (string) $attempt->status))"
                            :color="$attempt->status === 'approved' ? 'green' : ($attempt->status === 'in_review' ? 'yellow' : ($attempt->status === 'in_progress' ? 'blue' : ($attempt->status === 'not_started' ? 'slate' : 'red')))"
                        />
                    </div>
                @empty
                    <p class="text-sm text-slate-600">No verification attempts yet.</p>
                @endforelse
            </div>
        </section>
    </div>
</x-app-layout>
