<div class="summary">
    @if($isResult ?? false)
        <h1 tabindex="-1">{{ $report['headline'] }}</h1>
    @else
        <h2>{{ $report['headline'] }}</h2>
    @endif
    <p>{{ $report['summary'] }}</p>
    @if($report['safety'])
        <p class="safety"><svg aria-hidden="true"><use href="#i-shield"/></svg>{{ $report['safety'] }}</p>
    @endif
</div>
