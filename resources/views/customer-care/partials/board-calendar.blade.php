@php
    ['date' => $date, 'first' => $first, 'last' => $last, 'days' => $days, 'times' => $times, 'agenda' => $agenda] = $calendar;
    $agenda->appends($state)->fragment('agenda');
@endphp
<div class="cc-calendar">
    <section>
        <div class="cc-month">
            <h2>{{ $first->format('F Y') }}</h2>
            <div class="cc-actions">
                <a class="cc-button cc-square" aria-label="Previous month" href="{{ $boardUrl(['date' => $date->subMonthNoOverflow()->toDateString()]) }}"><x-shared-care-icon name="left" /></a>
                <a class="cc-button" href="{{ $boardUrl(['date' => today()->toDateString()]) }}">Today</a>
                <a class="cc-button cc-square" aria-label="Next month" href="{{ $boardUrl(['date' => $date->addMonthNoOverflow()->toDateString()]) }}"><x-shared-care-icon name="right" /></a>
            </div>
        </div>
        <div class="cc-grid">
            @foreach(\App\Support\WeeklySchedule::DAY_LABELS as $weekday)
                <span class="cc-weekday">{{ $weekday }}</span>
            @endforeach
            @for($day = $first->subDays($first->dayOfWeek); $day <= $last->addDays(6 - $last->dayOfWeek); $day = $day->addDay())
                @if($day->month !== $first->month)
                    <span class="cc-outside">{{ $day->day }}</span>
                @else
                    @php $count = $days[$day->day]; @endphp
                    <a href="{{ $boardUrl(['date' => $day->toDateString()]) }}#agenda"
                       aria-label="{{ $day->format('l, F j') }}, {{ $count }} {{ Str::plural('request', $count) }}"
                       @if($date->isSameDay($day)) aria-current="date" @endif
                       @class(['cc-day', 'cc-today' => $day->isToday(), 'cc-busy' => $count])>
                        <span>{{ $day->day }}</span>
                        @if($count)<strong>{{ $count }} <span>{{ Str::plural('request', $count) }}</span></strong>@endif
                    </a>
                @endif
            @endfor
        </div>
        <p class="cc-calendar-note"><x-shared-care-icon name="clock" /> Requested start times in {{ config('app.timezone') }}. Weekly requests appear on each requested day.</p>
    </section>
    <section class="cc-agenda" id="agenda">
        <h2>{{ $date->format('l, F j') }}</h2>
        <p>{{ $agenda->total() }} {{ Str::plural('request', $agenda->total()) }} for this day</p>
        @forelse($agenda as $item)
            @php [$start, $end] = $times[$item->id]; @endphp
            <a class="cc-event" href="{{ $positionUrl($item) }}">
                <div>
                    <span>{{ $start->format('g:i A') }}{{ $end ? ' – '.$end->format($start->isSameDay($end) ? 'g:i A' : 'M j, g:i A') : '' }}</span>
                    @include('customer-care.partials.board-status')
                </div>
                <strong>{{ $item->title }}</strong>
                <small>{{ $item->family?->name }} · {{ $item->city }} · {{ $item->applications_count }} {{ Str::plural('applicant', $item->applications_count) }}</small>
                @if($item->isRecurring())<small><x-shared-care-icon name="repeat" /> Recurring</small>@endif
            </a>
        @empty
            <div class="cc-empty">
                <x-shared-care-icon name="calendar" />
                <h3>{{ array_sum($days) ? 'No requests on this day' : 'No requests this month' }}</h3>
                @if(array_sum($days))
                    <p>Select a date with requests.</p>
                @elseif($filters)
                    <a href="{{ $clearUrl }}">Clear search and filters</a>
                @else
                    <a href="{{ $boardUrl(['layout' => 'list']) }}">See positions in the list</a>
                @endif
            </div>
        @endforelse
        {{ $agenda->links('pagination::simple-tailwind') }}
    </section>
</div>
