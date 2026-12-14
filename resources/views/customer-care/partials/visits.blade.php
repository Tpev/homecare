<fieldset @disabled($careRequest->staff_archived_at) class="min-w-0 space-y-6">
    @if($careRequest->staff_managed && $careRequest->status === 'open' && ! $careRequest->booking)
    <section class="hc-surface p-5 sm:p-6">
        <h2 class="text-xl font-semibold">Placement agreed offline</h2><p class="hc-care-subtitle">Record an agreement already confirmed with a caregiver.</p>
        <form method="GET" action="{{ route('customer-care.show', $careRequest) }}" class="mt-4 flex flex-wrap items-end gap-3"><input type="hidden" name="panel" value="visits"><label class="flex-1 text-sm font-semibold">Find caregiver<input name="caregiver_search" value="{{ $caregiverSearch }}" class="mt-2 block w-full rounded-xl border px-3 py-2" placeholder="Name, email, city or ZIP"></label><button class="hc-secondary-button">Search</button></form>
<details class="mt-5">
<summary class="cursor-pointer font-semibold">Record an agreed placement</summary>
<form method="POST" action="{{ route('customer-care.action', $careRequest) }}" class="mt-4 space-y-3">
@csrf
<input type="hidden" name="action" value="hire">
<label class="block text-sm font-semibold">Caregiver<select class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" name="caregiver_id" required>
<option value="">Choose an eligible caregiver</option>
@foreach($placements as $candidate)<option value="{{ $candidate->id }}">{{ $candidate->name }} — {{ $candidate->city }} · Gross pay ${{ number_format(app(\App\Support\MarketplacePricing::class)->caregiverQuoteForRequest($careRequest, $candidate->id)['caregiver_gross_rate_cents'] / 100, 2) }}/hour</option>
@endforeach
</select>
</label>
<label class="block text-sm font-semibold">Placement agreement / internal note<textarea class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" name="reason" required minlength="5" maxlength="2000">
</textarea>
</label>
<label class="block text-sm font-semibold">Payment for this visit<select name="funding_source" class="mt-2 block w-full rounded-xl border px-3 py-2"><option value="card">Usual card payment</option><option value="prepaid">Use eligible care hours</option></select></label>
<button class="hc-primary-button">Confirm hire</button>
</form>
</details>

    </section>
    @endif
    @if($sharedPlans->isNotEmpty())
        <section class="hc-surface p-5 sm:p-6">
            <h2 class="text-xl font-semibold">Caregiver schedules</h2>
            <div class="mt-4 flex flex-wrap gap-3">
                @foreach($sharedPlans as $sharedPlan)
                    <a class="hc-secondary-button" href="{{ route('customer-care.show', ['careRequest' => $sharedPlan->source_care_request_id, 'panel' => 'visits']) }}">Manage care with {{ $sharedPlan->caregiver->name }}</a>
                @endforeach
            </div>
        </section>
    @endif
    @if($careRequest->staff_managed && $careRequest->carePlan)
        <section class="hc-surface p-5 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-xl font-semibold">Recurring care</h2><span class="hc-care-status">{{ ucfirst($careRequest->carePlan->status) }}</span></div>
            <p class="hc-care-subtitle">{{ \App\Support\WeeklySchedule::label($careRequest->carePlan->weeklyScheduleSlots()) }}</p>
            @if(! in_array($careRequest->carePlan->status, ['ended', 'cancelled', 'declined', 'expired']))
                <details class="mt-4"><summary class="cursor-pointer text-sm font-semibold">Manage recurring care</summary>
                    <form method="POST" action="{{ route('customer-care.action', $careRequest) }}" class="mt-4 space-y-4">
                        @csrf<input type="hidden" name="action" value="plan"><label class="block text-sm font-semibold">Reason<input class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" name="reason" required minlength="5" maxlength="2000"></label>
                        <div class="flex flex-wrap gap-3">
                            @if($careRequest->carePlan->status === 'paused')<button class="hc-primary-button" name="plan_action" value="resume">Resume care</button>@else<button class="hc-secondary-button" name="plan_action" value="pause">Pause care</button>@endif
                            <button class="hc-secondary-button" name="plan_action" value="end">End recurring care</button>
                        </div>
                    </form>
                </details>
                @include('customer-care.partials.plan-changes')
            @endif
        </section>
    @endif
    <section class="hc-surface p-5 sm:p-6">
        <div class="mb-6"><p class="hc-care-eyebrow">Care in progress</p><h2 class="mt-2 text-2xl font-semibold">Visits & follow-up</h2><p class="hc-care-subtitle">Times use {{ config('app.timezone') }}. Review actual care before approving hours.</p></div>
        <div class="space-y-5">
            @forelse($bookings as $booking)
                @php
                    $actions = [];
                    if ($booking->status === 'scheduled') $actions += ['reschedule' => 'Reschedule', 'cancel' => 'Cancel visit'];
                    if (in_array($booking->status, ['scheduled', 'in_progress', 'paused'])) $actions['complete'] = 'Record completed care';
                    if (in_array($booking->status, ['completed', 'reviewed'])) {
                        if (! $booking->family_confirmed_at || $booking->careHourSettlement?->card_minutes > 0) $actions['approve'] = 'Approve hours';
                        $actions['dispute'] = 'Open dispute';
                    }
                    if ($booking->dispute_status === 'open') $actions['resolve_dispute'] = 'Resolve dispute';
                    if ($booking->status !== 'cancelled') $actions['coverage'] = 'Refresh coverage';
                    $selectedAction = (int) old('booking_id') === $booking->id && old('action') === 'visit' ? old('visit_action', '') : '';
                    $familyReview = $booking->familyReviewForCaregiver();
                @endphp
                <article id="visit-{{ $booking->id }}" class="scroll-mt-24 rounded-2xl border border-[#E3D6C5] p-4 sm:p-5" x-data="{ visitAction: @js($selectedAction) }">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div><p class="hc-care-eyebrow">Visit #{{ $booking->id }}</p><h3 class="mt-1 text-lg font-semibold">{{ $booking->scheduled_start_at?->format('D, M j · g:i A') }} – {{ $booking->scheduled_end_at?->format('g:i A') }}</h3><p class="hc-care-subtitle">{{ $booking->caregiver?->name }}</p></div>
                        <div class="flex flex-wrap items-center gap-3">
                            @if(! $careRequest->staff_archived_at && auth()->user()->canAccessCareRequests() && ! $booking->replacement_released_at)
                                <button type="button" x-data class="hc-secondary-button" @click="$dispatch('customer-care-caregiver-pay', { bookingId: {{ $booking->id }} })">Caregiver pay</button>
                                @if($booking->status === 'scheduled')<button type="button" x-data class="hc-secondary-button" @click="$dispatch('customer-care-edit-visit', { bookingId: {{ $booking->id }} })">Edit visit</button>@endif
                                @if(in_array($booking->status, ['scheduled', 'in_progress', 'paused']) && $booking->scheduled_end_at?->isFuture())<button type="button" x-data class="hc-secondary-button" @click="$dispatch('customer-care-remove-caregiver', { bookingId: {{ $booking->id }} })">Remove caregiver</button>@endif
                            @endif
                            <a class="hc-secondary-button" href="{{ route('customer-care.show', ['careRequest' => $booking->care_request_id, 'tab' => 'shift']) }}">Open visit</a><span class="hc-care-status">{{ ucfirst(str_replace('_', ' ', $booking->status)) }}</span>
                        </div>
                    </div>
                    <dl class="mt-5 grid gap-4 border-y border-[#E3D6C5] py-4 sm:grid-cols-3">
                        <div><dt class="hc-care-meta">Caregiver gross pay</dt><dd class="mt-1 text-sm font-semibold">${{ number_format(app(\App\Support\MarketplacePricing::class)->caregiverRateForBooking($booking), 2) }}/hour @if($booking->caregiver_pay_key) · Custom terms @endif</dd></div>
                        <div><dt class="hc-care-meta">Actual care</dt><dd class="mt-1 text-sm font-semibold">{{ $booking->worked_minutes !== null ? \App\Models\CareHourAccount::formatMinutes($booking->worked_minutes) : 'Not recorded yet' }}</dd></div>
                        <div><dt class="hc-care-meta">Hours review</dt><dd class="mt-1 text-sm font-semibold">{{ $booking->family_confirmed_at ? 'Approved' : ($booking->status === 'cancelled' ? 'Not required' : 'Awaiting approval') }}</dd></div>
                        <div><dt class="hc-care-meta">Payment</dt><dd class="mt-1 text-sm font-semibold">{{ ucfirst(str_replace('_', ' ', $booking->careHourSettlement?->status ?? $booking->payment?->status ?? $booking->careHourFunding?->status ?? 'Card billing')) }}</dd></div>
                    </dl>
                    @if($booking->payment?->status === 'transfer_failed')
                        <p class="mt-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Caregiver payment pending. Recorded earnings remain owed. {{ $booking->payment->last_error }}</p>
                    @endif
                    @if($booking->careHourSettlement && ($booking->careHourSettlement->card_minutes > 0 || in_array($booking->careHourSettlement->status, ['payment_attention', 'funding_on_hold', 'reconciliation_pending'])))
                        <p class="mt-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ ucfirst(str_replace('_', ' ', $booking->careHourSettlement->status)) }}. @if($booking->careHourSettlement->card_minutes > 0){{ $booking->careHourSettlement->card_minutes }} minutes need coverage. Add prepaid hours, then approve again.@endif</p>
                    @endif
                    @if($familyReview)
                        <div class="mt-4 rounded-xl bg-[#F3F7F3] p-4 text-sm text-hc-ink">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold">Family review</span>
                                <span class="tracking-wider text-amber-600" aria-hidden="true">{{ str_repeat('★', $familyReview->rating) }}{{ str_repeat('☆', 5 - $familyReview->rating) }}</span>
                                <span>{{ $familyReview->rating }}/5</span>
                            </div>
                            @if(filled($familyReview->comment))
                                <p class="mt-2 whitespace-pre-line break-words leading-6">{{ $familyReview->comment }}</p>
                            @endif
                        </div>
                    @endif
                    @if($actions && ! $careRequest->staff_archived_at && $careRequest->staff_managed)
                        <div class="mt-4 flex flex-wrap gap-2" aria-label="Actions for visit {{ $booking->id }}">
                            @if(! $familyReview && $booking->isEligibleForFamilyReview() && auth()->user()->canRecordFamilyReview())
                                @include('customer-care.partials.record-family-review')
                            @endif
                            @foreach($actions as $value => $label)<button type="button" class="{{ in_array($value, ['approve', 'complete']) ? 'hc-primary-button' : 'hc-secondary-button' }}" @click="visitAction = visitAction === @js($value) ? '' : @js($value)" :aria-expanded="visitAction === @js($value)" aria-controls="visit-form-{{ $booking->id }}">{{ $label }}</button>@endforeach
                        </div>
                        <form id="visit-form-{{ $booking->id }}" method="POST" action="{{ route('customer-care.action', $careRequest) }}" class="hc-care-soft mt-5 space-y-4 p-4 sm:p-5" x-cloak x-show="visitAction !== ''">
                            @csrf<input type="hidden" name="action" value="visit"><input type="hidden" name="booking_id" value="{{ $booking->id }}"><input type="hidden" name="visit_action" :value="visitAction">
                            <h4 class="text-lg font-semibold" x-text="(@js($actions))[visitAction]"></h4>
                            <p x-show="visitAction === 'cancel'" class="hc-care-subtitle">The caregiver will be informed and reserved hours will be released. The customer will not be notified.</p>
                            <p x-show="visitAction === 'approve'" class="hc-care-subtitle">Confirm that the actual hours are correct. Payment uses the card or care hours selected for this visit.</p>
                            <div x-show="['reschedule', 'complete'].includes(visitAction)" class="grid gap-4 sm:grid-cols-2">
                                <label class="block text-sm font-semibold">Start<input class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" type="datetime-local" name="start" value="{{ $selectedAction ? old('start') : $booking->scheduled_start_at?->format('Y-m-d\TH:i') }}" :required="['reschedule','complete'].includes(visitAction)" :disabled="!['reschedule','complete'].includes(visitAction)"></label>
                                <label class="block text-sm font-semibold">End<input class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" type="datetime-local" name="end" value="{{ $selectedAction ? old('end') : $booking->scheduled_end_at?->format('Y-m-d\TH:i') }}" :required="['reschedule','complete'].includes(visitAction)" :disabled="!['reschedule','complete'].includes(visitAction)"></label>
                            </div>
                            <label class="block text-sm font-semibold" x-show="visitAction === 'complete'">Unpaid break (minutes)<input class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" type="number" name="break_minutes" min="0" value="{{ $selectedAction ? old('break_minutes', 0) : 0 }}"></label>
                            <label class="block text-sm font-semibold">Reason / evidence<textarea class="mt-2 block w-full rounded-xl border px-3 py-2 text-sm font-normal focus:border-[#23483F] focus:ring-[#23483F]" name="reason" required minlength="5" maxlength="2000" rows="3" placeholder="Record what was agreed or verified">{{ $selectedAction ? old('reason') : '' }}</textarea></label>
                            <div class="flex flex-wrap gap-3"><button class="hc-primary-button" x-text="(@js($actions))[visitAction] || 'Save'">Save</button><button type="button" class="hc-secondary-button" @click="visitAction = ''">Keep unchanged</button></div>
                        </form>
                    @endif
                    @if($careRequest->staff_managed)@include('customer-care.partials.visit-proposals')@endif
                </article>
            @empty
                <div class="hc-care-soft p-8 text-center"><h3 class="text-lg font-semibold">Your first visit starts here</h3><p class="hc-care-subtitle">Hire a caregiver to schedule care.</p><a class="hc-care-text-link mt-2" href="{{ route('customer-care.show', ['careRequest' => $careRequest, 'tab' => 'caregivers']) }}">Find a caregiver</a></div>
            @endforelse
        </div>
        <div class="mt-5">{{ $bookings->links() }}</div>
    </section>
</fieldset>
