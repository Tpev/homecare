@if($inbox->total() || $attention->total())
    <details class="cc-attention" id="attention" @if(request()->hasAny(['replies', 'visits'])) open @endif>
        <summary>
            <span class="cc-bell"><x-shared-care-icon name="bell" /></span>
            <strong>Needs attention</strong>
            <span class="cc-tasks">
                @if($inbox->total())<span>{{ $inbox->total() }} {{ Str::plural('caregiver reply', $inbox->total()) }}</span>@endif
                @if($attention->total())<span>{{ $attention->total() }} {{ Str::plural('visit review', $attention->total()) }}</span>@endif
            </span>
            <span class="cc-review"><span>Review</span><x-shared-care-icon name="down" /></span>
        </summary>
        <div class="cc-inbox">
            @if($inbox->total())
                <section>
                    <h2>Unread replies</h2>
                    @foreach($inbox as $thread)
                        <a class="cc-task" href="{{ route('customer-care.show', ['careRequest' => $thread->care_request_id, 'panel' => 'messages', 'conversation' => $thread->id]) }}#conversation-{{ $thread->id }}">
                            <span>
                                <strong>{{ $thread->caregiver?->name }} replied</strong>
                                <small>{{ $thread->careRequest->family?->name }} · {{ $thread->careRequest->title }}</small>
                            </span>
                            <x-shared-care-icon name="right" />
                        </a>
                    @endforeach
                    {{ $inbox->links('pagination::simple-tailwind') }}
                </section>
            @endif
            @if($attention->total())
                <section>
                    <h2>Visit reviews</h2>
                    @foreach($attention as $visit)
                        @php
                            $reason = match (true) {
                                $visit->dispute_status === 'open' => 'Open dispute',
                                $visit->careHourFunding?->status === 'payment_attention' || $visit->careHourSettlement?->card_minutes > 0 => 'Add prepaid coverage',
                                in_array($visit->careHourSettlement?->status, ['payment_attention', 'funding_on_hold', 'reconciliation_pending']) => 'Review payment',
                                $visit->change_requests_count > 0 => 'Review schedule change',
                                $visit->time_corrections_count > 0 => 'Review time correction',
                                default => 'Review completed hours',
                            };
                        @endphp
                        <a class="cc-task" href="{{ route('customer-care.show', ['careRequest' => $visit->careRequest, 'panel' => 'visits', 'booking' => $visit->id]) }}#visit-{{ $visit->id }}">
                            <span>
                                <strong>{{ $reason }}</strong>
                                <small>{{ $visit->careRequest->family?->name }} · {{ $visit->scheduled_start_at?->format('M j, g:i A') }} · Visit #{{ $visit->id }}</small>
                            </span>
                            <x-shared-care-icon name="right" />
                        </a>
                    @endforeach
                    {{ $attention->links('pagination::simple-tailwind') }}
                </section>
            @endif
        </div>
    </details>
@else
    <span class="sr-only">No unread caregiver replies. No visits awaiting review.</span>
@endif
