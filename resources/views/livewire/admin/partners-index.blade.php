<div class="hc-page py-7 sm:py-10" x-data x-on:partner-selected.window="$nextTick(() => { const panel = document.getElementById('partner-detail'); if (panel) { panel.focus({ preventScroll: true }); panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); } })">
    <header class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-[#66746D]">Partner network</p>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Partner directory</h1>
            <p class="mt-3 max-w-2xl text-sm leading-6 text-[#66746D]">Know your partners, the services they offer, and the communities they cover.</p>
        </div>
        <div x-data="{ copied: false, copyFailed: false }" class="flex shrink-0 flex-wrap items-center gap-3">
            <a href="{{ route('admin.partner-leads.index') }}" class="inline-flex min-h-11 items-center justify-center gap-3 rounded-xl border border-[#D9CEC0] bg-white/80 px-5 py-3 text-sm font-semibold text-[#23483F] transition hover:bg-[#EAF0E9] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2">View partner leads <span aria-hidden="true">&rarr;</span></a>
            <button type="button" x-on:click="copyFailed = false; navigator.clipboard ? navigator.clipboard.writeText(@js(route('partner.register'))).then(() => { copied = true; setTimeout(() => copied = false, 3000); }).catch(() => copyFailed = true) : copyFailed = true" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-[#23483F] px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-[#19392F] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2">
                <span x-text="copied ? 'Signup link copied' : 'Copy partner signup link'">Copy partner signup link</span>
            </button>
            <p class="sr-only" role="status" x-text="copied ? 'Partner signup link copied to clipboard.' : ''"></p>
            <div x-cloak x-show="copyFailed" class="mt-2 max-w-sm text-xs text-[#66746D]">
                Copy this link:
                <input readonly aria-label="Partner signup link" value="{{ route('partner.register') }}" class="mt-1 w-full rounded-lg border-[#D9CEC0] bg-white text-xs" x-on:focus="$el.select()">
            </div>
        </div>
    </header>

    @if(session('partnerImpersonationEnded'))
        <p role="status" class="mt-5 rounded-xl border border-[#D5DFD0] bg-[#E6F1E8] px-4 py-3 text-sm text-[#28553B]">{{ session('partnerImpersonationEnded') }}</p>
    @endif

    <div class="mt-7 grid grid-cols-2 gap-3 lg:grid-cols-4" aria-label="All partner counts">
        @foreach(['all' => 'All partners', ...$statusOptions] as $value => $label)
            <button type="button" wire:click="$set('status', '{{ $value }}')" aria-pressed="{{ $status === $value ? 'true' : 'false' }}" class="rounded-2xl border px-4 py-4 text-left transition focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2 {{ $status === $value ? 'border-[#23483F] bg-[#EAF0E9]' : 'border-[#E3D6C5] bg-white/80 hover:border-[#93A99D]' }}">
                <span class="block text-xs font-semibold text-[#66746D]">{{ $label }}</span>
                <span class="mt-1 block text-2xl font-semibold tabular-nums text-[#23483F]">{{ number_format($value === 'all' ? $totalPartners : ($counts[$value] ?? 0)) }}</span>
            </button>
        @endforeach
    </div>

    <section class="mt-6 rounded-2xl border border-[#E3D6C5] bg-white/85 p-4 sm:p-5" aria-label="Filter partners">
        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr]">
            <div>
                <label for="partner-search" class="mb-2 block text-xs font-semibold text-[#23483F]">Search partners</label>
                <input id="partner-search" type="search" wire:model.live.debounce.300ms="q" maxlength="200" placeholder="Business, contact, city, county or ZIP" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-[#FFFDFA] text-sm placeholder:text-[#7A847D] focus:border-[#23483F] focus:ring-[#23483F]">
            </div>
            <div>
                <label for="partner-category" class="mb-2 block text-xs font-semibold text-[#23483F]">Service category</label>
                <select id="partner-category" wire:model.live="category" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-[#FFFDFA] text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                    <option value="all">All services</option>
                    @foreach($categoryOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="partner-state" class="mb-2 block text-xs font-semibold text-[#23483F]">Coverage state</label>
                <select id="partner-state" wire:model.live="state" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-[#FFFDFA] text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                    <option value="all">All states</option>
                    @foreach($stateOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </div>
        </div>
        @if($q !== '' || $category !== 'all' || $state !== 'all' || $status !== 'all')
            <button type="button" wire:click="clearFilters" class="mt-3 min-h-9 text-xs font-semibold text-[#23483F] underline underline-offset-4">Clear filters</button>
        @endif
    </section>

    <div class="mt-6 grid items-start gap-6 {{ $selectedPartner ? 'xl:grid-cols-[minmax(0,1fr)_minmax(360px,0.8fr)]' : '' }}">
        <section class="min-w-0" aria-label="Partners">
            <div class="mb-3 flex items-center justify-between gap-3">
                <p class="text-sm font-semibold text-[#23483F]">{{ number_format($partners->total()) }} {{ $partners->total() === 1 ? 'partner' : 'partners' }}{{ $q !== '' || $category !== 'all' || $state !== 'all' || $status !== 'all' ? ' matching your filters' : '' }}</p>
                <span wire:loading.delay wire:target="q,category,state,status,clearFilters" class="text-xs text-[#66746D]" role="status">Updating...</span>
            </div>
            <div class="grid gap-3 {{ $selectedPartner ? '' : 'lg:grid-cols-2' }}">
                @forelse($partners as $partner)
                    @php($statusStyle = match ($partner->status) { 'approved' => 'bg-[#E6F1E8] text-[#28553B]', 'paused' => 'bg-[#F0EAE3] text-[#6B6257]', default => 'bg-[#FFF0DE] text-[#8A5425]' })
                    <button type="button" wire:key="partner-{{ $partner->id }}" wire:click="selectPartner({{ $partner->id }})" aria-label="View {{ $partner->business_name }}" aria-expanded="{{ $selectedId === $partner->id ? 'true' : 'false' }}" aria-controls="partner-detail" class="min-w-0 rounded-2xl border bg-white p-5 text-left shadow-sm transition hover:border-[#93A99D] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2 {{ $selectedId === $partner->id ? 'border-[#23483F] ring-1 ring-[#23483F]' : 'border-[#E3D6C5]' }}">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h2 class="break-words text-xl font-semibold text-[#23483F]">{{ $partner->business_name }}</h2>
                                <p class="mt-1 break-words text-sm text-[#66746D]">{{ $partner->contact_name }}</p>
                            </div>
                            <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusStyle }}">{{ $partner->statusLabel() }}</span>
                        </div>
                        <div class="mt-4 flex flex-wrap gap-1.5">
                            @foreach($partner->categoryLabels() as $label)
                                <span class="rounded-lg bg-[#F4F1EA] px-2.5 py-1 text-xs font-medium text-[#43594F]">{{ $label }}</span>
                            @endforeach
                        </div>
                        <p class="mt-4 break-words text-sm leading-6 text-[#66746D]">{{ $partner->coverageSummary() }}</p>
                        <div class="mt-4 flex items-center justify-between gap-3 border-t border-[#F0E9DF] pt-3 text-xs">
                            <span class="text-[#66746D]">Joined {{ $partner->submitted_at?->format('M j, Y') ?? $partner->created_at?->format('M j, Y') }}</span>
                            <span class="font-semibold text-[#23483F]">View profile <span aria-hidden="true">&rarr;</span></span>
                        </div>
                    </button>
                @empty
                    <div class="rounded-2xl border border-dashed border-[#D9CEC0] bg-white/70 px-6 py-14 text-center lg:col-span-2">
                        <h2 class="text-2xl font-semibold">{{ $totalPartners ? 'No partners match these filters' : 'Your partner network starts here' }}</h2>
                        <p class="mx-auto mt-3 max-w-md text-sm leading-6 text-[#66746D]">{{ $totalPartners ? 'Try another service or location, or clear your filters to see everyone.' : 'Share your partner signup link. New registrations will appear here with their services, coverage and contact details.' }}</p>
                        @if($totalPartners)<button type="button" wire:click="clearFilters" class="mt-5 min-h-11 rounded-xl border border-[#D9CEC0] bg-white px-5 py-2 text-sm font-semibold text-[#23483F]">Clear filters</button>@endif
                    </div>
                @endforelse
            </div>
            <div class="mt-5">{{ $partners->links() }}</div>
        </section>

        @if($selectedPartner)
            <aside id="partner-detail" tabindex="-1" aria-labelledby="partner-detail-title" class="min-w-0 scroll-mt-24 rounded-2xl border border-[#D9CEC0] bg-[#FFFDFA] shadow-sm focus:outline-none focus:ring-2 focus:ring-[#23483F]" wire:key="partner-detail-{{ $selectedPartner->id }}">
                <div class="flex items-start justify-between gap-4 border-b border-[#E8DED1] p-5 sm:p-6">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-[0.12em] text-[#66746D]">Partner profile</p>
                        <h2 id="partner-detail-title" class="mt-2 break-words text-2xl font-semibold">{{ $selectedPartner->business_name }}</h2>
                        @php($website = $selectedPartner->website)
                        @if($website && in_array(strtolower((string) parse_url($website, PHP_URL_SCHEME)), ['http', 'https'], true))
                            <a href="{{ $website }}" target="_blank" rel="noopener noreferrer" class="mt-2 inline-block break-all text-sm font-medium text-[#23483F] underline underline-offset-4">{{ parse_url($website, PHP_URL_HOST) ?: 'Visit website' }} <span aria-hidden="true">&nearr;</span><span class="sr-only"> (opens in a new tab)</span></a>
                        @endif
                    </div>
                    <button type="button" wire:click="closePartner" aria-label="Close partner profile" class="flex size-10 shrink-0 items-center justify-center rounded-full border border-[#E3D6C5] text-xl text-[#66746D] hover:bg-[#F4F1EA] focus:outline-none focus:ring-2 focus:ring-[#23483F]">&times;</button>
                </div>
                <div class="space-y-6 p-5 sm:p-6">
                    <section aria-label="Partner account access" class="rounded-xl border border-[#D5DFD0] bg-[#F0F5EA] p-4">
                        <div class="flex items-start gap-3">
                            <span class="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-full bg-[#E1EAD9] text-[#45633D]" aria-hidden="true"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M14 4h5a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-5M4 12h11m-4-4 4 4-4 4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                            <div class="min-w-0"><h3 class="text-sm font-semibold text-[#23483F]">Open their workspace</h3><p class="mt-1 text-xs leading-5 text-[#66746D]">See this partner’s dashboard, leads and billing. A banner lets you return to admin.</p></div>
                        </div>
                        @if($canImpersonatePartner)
                            <form method="POST" action="{{ route('admin.partners.impersonate', $selectedPartner->id) }}" data-partner-session-handoff class="mt-3">
                                @csrf
                                <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center gap-3 rounded-xl border border-[#809775] bg-white/80 px-4 py-2.5 text-sm font-semibold text-[#23483F] transition hover:bg-white focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2">Sign in as partner <span aria-hidden="true">&rarr;</span></button>
                            </form>
                        @else
                            <p class="mt-3 text-xs leading-5 text-[#66746D]">Sign-in is unavailable because this partner’s account is not active.</p>
                        @endif
                    </section>
                    <section aria-labelledby="partner-credit-title" class="rounded-xl border border-[#E3D6C5] bg-white p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div><p class="text-[10px] font-semibold uppercase tracking-[0.12em] text-[#8A705C]">Admin grant</p><h3 id="partner-credit-title" class="mt-1 text-xl font-semibold text-[#23483F]">Lead credits</h3></div>
                            <div class="text-right"><strong class="block text-2xl font-semibold tabular-nums text-[#23483F]">{{ number_format($availableLeadCredits) }}</strong><span class="text-[11px] text-[#66746D]">available credits</span></div>
                        </div>
                        <p class="mt-2 text-xs leading-5 text-[#66746D]">Add credits for a trial, adjustment or agreed allocation. No charge or invoice is created.</p>
                        @if(session('partnerCreditsGranted'))
                            <p role="status" class="mt-4 rounded-xl bg-[#E6F1E8] px-3 py-2 text-sm text-[#28553B]">{{ session('partnerCreditsGranted') }}</p>
                        @endif
                        @if($canGrantLeadCredits)
                        <form wire:submit="grantLeadCredits" class="mt-4 space-y-4">
                            <div>
                                <label for="partner-credit-quantity" class="mb-2 block text-sm font-semibold text-[#23483F]">Credits to add</label>
                                <input id="partner-credit-quantity" type="number" wire:model="creditQuantity" min="1" max="100000" step="1" required inputmode="numeric" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-[#FFFDFA] text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                                <x-input-error :messages="$errors->get('creditQuantity')" class="mt-2" />
                            </div>
                            <div>
                                <label for="partner-credit-reason" class="mb-2 block text-sm font-semibold text-[#23483F]">Internal reason</label>
                                <textarea id="partner-credit-reason" wire:model="creditReason" rows="3" maxlength="1000" required placeholder="For example: 25 introductory credits agreed with the partner" aria-describedby="partner-credit-reason-help" class="w-full rounded-xl border-[#D9CEC0] bg-[#FFFDFA] text-sm placeholder:text-[#7A847D] focus:border-[#23483F] focus:ring-[#23483F]"></textarea>
                                <p id="partner-credit-reason-help" class="mt-1 text-xs leading-5 text-[#66746D]">Recorded with your name and the date. Visible only to admins.</p>
                                <x-input-error :messages="$errors->get('creditReason')" class="mt-2" />
                            </div>
                            @if($errors->has('creditGrant'))
                                <div role="alert" class="rounded-xl bg-[#FFF0DE] px-3 py-2 text-sm text-[#8A5425]">{{ $errors->first('creditGrant') }}</div>
                            @endif
                            <button type="submit" wire:loading.attr="disabled" wire:target="grantLeadCredits" class="inline-flex min-h-11 w-full items-center justify-center gap-3 rounded-xl bg-[#23483F] px-5 py-3 text-sm font-semibold text-white transition hover:bg-[#19392F] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2 disabled:opacity-60">
                                <span wire:loading.remove wire:target="grantLeadCredits">Add lead credits <span aria-hidden="true">+</span></span>
                                <span wire:loading wire:target="grantLeadCredits">Adding credits...</span>
                            </button>
                        </form>
                        @else
                            <p class="mt-4 rounded-xl bg-[#F4F1EA] p-3 text-xs leading-5 text-[#66746D]">Credits can be added when this partner’s account is active.</p>
                        @endif
                        @if($manualCreditGrants->isNotEmpty())
                            <details class="mt-5 border-t border-[#E8DED1] pt-4">
                                <summary class="cursor-pointer text-xs font-semibold text-[#23483F] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2">Recent manual grants</summary>
                                <ol class="mt-3 space-y-3" aria-label="Manual lead credit history">
                                    @foreach($manualCreditGrants as $grant)
                                        <li wire:key="partner-credit-grant-{{ $grant->id }}" class="rounded-xl border border-[#E8DED1] bg-[#FAF8F2] p-3">
                                            <div class="flex flex-wrap items-center justify-between gap-2"><strong class="text-sm tabular-nums text-[#28553B]">+{{ number_format($grant->quantity) }} {{ (int) $grant->quantity === 1 ? 'credit' : 'credits' }}</strong><time class="text-[11px] text-[#66746D]" datetime="{{ $grant->granted_at?->toIso8601String() }}">{{ $grant->granted_at?->format('M j, Y · g:i a') }}</time></div>
                                            <p class="mt-1 break-words text-xs text-[#66746D]">{{ $grant->adminGrantedBy?->name ?: 'Former admin' }} · {{ number_format($grant->used_quantity) }} used</p>
                                            <p class="mt-2 whitespace-pre-line break-words text-xs leading-5 text-[#56665D]">{{ $grant->grant_reason }}</p>
                                        </li>
                                    @endforeach
                                </ol>
                                @if($manualCreditGrants->count() === 20)
                                    <p class="mt-3 text-xs text-[#66746D]">Showing the 20 most recent manual grants.</p>
                                @endif
                            </details>
                        @endif
                    </section>
                    @if($selectedPartner->description)
                        <p class="whitespace-pre-line break-words text-sm leading-6 text-[#56665D]">{{ $selectedPartner->description }}</p>
                    @endif
                    <section aria-label="Main contact">
                        <h3 class="text-sm font-semibold">Main contact</h3>
                        <p class="mt-2 break-words text-sm text-[#56665D]">{{ $selectedPartner->contact_name }}</p>
                        <a href="mailto:{{ $selectedPartner->contact_email }}" class="mt-1 block break-all text-sm text-[#23483F] underline underline-offset-4">{{ $selectedPartner->contact_email }}</a>
                        <a href="tel:{{ preg_replace('/[^0-9+]/', '', $selectedPartner->contact_phone) }}" class="mt-2 block text-sm text-[#23483F] underline underline-offset-4">{{ $selectedPartner->contact_phone }}</a>
                    </section>
                    <section aria-label="Services and coverage">
                        <h3 class="text-sm font-semibold">Services</h3>
                        <div class="mt-2 flex flex-wrap gap-1.5">@foreach($selectedPartner->categoryLabels() as $label)<span class="rounded-lg bg-[#EAF0E9] px-2.5 py-1 text-xs font-medium text-[#23483F]">{{ $label }}</span>@endforeach</div>
                        <h3 class="mt-5 text-sm font-semibold">Coverage</h3>
                        <p class="mt-2 break-words text-sm leading-6 text-[#56665D]">{{ implode(', ', $selectedPartner->coverageStateLabels()) }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-sm leading-6 text-[#56665D]">{{ $selectedPartner->coverage_type === 'entire_states' ? 'Entire selected states' : $selectedPartner->coverage_areas }}</p>
                    </section>
                    @if($selectedPartner->customer_notes)
                        <section aria-label="Customers served">
                            <h3 class="text-sm font-semibold">Customers served</h3>
                            <p class="mt-2 whitespace-pre-line break-words text-sm leading-6 text-[#56665D]">{{ $selectedPartner->customer_notes }}</p>
                        </section>
                    @endif
                    <form wire:submit="savePartner" class="space-y-4 border-t border-[#E8DED1] pt-5">
                        <div>
                            <label for="partner-review-status" class="mb-2 block text-sm font-semibold text-[#23483F]">Partner status</label>
                            <select id="partner-review-status" wire:model="partnerStatus" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-white text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                                @foreach($statusOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                            </select>
                            <x-input-error :messages="$errors->get('partnerStatus')" class="mt-2" />
                        </div>
                        <div>
                            <label for="partner-internal-notes" class="mb-2 block text-sm font-semibold text-[#23483F]">Internal notes</label>
                            <textarea id="partner-internal-notes" wire:model="internalNotes" rows="4" maxlength="5000" placeholder="Conversation notes, next steps, or details for your team" aria-describedby="partner-notes-help" class="w-full rounded-xl border-[#D9CEC0] bg-white text-sm placeholder:text-[#7A847D] focus:border-[#23483F] focus:ring-[#23483F]"></textarea>
                            <p id="partner-notes-help" class="mt-1 text-xs text-[#66746D]">Visible only to admins.</p>
                            <x-input-error :messages="$errors->get('internalNotes')" class="mt-2" />
                        </div>
                        @if(session('partnerSaved'))<p role="status" class="rounded-xl bg-[#E6F1E8] px-3 py-2 text-sm text-[#28553B]">{{ session('partnerSaved') }}</p>@endif
                        <button type="submit" wire:loading.attr="disabled" wire:target="savePartner" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl bg-[#23483F] px-5 py-3 text-sm font-semibold text-white transition hover:bg-[#19392F] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2 disabled:opacity-60">
                            <span wire:loading.remove wire:target="savePartner">Save changes</span>
                            <span wire:loading wire:target="savePartner">Saving...</span>
                        </button>
                    </form>
                    <section aria-labelledby="partner-delivery-title" class="border-t border-[#E8DED1] pt-5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 id="partner-delivery-title" class="text-xl font-semibold text-[#23483F]">Send a lead</h3>
                            <span class="rounded-full bg-[#EAF0E9] px-3 py-1 text-xs font-semibold text-[#23483F]">{{ number_format($availableLeadCredits) }} {{ $availableLeadCredits === 1 ? 'credit' : 'credits' }} available</span>
                        </div>
                        <p class="mt-2 text-sm leading-6 text-[#66746D]">Each contact can be sent to one partner per service. Sending a lead uses one available credit.</p>
                        @if(session('partnerLeadSent'))<p role="status" class="mt-3 rounded-xl bg-[#E6F1E8] px-3 py-2 text-sm text-[#28553B]">{{ session('partnerLeadSent') }}</p>@endif
                        @if($selectedPartner->status !== 'approved')
                            <p class="mt-4 rounded-xl bg-[#F4F1EA] p-3 text-sm text-[#66746D]">Approve this partner and save their status before sending leads.</p>
                        @elseif($availableLeadCredits < 1)
                            <p class="mt-4 rounded-xl bg-[#F4F1EA] p-3 text-sm text-[#66746D]">This partner needs available credits before you can send a lead.</p>
                        @else
                            <form wire:submit="assignLead" class="mt-4 space-y-4">
                                @if(!$selectedAssignmentLead)
                                    <div>
                                        <label for="partner-lead-search" class="mb-2 block text-sm font-semibold text-[#23483F]">Find a family lead</label>
                                        <input id="partner-lead-search" type="search" wire:model.live.debounce.300ms="leadSearch" maxlength="150" placeholder="Name, email, phone, location or lead ID" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-white text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                                        <p class="mt-1 text-xs text-[#66746D]">Search by ID or enter at least two characters. Up to eight matches are shown.</p>
                                        @if(mb_strlen(trim($leadSearch)) >= 2 || ctype_digit(trim($leadSearch)))
                                            <ul class="mt-3 space-y-2" aria-label="Matching leads">
                                                @forelse($leadResults as $candidate)
                                                    <li wire:key="assignment-candidate-{{ $candidate->id }}">
                                                        <button type="button" wire:click="selectAssignmentLead({{ $candidate->id }})" class="w-full rounded-xl border border-[#E3D6C5] bg-white p-3 text-left text-sm hover:border-[#93A99D] focus:outline-none focus:ring-2 focus:ring-[#23483F]">
                                                            <span class="block font-semibold text-[#23483F]">{{ $candidate->name ?: 'Contact' }} <span class="font-normal text-[#66746D]">#{{ $candidate->id }}</span></span>
                                                            <span class="mt-1 block break-words text-xs text-[#66746D]">{{ implode(' · ', array_filter([$candidate->location, $candidate->zip, $candidate->email, $candidate->phone])) }}</span>
                                                        </button>
                                                    </li>
                                                @empty
                                                    <li class="rounded-xl bg-[#F4F1EA] p-3 text-sm text-[#66746D]">No family leads match this search.</li>
                                                @endforelse
                                            </ul>
                                        @endif
                                    </div>
                                @else
                                    <div class="rounded-xl border border-[#D9CEC0] bg-white p-4">
                                        <div class="flex items-start justify-between gap-3">
                                            <p class="break-words font-semibold text-[#23483F]">{{ $selectedAssignmentLead->name ?: 'Contact' }}</p>
                                            <button type="button" wire:click="clearAssignmentLead" class="shrink-0 text-xs font-semibold text-[#23483F] underline underline-offset-4">Change lead</button>
                                        </div>
                                        <p class="mt-2 break-words text-sm text-[#66746D]">{{ implode(' · ', array_filter([$selectedAssignmentLead->location, $selectedAssignmentLead->zip])) ?: 'Location not recorded' }}</p>
                                        <p class="mt-1 break-all text-xs text-[#66746D]">{{ implode(' · ', array_filter([$selectedAssignmentLead->email, $selectedAssignmentLead->phone])) }}</p>
                                    </div>
                                    @if(count($assignmentCategories))
                                        <div>
                                            <label for="partner-assignment-category" class="mb-2 block text-sm font-semibold text-[#23483F]">Requested service</label>
                                            <select id="partner-assignment-category" wire:model.live="assignmentCategory" class="min-h-11 w-full rounded-xl border-[#D9CEC0] bg-white text-sm focus:border-[#23483F] focus:ring-[#23483F]">
                                                @foreach($assignmentCategories as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                            </select>
                                            <p class="mt-1 text-xs text-[#66746D]">Services requested by this lead that match the partner's profile.</p>
                                        </div>
                                        <label class="flex items-start gap-3 text-sm leading-6 text-[#56665D]">
                                            <input type="checkbox" wire:model="sharingConfirmed" class="mt-1 rounded border-[#D9CEC0] text-[#23483F] focus:ring-[#23483F]">
                                            <span>I confirmed this contact agreed to share their contact details and selected request with {{ $selectedPartner->business_name }}.</span>
                                        </label>
                                        <label class="flex items-start gap-3 text-sm leading-6 text-[#56665D]">
                                            <input type="checkbox" wire:model="geographyConfirmed" class="mt-1 rounded border-[#D9CEC0] text-[#23483F] focus:ring-[#23483F]">
                                            <span>I checked the contact's location and confirmed the partner covers it.</span>
                                        </label>
                                        <button type="submit" wire:loading.attr="disabled" wire:target="assignLead" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl bg-[#23483F] px-5 py-3 text-sm font-semibold text-white hover:bg-[#19392F] focus:outline-none focus:ring-2 focus:ring-[#23483F] focus:ring-offset-2 disabled:opacity-60">
                                            <span wire:loading.remove wire:target="assignLead">Send lead · Use 1 credit</span>
                                            <span wire:loading wire:target="assignLead">Sending...</span>
                                        </button>
                                    @else
                                        <p class="rounded-xl bg-[#FFF0DE] p-3 text-sm text-[#8A5425]">This lead has no recorded service request matching this partner. Choose another lead or verify the request in the CRM first.</p>
                                    @endif
                                @endif
                                <x-input-error :messages="$errors->get('assignmentLeadId')" />
                                <x-input-error :messages="$errors->get('assignmentCategory')" />
                                <x-input-error :messages="$errors->get('assignment')" />
                            </form>
                        @endif
                    </section>
                </div>
            </aside>
        @endif
    </div>
</div>
