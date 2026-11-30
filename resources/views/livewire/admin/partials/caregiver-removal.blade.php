@if($removableBookings->isNotEmpty() || $removalBooking)
    <section class="rounded-xl border border-slate-200 bg-white p-4 sm:p-5" aria-labelledby="caregiver-removal-heading">
        <h2 id="caregiver-removal-heading" class="text-lg font-semibold text-slate-900">Upcoming caregiver bookings</h2>
        <p class="mt-1 text-sm text-slate-600">Remove a caregiver and open the care for a replacement. Past visits keep their history.</p>
        @if($removalBooking)
            <form wire:submit="removeCaregiver" class="mt-4 space-y-4 rounded-xl border border-amber-200 bg-amber-50 p-4">
                <p class="font-semibold text-slate-900">Remove {{ $removalBooking->caregiver?->name }} from booking #{{ $removalBooking->id }}</p>
                @if($removalBooking->care_plan_id)
                    <fieldset class="space-y-2 text-sm text-slate-800">
                        <legend class="mb-2 font-semibold">Which visits?</legend>
                        <label class="flex items-start gap-2"><input type="radio" wire:model="removalScope" value="visit" class="mt-0.5"><span>This visit only — the other recurring visits stay assigned.</span></label>
                        <label class="flex items-start gap-2"><input type="radio" wire:model="removalScope" value="upcoming" class="mt-0.5"><span>All upcoming visits with this caregiver — end this agreement and reopen the remaining schedule.</span></label>
                    </fieldset>
                @else
                    <p class="text-sm text-slate-700">The one-time job will reopen for another caregiver.</p>
                @endif
                <div>
                    <label for="caregiver-removal-reason" class="block text-sm font-semibold text-slate-800">Reason</label>
                    <textarea id="caregiver-removal-reason" wire:model="removalReason" rows="2" maxlength="1000" required class="mt-1 w-full rounded-lg border-slate-300" placeholder="Why is a replacement needed?"></textarea>
                    <x-input-error :messages="$errors->get('removalReason')" class="mt-1" />
                    <x-input-error :messages="$errors->get('removalScope')" class="mt-1" />
                </div>
                <p class="text-sm text-slate-700">Unused payment authorizations or reserved care hours are released. The caregiver is notified; family notifications follow the request's existing settings.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" wire:loading.attr="disabled" wire:target="removeCaregiver" wire:confirm="Remove this caregiver from the selected visits and reopen the care for a replacement?" class="rounded-lg bg-rose-700 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-800 disabled:opacity-50">Remove caregiver &amp; reopen job</button>
                    <button type="button" wire:click="cancelCaregiverRemoval" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Keep caregiver</button>
                </div>
            </form>
        @endif
        <div class="mt-4 divide-y divide-slate-100">
            @foreach($removableBookings as $visit)
                <div class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between" wire:key="removal-visit-{{ $visit->id }}">
                    <div><p class="font-semibold text-slate-900">{{ $visit->caregiver?->name }} <span class="text-sm font-normal text-slate-500">· Booking #{{ $visit->id }}</span></p><p class="text-sm text-slate-600">{{ $visit->scheduled_start_at->copy()->timezone($visit->carePlan?->timezone ?: config('app.timezone'))->format('D, M j, Y · g:i A T') }} · {{ $visit->care_plan_id ? 'Recurring care' : 'One-time visit' }}</p></div>
                    <button type="button" wire:click="startCaregiverRemoval({{ $visit->id }})" class="rounded-lg border border-rose-200 px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50">Remove caregiver</button>
                </div>
            @endforeach
        </div>
        {{ $removableBookings->links() }}
    </section>
@endif
