<div class="preview-score">
    @includeWhen($score['known'], 'marketing.assessment.dial')
    <div>
        <h3>LoLo support score @unless($score['known']) · {{ $score['display'] }} @endunless</h3>
        <p>{{ $score['explanation'] }}</p>
    </div>
</div>
@if($safety)
    <p class="safety" role="alert"><svg aria-hidden="true"><use href="#i-shield"/></svg>{{ $safety }}</p>
@endif
