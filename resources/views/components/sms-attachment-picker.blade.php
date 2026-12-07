@props(['pending' => false])
@php($previews = $this->attachmentPreviews())
<div class="rounded-xl border border-slate-200 bg-white p-3 sm:p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm font-semibold text-slate-800">Attachments <span class="font-normal text-slate-500">{{ count($previews) }}/5</span></p>
        <label class="relative inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-emerald-700 px-3 py-2 text-sm font-semibold text-emerald-800 focus-within:ring-2 focus-within:ring-emerald-600 {{ $pending ? 'opacity-50' : 'hover:bg-emerald-50' }}">
            <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="m21 11-8.5 8.5a6 6 0 0 1-8.5-8.5l9-9a4 4 0 0 1 5.7 5.7l-9 9a2 2 0 0 1-2.8-2.8l8.4-8.4"/></svg>
            Add files
            <input type="file" wire:model="newAttachments" multiple accept="image/jpeg,image/png,image/gif,application/pdf" aria-label="Attach photos or PDFs" @disabled($pending || count($previews) >= 5) :disabled="uploading || @js($pending || count($previews) >= 5)" class="sr-only">
        </label>
    </div>
    <p class="mt-2 text-xs leading-5 text-slate-500">JPG, PNG, GIF or PDF · 10 MB per file · 20 MB total. A message is optional when you attach a file.</p>
    <div x-cloak x-show="uploading" role="status" class="mt-3 rounded-lg bg-emerald-50 p-3 text-xs font-medium text-emerald-800">
        <span x-text="'Uploading… ' + progress + '%'"></span>
        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-emerald-100"><div class="h-full rounded-full bg-emerald-700" :style="'width:' + progress + '%'"></div></div>
    </div>
    <p x-cloak x-show="uploadError" role="alert" class="mt-2 text-sm text-rose-700">Upload failed. Check the file size and your connection, then try again.</p>
    @if($previews)
        <ul class="mt-3 space-y-2" aria-label="Selected attachments">
            @foreach($previews as $index => $file)
                <li wire:key="sms-upload-{{ $index }}-{{ $file['sha256'] }}" class="flex min-w-0 items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-2.5">
                    @if(in_array($file['content_type'], \App\Services\Messaging\SmsMediaService::PHOTO_TYPES, true))
                        <img src="{{ $this->attachments[$index]->temporaryUrl() }}" alt="Preview of {{ $file['name'] }}" class="h-14 w-14 shrink-0 rounded-lg bg-white object-cover">
                    @else
                        <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-xs font-bold text-slate-600">PDF</span>
                    @endif
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-900" title="{{ $file['name'] }}">{{ $file['name'] }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ $file['size'] < 1048576 ? number_format(max(1, ceil($file['size'] / 1024))).' KB' : number_format($file['size'] / 1048576, 1).' MB' }} <span class="ml-1 font-medium {{ $file['delivery'] === 'mms' ? 'text-emerald-800' : 'text-sky-800' }}">{{ $file['delivery'] === 'mms' ? 'Picture message' : 'Download link' }}</span></p>
                    </div>
                    <button type="button" wire:click="removeAttachment({{ $index }})" @disabled($pending) wire:loading.attr="disabled" :disabled="uploading || @js($pending)" aria-label="Remove {{ $file['name'] }}" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-500 hover:bg-white hover:text-rose-700 disabled:opacity-40"><span aria-hidden="true" class="text-xl">×</span></button>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-xs leading-5 text-slate-600">Photos are sent as picture messages. PDFs and photos over 4.5 MB combined are sent as download links that expire in 30 days.</p>
    @endif
    @foreach($errors->get('attachments*') as $messages)
        @foreach($messages as $error)<p role="alert" class="mt-2 text-sm text-rose-700">{{ $error }}</p>@endforeach
    @endforeach
    @error('newAttachments')<p role="alert" class="mt-2 text-sm text-rose-700">The files could not be uploaded. Choose files up to 10 MB each and try again.</p>@enderror
</div>
