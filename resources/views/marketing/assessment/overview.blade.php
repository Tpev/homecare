@php
    $score = $report['score'];
    $hours = $report['hours'];
@endphp
<section class="overview card" aria-label="Your results at a glance">
    <div class="metrics">
        <div class="score-metric">
            @includeWhen($score['known'], 'marketing.assessment.dial')
            <div>
                <h3>LoLo support score</h3>
                @unless($score['known'])<strong class="metric-value">{{ $score['display'] }}</strong>@endunless
                <p>{{ $score['explanation'] }}</p>
                <small>Higher scores mean more help with daily activities.</small>
            </div>
        </div>
        <div class="hours-metric">
            <h3><svg aria-hidden="true"><use href="#i-clock"/></svg>Extra help per week</h3>
            <strong class="metric-value">{{ $hours['display'] }}</strong>
            <p>{{ $hours['basis'] }}</p>
            <small>{{ $hours['note'] }}</small>
        </div>
    </div>
    <div class="interpretation">
        @include('marketing.assessment.method')
        <span>Based on your answers · For care planning only</span>
    </div>
</section>
