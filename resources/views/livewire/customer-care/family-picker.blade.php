<div
    x-data="{ adding: @js((bool) old('family_picker')), creating: @js((bool) old('family_picker_create')) }"
    x-init="if (adding || $wire.createRequest !== null) $nextTick(() => $refs.dialog.showModal())"
    x-on:pick-family.window="
        adding = false
        creating = $event.detail.create
        $wire.open(creating)
        $nextTick(() => $refs.dialog.showModal())
    "
>
    <dialog x-ref="dialog" wire:ignore.self class="cs-family-picker" aria-labelledby="family-picker-heading" x-on:click.self="$el.close()">
        <div class="cfp-content">
            <header>
                <h2 id="family-picker-heading" x-text="adding ? 'Create a family account' : (creating ? 'New request' : 'Families')">Families</h2>
                <button class="cfp-close" type="button" aria-label="Close" x-on:click="$refs.dialog.close()">
                    <x-shared-care-icon name="close" />
                </button>
            </header>
            <div x-show="!adding">
                <p x-text="creating ? 'Choose the family this request is for.' : 'Open an account to manage care or add prepaid hours.'"></p>
                <label class="cfp-search">
                    <x-shared-care-icon name="search" />
                    <input type="search" aria-label="Search families" placeholder="Search name, email or phone"
                           wire:model.live.debounce.300ms="search" x-ref="search" maxlength="120" autocomplete="off" autofocus>
                </label>
                <div class="cfp-results" aria-live="polite">
                    <p wire:loading.delay role="status">Finding families…</p>
                    <div wire:loading.attr="inert" wire:loading.class="invisible">
                        @if ($families)
                            @forelse ($families as $family)
                                <a wire:key="family-{{ $family->id }}" href="{{ route($createRequest ? 'customer-care.create' : 'customer-care.customer', $family) }}">
                                    <span class="cfp-avatar" aria-hidden="true">{{ str($family->name)->squish()->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('') }}</span>
                                    <span>
                                        <strong>{{ $family->name }}</strong>
                                        <x-care-assistance-badge :active="($family->activeFamilyAccountMembership?->familyAccount ?? $family->ownedFamilyAccount)?->careAssistance !== null" />
                                        <small>{{ $family->email }}@if ($family->phone) · {{ $family->phone }}@endif</small>
                                    </span>
                                    <x-shared-care-icon name="right" />
                                </a>
                            @empty
                                <p>No matching families.</p>
                            @endforelse
                            @if ($families->hasPages())
                                <nav aria-label="Family results">
                                    <button type="button" wire:click="previousPage('families')" @disabled($families->onFirstPage())>Previous</button>
                                    <span>Page {{ $families->currentPage() }}</span>
                                    <button type="button" wire:click="nextPage('families')" @disabled(! $families->hasMorePages())>Next</button>
                                </nav>
                            @endif
                        @endif
                    </div>
                </div>
                <button type="button" class="cfp-add" x-on:click="adding = true; $nextTick(() => $refs.name.focus())">
                    <x-shared-care-icon name="plus" /> Create a family account
                </button>
            </div>
            <form x-show="adding" wire:ignore method="POST" action="{{ route('customer-care.customers.store') }}">
                @csrf
                <input type="hidden" name="family_picker" value="1">
                <template x-if="creating">
                    <input type="hidden" name="family_picker_create" value="1">
                </template>
                <p>No invitation or access email will be sent.</p>
                @if (old('family_picker') && $errors->any())
                    <div role="alert">{{ $errors->first() }}</div>
                @endif
                <label>Name<input name="name" x-ref="name" required maxlength="255" value="{{ old('name') }}"></label>
                <label>Email<input name="email" type="email" required maxlength="255" value="{{ old('email') }}"></label>
                <label>Phone (optional)<input name="phone" type="tel" maxlength="50" value="{{ old('phone') }}"></label>
                <div class="cfp-actions">
                    <button type="button" x-on:click="
                        adding = false
                        if ($wire.createRequest === null) $wire.open(creating)
                        $nextTick(() => $refs.search.focus())
                    ">Back to families</button>
                    <button type="submit">Create account</button>
                </div>
            </form>
        </div>
    </dialog>
</div>
