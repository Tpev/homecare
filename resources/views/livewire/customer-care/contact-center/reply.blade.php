<form class="ct-compose" x-data="{ files: false, progress: 0, uploadError: false }"
      x-on:livewire-upload-start="progress = 0; uploadError = false"
      x-on:livewire-upload-progress="progress = $event.detail.progress"
      x-on:livewire-upload-error="uploadError = true"
      x-on:reply-sent.window="files = false"
      x-on:submit.prevent="if (!uploading && !sending && !$wire.pendingMessageId) { sending = true; try { await $wire.sendMessage() } finally { sending = false } }">
    @if($pendingMessageId)
        <p class="ct-notice" role="status">Awaiting confirmation. Check the delivery status before sending again.</p>
    @endif
    @foreach(['send', 'smsBody', 'phone', 'requestKey'] as $field)
        @error($field)<p role="alert">{{ $message }}</p>@enderror
    @endforeach
    <div class="ct-files" x-cloak x-show="files || $wire.attachments.length > 0">
        <x-sms-attachment-picker :pending="(bool) $pendingMessageId"/>
    </div>
    <div class="ct-compose-row">
        <button type="button" aria-label="Add attachments" title="Add attachments" class="ct-btn" x-on:click="files = !files" :aria-expanded="files || $wire.attachments.length > 0" :disabled="sending || uploading || !!$wire.pendingMessageId">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-8.5 8.5a6 6 0 0 1-8.5-8.5l9-9a4 4 0 0 1 5.7 5.7l-9 9a2 2 0 0 1-2.8-2.8l8.4-8.4"/></svg>
        </button>
        <textarea rows="2" wire:model="smsBody" aria-label="Reply" placeholder="Reply to {{ $contact['phone'] }}…" :disabled="sending || !!$wire.pendingMessageId"
            x-on:keydown.ctrl.enter.prevent="$el.form.requestSubmit()" x-on:keydown.meta.enter.prevent="$el.form.requestSubmit()"></textarea>
        <button type="submit" class="ct-btn ct-solid" :disabled="sending || uploading || !!$wire.pendingMessageId || (!$wire.smsBody.trim() && !$wire.attachments.length)">
            <span x-text="sending ? 'Sending…' : 'Send'">Send</span><x-shared-care-icon name="arrow"/>
        </button>
    </div>
    <div class="ct-split ct-foot">
        <span>{{ $contact['phone'] }} · {{ $attachments ? 'Text with attachments' : 'SMS' }}</span>
        @if($active->needs_reply)<span class="ct-pending">Needs reply</span>@else<span>{{ $active->last_incoming_id ? 'Resolved' : 'No reply needed' }}</span>@endif
    </div>
</form>
