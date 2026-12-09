@php
    $photoUrl = ! empty($caregiver['profile_photo_path']) ? \Illuminate\Support\Facades\Storage::disk('public')->url($caregiver['profile_photo_path']) : null;
    $inviteAllowedHere = $requestItem->status === \App\Models\CareRequest::STATUS_OPEN && ! $requestDatePassed;
    $displayName = $staffWorkspace ? $caregiver['name'] : \App\Support\CaregiverPublicIdentity::displayName($caregiver['name']);
@endphp
<article class="hc-candidate hc-discovery-candidate" data-testid="discovery-row" wire:key="invite-caregiver-card-{{ $caregiver['user_id'] }}-{{ $caregiver['relationship_state'] }}">
    <div class="hc-candidate-avatar" aria-hidden="true">
        @if($photoUrl)<img src="{{ $photoUrl }}" alt="" loading="lazy">@else{{ $caregiver['initials'] }}@endif
    </div>
    <div class="hc-candidate-identity">
        <h3 class="hc-candidate-name"><a href="{{ $caregiver['profile_url'] }}" wire:navigate>{{ $displayName }}</a></h3>
        @if(! empty($caregiver['personal_details']))<p class="hc-candidate-meta">{{ $caregiver['personal_details'] }}</p>@endif
        <p class="hc-candidate-meta">{{ collect([$caregiver['city'], $caregiver['state']])->filter()->implode(', ') ?: 'Location not listed' }}</p>
        @if ($staffWorkspace && isset($caregiver['distance_miles']))
            <p class="hc-candidate-meta">{{ $caregiver['distance_miles'] < 1 ? 'Less than 1 mile' : 'About '.number_format($caregiver['distance_miles'], 0).' miles' }} from care location</p>
        @endif
        @if ($staffWorkspace)
            @include('livewire.customer-care.partials.caregiver-weekday-shifts', ['caregiverId' => $caregiver['user_id']])
        @endif
        <div class="hc-candidate-metrics">
            @if($caregiver['reviews_count'] > 0)
                <span>★ {{ number_format($caregiver['average_rating'], 1) }} · {{ $caregiver['reviews_count'] }} {{ \Illuminate\Support\Str::plural('review', $caregiver['reviews_count']) }}</span>
            @else <span>No reviews yet</span> @endif
        </div>
        <div class="hc-candidate-trust">
            @if($caregiver['identity_verified'])<span>Identity verified</span>@endif
            @if($caregiver['background_check'])<span>Background check</span>@endif
            @if($caregiver['top_caregiver'])<span>Top caregiver</span>@endif
            @if($caregiver['has_platform_visits'] ?? false)<span>Completed visits on LoLo</span>@endif
        </div>
    </div>
    <div class="hc-candidate-side">
        <div class="hc-candidate-actions">
            <a href="{{ $caregiver['profile_url'] }}" wire:navigate class="hc-secondary-button">View profile</a>
            @if($caregiver['can_invite'] && $inviteAllowedHere)
                <button type="button" data-invite-trigger wire:click="beginCaregiverInvitation({{ $caregiver['user_id'] }})" class="hc-primary-button">Invite {{ $caregiver['first_name'] }}</button>
            @elseif($caregiver['can_reinvite'] && $inviteAllowedHere)
                <button type="button" data-invite-trigger wire:click="beginCaregiverInvitation({{ $caregiver['user_id'] }}, true)" class="hc-primary-button">Invite again</button>
            @elseif($caregiver['reply_url'])
                <a href="{{ $staffWorkspace ? route('customer-care.show', ['careRequest' => $requestItem->id, 'tab' => 'applicants']) : $caregiver['reply_url'] }}" wire:navigate class="hc-primary-button">View reply</a>
            @endif
            @if($staffWorkspace && $inviteAllowedHere && ! $caregiver['reply_url'])
                <button type="button" data-sms-invite-trigger x-on:click="$dispatch('open-caregiver-sms-invite', { caregiverId: {{ $caregiver['user_id'] }} })" class="hc-secondary-button" aria-label="Invite SMS for {{ $caregiver['name'] }}">Invite SMS</button>
            @endif
        </div>
    </div>
    <div class="hc-candidate-detail">
        <x-caregiver-certification-tags :summary="$caregiver['certification_summary']" :show-label="false" compact />
        @if(! empty($caregiver['care_experience_tags']))
            <div class="hc-candidate-trust" aria-label="Care experience">
                @foreach($caregiver['care_experience_tags'] as $tag)<span class="hc-recruit-chip">{{ $tag['label'] }}</span>@endforeach
            </div>
        @endif
        <p class="hc-candidate-meta"><strong>{{ $caregiver['status_label'] }}</strong> · {{ $caregiver['status_detail'] }}</p>
    </div>
</article>
