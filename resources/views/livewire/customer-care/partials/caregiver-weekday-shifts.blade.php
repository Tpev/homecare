@php($weekdayShifts = $caregiverWeekdayShifts[$caregiverId] ?? null)
@if ($weekdayShifts)
    <details class="hc-weekday-shifts" data-testid="caregiver-weekday-shifts" data-caregiver-id="{{ $caregiverId }}">
        <summary>
            <span class="hc-weekday-shifts-label">Requested days</span>
            <span class="hc-weekday-shifts-days">
                @foreach ($weekdayShifts['days'] as $day)
                    <span class="hc-weekday-shift {{ $day['busy'] ? 'hc-weekday-shift--busy' : '' }}" data-weekday="{{ $day['day'] }}" data-busy="{{ $day['busy'] ? 'true' : 'false' }}">
                        @if ($day['busy'])<span aria-hidden="true">!</span>@endif
                        {{ $day['label'] }}<span class="sr-only">: {{ $day['busy'] ? 'Existing shift' : 'No existing shift found' }}</span>
                    </span>
                @endforeach
            </span>
            <span class="hc-weekday-shifts-caption">{{ $weekdayShifts['busy_count'] ? 'Existing shifts on '.$weekdayShifts['busy_count'].' of '.count($weekdayShifts['days']).' requested days' : 'No existing shifts found' }} <span aria-hidden="true">· Details ▾</span></span>
        </summary>
        <div class="hc-weekday-shifts-detail">
            <p>Red means a shift on a requested day, even at different hours. You can still invite or shortlist.</p>
            @if ($weekdayShifts['busy_count'])
                <ul>
                    @foreach ($weekdayShifts['days'] as $day)
                        @if ($day['detail'])
                            <li>
                                <strong>{{ $day['detail']['date'] }}</strong> · {{ $day['detail']['kind'] }}<br>
                                {{ $day['detail']['hours'] }} · <span data-testid="occupied-shift-customer">Customer: <strong>{{ $day['detail']['customer_name'] }}</strong></span>
                            </li>
                        @endif
                    @endforeach
                </ul>
                <p>Showing the next existing shift for each flagged weekday within this request’s dates.</p>
            @endif
            <p>Includes recurring commitments before visits are generated. No existing shift does not confirm availability.</p>
        </div>
    </details>
@endif
