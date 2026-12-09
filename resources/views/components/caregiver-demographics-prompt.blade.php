@props(['profile'])

@if ($profile?->status === 'active' && ! $profile->demographicsAreAnswered())
    <aside aria-label="Profile details reminder" class="rounded-2xl border border-[#D8E7DF] bg-[#F4FAF6] p-4 sm:p-5"
        x-data="{
            visible: true,
            dismissKey: 'caregiver-demographics-dismissed-{{ $profile->user_id }}',
            init() { try { this.visible = localStorage.getItem(this.dismissKey) !== '1' } catch (e) {} },
            dismiss() { this.visible = false; try { localStorage.setItem(this.dismissKey, '1') } catch (e) {} }
        }"
        x-show="visible" x-cloak>
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="font-display text-lg font-semibold text-[#17313F]">Complete your profile details</h2>
                <p class="mt-1 text-sm leading-6 text-[#4B5B6B]">You can now add gender and age to your profile. Your date of birth stays private.</p>
                <p class="mt-1 text-xs text-[#607080]">You can keep working while you update these details.</p>
                <a href="{{ route('caregiver.profile.edit') }}#personal-details" wire:navigate class="mt-3 inline-flex min-h-11 items-center rounded-xl border border-[#CFE1D8] bg-white px-4 py-2 text-sm font-semibold text-[#23483F] hover:bg-[#EAF0E9] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2">Update profile details</a>
            </div>
            <button type="button" aria-label="Dismiss profile details reminder" class="flex size-10 shrink-0 items-center justify-center rounded-full text-xl text-[#607080] hover:bg-white focus:outline-none focus:ring-2 focus:ring-[#23483F]"
                x-on:click="dismiss()">&times;</button>
        </div>
    </aside>
@endif
