@php
    $label = match ($item->bucket) {
        'cancelled' => 'cancelled',
        'closed' => $item->visit_status ?? 'closed',
        'expired' => $item->status === 'open' ? 'window_ended' : 'expired',
        default => $item->visit_status ?? $item->status,
    };
    $tone = match ($label) {
        'open' => 'green',
        'draft', 'paused' => 'gold',
        'cancelled', 'disputed' => 'red',
        'expired', 'window_ended', 'completed', 'reviewed', 'closed' => 'gray',
        default => 'blue',
    };
@endphp
<span class="cc-badge cc-{{ $tone }}">{{ ucfirst(str_replace('_', ' ', $label)) }}</span>
