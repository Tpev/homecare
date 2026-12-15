@if($requests->isNotEmpty())
    <table @class(['cc-table', 'cc-table-pay' => $hourlyOffers !== null])>
        <thead>
            <tr>
                <th scope="col">Request</th>
                <th scope="col">Family</th>
                <th scope="col">Schedule</th>
                @if($hourlyOffers !== null)
                    <th scope="col" title="Gross hourly pay before processing fees">Caregiver pay</th>
                @endif
                <th scope="col">Applicants</th>
                <th scope="col">Status</th>
                <th scope="col"><span class="sr-only">Open request</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach($requests as $item)
                @php
                    $familyName = $item->family?->name ?? 'Unknown family';
                    $initials = Str::of($familyName)->squish()->explode(' ')->take(2)->map(fn ($part) => Str::upper(mb_substr($part, 0, 1)))->join('');
                    $schedule = $schedules[$item->id]['primary'];
                    $recurring = $item->isRecurring();
                    $start = $schedule['start_at'] ?? null;
                    $end = $schedule['end_at'] ?? null;
                    $near = $start && (!$end || $start->isSameDay($end)) && ($start->isToday() || $start->isTomorrow());
                    $dates = $near ? ($start->isToday() ? 'Today' : 'Tomorrow').$start->format(', M j') : $schedule['date'];
                    $times = $schedule['time'];
                    if ($start && (!$end || $start->offset === $end->offset)) {
                        $times .= ' '.$start->format('T');
                    }
                    if ($recurring && $schedule['rows'] && count(array_unique(array_column($schedule['rows'], 'time'))) === 1) {
                        $times = $schedule['rows'][0]['time'];
                    }
                @endphp
                <tr>
                    <th scope="row" class="cc-request">
                        <a class="cc-link" href="{{ $positionUrl($item) }}">{{ $item->title }}</a>
                        <small>
                            #{{ $item->id }} <span>·</span>
                            <b @class(['cc-recurring' => $recurring])>{{ $recurring ? 'Recurring' : 'One-time' }}</b>
                            <span>·</span> {{ $item->staff_managed ? 'Team-managed' : 'Family-managed' }}
                        </small>
                        @if($item->isCareAssistance())<x-care-assistance-badge active />@endif
                    </th>
                    <td class="cc-family">
                        <div>
                            <span class="cc-initials cc-avatar-{{ $item->family_user_id % 5 }}" aria-hidden="true">{{ $initials }}</span>
                            <div>
                                @if($item->family)
                                    <a class="cc-family-link" href="{{ route('customer-care.customer', $item->family_user_id) }}">{{ $familyName }}</a>
                                @else
                                    {{ $familyName }}
                                @endif
                                <small>{{ implode(', ', array_filter([$item->city, $item->state])) }}</small>
                            </div>
                        </div>
                    </td>
                    <td class="cc-schedule">
                        <div>
                            <x-shared-care-icon :name="$recurring ? 'repeat' : 'calendar'" />
                            <div>
                                <span class="sr-only">{{ $schedule['label'] }}</span>
                                <span @class(['cc-soon' => $near && $item->bucket === 'open'])>{{ $dates }}</span>
                                <small>{{ $times }}</small>
                                @if($recurring)
                                    <small title="{{ $schedule['range'] }}">{{ $item->recurring_starts_on?->format('M j, Y') ?? 'Start not set' }} – {{ $item->recurring_ends_on?->format('M j, Y') ?? 'Ongoing' }}{{ $schedule['timezone'] !== config('app.timezone') ? ' · '.$schedule['timezone'] : '' }}</small>
                                @endif
                                @if($sort === 'soonest' && $recurring && $schedules[$item->id]['next_at'])
                                    <small>Next {{ $schedules[$item->id]['next_at']->format('D, M j · g:i A T') }}</small>
                                @endif
                            </div>
                        </div>
                    </td>
                    @if($hourlyOffers !== null)
                        <td class="cc-pay" title="{{ $recurring ? 'Starting gross rate for the series' : 'Gross hourly pay before processing fees' }}">
                            @if($hourlyOffers[$item->id] !== null)
                                <strong>${{ number_format($hourlyOffers[$item->id] / 100, 2) }}</strong><span>/hr</span>
                            @else
                                <span>Unavailable</span>
                            @endif
                            <span class="cc-pay-label">Caregiver pay</span>
                        </td>
                    @endif
                    <td class="cc-applicants">
                        <span @class(['cc-unfilled' => !$item->applications_count && $item->bucket === 'open'])>
                            <x-shared-care-icon name="people" />{{ $item->applications_count }}<span class="cc-mobile-label">{{ Str::plural('applicant', $item->applications_count) }}</span>
                        </span>
                        @if($item->shortlisted_count)<small>{{ $item->shortlisted_count }} shortlisted</small>@endif
                    </td>
                    <td class="cc-status">@include('customer-care.partials.board-status')</td>
                    <td class="cc-go"><x-shared-care-icon name="right" /></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="cc-page">
        @if($requests->hasPages())
            {{ $requests->links() }}
        @else
            <span>{{ $requests->total() }} {{ Str::plural('position', $requests->total()) }}</span>
        @endif
        <span>Times in {{ config('app.timezone') }} unless shown</span>
    </div>
@else
    <div class="cc-empty">
        <x-shared-care-icon name="search" />
        <h2>{{ $filters ? 'No matching requests' : 'No requests here' }}</h2>
        @if($requests->currentPage() > 1)
            <a href="{{ $boardUrl() }}">Go to the first page</a>
        @elseif($filters)
            <a href="{{ $clearUrl }}">Clear search and filters</a>
        @elseif($archived)
            <p>Removed requests appear here with their history.</p>
        @else
            <a href="{{ $boardUrl(['status' => 'all']) }}">View all positions</a>
        @endif
    </div>
@endif
