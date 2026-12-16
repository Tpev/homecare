<section class="plan">
    <h2>A plan for this week</h2>
    <ol class="steps">
        @foreach($report['steps'] as $step)
            <li><h3>{{ $step['title'] }}</h3><p>{{ $step['description'] }}</p></li>
        @endforeach
    </ol>
    <div class="note"><h3>When to check in again</h3>{{ $report['revisit'] }}</div>
</section>
<section class="breakdown">
    <h2>Daily life at a glance</h2>
    <p>Open an activity to see the reasoning and a practical suggestion.</p>
    @foreach(collect($report['areas'])->groupBy('section') as $section => $areas)
        @php
            $count = $areas->whereIn('level', ['support', 'priority'])->count();
            $known = $areas->where('level', '!=', 'unknown')->count();
        @endphp
        <div class="domain">
            <h3>{{ $section }}
                @if($section !== 'Support and safety')
                    <small>{{ $known ? 'Help with '.$count.' of '.$known.' rated '.Str::plural('activity', $known) : 'To review' }}</small>
                @endif
            </h3>
            @foreach($areas as $area)
                <details>
                    <summary>
                        <svg aria-hidden="true"><use href="#i-{{ $area['icon'] }}"/></svg>
                        {{ $area['name'] }}
                        <span class="status {{ $area['level'] }}">{{ $area['status'] }}</span>
                        <svg class="chevron" aria-hidden="true"><use href="#i-chevron"/></svg>
                    </summary>
                    <p>{{ $area['description'] }} <strong>{{ $area['action'] }}</strong></p>
                </details>
            @endforeach
        </div>
    @endforeach
</section>
