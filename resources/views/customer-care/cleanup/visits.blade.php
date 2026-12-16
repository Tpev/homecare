<section class="hc-surface overflow-hidden">
    <div class="flex flex-wrap justify-between gap-2 border-b px-4 py-3 text-sm font-semibold">
        <span>Visit details · {{ config('app.timezone') }}</span>
        <span>{{ $selecting ? 'Selections apply to this page only' : 'Payments and prepaid hours stay unchanged' }}</span>
    </div>
    @forelse($review->visits as $visit)
        @php($protected = count($visit['issues']) > 0)
        <div class="flex items-start gap-3 border-b p-4 last:border-b-0" @if($selecting && $protected) x-show="!readyOnly" @endif>
            @if($selecting)
                <input type="checkbox" class="mt-1 rounded disabled:opacity-40" name="bookings[]" id="visit-{{ $visit['id'] }}"
                       value="{{ $visit['id'] }}" x-model="selected" @disabled($protected) aria-label="Select visit #{{ $visit['id'] }}">
            @endif
            <div class="grid min-w-0 flex-1 gap-2 text-sm md:grid-cols-4">
                <div>
                    <strong>{{ $visit['family'] }} · #{{ $visit['id'] }}</strong>
                    <p class="hc-care-meta">{{ $visit['caregiver'] ?: 'No caregiver' }}</p>
                </div>
                <div>
                    <span>{{ $visit['start'] }} – {{ $visit['end'] }}</span>
                    <p class="hc-care-meta">
                        <a class="underline" target="_blank" rel="noopener" href="{{ route('customer-care.show', ['careRequest' => $visit['request'], 'panel' => 'visits', 'booking' => $visit['id']]) }}">Request #{{ $visit['request'] }} ↗</a>
                        @if($visit['plan']) · Plan #{{ $visit['plan'] }} @endif
                    </p>
                </div>
                <div>
                    <span>{{ ucfirst(str_replace('_',' ', $visit['status'])) }}</span>
                    <p class="hc-care-meta">{{ $visit['money'] }}</p>
                </div>
                @if($protected)
                    <div class="text-amber-900"><strong>Protected</strong><p>{{ implode(' · ', $visit['issues']) }}</p></div>
                @else
                    <strong class="text-emerald-800">{{ $selecting ? 'Eligible for review' : ($visit['action'] === 'Cancel' ? 'Cancel silently' : 'Keep unchanged') }}</strong>
                @endif
            </div>
        </div>
    @empty
        <p class="p-5 text-sm">{{ $selecting ? 'No past scheduled visits match these filters.' : 'No linked visits.' }}</p>
    @endforelse
</section>
