<div class="flex flex-wrap items-center gap-2">
    <button type="button" class="hc-primary-button" wire:click="edit">Edit request</button>
    @if($bookings->isNotEmpty())
        <button type="button" class="hc-secondary-button" wire:click="startRemoval({{ $bookings->first()->id }})">Remove caregiver</button>
    @endif
    @if($panel !== '')
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3 sm:p-6" x-data x-trap.inert.noscroll="true" @keydown.escape.window="$wire.close()">
            <section role="dialog" aria-modal="true" aria-labelledby="staff-action-title" class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white p-5 text-left shadow-xl sm:p-7">
                <div class="flex items-start justify-between gap-4">
                    <h2 id="staff-action-title" class="text-xl font-semibold">{{ $panel === 'remove' ? 'Remove caregiver' : ($panel === 'schedule' ? 'Edit visit' : 'Edit request') }}</h2>
                    <button type="button" class="hc-care-text-link" wire:click="close" aria-label="Close panel">Close</button>
                </div>
                @if($errors->any())<div role="alert" class="my-4 rounded-xl bg-red-50 p-3 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <form wire:submit="{{ $panel === 'remove' ? 'removeCaregiver' : 'save' }}" class="mt-5 flex min-h-0 flex-col">
                    <div class="space-y-5 overflow-y-auto">
                    @if($selectedBooking)
                        @if($panel === 'remove' && $bookings->count() > 1)
                            <label class="block text-sm font-semibold">Caregiver / visit
                                <select class="mt-1 w-full rounded-lg border-gray-300" wire:change="startRemoval($event.target.value)">
                                    @foreach($bookings as $visit)<option value="{{ $visit->id }}" @selected($visit->id === $bookingId)>{{ $visit->caregiver?->name }} · {{ $visit->scheduled_start_at->format('D, M j · g:i A') }}</option>@endforeach
                                </select>
                            </label>
                        @else
                            <p class="font-semibold">{{ $selectedBooking->caregiver?->name }} · {{ $selectedBooking->scheduled_start_at->format('D, M j · g:i A') }}</p>
                        @endif
                        @if($selectedBooking->care_plan_id)
                            <fieldset class="flex flex-wrap gap-4 text-sm"><legend class="mb-2 font-semibold">Apply to</legend>
                                <label><input type="radio" wire:model.live="scope" value="visit"> This visit only</label>
                                <label><input type="radio" wire:model.live="scope" value="upcoming"> All upcoming visits with this caregiver</label>
                            </fieldset>
                        @endif
                    @endif
                    @if($panel === 'remove')
                        <p class="text-sm text-gray-600">{{ in_array($selectedBooking?->status, ['in_progress', 'paused']) ? 'End this visit now, keep the time already worked, and reopen the remaining care.' : 'The caregiver will be informed and the selected care will reopen for a replacement.' }}</p>
                        @if($scope === 'upcoming')<p class="text-sm font-semibold">{{ $bookings->where('care_plan_id', $selectedBooking->care_plan_id)->count() }} scheduled or active visits affected. Future visits in this agreement will also be unassigned.</p>@endif
                        <label class="block text-sm font-semibold">Note <span class="font-normal text-gray-500">(optional)</span><textarea wire:model="note" rows="2" maxlength="1000" class="mt-1 w-full rounded-lg border-gray-300"></textarea></label>
                    @else
                        @if($panel === 'edit')
                            <div class="grid gap-4 sm:grid-cols-2">
                                @foreach(['title' => 'Request title', 'recipient_name' => 'Care recipient', 'address_line1' => 'Street address', 'address_line2' => 'Apartment / unit', 'city' => 'City', 'state' => 'State', 'zip' => 'ZIP code'] as $field => $label)
                                    <label class="block text-sm font-semibold">{{ $label }}<input wire:model="form.{{ $field }}" class="mt-1 w-full rounded-lg border-gray-300" @if($field !== 'address_line2') required @endif></label>
                                @endforeach
                            </div>
                            @foreach(['scope_of_work' => 'Care needed', 'care_notes' => 'Care notes', 'home_access_notes' => 'Home access'] as $field => $label)
                                <label class="block text-sm font-semibold">{{ $label }}<textarea wire:model="form.{{ $field }}" rows="2" class="mt-1 w-full rounded-lg border-gray-300" @if($field === 'scope_of_work') required @endif></textarea></label>
                            @endforeach
                            <fieldset><legend class="mb-2 text-sm font-semibold">Services</legend><div class="grid gap-2 sm:grid-cols-2">@foreach($tasks as $task)<label class="text-sm"><input type="checkbox" wire:model="form.tasks" value="{{ $task->id }}"> {{ $task->name }}</label>@endforeach</div></fieldset>
                            <fieldset class="rounded-xl border bg-[#F3F7F3] p-4">
                                <legend class="px-1 text-sm font-semibold">Caregiver pay · CS only</legend>
                                @if($requestItem->isRecurring() && ! in_array($requestItem->status, ['draft', 'open']))
                                    <p class="text-sm">Care is already assigned. Use Caregiver pay on the dated visit to change its pay.</p>
                                @else
                                    <label class="block text-sm font-semibold">Gross hourly rate (USD)
                                        <input wire:model="caregiverHourlyRate" type="number" min="0.01" step="0.01" inputmode="decimal" placeholder="Use standard rate" class="mt-1 block w-full rounded-lg border-gray-300 sm:max-w-xs">
                                    </label>
                                    <p class="mt-2 text-sm">Hidden from families. The family's price stays the same. Blank uses the applicable standard or Care Assistance rate.</p>
                                    <p class="mt-1 text-sm text-gray-600">{{ $requestItem->isRecurring() ? 'This is the starting rate for new caregiver offers. Existing care assignments and dated visits keep their agreed pay. Higher offers already made to caregivers are honored.' : 'Higher offers already made to caregivers are honored. Accepted visit pay cannot be reduced.' }}</p>
                                @endif
                            </fieldset>
                        @endif
                        <div class="border-t pt-4">
                            @if($panel === 'edit' && $canChangeType)<label class="mb-3 block text-sm font-semibold">Care type<select wire:model.live="form.request_type" class="mt-1 block w-full rounded-lg border-gray-300"><option value="one_time">One-time visit</option><option value="recurring">Recurring care</option></select></label>@endif
                            <p class="mb-3 text-sm font-semibold">Schedule · {{ $scope === 'upcoming' ? ($selectedBooking?->carePlan?->timezone ?? config('app.timezone')) : config('app.timezone') }}</p>
                            @if(($panel === 'edit' && ($form['request_type'] ?? '') === 'recurring') || ($panel === 'schedule' && $scope === 'upcoming'))
                                @foreach($form['slots'] ?? [] as $index => $slot)
                                    <div class="mb-3 flex flex-wrap items-end gap-2" wire:key="staff-schedule-{{ $index }}">
                                        <label class="text-sm">Day<select wire:model="form.slots.{{ $index }}.day" class="block rounded-lg border-gray-300">@foreach(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $day => $name)<option value="{{ $day }}">{{ $name }}</option>@endforeach</select></label>
                                        <label class="text-sm">Start<input type="time" wire:model="form.slots.{{ $index }}.start_time" class="block rounded-lg border-gray-300" required></label>
                                        <label class="text-sm">End<input type="time" wire:model="form.slots.{{ $index }}.end_time" class="block rounded-lg border-gray-300" required></label>
                                        <button type="button" wire:click="removeDay({{ $index }})" class="hc-care-text-link py-2" aria-label="Remove day {{ $index + 1 }}">Remove</button>
                                    </div>
                                @endforeach
                                @if(count($form['slots'] ?? []) < 7)<button type="button" class="hc-care-text-link mb-3" wire:click="addDay">+ Add day</button>@endif
                                <div class="grid gap-4 sm:grid-cols-2"><label class="text-sm">Starts on<input type="date" wire:model="form.starts_on" class="mt-1 block w-full rounded-lg border-gray-300" required></label><label class="text-sm">Ends on (optional)<input type="date" wire:model="form.ends_on" class="mt-1 block w-full rounded-lg border-gray-300"></label></div>
                                <p class="mt-2 text-sm text-gray-500">Changes apply to upcoming care. Completed and active visits keep their recorded times.</p>
                            @else
                                <div class="grid gap-4 sm:grid-cols-2"><label class="text-sm">Start<input type="datetime-local" wire:model="form.start" class="mt-1 block w-full rounded-lg border-gray-300" required></label><label class="text-sm">End<input type="datetime-local" wire:model="form.end" class="mt-1 block w-full rounded-lg border-gray-300" required></label></div>
                            @endif
                        </div>
                    @endif
                    </div>
                    <div class="mt-5 flex shrink-0 flex-wrap gap-3 border-t bg-white pt-3">
                        <button class="hc-primary-button disabled:opacity-50" wire:loading.attr="disabled" wire:target="save,removeCaregiver">{{ $panel === 'remove' ? (in_array($selectedBooking?->status, ['in_progress', 'paused']) ? 'End visit & reopen care' : 'Remove caregiver & reopen job') : 'Save changes' }}</button>
                        <button type="button" class="hc-secondary-button" wire:click="close">Cancel</button>
                        <span wire:loading wire:target="save,removeCaregiver" class="self-center text-sm">Saving…</span>
                    </div>
                </form>
            </section>
        </div>
    @endif
</div>
