<div class="pw pcrm" x-data="{
    dragging: null, dropStage: null,
    init() {
        const match = window.location.hash.match(/^#lead-(\d+)$/);
        if (match && !new URLSearchParams(window.location.search).has('lead')) this.$wire.selectLead(Number(match[1]));
    },
    dropLead(stage) {
        const id = this.dragging;
        this.dragging = null; this.dropStage = null;
        if (id) this.$wire.changeStatus(id, stage);
    }
}">
    <header class="pw-heading">
        <div><p class="pw-eyebrow">{{ $profile->business_name }}</p><h1 class="pw-title">Good conversations. Real progress.</h1><p class="pw-subtitle">Your leads, next steps and little details that make the difference.</p></div>
        <span class="pw-status">{{ number_format($remainingCredits) }} credits available</span>
    </header>
    <x-partner-workspace-nav />
    @if(session('crmStatus'))
        <div class="pw-notice pw-notice--success" role="status">{{ session('crmStatus') }}</div>
    @endif
    @if($errors->any() && !$selectedLead && !$showLeadForm)
        <div class="pw-notice pw-notice--error" role="alert" tabindex="-1" x-init="$nextTick(() => $el.focus())"><strong>We couldn’t save that change.</strong><ul>
            @foreach(array_unique($errors->all()) as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul></div>
    @endif
    <section class="pcrm-stats" aria-label="Your lead pipeline">
        @foreach(['new' => ['New leads', 'Ready for a first hello'], 'active' => ['Active conversations', 'New, contacted & in progress'], 'due' => ['Follow-ups due', 'Today and overdue'], 'won' => ['Won leads', 'Connections that became clients']] as $key => [$label, $description])
            <div class="pcrm-stat pcrm-stat--{{ $key }}"><span class="pcrm-stat-label">{{ $label }}</span><strong>{{ number_format($crmStats[$key] ?? 0) }}</strong><span class="pcrm-stat-caption">{{ $description }}</span></div>
        @endforeach
    </section>
    <section class="pcrm-workspace" aria-labelledby="crm-leads-heading">
        <header class="pcrm-workspace-header">
            <div><p class="pw-eyebrow">Your relationship workspace</p><h2 id="crm-leads-heading">My leads <span class="pw-counter">{{ number_format($totalCount) }}</span></h2><p>LoLo introductions and the people you bring.</p></div>
            <div class="pcrm-workspace-actions">
                <div class="pcrm-view-toggle" role="group" aria-label="Lead view">
                    <button type="button" wire:click="$set('viewMode', 'list')" aria-pressed="{{ $viewMode === 'list' ? 'true' : 'false' }}"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M7 5h10M7 10h10M7 15h10M3 5h.1M3 10h.1M3 15h.1" stroke-linecap="round"/></svg>List</button>
                    <button type="button" wire:click="$set('viewMode', 'board')" aria-pressed="{{ $viewMode === 'board' ? 'true' : 'false' }}"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="4" width="5" height="12" rx="1"/><rect x="12" y="4" width="5" height="8" rx="1"/></svg>Board</button>
                </div>
                <button type="button" wire:click="openCreate" class="pw-button"><span class="pcrm-plus" aria-hidden="true">+</span> Add a lead</button>
            </div>
        </header>
        <div class="pcrm-filters">
            <div class="pcrm-field pcrm-field--search"><label for="crm-search">Search leads</label><div class="pcrm-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg><input id="crm-search" type="search" wire:model.live.debounce.300ms="search" maxlength="200" placeholder="Name, email, phone or location" autocomplete="off"></div></div>
            <div class="pcrm-field"><label for="crm-category">Service</label><select id="crm-category" wire:model.live="categoryFilter"><option value="">All services</option>
                @foreach($categories as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="pcrm-field"><label for="crm-status">Stage</label><select id="crm-status" wire:model.live="statusFilter"><option value="">All stages</option><option value="active">Active conversations</option>
                @foreach($statuses as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="pcrm-field"><label for="crm-source">Source</label><select id="crm-source" wire:model.live="sourceFilter"><option value="">All leads</option>
                @foreach($origins as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select></div>
            <div class="pcrm-field"><label for="crm-follow-up-filter">Follow-up</label><select id="crm-follow-up-filter" wire:model.live="followUpFilter"><option value="">Any time</option><option value="due">All due</option><option value="today">Due today</option><option value="overdue">Overdue</option></select></div>
        </div>
        <div class="pcrm-results-bar"><p><strong>{{ number_format($leads->total()) }}</strong> {{ $leads->total() === 1 ? 'lead' : 'leads' }} in this view
            @if($viewMode === 'board')
                <span class="pcrm-board-hint">Drag a card to move it, or use its stage menu.</span>
            @endif
            </p><div><span class="pcrm-updating" wire:loading.delay wire:target="search,categoryFilter,statusFilter,sourceFilter,followUpFilter,viewMode,clearFilters" role="status">Updating…</span>
                @if($search !== '' || $categoryFilter !== '' || $statusFilter !== '' || $sourceFilter !== '' || $followUpFilter !== '')
                    <button type="button" wire:click="clearFilters" class="pcrm-text-button">Clear filters</button>
                @endif
            </div>
        </div>
        @if($leads->total() === 0)
            <div class="pcrm-empty"><div class="pcrm-empty-art" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.3"><rect x="5" y="7" width="22" height="21" rx="4"/><path d="M11 4v6M21 4v6M10 15h12M10 20h8"/></svg></div><h3>{{ $totalCount ? 'A fresh view might help.' : 'Every relationship starts somewhere.' }}</h3><p>{{ $totalCount ? 'Try another service, stage or search to find the conversation you’re looking for.' : 'Your LoLo introductions will arrive here. You can also add a lead you already know and start keeping track.' }}</p>
                @if($totalCount)
                    <button type="button" wire:click="clearFilters" class="pw-button pw-button--secondary">Clear filters</button>
                @else
                    <button type="button" wire:click="openCreate" class="pw-button">Add your first lead <span aria-hidden="true">→</span></button>
                @endif
            </div>
        @elseif($viewMode === 'board')
            <div class="pcrm-board-scroll" tabindex="0" role="region" aria-label="Sales board; scroll horizontally for more stages"><div class="pcrm-board">
                @foreach($statuses as $stage => $label)
                    <section class="pcrm-column pcrm-column--{{ $stage }}" aria-label="{{ $label }} leads" wire:key="crm-column-{{ $stage }}" :class="{ 'pcrm-column--drop': dropStage === '{{ $stage }}' }" x-on:dragover.prevent="if (dragging) dropStage = '{{ $stage }}'" x-on:dragleave="if (!$el.contains($event.relatedTarget)) dropStage = null" x-on:drop.prevent="dropLead('{{ $stage }}')">
                        <header class="pcrm-column-header"><h3><span class="pcrm-stage-dot" aria-hidden="true"></span>{{ $label }}</h3><span>{{ number_format($boardCounts[$stage] ?? 0) }}</span></header>
                        <div class="pcrm-column-cards">
                            @forelse($boardColumns[$stage] ?? [] as $lead)
                                @php($openFollowUp = $lead->follow_up_on && !in_array($lead->sales_status, ['won', 'lost'], true))
                                <article class="pcrm-board-card relative" wire:key="crm-card-{{ $lead->id }}" draggable="true" :class="{ 'pcrm-board-card--dragging': dragging === {{ $lead->id }} }" x-on:dragstart="dragging = {{ $lead->id }}; $event.dataTransfer.effectAllowed = 'move'; $event.dataTransfer.setData('text/plain', '{{ $lead->id }}')" x-on:dragend="dragging = null; dropStage = null">
                                    <span class="pcrm-origin pcrm-origin--{{ $lead->origin }}">{{ $lead->originLabel() }}</span><button type="button" wire:click="selectLead({{ $lead->id }})" class="pcrm-card-name">{{ $lead->contact_name }}</button><p class="pcrm-card-service">{{ $lead->categoryLabel() }}</p><p class="pcrm-card-location">{{ implode(' · ', array_filter([$lead->location, $lead->zip])) ?: 'Location not provided' }}</p>
                                    @if($openFollowUp)
                                        <span class="pcrm-follow-up {{ $lead->follow_up_on->lt(today()) ? 'pcrm-follow-up--overdue' : ($lead->follow_up_on->isToday() ? 'pcrm-follow-up--today' : '') }}"><span aria-hidden="true">◷</span> {{ $lead->follow_up_on->lt(today()) ? 'Overdue · ' : ($lead->follow_up_on->isToday() ? 'Today · ' : 'Follow up · ') }}{{ $lead->follow_up_on->format('M j') }}</span>
                                    @endif
                                    <div class="pcrm-card-footer"><span>{{ $lead->isManual() ? 'Added' : 'Delivered' }} {{ $lead->assigned_at?->format('M j') }}</span><button type="button" wire:click="selectLead({{ $lead->id }})" aria-label="Open {{ $lead->contact_name }}" class="pcrm-card-open">↗</button></div>
                                    <label class="sr-only" for="crm-card-stage-{{ $lead->id }}">Sales stage for {{ $lead->contact_name }}</label><select id="crm-card-stage-{{ $lead->id }}" class="pcrm-stage-select" wire:change="changeStatus({{ $lead->id }}, $event.target.value)" wire:loading.attr="disabled" wire:target="changeStatus">
                                        @foreach($statuses as $code => $stageLabel)
                                            <option value="{{ $code }}" @selected($lead->sales_status === $code)>{{ $stageLabel }}</option>
                                        @endforeach
                                    </select>
                                </article>
                            @empty
                                <div class="pcrm-column-empty"><span aria-hidden="true">+</span><p>No leads here yet</p></div>
                            @endforelse
                        </div>
                        @if(($boardCounts[$stage] ?? 0) > count($boardColumns[$stage] ?? []))
                            <button type="button" wire:click="loadMoreColumn('{{ $stage }}')" class="pcrm-load-more" wire:loading.attr="disabled" wire:target="loadMoreColumn">Show more {{ mb_strtolower($label) }} leads</button>
                        @endif
                    </section>
                @endforeach
            </div></div>
        @else
            <table class="pcrm-table"><caption class="sr-only">Your leads, services, sales stages and follow-up dates</caption><thead><tr><th scope="col">Contact</th><th scope="col">Service &amp; location</th><th scope="col">Sales stage</th><th scope="col">Next follow-up</th><th scope="col">Received</th><th scope="col"><span class="sr-only">Open lead</span></th></tr></thead><tbody>
                @foreach($leads as $lead)
                    @php($openFollowUp = $lead->follow_up_on && !in_array($lead->sales_status, ['won', 'lost'], true))
                    <tr wire:key="crm-list-{{ $lead->id }}" class="{{ $selectedId === $lead->id ? 'pcrm-row--selected' : '' }}">
                        <td class="pcrm-table-contact"><div class="pcrm-contact-row"><span class="pw-avatar" aria-hidden="true">{{ collect(preg_split('/\s+/', trim($lead->contact_name)))->filter()->take(2)->map(fn($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('') }}</span><div><button type="button" wire:click="selectLead({{ $lead->id }})" class="pcrm-contact-name">{{ $lead->contact_name }}</button><span class="pcrm-contact-detail">{{ $lead->contact_email ?: $lead->contact_phone }}</span><span class="pcrm-origin pcrm-origin--{{ $lead->origin }}">{{ $lead->originLabel() }}</span></div></div></td>
                        <td class="pcrm-table-service"><span class="pcrm-mobile-label">Service</span><strong>{{ $lead->categoryLabel() }}</strong><span>{{ implode(' · ', array_filter([$lead->location, $lead->zip])) ?: 'Location not provided' }}</span></td>
                        <td class="pcrm-table-stage"><span class="pcrm-mobile-label">Sales stage</span><label class="sr-only" for="crm-list-stage-{{ $lead->id }}">Sales stage for {{ $lead->contact_name }}</label><select id="crm-list-stage-{{ $lead->id }}" class="pcrm-stage-select pcrm-stage-select--{{ $lead->sales_status }}" wire:change="changeStatus({{ $lead->id }}, $event.target.value)" wire:loading.attr="disabled" wire:target="changeStatus">
                            @foreach($statuses as $code => $label)
                                <option value="{{ $code }}" @selected($lead->sales_status === $code)>{{ $label }}</option>
                            @endforeach
                        </select></td>
                        <td class="pcrm-table-follow-up"><span class="pcrm-mobile-label">Next follow-up</span>
                            @if($openFollowUp)
                                <span class="pcrm-follow-up {{ $lead->follow_up_on->lt(today()) ? 'pcrm-follow-up--overdue' : ($lead->follow_up_on->isToday() ? 'pcrm-follow-up--today' : '') }}">{{ $lead->follow_up_on->format('M j, Y') }}</span><small>{{ $lead->follow_up_on->lt(today()) ? 'Overdue' : ($lead->follow_up_on->isToday() ? 'Due today' : 'Upcoming') }}</small>
                            @else
                                <span class="pcrm-muted">{{ in_array($lead->sales_status, ['won', 'lost'], true) ? 'Closed' : 'Not scheduled' }}</span>
                            @endif
                        </td>
                        <td class="pcrm-table-date"><span>{{ $lead->assigned_at?->format('M j, Y') }}</span><small>{{ $lead->isManual() ? 'Added by you' : 'Delivered by LoLo' }}</small></td>
                        <td class="pcrm-table-action"><button type="button" wire:click="selectLead({{ $lead->id }})" class="pcrm-open-button" aria-label="Open {{ $lead->contact_name }}">View <span aria-hidden="true">↗</span></button></td>
                    </tr>
                @endforeach
            </tbody></table>
            @if($leads->hasPages())
                <div class="pcrm-pagination">{{ $leads->links() }}</div>
            @endif
        @endif
    </section>
    <footer class="pcrm-footnote"><span>Your own leads are free to add and don’t use lead credits.</span><a href="{{ route('partner.dashboard') }}#lead-packages" wire:navigate class="pw-link">Explore lead packages <span aria-hidden="true">↗</span></a></footer>
    @if($selectedLead || $showLeadForm)
        <div class="pcrm-drawer-layer" wire:key="crm-panel" x-data="{
            previousFocus: document.activeElement, previousOverflow: document.body.style.overflow,
            init() { document.body.style.overflow = 'hidden'; this.$nextTick(() => this.$refs.title.focus()); },
            destroy() { document.body.style.overflow = this.previousOverflow; if (this.previousFocus?.isConnected) this.previousFocus.focus({ preventScroll: true }); },
            close() { this.$wire.showLeadForm ? this.$wire.closeLeadForm() : this.$wire.closeLead(); },
            trapFocus(event) {
                const items = [...this.$refs.dialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex=\'-1\'])')].filter(el => el.getClientRects().length);
                const first = items[0], last = items[items.length - 1];
                if (!first) { event.preventDefault(); return; }
                if (event.shiftKey && (document.activeElement === first || document.activeElement === this.$refs.title)) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            }
        }" x-on:keydown.escape.prevent.stop="close()" x-on:crm-panel-opened.window="$nextTick(() => { $refs.body.scrollTop = 0; $refs.title.focus(); })">
            <div class="pcrm-drawer-backdrop" aria-hidden="true" x-on:click="close()"></div>
            <aside class="pcrm-drawer" role="dialog" aria-modal="true" aria-labelledby="crm-panel-title" x-ref="dialog" x-on:keydown.tab="trapFocus($event)">
                <header class="pcrm-drawer-header"><div><p class="pw-eyebrow">{{ $showLeadForm ? 'Your own connections' : $selectedLead->originLabel() }}</p><h2 id="crm-panel-title" tabindex="-1" x-ref="title">{{ $showLeadForm ? ($editingManualId ? 'Edit your lead' : 'Add a new lead') : $selectedLead->contact_name }}</h2></div><button type="button" x-on:click="close()" class="pcrm-close" aria-label="Close lead panel"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button></header>
                <div class="pcrm-drawer-body" x-ref="body">
                    @if(session('crmStatus'))
                        <div class="pw-notice pw-notice--success" role="status">{{ session('crmStatus') }}</div>
                    @endif
                    @if($errors->any())
                        <div class="pw-notice pw-notice--error" role="alert" tabindex="-1" x-init="$nextTick(() => $el.focus())"><strong>Check these details</strong><ul>
                            @foreach(array_unique($errors->all()) as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul></div>
                    @endif
                    @if($showLeadForm)
                        <p class="pcrm-form-intro">{{ $editingManualId ? 'Keep the contact details and service request up to date.' : 'Bring a connection into your workspace. Adding your own lead is free and uses no lead credits.' }}</p>
                        <form wire:submit="saveManualLead" class="pcrm-manual-form">
                            <div class="pcrm-field"><label for="crm-manual-name">Contact name <span aria-hidden="true">*</span></label><input id="crm-manual-name" type="text" wire:model="manualForm.contact_name" maxlength="200" required autocomplete="name" placeholder="Full name"></div>
                            <div class="pcrm-form-grid"><div class="pcrm-field"><label for="crm-manual-email">Email</label><input id="crm-manual-email" type="email" wire:model="manualForm.contact_email" maxlength="254" autocomplete="email" placeholder="name@example.com"></div><div class="pcrm-field"><label for="crm-manual-phone">Phone</label><input id="crm-manual-phone" type="tel" wire:model="manualForm.contact_phone" maxlength="40" autocomplete="tel" placeholder="(555) 123-4567"></div></div>
                            <p class="pcrm-field-hint">Add an email address or phone number so you can get in touch.</p>
                            <div class="pcrm-field"><label for="crm-manual-service">Service requested <span aria-hidden="true">*</span></label><select id="crm-manual-service" wire:model="manualForm.category" required>
                                @foreach($categories as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select></div>
                            <div class="pcrm-form-grid pcrm-form-grid--location"><div class="pcrm-field"><label for="crm-manual-location">City / area</label><input id="crm-manual-location" type="text" wire:model="manualForm.location" maxlength="255" autocomplete="address-level2" placeholder="City, state or area"></div><div class="pcrm-field"><label for="crm-manual-zip">ZIP code</label><input id="crm-manual-zip" type="text" wire:model="manualForm.zip" maxlength="20" autocomplete="postal-code" placeholder="ZIP code"></div></div>
                            <div class="pcrm-field"><label for="crm-manual-context">About the request</label><textarea id="crm-manual-context" wire:model="manualForm.service_context" maxlength="5000" rows="5" placeholder="What are they looking for? Add any useful details about this request."></textarea></div>
                            <div class="pcrm-form-footer"><button type="button" wire:click="closeLeadForm" class="pw-button pw-button--secondary">Cancel</button><button type="submit" class="pw-button" wire:loading.attr="disabled" wire:target="saveManualLead"><span wire:loading.remove wire:target="saveManualLead">{{ $editingManualId ? 'Save changes' : 'Add lead' }} <span aria-hidden="true">→</span></span><span wire:loading wire:target="saveManualLead">Saving…</span></button></div>
                        </form>
                    @elseif($selectedLead)
                        <div class="pcrm-detail-topline"><span class="pcrm-stage-badge pcrm-stage-badge--{{ $selectedLead->sales_status }}">{{ $selectedLead->statusLabel() }}</span><span>{{ $selectedLead->isManual() ? 'Added' : 'Delivered' }} {{ $selectedLead->assigned_at?->format('M j, Y') }}</span></div>
                        <section class="pcrm-contact-summary" aria-labelledby="crm-contact-heading">
                            <div class="pcrm-section-heading"><h3 id="crm-contact-heading">Contact &amp; request</h3>
                                @if($selectedLead->isManual())
                                    <button type="button" wire:click="openEditManual" class="pcrm-text-button">Edit details</button>
                                @endif
                            </div>
                            <dl><div><dt>Service</dt><dd>{{ $selectedLead->categoryLabel() }}</dd></div><div><dt>Phone</dt><dd>
                                @if($selectedLead->contact_phone)
                                    <a href="tel:{{ preg_replace('/[^+0-9]/', '', $selectedLead->contact_phone) }}">{{ $selectedLead->contact_phone }}</a>
                                @else
                                    Not provided
                                @endif
                            </dd></div><div><dt>Email</dt><dd>
                                @if($selectedLead->contact_email)
                                    <a href="mailto:{{ $selectedLead->contact_email }}">{{ $selectedLead->contact_email }}</a>
                                @else
                                    Not provided
                                @endif
                            </dd></div><div><dt>Location</dt><dd>{{ implode(' · ', array_filter([$selectedLead->location, $selectedLead->zip])) ?: 'Not provided' }}</dd></div></dl>
                            @if($selectedLead->service_context)
                                <div class="pcrm-request-context"><span>About this request</span><p>{{ $selectedLead->service_context }}</p></div>
                            @endif
                        </section>
                        <section class="pcrm-detail-section" aria-labelledby="crm-next-step-heading"><div class="pcrm-section-heading"><h3 id="crm-next-step-heading">Keep the conversation moving</h3></div>
                            <form wire:submit="saveStatus" class="pcrm-inline-form"><div class="pcrm-field"><label for="crm-detail-stage">Sales stage</label><select id="crm-detail-stage" wire:model="statusDraft">
                                @foreach($statuses as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select></div><button type="submit" class="pw-button pw-button--secondary" wire:loading.attr="disabled" wire:target="saveStatus">Save stage</button></form>
                            <form wire:submit="saveFollowUp" class="pcrm-inline-form"><div class="pcrm-field"><label for="crm-detail-follow-up">Next follow-up</label><input id="crm-detail-follow-up" type="date" wire:model="followUpOn"></div><button type="submit" class="pw-button pw-button--secondary" wire:loading.attr="disabled" wire:target="saveFollowUp">Save date</button></form>
                            <p class="pcrm-field-hint">Clear the date and save to remove a follow-up. Won and lost leads are excluded from due follow-ups.</p>
                        </section>
                        <section class="pcrm-detail-section" aria-labelledby="crm-notes-heading"><div class="pcrm-section-heading"><div><h3 id="crm-notes-heading">Notes &amp; activity</h3><p>The story of this conversation, in one place.</p></div></div>
                            <form wire:submit="addNote" class="pcrm-note-form"><label for="crm-note" class="sr-only">Add a note</label><textarea id="crm-note" wire:model="noteBody" rows="4" maxlength="5000" required placeholder="What happened? Capture a conversation, a question or the next step…"></textarea><div><span>Notes stay in your partner workspace.</span><button type="submit" class="pw-button" wire:loading.attr="disabled" wire:target="addNote"><span wire:loading.remove wire:target="addNote">Add note</span><span wire:loading wire:target="addNote">Saving…</span></button></div></form>
                            <ol class="pcrm-timeline" aria-label="Lead activity">
                                @forelse($activities as $activity)
                                    <li class="pcrm-timeline-item pcrm-timeline-item--{{ $activity->type }}" wire:key="crm-activity-{{ $activity->id }}"><span class="pcrm-timeline-dot" aria-hidden="true">{{ $activity->type === 'note' ? '✎' : ($activity->type === 'status' ? '↗' : '·') }}</span><div class="pcrm-timeline-content"><div class="pcrm-activity-meta"><strong>{{ $activity->user?->name ?: 'Partner' }}</strong><time datetime="{{ $activity->created_at?->toIso8601String() }}">{{ $activity->created_at?->format('M j, Y · g:i a') }}</time></div>
                                        @if($activity->type === 'note')
                                            <p class="pcrm-note-body">{{ $activity->body }}</p>
                                        @elseif($activity->type === 'status')
                                            <p>Moved from <strong>{{ $statuses[data_get($activity->metadata, 'from')] ?? data_get($activity->metadata, 'from', 'New') }}</strong> to <strong>{{ $statuses[data_get($activity->metadata, 'to')] ?? data_get($activity->metadata, 'to', '') }}</strong>.</p>
                                        @elseif($activity->type === 'follow_up')
                                            <p>{{ data_get($activity->metadata, 'to') ? 'Follow-up set for '.\Illuminate\Support\Carbon::parse(data_get($activity->metadata, 'to'))->format('M j, Y').'.' : 'Follow-up date cleared.' }}</p>
                                        @else
                                            <p>{{ $activity->body ?: 'Lead added to your workspace.' }}</p>
                                        @endif
                                    </div></li>
                                @empty
                                    <li class="pcrm-timeline-start"><span aria-hidden="true">○</span><p>{{ $selectedLead->isManual() ? 'Added to your workspace' : 'Delivered by LoLo' }} on {{ $selectedLead->assigned_at?->format('M j, Y') }}. Add your first note above.</p></li>
                                @endforelse
                            </ol>
                            @if($activitiesTruncated)
                                <button type="button" wire:click="loadMoreActivities" class="pcrm-load-more" wire:loading.attr="disabled" wire:target="loadMoreActivities">Load earlier activity</button>
                            @endif
                        </section>
                    @endif
                </div>
            </aside>
        </div>
    @endif
</div>
