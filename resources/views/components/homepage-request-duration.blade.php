@props(['model', 'customModel', 'label' => 'Visit length', 'customLabel' => 'Total hours', 'recurring' => false])
@php($selectId = 'hpr-'.str_replace('.', '-', $model))
<div class="hpr-field">
    <label for="{{ $selectId }}">{{ $label }}</label>
    <select id="{{ $selectId }}" wire:model="{{ $model }}" @error($model) aria-invalid="true" @enderror>
        @foreach(range(60, 720, 30) as $minutes)
            <option value="{{ $minutes }}">{{ $minutes / 60 }} {{ $minutes === 60 ? 'hour' : 'hours' }}</option>
        @endforeach
        <option value="12_plus">12+ hours</option>
    </select>
    @error($model)<p class="hpr-error">{{ $message }}</p>@enderror
    <div class="hpr-lower-fields" x-cloak x-show="$wire.$get(@js($model)) === '12_plus'">
        <x-homepage-request-input :label="$customLabel" :model="$customModel" type="number" min="12.5" max="24" step="0.5" inputmode="decimal" placeholder="e.g. 13.5"
            :hint="$recurring ? '12.5–24 hours, in half-hour steps. Weekly visits must finish before midnight.' : '12.5–24 hours, in half-hour steps.'" />
    </div>
</div>
