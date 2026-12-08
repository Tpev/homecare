<div>
    @if($show)
        <div x-data x-trap.inert.noscroll="true" x-init="$nextTick(() => $refs.smsHeading.focus())"
             x-on:keydown.escape.stop.prevent="$wire.close()"
             role="dialog" aria-modal="true" aria-labelledby="sms-invite-title"
             class="fixed inset-0 z-[110] flex h-dvh items-stretch justify-center bg-[#17313F]/60 sm:items-center sm:p-4">
            <section class="flex h-full w-full max-w-[640px] flex-col overflow-hidden bg-[#FFFCF8] text-[#17313F] shadow-2xl sm:h-auto sm:max-h-[90vh] sm:rounded-2xl">
                <header class="flex shrink-0 items-start justify-between gap-4 border-b border-[#E4DDD3] bg-white px-5 py-4">
                    <div class="min-w-0">
                        <p class="hc-brand-kicker">Customer Success</p>
                        <h2 id="sms-invite-title" x-ref="smsHeading" tabindex="-1" class="mt-1 font-display text-xl font-semibold">Invite by SMS</h2>
                        @if($preview)
                            <p class="mt-1 break-words text-sm">To <strong>{{ $preview['name'] }}</strong> <span class="text-[#607080]">{{ $preview['phone'] }}</span></p>
                        @endif
                    </div>
                    <button type="button" wire:click="close" wire:loading.attr="disabled" wire:target="send" aria-label="Close SMS invitation" class="hc-secondary-button shrink-0">Close</button>
                </header>
                <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 py-4">
                    @if($message)
                        <div role="status" aria-live="polite" @if(!in_array($message->status, ['delivered', 'failed', 'undelivered', 'canceled'])) wire:poll.10s @endif
                             class="mb-4 rounded-xl border border-[#DED6CA] bg-white p-4 text-sm">
                            <p class="font-semibold">SMS {{ $message->deliveryLabel() }}</p>
                            @if($message->awaitingProviderConfirmation())
                                <p class="mt-1">Waiting for the messaging provider. This attempt is saved; do not resend while confirmation is pending.</p>
                            @elseif(in_array($message->status, ['failed', 'undelivered', 'canceled']))
                                <p class="mt-1">The SMS could not be delivered. {{ $message->error_message }} Close and reopen Invite SMS to review a new attempt.</p>
                            @else
                                <p class="mt-1">The text is recorded in the caregiver's SMS conversation. Replies appear there for follow-up.</p>
                            @endif
                        </div>
                    @elseif($previousMessage)
                        <p class="mb-4 rounded-xl border border-[#DED6CA] bg-white p-3 text-sm">Previous SMS for this request: <strong>{{ $previousMessage->deliveryLabel() }}</strong> · {{ $previousMessage->created_at->format('M j, g:i A') }}. Sending again creates a new text.</p>
                    @endif
                    @if($preview)
                        <label for="caregiver-sms-text" class="block font-semibold">Message preview</label>
                        <p id="caregiver-sms-hint" class="mt-1 text-sm text-[#607080]">{{ $message ? 'The text below is the recorded message.' : 'Review and edit before sending. Earnings are estimates for the requested hours.' }}</p>
                        <div x-data="{ body: $wire.entangle('smsBody') }">
                            <textarea id="caregiver-sms-text" x-model="body" rows="13" maxlength="1600" @readonly($message)
                                aria-describedby="caregiver-sms-hint caregiver-sms-count"
                                class="mt-3 block w-full resize-y rounded-xl border border-[#B7ADA0] bg-white px-4 py-3 text-base leading-6 text-[#17313F] focus:border-[#4F6FAF] focus:ring-2 focus:ring-[#4F6FAF]/30"></textarea>
                            <p id="caregiver-sms-count" class="mt-2 text-right text-xs text-[#607080]"><span x-text="body.length"></span>/1,600 characters · May send as multiple SMS segments</p>
                        </div>
                    @endif
                    @if($errors->any())
                        <p role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() }}</p>
                    @endif
                    @unless($message)
                        <p class="mt-4 text-xs leading-5 text-[#607080]">YES or NO replies are for your team to follow up. Sending this text does not book care or change the caregiver's application.</p>
                    @endunless
                </div>
                <footer class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-t border-[#E4DDD3] bg-white px-5 py-4">
                    @if($message)
                        <button type="button" wire:click="close" class="hc-primary-button ml-auto">Done</button>
                    @else
                        <button type="button" wire:click="refreshPreview" wire:loading.attr="disabled" class="hc-secondary-button">Reset to request details</button>
                        <button type="button" wire:click="send" wire:loading.attr="disabled" @disabled(!isset($preview['fingerprint'])) class="hc-primary-button disabled:opacity-50">
                            <span wire:loading.remove wire:target="send">Send SMS</span>
                            <span wire:loading wire:target="send">Sending...</span>
                        </button>
                    @endif
                </footer>
            </section>
        </div>
    @endif
</div>
