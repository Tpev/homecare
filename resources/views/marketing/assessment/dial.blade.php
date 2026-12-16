<div class="dial">
    <svg aria-hidden="true" viewBox="0 0 120 120">
        @for($i = 0; $i < $score['max']; $i++)
            <path class="{{ $i < $score['low'] ? 'counted' : ($i < $score['high'] ? 'possible' : '') }}"
                d="M60 4v9" transform="rotate({{ 7.5 + 15 * $i }} 60 60)"/>
        @endfor
    </svg>
    <strong @class(['interval' => $score['unknown']])>{{ $score['display'] }}</strong>
    <span>out of {{ $score['max'] }}</span>
</div>
