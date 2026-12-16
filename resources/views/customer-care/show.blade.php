<x-app-layout>
    <div class="hc-page pt-5">
        @if(auth()->user()->canUseCareRoster() && $careRequest->staff_managed && ! $careRequest->staff_archived_at)
            <a class="hc-secondary-button mb-4" href="{{ route('customer-care.roster', ['request' => $careRequest->id]) }}">Build caregiver roster</a>
        @endif
        @if($actionResult)
            <div role="status" class="rounded-2xl border border-green-200 bg-green-50 p-4 text-sm text-green-900">{{ $actionResult['status'] }}</div>
        @elseif(! $careRequest->staff_managed || in_array($tab, ['messages', 'activity', 'visits']))
            @include('customer-care.partials.status')
        @endif
        @if($actionResult['remaining_care_request_id'] ?? null)<p class="my-3 text-sm"><a class="hc-care-text-link" href="{{ route('customer-care.show', ['careRequest' => $actionResult['remaining_care_request_id'], 'tab' => 'caregivers']) }}">Find cover for the rest of today’s visit</a></p>@endif
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-[#D8E1D7] bg-[#F3F7F3] p-4">
            <div class="text-sm">
                @php
                    $board = Arr::only((array) request()->query('board'), ['status', 'view', 'layout', 'date', 'sort', 'type', 'applicants', 'managed', 'search', 'requests', 'agenda']);
                    $board = array_filter($board, 'is_string');
                    $requestUrl = fn (?string $panel = null) => route('customer-care.show', array_filter([
                        'careRequest' => $careRequest, 'panel' => $panel, 'board' => $board,
                    ]));
                @endphp
                <a class="hc-care-text-link" href="{{ route('customer-care.index', $board) }}">{{ $board ? '← Back to positions' : 'Customer Success' }}</a>
                <span class="mx-2">/</span><a class="hc-care-text-link" href="{{ route('customer-care.customer', $careRequest->family) }}">{{ $careRequest->family->name }}</a>
                <p class="mt-1 hc-care-meta">{{ $careRequest->staff_managed ? 'Managing for this family · Customer notifications off' : 'Customer-managed request' }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                @if(! $careRequest->staff_archived_at && auth()->user()->canAccessCareRequests())<livewire:customer-care.request-actions :care-request="$careRequest->id" /><livewire:customer-care.caregiver-pay :care-request="$careRequest->id" />@endif
                @if(! auth()->user()->canAccessCareRequests() && $careRequest->staff_managed && ! $careRequest->staff_archived_at && in_array($careRequest->status, ['draft', 'open']) && ! $careRequest->booking)<a class="hc-secondary-button" href="{{ route('customer-care.edit', $careRequest) }}">Edit request</a>@endif
                @if(auth()->user()->canCleanUpCare() && ! $careRequest->is_system_generated && ! $careRequest->staff_archived_at)
                    <a class="hc-secondary-button" href="{{ route('customer-care.cleanup.archive', $careRequest) }}">Archive &amp; cleanup</a>
                @endif
                @if($careRequest->staff_managed)
                <a class="hc-care-text-link" href="{{ $requestUrl('messages') }}">Messages @if($unreadMessages) ({{ $unreadMessages }})@endif</a>
                <a class="hc-care-text-link" href="{{ $requestUrl('visits') }}">{{ $careRequest->isRecurring() || $careRequest->care_plan_id ? 'Recurring care' : 'Visit tools' }}</a>
                <a class="hc-care-text-link" href="{{ $requestUrl('activity') }}">Internal notes</a>
                <a class="hc-care-text-link" href="{{ route('customer-care.customer', $careRequest->family) }}">Prepaid hours</a>
                @unless($careRequest->staff_archived_at)<button type="button" class="hc-care-text-link" x-data @click="$dispatch('open-modal', 'remove-managed-request')">Remove request (notifies caregivers)</button>@endunless
                @else
                    <a class="hc-care-text-link" href="{{ $requestUrl('visits') }}">Visits</a>
                @endif
            </div>
        </div>
        <livewire:customer-care.payment-recovery :care-request="$careRequest->id" />
        @if(! $careRequest->staff_managed)
            @if($tab === 'visits')
                <section class="my-5">@include('customer-care.partials.visits')</section>
            @else
                <section class="my-5 hc-surface p-5"><h1 class="text-2xl font-semibold">{{ $careRequest->title }}</h1><p class="mt-3 whitespace-pre-line">{{ $careRequest->scope_of_work }}</p><p class="hc-care-subtitle">{{ $careRequest->address_line1 }}, {{ $careRequest->city }}, {{ $careRequest->state }} {{ $careRequest->zip }}</p></section>
            @endif
            @if($careRequest->staff_archived_at)
                @if(auth()->user()->canCleanUpCare() && ! $careRequest->is_system_generated)
                    <form class="hc-surface mt-5 p-5" method="POST" action="{{ route('customer-care.action', $careRequest) }}">
                        @csrf<input type="hidden" name="action" value="restore">
                        <p class="hc-care-subtitle">Archived request. Restoring visibility will keep the posting closed and the customer in control.</p>
                        <button class="hc-secondary-button">Restore request</button>
                    </form>
                @endif
            @else
            <details class="mt-5"><summary class="hc-care-text-link cursor-pointer">Customer notification settings</summary>
            <section class="hc-surface p-5 sm:p-6">
                <h2 class="text-xl font-semibold">Manage this request for the customer</h2>
                <p class="hc-care-subtitle">Your team will handle care and follow-up. Taking over turns off future customer notifications for this request and its visits. Notifications already sent cannot be recalled.</p>
                <form class="mt-5 space-y-4" method="POST" action="{{ route('customer-care.action', $careRequest) }}">
                    @csrf<input type="hidden" name="action" value="take_over">
                    <label class="block text-sm font-semibold">Reason<input class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" name="reason" required minlength="5" maxlength="2000" value="{{ old('reason') }}"></label>
                    <button class="hc-primary-button">Start managing silently</button>
                </form>
            </section>
            </details>
            @endif

        @else
            @if($careRequest->staff_archived_at)
                <section class="hc-care-next mt-5"><div><h1 class="text-2xl font-semibold">{{ $careRequest->title }}</h1><p class="hc-care-subtitle">Archived request · Recorded care and outstanding payment or hours reviews are preserved. Restore to review them; restoring does not reopen the posting or restart recurring care.</p><a class="hc-care-text-link" href="{{ $requestUrl('visits') }}">View visits and outstanding reviews</a></div><form method="POST" action="{{ route('customer-care.action', $careRequest) }}">@csrf<input type="hidden" name="action" value="restore"><button class="hc-secondary-button">Restore request</button></form></section>
            @endif
            @if(in_array($tab, ['messages', 'activity', 'visits'], true))
                <section class="my-5 space-y-4" aria-label="Care team tools"><a class="hc-care-text-link" href="{{ $requestUrl() }}">← Back to request</a>@include('customer-care.partials.'.$tab)</section>
            @endif
            @include('customer-care.partials.remove-request')
        @endif
    </div>
    @if($careRequest->staff_managed && ! $careRequest->staff_archived_at)
        <livewire:customer-care.manage-care-request :care-request="$careRequest->id" />
    @endif
</x-app-layout>
