<div wire:poll.15s>
    @if($visits->isNotEmpty())
        <section class="my-5 rounded-2xl border border-amber-200 bg-amber-50/60 p-5 sm:p-6" aria-label="Payment recovery">
            <div class="flex flex-wrap items-start justify-between gap-3"><div><p class="text-xs font-bold uppercase tracking-widest text-amber-800">Payment needs attention</p><h2 class="mt-1 text-xl font-semibold">Help the customer finish payment</h2><p class="mt-1 text-sm text-gray-600">Send a secure link. The customer can resolve it without logging in.</p></div><span class="rounded-full bg-white px-3 py-1 text-xs font-semibold">{{ $visits->count() }} {{ $visits->count() === 1 ? 'visit' : 'visits' }}</span></div>
            @foreach($visits as $visit)
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-amber-200 pt-4">
                    <div><p class="font-semibold">{{ $visit['booking']->scheduled_start_at->timezone(config('marketplace.timezone', 'America/New_York'))->format('D, M j · g:i A') }}</p><p class="mt-1 text-sm text-gray-600">@if($visit['offer']){{ $visit['offer']['purpose'] === 'authorization' ? 'Temporary authorization' : 'Payment due' }} · ${{ number_format($visit['offer']['amount'] / 100, 2) }} {{ strtoupper($visit['offer']['currency']) }}@else{{ $visit['error'] }}@endif</p></div>
                    @if($visit['offer'])<button class="hc-primary-button" type="button" wire:click="open({{ $visit['booking']->id }})" wire:loading.attr="disabled">Send recovery link</button>@endif
                </div>
            @endforeach
        </section>
    @endif
    @error('recovery')<p role="alert" class="my-3 rounded-xl bg-red-50 p-3 text-red-800">{{ $message }}</p>@enderror
    @if($link)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-gray-900/50 p-3 sm:p-6" x-data="{ copied: false }" x-trap.inert.noscroll="true" @keydown.escape.window="$wire.close()">
            <section role="dialog" aria-modal="true" aria-labelledby="recovery-title" class="flex max-h-[92dvh] w-full max-w-xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl">
                <header class="flex items-start justify-between gap-4 border-b p-5 sm:p-6"><div><p class="text-xs font-bold uppercase tracking-widest text-[#60776C]">Customer Success</p><h2 id="recovery-title" class="mt-1 text-2xl font-semibold">Send payment recovery link</h2></div><button type="button" class="hc-secondary-button" wire:click="close">Close</button></header>
                <div class="space-y-5 overflow-y-auto p-5 sm:p-6">
                    <div class="rounded-2xl bg-[#F3F7F3] p-4"><div class="flex items-center justify-between gap-3"><span class="text-sm font-semibold">{{ $link->purpose === 'authorization' ? 'Temporary authorization' : 'Payment due' }}</span><strong class="text-2xl">${{ number_format($link->amount_cents / 100, 2) }}</strong></div><p class="mt-2 text-sm text-gray-600">{{ $link->booking->family->name }} · {{ $link->booking->scheduled_start_at->format('M j, Y') }}</p><p class="mt-1 text-sm">{{ $state === 'completed' ? 'Resolved — no further customer action needed.' : ($state === 'unavailable' ? 'This link has expired or the visit has changed.' : 'No login needed · Link valid for 3 days') }}</p></div>
                    @if($state === 'ready')
                        <div><label class="block text-sm font-semibold" for="recovery-link">Secure customer link</label><div class="mt-2 flex gap-2"><input id="recovery-link" class="min-w-0 flex-1 rounded-xl border-gray-300 bg-gray-50 text-sm" readonly value="{{ $url }}"><button class="hc-secondary-button" type="button" @click="navigator.clipboard.writeText(@js($url)).then(() => copied = true).catch(() => $el.previousElementSibling.select())" x-text="copied ? 'Copied!' : 'Copy link'">Copy link</button></div><a class="mt-2 inline-block text-sm underline" href="{{ $url }}" target="_blank" rel="noreferrer">Preview customer page ↗</a></div>
                        <div><div class="flex items-center justify-between gap-2"><label for="recovery-sms" class="text-sm font-semibold">SMS message</label>@unless($sentMessageId)<button type="button" wire:click="resetMessage" class="text-sm underline">Reset text</button>@endunless</div><p class="mt-1 text-xs text-gray-500">To {{ $link->booking->family->phone ?: 'No phone number saved' }}</p><textarea id="recovery-sms" wire:model="smsBody" rows="6" maxlength="1600" class="mt-2 block w-full rounded-xl border-gray-300 text-sm leading-relaxed" @disabled($sentMessageId)></textarea><p class="mt-2 text-xs text-gray-500">Edit the wording before sending. Keep the secure link in the message.</p></div>
                    @endif
                    @if($sentMessageId && $link->smsMessage)<div role="status" class="rounded-xl bg-[#F3F7F3] p-3 text-sm">SMS {{ str_replace('_', ' ', $link->smsMessage->status) }}.@if($link->smsMessage->error_message)<p class="mt-1">{{ $link->smsMessage->error_message }}</p>@endif</div>@endif
                    @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif
                </div>
                <footer class="flex flex-wrap items-center justify-between gap-3 border-t bg-[#FFFDFA] p-5"><button type="button" wire:click="revoke" wire:confirm="Disable this recovery link?" class="text-sm text-red-700 underline">Revoke link</button>@if($state === 'ready' && ! $sentMessageId)<button type="button" wire:click="send" wire:loading.attr="disabled" @disabled(! $link->booking->family->phone) class="hc-primary-button"><span wire:loading.remove wire:target="send">Send SMS</span><span wire:loading wire:target="send">Sending…</span></button>@else<button type="button" wire:click="close" class="hc-primary-button">Done</button>@endif</footer>
            </section>
        </div>
    @endif
</div>
