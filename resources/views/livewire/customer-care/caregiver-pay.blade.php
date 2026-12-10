<div>
    @if($request && (! $request->isRecurring() || in_array($request->status, ['draft', 'open'])))
        <button type="button" class="hc-secondary-button" wire:click="edit">Caregiver pay</button>
    @elseif($request?->caregiver_pay_override_cents !== null)
        <span class="text-sm">Starting caregiver pay: ${{ number_format($request->caregiver_pay_override_cents / 100, 2) }}/hour gross</span>
    @endif
    @if($open && $target)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3 sm:p-6" x-data x-trap.inert.noscroll="true" @keydown.escape.window="$wire.set('open', false)">
            <section role="dialog" aria-modal="true" aria-labelledby="caregiver-pay-title" class="flex max-h-[90vh] w-full max-w-xl flex-col overflow-hidden rounded-2xl bg-white p-5 text-left shadow-xl sm:p-7">
                <div class="flex items-center justify-between gap-3"><h2 id="caregiver-pay-title" class="text-xl font-semibold">Caregiver pay</h2><button type="button" class="hc-care-text-link" wire:click="$set('open', false)">Close</button></div>
                <p class="mt-2 text-sm">{{ $target instanceof \App\Models\CareRequest && $target->isRecurring() ? 'Starting rate for new caregiver offers on this recurring request.' : (($target->scheduled_start_at ?? $target->requested_start_at)?->format('D, M j · g:i A').' · This visit only') }}</p>
                <form wire:submit="save" class="mt-5 flex min-h-0 flex-col">
                    <div class="space-y-4 overflow-y-auto">
                        @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                        <p class="text-sm">Current gross rate: <strong>${{ number_format($current['caregiver_gross_rate_cents'] / 100, 2) }}/hour</strong></p>
                        @if($readOnly)<p class="rounded-xl bg-gray-100 p-3 text-sm">This visit keeps its recorded pay. Ask the payment administrator to review any correction.</p>@endif
                        <label class="block text-sm font-semibold">Gross hourly rate (USD)<input wire:model.live.debounce.250ms="amount" type="number" min="0.01" step="0.01" inputmode="decimal" placeholder="{{ number_format($current['standard_rate_cents'] / 100, 2, '.', '') }}" class="mt-1 w-full rounded-lg border-gray-300" @disabled($readOnly)></label>
                        @unless($readOnly)<div class="flex flex-wrap items-center gap-2 text-sm"><button type="button" class="hc-care-text-link" wire:click="standard">Use standard rate</button><span>Blank uses the applicable standard or Care Assistance rate: ${{ number_format($current['standard_rate_cents'] / 100, 2) }}/hour.</span></div>@endunless
                        <dl class="space-y-2 rounded-xl bg-[#F3F7F3] p-4 text-sm">
                            <div class="flex justify-between gap-4"><dt>Estimated caregiver gross</dt><dd class="font-semibold">${{ number_format($quote['caregiver_gross_amount_cents'] / 100, 2) }}</dd></div>
                            <div class="flex justify-between gap-4"><dt>Family price · unchanged</dt><dd class="font-semibold">${{ number_format($quote['total_charge_cents'] / 100, 2) }}</dd></div>
                            <div class="flex justify-between gap-4"><dt>{{ $quote['platform_contribution_cents'] > 0 ? 'Estimated LoLo contribution' : 'Estimated LoLo margin' }}</dt><dd class="font-semibold">${{ number_format(abs($quote['platform_margin_cents']) / 100, 2) }}</dd></div>
                        </dl>
                        <p class="text-sm text-gray-600">Estimates use {{ $quote['worked_minutes'] }} scheduled minutes. Final pay follows approved care time. {{ $quote['caregiver_fee_policy'] === \App\Models\CarePricingAgreement::PLATFORM_PAYS_PROCESSING ? 'LoLo covers processing fees; those fees also affect the final LoLo contribution or margin.' : 'The existing payment-processing deductions apply to caregiver gross pay.' }}</p>
                        <p class="text-sm text-gray-600">{{ $bookingId ? 'This change applies to the assigned caregiver for this entire visit, including time already worked. Accepted pay cannot be reduced.' : 'This is the advertised rate for this shift. Existing caregivers keep any higher rate already offered to them.' }}</p>
                        <a class="hc-care-text-link text-sm" href="{{ route('customer-care.caregiver-pay-guide') }}" target="_blank" rel="noopener">Caregiver pay guide</a>
                        <label class="block text-sm font-semibold">Internal note (optional)<textarea wire:model="note" maxlength="1000" rows="2" class="mt-1 w-full rounded-lg border-gray-300"></textarea></label>
                        @if($history->isNotEmpty())<details class="text-sm"><summary class="cursor-pointer font-semibold">Pay history</summary>@foreach($history as $change)<p class="mt-2">${{ number_format($change->previous_rate_cents / 100, 2) }} → ${{ number_format($change->rate_cents / 100, 2) }}/hour · {{ $change->actor_name ?? 'Staff' }} · {{ $change->created_at }}@if($change->note)<br>{{ $change->note }}@endif</p>@endforeach</details>@endif
                    </div>
                    <div class="mt-5 flex shrink-0 gap-3 border-t bg-white pt-3">@unless($readOnly)<button class="hc-primary-button disabled:opacity-50" wire:loading.attr="disabled" wire:target="save">Save</button>@endunless<button type="button" class="hc-secondary-button" wire:click="$set('open', false)">{{ $readOnly ? 'Close' : 'Cancel' }}</button><span wire:loading wire:target="save" class="self-center text-sm">Saving…</span></div>
                </form>
            </section>
        </div>
    @endif
</div>
