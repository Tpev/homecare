@props(['label', 'model', 'type' => 'text', 'hint' => null])
@php($inputId = 'hpr-'.str_replace('.', '-', $model))
<div class="hpr-field">
    <label for="{{ $inputId }}">{{ $label }}</label>
    <input id="{{ $inputId }}" type="{{ $type }}" wire:model="{{ $model }}" {{ $attributes }}
           @error($model) aria-invalid="true" @enderror aria-describedby="{{ $inputId }}-help">
    <div id="{{ $inputId }}-help">
        @if($hint)<p class="hpr-hint">{{ $hint }}</p>@endif
        @error($model)<p class="hpr-error">{{ $message }}</p>@enderror
    </div>
</div>
