<x-app-layout>
    <x-slot:title>Preview · Silent cleanup</x-slot:title>
    <div class="hc-page space-y-5 py-6">
        @php($back = $review->root ? route('customer-care.show', $review->root) : route('customer-care.cleanup'))
        <a href="{{ $back }}" class="hc-care-text-link">← Back without changes</a>
        <header class="space-y-2">
            <p class="hc-care-eyebrow">Silent cleanup · Preview only</p>
            <h1 class="text-2xl font-semibold">{{ $review->root ? 'Archive request #'.$review->root->id.' · '.$review->root->family?->name : 'Review past visits' }}</h1>
            @if($review->root)
                <p>{{ $review->root->title }}</p>
                <p class="hc-care-subtitle">Archived requests leave the active lists. Restoring visibility will not reopen postings, invitations, schedules or visits.</p>
            @else
                <p class="hc-care-subtitle">Only selected visits will be cancelled. Parent requests, recurring plans, invitations and other dates will stay unchanged.</p>
            @endif
        </header>
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
            <strong>No notifications · No deletion · No charges or releases</strong>
            <p class="mt-1">Messages, recorded care, payments and history stay available. Status changes remain visible in the app. No SMS, email, push or inbox alerts will be sent.</p>
        </div>
        @if($review->blocked)
            <div role="alert" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <strong>Cleanup blocked. Nothing will change.</strong>
                <p>Resolve these items separately or select eligible past visits individually.</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach($review->blocked as $issue)<li>{{ $issue }}</li>@endforeach
                </ul>
                <a class="mt-3 inline-block underline" href="{{ route('customer-care.cleanup', ['search' => $review->root?->id]) }}">Review past visits</a>
            </div>
        @endif
        @if($review->root)
            <section class="hc-surface divide-y">
                <h2 class="p-4 font-semibold">Posting, schedule and outreach changes</h2>
                @foreach($review->changes as $entry)
                    @continue($entry['label'] === 'Visit')
                    <div class="grid gap-2 p-4 text-sm md:grid-cols-3">
                        <strong>{{ $entry['label'] }} #{{ $entry['id'] }}</strong>
                        <span>{{ str_replace('_', ' ', $entry['from']) }} → {{ str_replace('_', ' ', $entry['to']) }}</span>
                        <span>{{ $entry['detail'] }}</span>
                    </div>
                @endforeach
                @foreach($review->preserved as $detail)<p class="p-4 text-sm">{{ $detail }} · Keep unchanged</p>@endforeach
            </section>
        @endif
        @include('customer-care.cleanup.visits', ['selecting' => false])
        @if($token)
            <form method="POST" action="{{ route('customer-care.cleanup.apply') }}" class="hc-surface space-y-4 p-5" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <input type="hidden" name="preview" value="{{ $token }}">
                @php($quantity = $review->visitCount().' '.Str::plural('visit', $review->visitCount()))
                <h2 class="font-semibold">{{ $review->root ? 'Archive request #'.$review->root->id.' · ' : '' }}{{ $quantity }} to cancel</h2>
                <label class="block text-sm font-semibold">Internal reason and evidence
                    <textarea required name="reason" minlength="5" maxlength="1000" rows="2" class="mt-1 block w-full rounded-xl border-gray-300 text-sm font-normal" placeholder="How did you verify that this care is no longer needed or never took place?"></textarea>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" class="mt-1 rounded" name="verified" value="1" required>
                    I verified the listed changes and confirmed that every visit marked for cancellation was unused.
                </label>
                <p class="hc-care-meta">This preview expires in 15 minutes. If a record changes, you’ll need a new preview.</p>
                <div class="flex flex-wrap items-center gap-5">
                    <button class="hc-primary-button disabled:opacity-50" type="submit" :disabled="busy">{{ $review->root ? 'Archive silently' : 'Cancel '.$quantity.' silently' }}</button>
                    <a class="hc-care-text-link" href="{{ $back }}">Keep unchanged</a>
                </div>
            </form>
        @endif
    </div>
</x-app-layout>
