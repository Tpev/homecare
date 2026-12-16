<x-app-layout>
    <x-slot:title>Past visits · Silent cleanup</x-slot:title>
    <div class="hc-page space-y-5 py-6">
        <nav class="flex flex-wrap gap-5">
            <a class="hc-care-text-link" href="{{ route('customer-care.index') }}">← Positions</a>
            <a class="hc-care-text-link" href="{{ route('customer-care.index', ['view' => 'archived']) }}">Archived requests</a>
        </nav>
        @include('customer-care.partials.status')
        <header class="space-y-2">
            <p class="hc-care-eyebrow">Admin &amp; Customer Success · Silent cleanup</p>
            <h1 class="text-2xl font-semibold">Past visits still scheduled</h1>
            <p class="hc-care-subtitle">Select only visits you verified did not happen. A missing check-in alone cannot confirm that. No one will be notified.</p>
            <p class="hc-care-meta">This changes individual visits only. To archive a whole request, open the original request and choose Archive &amp; cleanup.</p>
        </header>
        <form method="GET" action="{{ route('customer-care.cleanup') }}" class="hc-surface flex flex-wrap items-end gap-3 p-4">
            <label class="w-full text-sm font-semibold sm:flex-1">Family, caregiver or ID
                <input type="search" class="mt-1 block w-full rounded-lg border-gray-300 text-sm" name="search" value="{{ $search }}" placeholder="Name, visit, request or plan number" maxlength="100">
            </label>
            <label class="text-sm font-semibold">Ended before
                <input type="date" class="mt-1 block w-full rounded-lg border-gray-300 text-sm" name="before" max="{{ today()->toDateString() }}" value="{{ $before }}">
            </label>
            <button type="submit" class="hc-secondary-button">Filter</button>
            <a href="{{ route('customer-care.cleanup') }}" class="hc-care-text-link px-2 py-3">Reset</a>
        </form>
        <form method="POST" action="{{ route('customer-care.cleanup.preview') }}" class="space-y-4"
              x-data="{ selected: [], readyOnly: false, ids: @js(collect($review->visits)->where('action','Cancel')->keys()->map(fn($id) => (string) $id)->values()->all()) }">
            @csrf
            <section class="hc-surface sticky top-0 z-10 flex flex-wrap items-center justify-between gap-3 bg-white p-4">
                <div>
                    <h2 class="font-semibold">{{ $bookings->total() }} matching {{ Str::plural('visit', $bookings->total()) }}</h2>
                    <p class="hc-care-meta">{{ $review->visitCount() }} selectable · {{ count($review->blocked) }} protected on this page</p>
                </div>
                <label class="text-sm"><input type="checkbox" class="rounded" x-model="readyOnly"> Hide protected</label>
                @if($review->visitCount())
                    <button class="hc-care-text-link" type="button" @click="selected = selected.length === ids.length ? [] : [...ids]"
                            x-text="selected.length === ids.length ? 'Clear selection' : 'Select eligible on page'">Select eligible on page</button>
                    <button class="hc-primary-button disabled:opacity-50" type="submit" :disabled="!selected.length">
                        Preview selection (<span x-text="selected.length">0</span>)
                    </button>
                @endif
            </section>
            @include('customer-care.cleanup.visits', ['selecting' => true])
            {{ $bookings->links() }}
        </form>
    </div>
</x-app-layout>
