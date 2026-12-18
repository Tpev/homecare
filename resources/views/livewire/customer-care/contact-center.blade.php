@use('App\Services\ContactCenter\ContactDirectory')
@use('Illuminate\Support\Carbon')
@use('Illuminate\Support\Str')
<div class="ct-page" wire:poll.15s.visible="refreshInbox"
     x-data="{ detail: false, uploading: false, sending: false, switching: false,
        async choose(id, selected) {
            if (this.uploading || this.sending || this.switching) return
            if (!selected) {
                if ((this.$wire.smsBody.trim() || this.$wire.attachments.length || this.$wire.editing)
                    && !this.$wire.pendingMessageId && !confirm('Discard unsaved changes and open this conversation?')) return
                this.switching = true
                try { await this.$wire.openThread(id) } finally { this.switching = false }
            }
            this.detail = true
            this.$nextTick(() => this.$dispatch('thread-opened'))
        }
     }" :class="{ 'ct-detail': detail }"
     x-on:livewire-upload-start="uploading = true"
     x-on:livewire-upload-finish="uploading = false"
     x-on:livewire-upload-cancel="uploading = false"
     x-on:livewire-upload-error="uploading = false">
    <link rel="stylesheet" href="{{ asset('css/contact-center.css') }}?v={{ filemtime(public_path('css/contact-center.css')) }}">
    <header class="ct-head">
        <div class="ct-flex">
            <a class="ct-home" href="{{ route('customer-care.index') }}">Customer Success</a>
            <x-shared-care-icon name="right"/>
            <h1>Contact Center</h1>
        </div>
        <button type="button" class="ct-refresh" wire:click="refreshInbox" wire:loading.attr="disabled" aria-label="Refresh conversations" title="Refresh conversations">
            <span wire:loading.remove wire:target="refreshInbox">Auto-refresh every 15s</span>
            <span wire:loading wire:target="refreshInbox">Refreshing…</span>
            <x-shared-care-icon name="repeat" />
        </button>
    </header>
    <div class="ct-workspace" :inert="switching" :aria-busy="switching">
        <section class="ct-list" aria-label="Text conversations">
            <div class="ct-controls">
                <div class="ct-flex">
                    <h2>Texts</h2>
                    <span class="ct-count" aria-live="polite">{{ number_format($threads->total()) }}</span>
                </div>
                <label class="ct-search">
                    <x-shared-care-icon name="search" />
                    <input type="search" wire:model.live.debounce.350ms="search" aria-label="Search texts" maxlength="120" placeholder="Name, number or message" autocomplete="off">
                </label>
                <div class="ct-tabs" role="group" aria-label="Filter conversations">
                    <button type="button" aria-pressed="{{ $needsOnly ? 'false' : 'true' }}" wire:click="filter(false)">All texts</button>
                    <button type="button" aria-pressed="{{ $needsOnly ? 'true' : 'false' }}" wire:click="filter(true)">Needs reply</button>
                </div>
            </div>
            <div class="ct-rows" wire:key="list-{{ $inboxPage }}-{{ (int) $needsOnly }}-{{ md5($search) }}">
                @forelse($threads as $thread)
                    @php
                        $item = $contacts[$thread->contact_phone];
                        $current = $active?->id === $thread->id;
                        $at = Carbon::parse($thread->occurred_at);
                        $initials = $item['name'] ? Str::upper(collect(preg_split('/\s+/u', trim($item['name'])))->take(2)->map(fn ($word) => Str::substr($word, 0, 1))->implode('')) : '?';
                    @endphp
                    <button type="button" wire:key="ct-row-{{ $thread->id }}" class="ct-row" data-kind="{{ $item['type'] }}"
                        aria-current="{{ $current ? 'true' : 'false' }}" :disabled="uploading || sending"
                        x-on:click="choose({{ $thread->id }}, {{ $current ? 'true' : 'false' }})">
                        <span class="ct-avatar" aria-hidden="true">{{ $initials }}</span>
                        <span class="ct-summary">
                            <span class="ct-line">
                                <strong>{{ $item['name'] ?? $item['phone'] }}</strong>
                                <time datetime="{{ $at->toIso8601String() }}" title="{{ $at->format('M j, Y · g:i A T') }}">{{ $at->isToday() ? $at->format('g:i A') : ($at->isYesterday() ? 'Yesterday' : $at->format('M j')) }}</time>
                            </span>
                            <span class="ct-meta">
                                <span class="ct-type">{{ ucfirst($item['type']) }}</span>
                                @if($thread->needs_reply)<span class="ct-pending">Needs reply</span>@endif
                            </span>
                            <span class="ct-preview">@if($thread->direction === 'outgoing'){{ Str::before($thread->sentBy?->name ?: 'LoLo', ' ') }}: @endif{{ trim($thread->body) ?: 'Attachment' }}</span>
                        </span>
                    </button>
                @empty
                    <div class="ct-empty">
                        <x-shared-care-icon name="message" />
                        <strong>{{ trim($search) !== '' ? 'No matching conversations' : ($needsOnly ? 'All caught up' : 'No texts yet') }}</strong>
                        @if(trim($search) !== '')<button type="button" class="ct-link" wire:click="$set('search', '')">Clear search</button>@endif
                    </div>
                @endforelse
            </div>
            @if($threads->hasPages())
                <div class="ct-pager">
                    <button type="button" class="ct-btn" aria-label="Previous conversations" wire:click="pageInbox({{ $inboxPage - 1 }})" @disabled($threads->onFirstPage())><x-shared-care-icon name="left"/></button>
                    <span>{{ $threads->firstItem() }}–{{ $threads->lastItem() }} of {{ number_format($threads->total()) }}</span>
                    <button type="button" class="ct-btn" aria-label="Next conversations" wire:click="pageInbox({{ $inboxPage + 1 }})" @disabled(! $threads->hasMorePages())><x-shared-care-icon name="right"/></button>
                </div>
            @endif
        </section>

        @if($active)
            <section class="ct-thread" wire:key="ct-thread-{{ $anchorId }}" aria-label="Text history">
                <div class="ct-contact">
                    <button type="button" class="ct-back" x-on:click="detail = false"><x-shared-care-icon name="left"/> All texts</button>
                    <div class="ct-split">
                        <div class="ct-identity">
                            <div class="ct-flex">
                                <h2>
                                    @if($contact['url'])
                                        <a href="{{ $contact['url'] }}" target="_blank" rel="noopener noreferrer" title="Open {{ $contact['type'] }} record in a new tab">{{ $contact['name'] }} <span aria-hidden="true">↗</span></a>
                                    @else
                                        {{ $contact['name'] ?? $contact['phone'] }}
                                    @endif
                                </h2>
                                <span class="ct-tag" data-kind="{{ $contact['type'] }}">{{ ucfirst($contact['type']) }}</span>
                            </div>
                            <div class="ct-numbers">
                                @if($contact['name'])<span>{{ $contact['phone'] }}</span><span>·</span>@endif
                                <span>LoLo {{ ContactDirectory::displayPhone($active->line_phone) }}</span>
                            </div>
                        </div>
                        <div class="ct-actions">
                            <button type="button" class="ct-btn" wire:click="editContact" aria-expanded="{{ $editing ? 'true' : 'false' }}" @disabled($editing)>{{ $contact['name'] || $contact['tagged'] ? 'Edit contact' : 'Tag contact' }}</button>
                            @if($active->needs_reply)
                                <button type="button" class="ct-btn ct-solid" wire:click="setNeedsReply(false, {{ (int) $seenIncomingId }})" wire:loading.attr="disabled" wire:target="setNeedsReply" @disabled($editing || $historyPage > 1)><x-shared-care-icon name="check"/> Mark resolved</button>
                            @else
                                <button type="button" class="ct-btn" wire:click="setNeedsReply(true)" wire:loading.attr="disabled" wire:target="setNeedsReply" @disabled($editing || $historyPage > 1)>Mark needs reply</button>
                            @endif
                        </div>
                    </div>
                    @if($contact['stale'])
                        <p class="ct-notice">The saved profile no longer matches this number. Review the contact before replying.</p>
                    @endif
                    @if($contact['matches']->count() > 1 || ($contact['matches']->isNotEmpty() && ! $contact['url']))
                        <div class="ct-matches">
                            <span>{{ $contact['matches']->count() > 1 ? 'Shared number · Verify who’s texting' : 'Possible match' }}</span>
                            @foreach($contact['matches'] as $candidate)
                                <a class="ct-link" href="{{ $candidate['url'] }}" target="_blank" rel="noopener noreferrer">{{ $candidate['name'] }} · {{ ucfirst($candidate['type']) }} ↗</a>
                            @endforeach
                        </div>
                    @endif
                </div>
                @if($editing)
                    <form class="ct-edit" wire:submit="saveContact" x-on:keydown.escape="$wire.cancelEdit()" wire:key="ct-editor-{{ $anchorId }}">
                        <div class="ct-split">
                            <h3>Contact for {{ $contact['phone'] }}</h3>
                            <button class="ct-btn" type="button" aria-label="Close contact editor" wire:click="cancelEdit"><x-shared-care-icon name="close"/></button>
                        </div>
                        @if($contact['matches']->isNotEmpty())
                            <label>Linked record
                                <select wire:model="matchKey">
                                    <option value="">Custom tag only</option>
                                    @foreach($contact['matches'] as $key => $candidate)
                                        <option value="{{ $key }}">{{ $candidate['name'] }} · {{ ucfirst($candidate['type']) }} #{{ $candidate['id'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                        @error('matchKey')<p role="alert">{{ $message }}</p>@enderror
                        <div class="ct-fields" x-show="!$wire.matchKey">
                            <label>Contact name<input type="text" wire:model="contactName" placeholder="Full name" maxlength="120" autocomplete="off"></label>
                            <label>Contact type<select wire:model="contactType">
                                @foreach(ContactDirectory::TYPES as $kind)
                                    <option value="{{ $kind }}">{{ ucfirst($kind) }}</option>
                                @endforeach
                            </select></label>
                        </div>
                        @error('contactName')<p role="alert">{{ $message }}</p>@enderror
                        @error('contactType')<p role="alert">{{ $message }}</p>@enderror
                        <p class="ct-hint">Shared across LoLo lines. Changes here leave the original profile untouched.</p>
                        <div class="ct-actions">
                            @if($contact['tagged'])<button class="ct-link" type="button" wire:confirm="Remove this tag and use automatic matching?" wire:click="resetContact">Use automatic matching</button>@endif
                            <button class="ct-btn" type="button" wire:click="cancelEdit">Cancel</button>
                            <button class="ct-btn ct-solid" type="submit" wire:loading.attr="disabled">Save contact</button>
                        </div>
                    </form>
                @else
                    @include('livewire.customer-care.contact-center.history')
                @endif
                <div @if($editing) hidden @endif wire:key="ct-bottom-{{ $anchorId }}">
                    @if($canReply)
                        @include('livewire.customer-care.contact-center.reply')
                    @else
                        <p class="ct-notice">Read only · Replies are available for valid numbers on the configured LoLo texting line.</p>
                    @endif
                </div>
            </section>
        @else
            <section class="ct-empty ct-placeholder"><x-shared-care-icon name="message"/><h2>Text conversations</h2><p>Select a conversation to view its history.</p></section>
        @endif
    </div>
</div>
