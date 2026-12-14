@php
    $retry = old('action') === 'record_family_review' && (int) old('booking_id') === $booking->id;
    $dialogId = 'record-review-'.$booking->id;
@endphp
<div x-data="{ rating: {{ $retry ? (int) old('rating') : 0 }}, hover: 0, submitting: false }"
     x-init="if (@js($retry) || location.hash === '#{{ $dialogId }}') $nextTick(() => $refs.dialog.showModal())"
     @hashchange.window="if (location.hash === '#{{ $dialogId }}') $refs.dialog.showModal()">
    <button type="button" class="hc-primary-button gap-2" aria-haspopup="dialog" aria-controls="{{ $dialogId }}" @click="$refs.dialog.showModal()">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true">
            <path d="m12 2 3.1 6.4 7 1-5.1 5 1.2 7L12 18l-6.2 3.4 1.2-7-5.1-5 7-1z"/>
        </svg>
        Record family review
    </button>
    <dialog x-ref="dialog" id="{{ $dialogId }}" aria-labelledby="{{ $dialogId }}-title"
            class="m-auto max-h-[92dvh] w-[calc(100%-1.5rem)] max-w-xl overscroll-contain rounded-3xl bg-[#FFFDFA] text-hc-ink shadow-2xl backdrop:bg-[#112E24]/50"
            @close="if (location.hash === '#{{ $dialogId }}') history.replaceState(null, '', location.pathname + location.search)">
        <form method="POST" action="{{ route('customer-care.action', $careRequest) }}" @submit="submitting = true">
            @csrf
            <input type="hidden" name="action" value="record_family_review">
            <input type="hidden" name="booking_id" value="{{ $booking->id }}">
            @if(request()->integer('booking') === $booking->id)
                <input type="hidden" name="booking" value="{{ $booking->id }}">
            @endif
            <input type="hidden" name="page" value="{{ $bookings->currentPage() }}">
            <header class="relative border-b border-hc-border bg-[#F7F2EA] p-5 sm:px-7">
                <p class="hc-care-eyebrow pr-10">Visit #{{ $booking->id }} · {{ $booking->scheduled_start_at?->format('M j, Y') }}</p>
                <h2 class="mt-1 text-2xl font-semibold sm:text-3xl" id="{{ $dialogId }}-title">Record family review</h2>
                <p class="mt-2 break-words text-sm">From <strong>{{ $careRequest->family->name }}</strong> for <strong>{{ $booking->caregiver->name }}</strong></p>
                <button type="button" aria-label="Close review form" class="absolute right-3 top-3 grid size-10 place-items-center rounded-full hover:bg-black/5" @click="$refs.dialog.close()">
                    <svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
                </button>
            </header>
            <div class="space-y-5 p-5 text-sm sm:px-7">
                @if($retry && $errors->any())
                    <div class="rounded-xl bg-red-50 p-3 text-red-800" role="alert">
                        @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                    </div>
                @endif
                <fieldset>
                    <legend class="font-semibold">How did the family share their feedback?</legend>
                    <div class="mt-2 grid grid-cols-3 gap-2">
                        @foreach(['phone' => 'Phone call', 'text' => 'Text', 'email' => 'Email'] as $value => $label)
                            <label class="relative cursor-pointer">
                                <input class="peer sr-only" type="radio" name="channel" value="{{ $value }}" @checked($retry && old('channel') === $value) required>
                                <span class="flex min-h-11 items-center justify-center gap-1.5 rounded-xl border border-hc-border bg-white text-sm font-medium hover:bg-hc-bg peer-checked:border-hc-primary peer-checked:bg-[#E5EDE3] peer-focus-visible:ring-2 peer-focus-visible:ring-hc-primary-soft">
                                    <svg class="hidden size-4 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">
                                        @if($value === 'phone')
                                            <path d="M5 3h4l2 5-3 2c1 3 3 5 6 6l2-3 5 2v4a2 2 0 0 1-2 2C10 21 3 14 3 5a2 2 0 0 1 2-2Z"/>
                                        @elseif($value === 'text')
                                            <path d="M6 4h12a3 3 0 0 1 3 3v8a3 3 0 0 1-3 3H9l-6 3V7a3 3 0 0 1 3-3Z M8 9h8 M8 13h5"/>
                                        @else
                                            <rect x="2" y="5" width="20" height="14" rx="2"/><path d="m3 6 9 7 9-7"/>
                                        @endif
                                    </svg>
                                    {{ $label }}
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <fieldset>
                    <legend class="font-semibold">Family’s rating</legend>
                    <div class="mt-1 flex flex-wrap items-center gap-x-3">
                        <div class="-ml-1 flex" @mouseleave="hover = 0">
                            @for($star = 1; $star <= 5; $star++)
                                <label class="relative cursor-pointer" @mouseenter="hover = {{ $star }}">
                                    <input type="radio" name="rating" value="{{ $star }}" aria-label="{{ $star }} out of 5" x-model.number="rating" required class="peer sr-only">
                                    <svg aria-hidden="true" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"
                                         class="size-11 rounded-lg p-1 transition-colors peer-focus-visible:ring-2 peer-focus-visible:ring-hc-primary-soft"
                                         :class="(hover || rating) >= {{ $star }} ? 'fill-amber-400 text-amber-500' : 'fill-transparent text-[#A6B1AA]'">
                                        <path d="m12 2 3.1 6.4 7 1-5.1 5 1.2 7L12 18l-6.2 3.4 1.2-7-5.1-5 7-1z"/>
                                    </svg>
                                </label>
                            @endfor
                        </div>
                        <span class="font-semibold" aria-live="polite" x-text="rating ? rating + ' out of 5' : ''"></span>
                    </div>
                </fieldset>
                <div>
                    <label class="font-semibold" for="{{ $dialogId }}-comment">Family feedback <span class="font-normal text-hc-muted">(optional)</span></label>
                    <textarea id="{{ $dialogId }}-comment" name="comment" rows="4" maxlength="1500" placeholder="Use the family’s own words. Leave out private care details."
                              class="mt-2 block w-full resize-y rounded-xl border-hc-border bg-white px-3 py-2.5 text-sm leading-6 focus:border-hc-primary focus:ring-hc-primary">{{ $retry && is_string(old('comment')) ? old('comment') : '' }}</textarea>
                    <p class="mt-2 text-xs leading-5 text-[#485E53]">The caregiver can see this feedback. Only the rating counts toward their profile.</p>
                </div>
                <label class="flex cursor-pointer items-start gap-3 leading-5">
                    <input type="checkbox" name="consent" value="1" required @checked($retry && old('consent') === '1') class="mt-0.5 size-5 rounded border-[#879B91] text-hc-primary focus:ring-hc-primary">
                    <span>The family chose this rating and agreed to share this review.</span>
                </label>
            </div>
            <footer class="flex flex-wrap justify-end gap-3 border-t border-hc-border p-4 sm:px-7">
                <button type="button" class="hc-secondary-button" @click="$refs.dialog.close()">Cancel</button>
                <button class="hc-primary-button disabled:opacity-60" type="submit" :disabled="submitting">Submit family review</button>
            </footer>
        </form>
    </dialog>
</div>
