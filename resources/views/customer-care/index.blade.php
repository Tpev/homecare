<x-app-layout>
    <x-slot:title>Positions · Customer Success</x-slot:title>
    @php
        $boardUrl = fn (array $changes = []) => route('customer-care.index', array_replace($state, $changes));
        $clearUrl = $boardUrl(array_fill_keys(array_keys($filters), null));
        $filterCount = count($filters) - (int) ($search !== '');
        $archiveUrl = $boardUrl(['view' => $archived ? null : 'archived', 'status' => $archived ? 'open' : 'all']);
        $board = $state;
        if ($layout === 'list' && $requests->currentPage() > 1) {
            $board['requests'] = $requests->currentPage();
        } elseif ($layout === 'calendar' && $calendar['agenda']->currentPage() > 1) {
            $board['agenda'] = $calendar['agenda']->currentPage();
        }
        $positionUrl = fn ($item) => route('customer-care.show', ['careRequest' => $item, 'board' => $board]);
    @endphp
    <div class="hc-page cc-board" x-data>
        @include('customer-care.partials.status')
        <header class="cc-heading">
            <h1>{{ $archived ? 'Archived requests' : 'Positions' }}</h1>
            <a class="cc-archive cc-compact" href="{{ $archiveUrl }}">
                <x-shared-care-icon :name="$archived ? 'left' : 'archive'" />{{ $archived ? 'Positions' : 'Archived' }}
            </a>
            <div class="cc-actions">
                <button class="cc-button" type="button" @click="$dispatch('pick-family', { create: false })">
                    <x-shared-care-icon name="people" /> Families
                </button>
                <button class="cc-button cc-primary" type="button" @click="$dispatch('pick-family', { create: true })">
                    <x-shared-care-icon name="plus" /> New request
                </button>
                <details class="cc-popup" @click.outside="$el.open = false" @keydown.escape="$el.open = false; $el.querySelector('summary').focus()">
                    <summary class="cc-button cc-square" aria-label="More tools" title="More tools"><x-shared-care-icon name="more" /></summary>
                    <div class="cc-menu">
                        @if(auth()->user()->canCleanUpCare())
                            <a href="{{ route('customer-care.cleanup') }}">Clean up past visits</a>
                        @endif
                        @if(auth()->user()->canUseCareRoster())
                            <a href="{{ route('customer-care.roster') }}">Build caregiver roster</a>
                        @endif
                        <a href="{{ route('customer-care.caregiver-pay-guide') }}">Caregiver pay guide</a>
                        <a href="{{ route('admin.care-assistance.index') }}">Care Assistance applications</a>
                    </div>
                </details>
            </div>
        </header>

        @include('customer-care.partials.board-attention')

        <section class="cc-surface" aria-label="Positions">
            <div class="cc-navigation">
                <nav aria-label="Positions by status" class="cc-tabs">
                    @foreach($tabs as $value => $label)
                        <a href="{{ $boardUrl(['status' => $value]) }}" @if($status === $value) aria-current="page" @endif
                           @if($value === 'pending') title="Draft requests awaiting posting" @endif>
                            {{ $label }} <span>{{ number_format($counts[$value] ?? 0) }}</span>
                        </a>
                    @endforeach
                </nav>
                <a class="cc-archive" href="{{ $archiveUrl }}">
                    <x-shared-care-icon :name="$archived ? 'left' : 'archive'" />{{ $archived ? 'Back to positions' : 'Archived' }}
                </a>
            </div>

            <div @class(['cc-toolbar', 'cc-toolbar-calendar' => $layout === 'calendar'])>
                <form class="cc-search-tools" action="{{ route('customer-care.index') }}" method="GET" role="search">
                    @foreach(Arr::only($state, ['view', 'status', 'layout', 'date']) as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    <div class="cc-search">
                        <label for="customer-search" class="sr-only">Search by request, ID, family name, email or location</label>
                        <button aria-label="Search"><x-shared-care-icon name="search" /></button>
                        <input type="search" id="customer-search" name="search" value="{{ $search }}" maxlength="120"
                               placeholder="Search request, family, city or ZIP" autocomplete="off"
                               @keydown.window="if ($event.key === '/' && !$event.target.closest('input,textarea,select,[contenteditable],dialog')) { $event.preventDefault(); $el.focus() }">
                        @if($search !== '')
                            <a href="{{ $boardUrl(['search' => null]) }}" aria-label="Clear search"><x-shared-care-icon name="close" /></a>
                        @else
                            <kbd>/</kbd>
                        @endif
                    </div>
                    <details class="cc-popup cc-filters" @click.outside="$el.open = false" @keydown.escape="$el.open = false; $el.querySelector('summary').focus()">
                        <summary class="cc-button"><x-shared-care-icon name="filter" /> Filters @if($filterCount)<span>{{ $filterCount }}</span>@endif</summary>
                        <div class="cc-menu">
                            @foreach([
                                'type' => ['Care type', ['' => 'All types', 'one_time' => 'One-time', 'recurring' => 'Recurring']],
                                'applicants' => ['Applicants', ['' => 'Any number', 'none' => 'No applicants', 'some' => 'Has applicants', 'shortlisted' => 'Has shortlisted applicants']],
                                'managed' => ['Managed by', ['' => 'Anyone', 'staff' => 'Care team', 'family' => 'Family']],
                            ] as $field => [$label, $options])
                                <label>{{ $label }}
                                    <select name="{{ $field }}">
                                        @foreach($options as $value => $option)<option value="{{ $value }}" @selected($$field === $value)>{{ $option }}</option>@endforeach
                                    </select>
                                </label>
                            @endforeach
                            <div>
                                <a href="{{ $boardUrl(['type' => null, 'managed' => null, 'applicants' => null]) }}">Reset</a>
                                <button class="cc-button cc-primary">Apply filters</button>
                            </div>
                        </div>
                    </details>
                    @if($layout === 'list')
                        <label class="cc-sort">
                            <span class="sr-only">Sort positions</span><x-shared-care-icon name="sort" />
                            <select name="sort" @change="$el.form.requestSubmit()">
                                @foreach($sorts as $value => $label)
                                    <option value="{{ $value }}" @selected($sort === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    @else
                        <input type="hidden" name="sort" value="{{ $sort }}">
                    @endif
                </form>
                <nav class="cc-mode" aria-label="View positions">
                    @foreach(['list' => 'List', 'calendar' => 'Calendar'] as $mode => $label)
                        <a href="{{ $boardUrl(['layout' => $mode]) }}" @if($layout === $mode) aria-current="page" @endif>
                            <x-shared-care-icon :name="$mode" />{{ $label }}
                        </a>
                    @endforeach
                </nav>
            </div>
            @if($filterCount || $search !== '' || in_array($status, ['pending', 'expired', 'filled', 'closed']) || $archived)
                <div class="cc-applied">
                    @if($archived) <span>Removed requests and their history</span>
                    @elseif($status === 'pending') <span>Drafts waiting to be posted</span>
                    @elseif($status === 'filled') <span>Assigned positions with care still to come or in progress</span>
                    @elseif($status === 'closed') <span>Completed visits and ended recurring care</span>
                    @elseif($status === 'expired') <span>Expired requests and positions whose requested hours have ended</span> @endif
                    @foreach($filters as $field => $value)
                        <a href="{{ $boardUrl([$field => null]) }}">
                            {{ $field === 'search' ? '“'.$value.'”' : ['one_time' => 'One-time', 'recurring' => 'Recurring', 'none' => 'No applicants', 'some' => 'Has applicants', 'shortlisted' => 'Shortlisted', 'staff' => 'Team-managed', 'family' => 'Family-managed'][$value] }}
                            <x-shared-care-icon name="close" />
                        </a>
                    @endforeach
                    @if(count($filters) > 1)<a class="cc-reset" href="{{ $clearUrl }}">Clear all</a>@endif
                </div>
            @endif
            @include('customer-care.partials.board-'.$layout)
        </section>
        <livewire:customer-care.family-picker />
    </div>
</x-app-layout>
