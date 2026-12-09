<section class="rounded-xl border border-slate-200 bg-slate-50 p-4" aria-labelledby="caregiver-personal-details-{{ $caregiverUserId }}">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 id="caregiver-personal-details-{{ $caregiverUserId }}" class="text-sm font-semibold text-slate-900">Personal details</h3>
            <p class="mt-1 text-xs leading-5 text-slate-600">Use the gender provided by the caregiver. Changes are recorded in the admin history.</p>
        </div>
        <dl class="text-sm"><dt class="text-xs text-slate-500">Age</dt><dd class="mt-1 font-semibold text-slate-900">{{ $age !== null ? $age.' years old' : 'Not provided' }}</dd></dl>
    </div>
    <form wire:submit="saveGender" class="mt-4 space-y-3">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <div class="min-w-0 flex-1">
                <label for="caregiver-gender-{{ $caregiverUserId }}" class="mb-1.5 block text-sm font-semibold text-slate-900">Gender</label>
                <select id="caregiver-gender-{{ $caregiverUserId }}" wire:model="gender" class="min-h-11 w-full rounded-lg border-slate-300 bg-white text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                    <option value="">Not provided</option>
                    @foreach($genderOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="saveGender,reloadGender" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-[#23483F] px-4 py-2 text-sm font-semibold text-white hover:bg-[#19392F] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2 disabled:opacity-60">Save gender</button>
        </div>
        <x-input-error :messages="$errors->get('gender')" />
        @error('genderConflict')
            <div role="alert" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                <p>{{ $message }}</p>
                <button type="button" wire:click="reloadGender" wire:loading.attr="disabled" class="mt-2 font-semibold underline underline-offset-2">Reload current details</button>
            </div>
        @enderror
        @if($notice)<p role="status" class="text-sm text-emerald-800">{{ $notice }}</p>@endif
    </form>
</section>
