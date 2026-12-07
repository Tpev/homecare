@props(['sms', 'context' => 'timeline'])
@if($sms->media)
    <div class="mt-3 grid min-w-0 grid-cols-1 gap-2 sm:grid-cols-2" aria-label="Message attachments">
        @foreach($sms->media as $index => $file)
            @php
                $photo = in_array($file['content_type'] ?? '', [...\App\Services\Messaging\SmsMediaService::PHOTO_TYPES, 'image/webp'], true);
                $name = $file['name'] ?? ($photo ? 'Photo ' : 'Attachment ').($index + 1);
                $url = route('sms.media.show', ['message' => $sms->id, 'index' => $index]);
            @endphp
            <div wire:key="sms-media-{{ $context }}-{{ $sms->id }}-{{ $index }}" class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white" x-data="{ failed: false, loaded: false }">
                @if($photo)
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" aria-label="Open {{ $name }}" class="relative block bg-slate-50 focus-visible:outline-2 focus-visible:outline-emerald-700">
                        <img src="{{ $url }}" alt="{{ $name }}" loading="lazy" class="h-36 w-full object-contain" x-show="!failed" x-init="if ($el.complete && $el.naturalWidth) loaded = true" x-on:load="loaded = true" x-on:error="failed = true">
                        <span x-cloak x-show="!loaded && !failed" class="absolute inset-0 flex items-center justify-center bg-slate-50 text-xs text-slate-500">Loading preview…</span>
                        <span x-cloak x-show="failed" class="flex min-h-24 items-center justify-center px-3 text-xs text-slate-500">Preview unavailable · click to retry</span>
                    </a>
                @endif
                <div class="p-3">
                    <p class="truncate text-sm font-semibold text-slate-800" title="{{ $name }}">{{ $name }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ strtoupper(explode('/', $file['content_type'] ?? 'application/file')[1] ?? 'File') }}@if(isset($file['size'])) · {{ $file['size'] < 1048576 ? number_format(max(1, ceil($file['size'] / 1024))).' KB' : number_format($file['size'] / 1048576, 1).' MB' }}@endif</p>
                    @if(($file['delivery'] ?? '') === 'link')<p class="mt-1 text-xs text-sky-800">{{ $sms->created_at->copy()->addDays(30)->isPast() ? 'Recipient link expired' : 'Download link · valid for 30 days' }}</p>@endif
                    <a href="{{ $url }}?download=1" class="mt-2 inline-flex min-h-10 items-center text-xs font-semibold text-emerald-800 underline underline-offset-4" aria-label="Download {{ $name }}">Download</a>
                </div>
            </div>
        @endforeach
    </div>
@endif
