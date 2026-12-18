<div class="ct-log" wire:key="ct-log-{{ $anchorId }}-{{ $historyPage }}"
     x-data="{ pinned: true, observer: null,
        bottom() { this.pinned = true; this.$el.scrollTop = this.$el.scrollHeight },
        init() {
            this.observer = new ResizeObserver(() => { if (this.pinned) this.bottom() })
            this.observer.observe(this.$refs.items)
        },
        destroy() { this.observer?.disconnect() }
     }" x-on:thread-opened.window="if (pinned) bottom()" x-on:reply-sent.window="bottom()"
     x-on:scroll.passive="pinned = $el.scrollHeight - $el.scrollTop - $el.clientHeight < 60" aria-label="Messages">
    <div x-ref="items" class="ct-items">
        @if($messages->hasMorePages())
            <button type="button" class="ct-link ct-older" wire:click="pageHistory({{ $historyPage + 1 }})">Older messages</button>
        @endif
        @php
            $day = null;
        @endphp
        @foreach($messages->getCollection()->reverse() as $sms)
            @php
                $when = \Illuminate\Support\Carbon::parse($sms->occurred_at);
                $out = $sms->direction === 'outgoing';
                $sender = $out ? ($sms->sentBy?->name ?: 'LoLo') : ($contact['matches']->count() > 1 ? $contact['phone'] : ($contact['name'] ?: $contact['phone']));
                $failed = in_array($sms->status, ['failed', 'undelivered'], true);
            @endphp
            @if($day !== $when->toDateString())
                @php
                    $day = $when->toDateString();
                @endphp
                <div class="ct-day" wire:key="ct-day-{{ $day }}">{{ $when->isToday() ? 'Today' : ($when->isYesterday() ? 'Yesterday' : $when->format('D, M j, Y')) }}</div>
            @endif
            <article class="ct-message {{ $out ? 'ct-out' : '' }}" wire:key="ct-sms-{{ $sms->id }}">
                <div class="ct-by">
                    <strong>{{ $sender }}</strong>@if($out && $sms->sentBy) · LoLo @endif ·
                    <time datetime="{{ $when->toIso8601String() }}" title="{{ $when->format('M j, Y · g:i A T') }}">{{ $when->format('g:i A') }}</time>
                </div>
                @if(filled($sms->body))
                    <p class="ct-bubble" dir="auto">{{ $sms->body }}</p>
                @elseif(! $sms->media)
                    <p class="ct-bubble">Attachment unavailable</p>
                @endif
                <x-sms-attachments :sms="$sms" context="contact-center"/>
                @if($out)
                    <div class="ct-delivery {{ $failed ? 'ct-error' : '' }}">
                        @if($sms->status === 'delivered')<x-shared-care-icon name="check"/>@endif
                        {{ $sms->deliveryLabel() }}@if($failed && $sms->error_code) · Error {{ $sms->error_code }}@endif
                    </div>
                @endif
            </article>
        @endforeach
        @if($historyPage > 1)
            <div class="ct-actions">
                <button type="button" class="ct-btn" wire:click="pageHistory({{ $historyPage - 1 }})">Newer messages</button>
                @if($historyPage > 2)<button type="button" class="ct-btn" wire:click="pageHistory(1)">Latest texts</button>@endif
            </div>
        @endif
    </div>
</div>
