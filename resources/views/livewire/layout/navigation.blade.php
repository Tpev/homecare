<?php

use App\Livewire\Actions\Logout;
use Livewire\Volt\Component;

new class extends Component
{
    #[\Livewire\Attributes\On('notifications-read')]
    public function refreshNotifications(): void {}

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect('/', navigate: true);
    }
}; ?>

<nav x-data="{ open: false }" class="sticky top-0 z-40 border-b border-[#E3D6C5]/80 bg-[rgba(255,253,250,0.94)] backdrop-blur">
    @guest
        <x-marketing.phone-contact banner />
    @endguest
    @php
        $user = auth()->user();
        $isCaregiver = $user?->role === 'caregiver';
        $isFamily = $user?->role === 'family';
        $isPartner = $user?->role === 'partner';
        $isAdmin = $user?->isAdministrator() === true;
        $isContentTeam = $user?->isContentTeamMember() === true;
        $isSales = $user?->role === 'sales';
        $isSdr = $user?->role === 'sdr';
        $isCustomerSuccess = $user?->role === 'customer_success';
        $usesAdminOrSalesNavigation = $isAdmin || $isSales;
        $canAccessSdr = $isAdmin || $isSales || $isSdr;
        $continuousCoverageVisible = app(\App\Services\ContinuousCoverage\ContinuousCoverageAccess::class)->visibleInNavigation($user);
        $caregiverProfile = $isCaregiver ? $user?->caregiverProfile : null;
        $caregiverOnboardingState = $isCaregiver
            ? app(\App\Support\CaregiverOnboardingState::class)->build($user)
            : null;
        $caregiverOnboardingMode = $isCaregiver && (($caregiverOnboardingState['onboarding_mode'] ?? false) === true);
        $identityStatus = $isCaregiver ? (string) ($caregiverProfile?->identity_verification_status ?? 'not_started') : '';
        $identityApproved = $isCaregiver
            ? ((bool) $caregiverProfile?->identity_verified_at || $identityStatus === 'approved')
            : false;

        $messageUnread = 0;
        $invitationUnread = 0;
        $notificationUnread = 0;
        $supportUnread = 0;
        $supportUnreadTickets = collect();

        if (\Illuminate\Support\Facades\Schema::hasTable('care_request_conversations')) {
            if ($isFamily) {
                $messageUnread = \App\Models\CareRequestConversation::query()
                    ->where('family_user_id', $user->id)
                    ->whereNotNull('last_message_at')
                    ->where('last_message_sender_id', '!=', $user->id)
                    ->where(function ($query) {
                        $query->whereNull('family_last_read_at')
                            ->orWhereColumn('last_message_at', '>', 'family_last_read_at');
                    })
                    ->count();
            } elseif ($isCaregiver) {
                $messageUnread = \App\Models\CareRequestConversation::query()
                    ->where('caregiver_user_id', $user->id)
                    ->whereNotNull('last_message_at')
                    ->where('last_message_sender_id', '!=', $user->id)
                    ->where(function ($query) {
                        $query->whereNull('caregiver_last_read_at')
                            ->orWhereColumn('last_message_at', '>', 'caregiver_last_read_at');
                    })
                    ->count();

                if (\Illuminate\Support\Facades\Schema::hasTable('care_request_invitations')) {
                    $invitationUnread = \App\Models\CareRequestInvitation::query()
                        ->where('caregiver_user_id', $user->id)
                        ->where('status', \App\Models\CareRequestInvitation::STATUS_PENDING)
                        ->where(function ($query) {
                            $query->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                        })
                        ->count();
                }

                if (\Illuminate\Support\Facades\Schema::hasTable('care_plans')) {
                    $invitationUnread += \App\Models\CarePlan::query()
                        ->where('caregiver_user_id', $user->id)
                        ->where('status', \App\Models\CarePlan::STATUS_PENDING_CAREGIVER)
                        ->count();
                }

            }

            if (($isCaregiver || $isFamily || $isAdmin) && \Illuminate\Support\Facades\Schema::hasTable('notifications')) {
                $notificationUnread = $user->unreadNotifications()->count();
            }
        }

        if ($user
            && \Illuminate\Support\Facades\Schema::hasTable('support_tickets')
            && \Illuminate\Support\Facades\Schema::hasColumn('support_tickets', 'last_public_message_at')
        ) {
            $supportUnreadQuery = \App\Models\SupportTicket::query()
                ->whereNotNull('last_public_message_at');

            if ($isAdmin) {
                $adminSupportUnreadQuery = $supportUnreadQuery
                    ->unreadForAdmin();

                $supportUnread = (clone $adminSupportUnreadQuery)->count();
                $supportUnreadTickets = $adminSupportUnreadQuery
                    ->with([
                        'opener:id,name',
                        'assignedAdmin:id,name',
                        'latestPublicMessage.sender:id,name,role',
                    ])
                    ->orderByDesc('last_public_message_at')
                    ->limit(5)
                    ->get();
            } elseif ($isFamily || $isCaregiver) {
                $supportUnread = $supportUnreadQuery
                    ->where('opener_user_id', $user->id)
                    ->where('last_public_message_sender_id', '!=', $user->id)
                    ->where(function ($query) {
                        $query->whereNull('opener_last_read_at')
                            ->orWhereColumn('last_public_message_at', '>', 'opener_last_read_at');
                    })
                    ->count();
            }
        }

        $myProfileHref = $isPartner ? route('partner.profile.edit') : ($isCaregiver ? route('caregiver.profile.edit') : route('profile'));
        $myProfileLabel = $isPartner ? 'Business profile' : ($isCaregiver ? 'My Caregiver Profile' : ($isFamily ? 'My Family Profile' : 'My Profile'));
        $securityHref = route('profile').'#password-security';
        $publicProfileHref = $isCaregiver && $caregiverProfile?->slug ? route('caregivers.show', $caregiverProfile->slug) : null;

        $avatarUrl = null;
        if ($isCaregiver && $caregiverProfile?->profile_photo_path) {
            $avatarUrl = \Illuminate\Support\Facades\Storage::disk('public')->url($caregiverProfile->profile_photo_path);
        }

        $nameParts = preg_split('/\s+/', trim((string) ($user?->name ?? 'Guest')));
        $initials = collect($nameParts)->filter()->map(fn ($part) => strtoupper(substr($part, 0, 1)))->take(2)->implode('');
        $initials = $initials !== '' ? $initials : strtoupper(substr((string) ($user?->name ?? 'G'), 0, 1));

        $adminCrmLink = [
            'label' => 'CRM',
            'href' => route('admin.crm.index'),
            'active' => request()->routeIs('admin.crm.*') || request()->routeIs('admin.leads.*'),
        ];

        $customerCareLink = [
            'label' => 'Customer Success',
            'href' => route('customer-care.index'),
            'active' => request()->routeIs('customer-care.*') && ! request()->routeIs('customer-care.gifts', 'customer-care.contact-center*'),
        ];
        $contactCenterLinks = $user?->canUseContactCenter() ? [[
            'label' => 'Contact Center',
            'href' => route('customer-care.contact-center'),
            'active' => request()->routeIs('customer-care.contact-center*'),
        ]] : [];
        $giftPurchasesLink = [
            'label' => 'Gift card purchases',
            'href' => route('customer-care.gifts'),
            'active' => request()->routeIs('customer-care.gifts'),
        ];
        $careAssistanceLink = [
            'label' => 'Care assistance',
            'href' => route('admin.care-assistance.index'),
            'active' => request()->routeIs('admin.care-assistance.*'),
        ];
        $customerCareNavLinks = [
            $customerCareLink,
            ...$contactCenterLinks,
            ...($user?->canAccessCareRequests() ? [[
                'label' => 'Care requests', 'href' => route('admin.requests.index'),
                'active' => request()->routeIs('admin.requests.*'),
            ]] : []),
            ['label' => 'Customer onboarding', 'href' => route('admin.customer-onboarding.index'),
                'active' => request()->routeIs('admin.customer-onboarding.*', 'admin.family-onboarding.*')],
            $giftPurchasesLink,
            ...($user?->canAccessCareAssistance() ? [$careAssistanceLink] : []),
        ];

        $sdrNavLinks = [
            $adminCrmLink,
            [
                'label' => 'Customer onboarding',
                'href' => route('admin.customer-onboarding.index'),
                'active' => request()->routeIs('admin.customer-onboarding.*') || request()->routeIs('admin.family-onboarding.*'),
            ],
            [
                'label' => 'Family calling console',
                'href' => route('sdr.family-calling'),
                'active' => request()->routeIs('sdr.family-calling'),
            ],
            [
                'label' => 'Family leads CRM',
                'href' => route('admin.family-acquisition.leads'),
                'active' => request()->routeIs('admin.family-acquisition.leads'),
            ],
            [
                'label' => 'Referral outreach',
                'href' => route('sdr.calling'),
                'active' => request()->routeIs('sdr.calling'),
            ],
        ];

        $adminNavGroups = [
            'acquisition' => [
                'label' => 'Acquire families',
                'active' => request()->routeIs('admin.family-acquisition.*')
                    || request()->routeIs('admin.customer-onboarding.*')
                    || request()->routeIs('admin.family-onboarding.*')
                    || request()->routeIs('sdr.family-calling')
                    || request()->routeIs('admin.sdr-outreach.*'),
                'items' => [
                    [
                        'label' => 'Management overview',
                        'href' => route('admin.family-acquisition.overview'),
                        'active' => request()->routeIs('admin.family-acquisition.overview'),
                    ],
                    [
                        'label' => 'Customer onboarding',
                        'href' => route('admin.customer-onboarding.index'),
                        'active' => request()->routeIs('admin.customer-onboarding.*'),
                    ],
                    [
                        'label' => 'Family onboarding',
                        'href' => route('admin.family-onboarding.index'),
                        'active' => request()->routeIs('admin.family-onboarding.*'),
                    ],
                    [
                        'label' => 'Family leads CRM',
                        'href' => route('admin.family-acquisition.leads'),
                        'active' => request()->routeIs('admin.family-acquisition.leads') || request()->routeIs('admin.leads.*'),
                    ],
                    [
                        'label' => 'Family calling console',
                        'href' => route('sdr.family-calling'),
                        'active' => request()->routeIs('sdr.family-calling'),
                    ],
                    [
                        'label' => 'SDR Outreach',
                        'href' => route('admin.sdr-outreach.index'),
                        'active' => request()->routeIs('admin.sdr-outreach.*'),
                    ],
                ],
            ],
            'care' => [
                'label' => 'Care operations',
                'active' => $customerCareLink['active'] || request()->routeIs('customer-care.contact-center*', 'admin.requests.*')
                    || request()->routeIs('admin.care-plans.*')
                    || request()->routeIs('admin.care-assistance.*')
                    || request()->routeIs('admin.caregivers.reviews')
                    || request()->routeIs('admin.support.tickets*')
                    || request()->routeIs('admin.notifications.*'),
                'items' => [
                    $customerCareLink,
                    ...$contactCenterLinks,
                    [
                        'label' => 'Admin Requests',
                        'href' => route('admin.requests.index'),
                        'active' => request()->routeIs('admin.requests.*'),
                    ],
                    [
                        'label' => 'Recurring Care',
                        'href' => route('admin.care-plans.index'),
                        'active' => request()->routeIs('admin.care-plans.*'),
                    ],
                    [
                        'label' => 'Caregiver Screening',
                        'href' => route('admin.caregivers.reviews'),
                        'active' => request()->routeIs('admin.caregivers.reviews'),
                    ],
                    [
                        'label' => 'Care Assistance',
                        'href' => route('admin.care-assistance.index'),
                        'active' => request()->routeIs('admin.care-assistance.*'),
                        'full_navigation' => true,
                    ],
                    [
                        'label' => $supportUnread > 0 ? "Admin Support ($supportUnread)" : 'Admin Support',
                        'href' => route('admin.support.tickets'),
                        'active' => request()->routeIs('admin.support.tickets*'),
                    ],
                    [
                        'label' => $notificationUnread > 0 ? "Notifications ($notificationUnread)" : 'Notifications',
                        'href' => route('admin.notifications.index'),
                        'active' => request()->routeIs('admin.notifications.*'),
                    ],
                ],
            ],
            'people' => [
                'label' => 'People',
                'active' => request()->routeIs('admin.users.*')
                    || request()->routeIs('admin.partners.*')
                    || request()->routeIs('admin.partner-leads.*')
                    || request()->routeIs('admin.caregivers.moderation_logs'),
                'items' => [
                    [
                        'label' => 'Partner directory',
                        'href' => route('admin.partners.index'),
                        'active' => request()->routeIs('admin.partners.*'),
                    ],
                    [
                        'label' => 'Partner leads',
                        'href' => route('admin.partner-leads.index'),
                        'active' => request()->routeIs('admin.partner-leads.*'),
                    ],
                    [
                        'label' => 'Admin Users',
                        'href' => route('admin.users.index'),
                        'active' => request()->routeIs('admin.users.index'),
                    ],
                    [
                        'label' => 'Moderation Logs',
                        'href' => route('admin.caregivers.moderation_logs'),
                        'active' => request()->routeIs('admin.caregivers.moderation_logs'),
                    ],
                ],
            ],
            'content_ai' => [
                'label' => 'Content & AI',
                'active' => request()->routeIs('admin.content.*')
                    || request()->routeIs('admin.ai-support.*')
                    || request()->routeIs('admin.voice-ai.*')
                    || request()->routeIs('admin.provider-outreach-ai.*'),
                'items' => [
                    [
                        'label' => 'Articles',
                        'href' => route('admin.content.posts.index'),
                        'active' => request()->routeIs('admin.content.posts.*'),
                    ],
                    [
                        'label' => 'Media Library',
                        'href' => route('admin.content.media.index'),
                        'active' => request()->routeIs('admin.content.media.*'),
                    ],
                    [
                        'label' => 'Authors & Taxonomy',
                        'href' => route('admin.content.settings'),
                        'active' => request()->routeIs('admin.content.settings'),
                    ],
                    [
                        'label' => 'AI Support overview',
                        'href' => route('admin.ai-support.index'),
                        'active' => request()->routeIs('admin.ai-support.index'),
                    ],
                    [
                        'label' => 'AI Pilot Users',
                        'href' => route('admin.ai-support.pilots.index'),
                        'active' => request()->routeIs('admin.ai-support.pilots.*'),
                    ],
                    [
                        'label' => 'AI Knowledge Base',
                        'href' => route('admin.ai-support.knowledge.index'),
                        'active' => request()->routeIs('admin.ai-support.knowledge.*'),
                    ],
                    [
                        'label' => 'AI Support activity',
                        'href' => route('admin.ai-support.activity.index'),
                        'active' => request()->routeIs('admin.ai-support.activity.*'),
                    ],
                    [
                        'label' => 'AI Availability',
                        'href' => route('admin.ai-support.settings'),
                        'active' => request()->routeIs('admin.ai-support.settings'),
                    ],
                    [
                        'label' => 'Voice AI Test',
                        'href' => route('admin.voice-ai.index'),
                        'active' => request()->routeIs('admin.voice-ai.*'),
                    ],
                    [
                        'label' => 'Provider AI Outreach',
                        'href' => route('admin.provider-outreach-ai.index'),
                        'active' => request()->routeIs('admin.provider-outreach-ai.*'),
                    ],
                ],
            ],
            'communications' => [
                'label' => 'Communications & money',
                'active' => request()->routeIs('admin.sms.*')
                    || request()->routeIs('admin.payments.ops', 'admin.care-hours.*') || $giftPurchasesLink['active'],
                'items' => [
                    [
                        'label' => 'Admin SMS',
                        'href' => route('admin.sms.index'),
                        'active' => request()->routeIs('admin.sms.*'),
                    ],
                    [
                        'label' => 'Admin Payments',
                        'href' => route('admin.payments.ops'),
                        'active' => request()->routeIs('admin.payments.ops'),
                    ],
                    ['label' => 'Prepaid hours', 'href' => route('admin.care-hours.index'), 'active' => request()->routeIs('admin.care-hours.index', 'admin.care-hours.show')],
                    ['label' => 'Gift card purchases', 'href' => route('admin.care-hours.gifts.index'), 'active' => request()->routeIs('admin.care-hours.gifts.*') || $giftPurchasesLink['active']],
                ],
            ],
            'analytics' => [
                'label' => 'Analytics',
                'active' => request()->routeIs('admin.analytics.*'),
                'items' => [
                    [
                        'label' => 'Care Coverage Calendar',
                        'href' => route('admin.analytics.care-coverage-calendar'),
                        'active' => request()->routeIs('admin.analytics.care-coverage-calendar'),
                    ],
                    [
                        'label' => 'Usage Analytics',
                        'href' => route('admin.analytics.usage'),
                        'active' => request()->routeIs('admin.analytics.usage'),
                    ],
                    [
                        'label' => 'Admin Funnel',
                        'href' => route('admin.analytics.funnel'),
                        'active' => request()->routeIs('admin.analytics.funnel'),
                    ],
                    [
                        'label' => 'Admin Coverage',
                        'href' => route('admin.analytics.caregiver-map'),
                        'active' => request()->routeIs('admin.analytics.caregiver-map'),
                    ],
                ],
            ],
        ];

        $contentNavItems = [
            [
                'label' => 'Articles',
                'href' => route('admin.content.posts.index'),
                'active' => request()->routeIs('admin.content.posts.*'),
            ],
            [
                'label' => 'Media Library',
                'href' => route('admin.content.media.index'),
                'active' => request()->routeIs('admin.content.media.*'),
            ],
        ];
        if ($user?->canPublishContent()) {
            $contentNavItems[] = [
                'label' => 'Authors & Taxonomy',
                'href' => route('admin.content.settings'),
                'active' => request()->routeIs('admin.content.settings'),
            ];
        }

        $notificationHref = $isFamily
            ? route('family.notifications.index')
            : (($isCaregiver && ! $caregiverOnboardingMode) ? route('caregiver.notifications.index') : null);

        if ($isAdmin && $continuousCoverageVisible) {
            $adminNavGroups['care']['active'] = $adminNavGroups['care']['active'] || request()->routeIs('admin.continuous-coverage.*');
            $adminNavGroups['care']['items'][] = [
                'label' => 'Continuous Coverage',
                'href' => route('admin.continuous-coverage.index'),
                'active' => request()->routeIs('admin.continuous-coverage.*'),
            ];
        }

        $adminWorkQueueItems = $isAdmin
            ? array_merge(
                array_slice($adminNavGroups['acquisition']['items'], 1),
                $adminNavGroups['care']['items'],
                array_slice($adminNavGroups['communications']['items'], 1),
            )
            : [];
        $adminInsightItems = $isAdmin
            ? array_merge(
                [$adminNavGroups['acquisition']['items'][0]],
                $adminNavGroups['analytics']['items'],
            )
            : [];
        $hasActiveAdminItem = fn (array $items): bool => collect($items)->contains(
            fn (array $item): bool => $item['active'],
        );
        $adminWorkQueuesActive = $isAdmin && $hasActiveAdminItem($adminWorkQueueItems);
        $adminInsightsActive = $isAdmin && $hasActiveAdminItem($adminInsightItems);
        $adminDashboardActive = $isAdmin && request()->routeIs('admin.crm.index');
        $adminAllToolsActive = $isAdmin
            && collect($adminNavGroups)->contains(fn (array $group): bool => $group['active'])
            && ! $adminWorkQueuesActive
            && ! $adminInsightsActive;

        $primaryLinks = [];

        if ($usesAdminOrSalesNavigation) {
            $primaryLinks = [$adminCrmLink];
        } elseif ($isSdr) {
            $primaryLinks = array_merge($sdrNavLinks, [$customerCareLink, $giftPurchasesLink, $careAssistanceLink]);
        } elseif ($isCustomerSuccess) {
            $primaryLinks = $customerCareNavLinks;
        } elseif ($isPartner) {
            $primaryLinks = [
                ['label' => 'Dashboard', 'href' => route('partner.dashboard'), 'active' => request()->routeIs('partner.dashboard')],
                ['label' => 'My leads', 'href' => route('partner.leads.index'), 'active' => request()->routeIs('partner.leads.*')],
                ['label' => 'Billing', 'href' => route('partner.billing.show'), 'active' => request()->routeIs('partner.billing.*')],
            ];
        } else {
            if ($user && ! $caregiverOnboardingMode && ! $isFamily) {
                $primaryLinks[] = [
                    'label' => $isFamily ? 'Home' : 'Dashboard',
                    'href' => route('dashboard'),
                    'active' => request()->routeIs('dashboard'),
                ];
            }

            if ($isFamily) {
                $primaryLinks[] = [
                    'label' => 'Care',
                    'href' => route('family.requests.index'),
                    'active' => request()->routeIs('family.requests.index')
                        || request()->routeIs('family.requests.show')
                        || request()->routeIs('family.care.*')
                        || request()->routeIs('family.continuous-coverage.*'),
                ];
                $primaryLinks[] = [
                    'label' => 'Caregivers',
                    'href' => route('caregivers.search'),
                    'active' => request()->routeIs('caregivers.search') || request()->routeIs('caregivers.show'),
                ];
                $primaryLinks[] = [
                    'label' => $messageUnread > 0 ? "Messages ($messageUnread)" : 'Messages',
                    'href' => route('messages.index'),
                    'active' => request()->routeIs('messages.*'),
                ];
                $primaryLinks[] = [
                    'label' => 'Request care',
                    'href' => route('family.requests.create'),
                    'active' => request()->routeIs('family.requests.create'),
                    'primary' => true,
                ];
            }

            if ($isCaregiver) {
                if ($caregiverOnboardingMode) {
                    $primaryLinks[] = [
                        'label' => 'Setup',
                        'href' => route('caregiver.setup.index'),
                        'active' => request()->routeIs('caregiver.setup.*')
                            || request()->routeIs('caregiver.onboarding')
                            || request()->routeIs('caregiver.verification.*')
                            || request()->routeIs('caregiver.tasks.*')
                            || request()->routeIs('caregiver.insurance.*')
                            || request()->routeIs('caregiver.video.*')
                            || request()->routeIs('caregiver.payouts.connect.*'),
                    ];
                    $primaryLinks[] = [
                        'label' => $supportUnread > 0 ? "Support ($supportUnread)" : 'Support',
                        'href' => route('support.index'),
                        'active' => request()->routeIs('support.*'),
                    ];
                } else {
                    $primaryLinks[] = [
                        'label' => $invitationUnread > 0 ? "Work Inbox ($invitationUnread)" : 'Work Inbox',
                        'href' => route('caregiver.work-inbox.index'),
                        'active' => request()->routeIs('caregiver.work-inbox.*'),
                    ];
                    $primaryLinks[] = [
                        'label' => 'Recurring Clients',
                        'href' => route('caregiver.regular-clients.index'),
                        'active' => request()->routeIs('caregiver.regular-clients.*'),
                    ];
                    if ($continuousCoverageVisible) {
                        $primaryLinks[] = [
                            'label' => 'Coverage',
                            'href' => route('caregiver.continuous-coverage.index'),
                            'active' => request()->routeIs('caregiver.continuous-coverage.*'),
                        ];
                    }
                    $primaryLinks[] = [
                        'label' => 'My Visits',
                        'href' => route('caregiver.shifts.index'),
                        'active' => request()->routeIs('caregiver.shifts.*'),
                    ];
                    $primaryLinks[] = [
                        'label' => 'My Earnings',
                        'href' => route('caregiver.earnings.index'),
                        'active' => request()->routeIs('caregiver.earnings.*'),
                    ];
                    $primaryLinks[] = [
                        'label' => $messageUnread > 0 ? "Messages ($messageUnread)" : 'Messages',
                        'href' => route('messages.index'),
                        'active' => request()->routeIs('messages.*'),
                    ];
                }
            }
        }
    @endphp

    <div class="hc-page relative">
        <div class="flex h-[4.5rem] items-center justify-between gap-3 py-2">
            <div class="shrink-0 flex items-center">
                <a href="{{ $user ? ($isAdmin ? route('admin.crm.index') : ($isContentTeam ? route('admin.content.posts.index') : ($isSdr ? route('sdr.family-calling') : ($isFamily ? route('family.requests.index') : route('dashboard'))))) : route('landing') }}" wire:navigate class="inline-flex items-center gap-3">
                    <span class="inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-[#23483F]/10 bg-[rgba(255,253,250,0.96)] shadow-sm">
                        <img src="{{ asset('images/marketing/lolo/lolo-app-icon.svg') }}" alt="LoLo" class="block h-7 w-7 object-contain" />
                    </span>
                    <span class="block">
                        <img src="{{ asset('images/marketing/lolo/lolo-wordmark-evergreen.svg') }}" alt="LoLo" class="block h-6 w-auto object-contain sm:h-7" />
                        <span class="mt-1 hidden text-[11px] font-medium uppercase tracking-[0.16em] text-[#6E746F] md:block">{{ $isPartner ? 'Partner workspace' : ($usesAdminOrSalesNavigation ? ($isAdmin ? 'Admin console' : 'Sales workspace') : ($isSdr ? 'SDR workspace' : ($isContentTeam ? 'Content workspace' : ($isCaregiver ? 'Caregiver workspace' : ($isFamily ? 'Family workspace' : ($isCustomerSuccess ? 'Customer care' : 'Care that feels personal.')))))) }}</span>
                    </span>
                </a>
            </div>

            <div class="hidden min-w-0 flex-1 items-center gap-2 lg:flex {{ $isAdmin ? 'lg:ml-6 lg:mr-36 xl:mr-72' : 'lg:ml-8 lg:mr-72' }}" @if($isCustomerSuccess) data-customer-success-nav @endif>
                @if ($isContentTeam && ! $isAdmin)
                    <div class="relative" x-data="{ open: false }">
                        <button type="button" @click="open = !open" class="inline-flex items-center gap-1 rounded-full px-4 py-2 text-sm font-semibold transition {{ request()->routeIs('admin.content.*') ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#547067] hover:bg-[#F8F0E2] hover:text-[#23483F]' }}">
                            <span>Content</span><svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.12l3.71-3.89a.75.75 0 111.08 1.04l-4.25 4.46a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd" /></svg>
                        </button>
                        <div x-cloak x-show="open" x-transition @click.outside="open = false" class="absolute left-0 z-50 mt-2 w-56 rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.98)] p-2 shadow-xl" style="display: none;">
                            @foreach($contentNavItems as $item)<a href="{{ $item['href'] }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm font-medium {{ $item['active'] ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#23483F] hover:bg-[#F8F0E2]' }}">{{ $item['label'] }}</a>@endforeach
                        </div>
                    </div>
                @endif
                @if ($usesAdminOrSalesNavigation)
                    @if ($isAdmin)
                        <div data-admin-compact-navigation class="flex min-w-0 items-center gap-1">
                            <a
                                href="{{ $adminCrmLink['href'] }}"
                                wire:navigate
                                class="inline-flex items-center rounded-full px-3 py-2 text-sm font-semibold transition {{ $adminDashboardActive ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#547067] hover:bg-[#F8F0E2] hover:text-[#23483F]' }}"
                            >
                                Dashboard
                            </a>

                            <div class="relative" x-data="{ open: false }" @keydown.escape.window="open = false">
                                <button
                                    type="button"
                                    @click="open = !open"
                                    :aria-expanded="open"
                                    aria-controls="admin-work-queues-menu"
                                    class="inline-flex items-center gap-1 rounded-full px-3 py-2 text-sm font-semibold transition {{ $adminWorkQueuesActive ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#547067] hover:bg-[#F8F0E2] hover:text-[#23483F]' }}"
                                >
                                    <span>Work queues</span>
                                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.12l3.71-3.89a.75.75 0 111.08 1.04l-4.25 4.46a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
                                    </svg>
                                </button>

                                <div
                                    id="admin-work-queues-menu"
                                    x-cloak
                                    x-show="open"
                                    x-transition
                                    @click.outside="open = false"
                                    class="absolute left-0 z-50 mt-2 max-h-[calc(100dvh-6rem)] w-72 overflow-y-auto rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.99)] p-2 shadow-xl"
                                    style="display: none;"
                                >
                                    <div class="px-3 pb-2 pt-1">
                                        <p class="text-xs font-bold uppercase tracking-[0.14em] text-[#6E746F]">Work queues</p>
                                        <p class="mt-1 text-xs leading-5 text-[#6E746F]">The places that may need action now.</p>
                                    </div>
                                    @foreach ($adminWorkQueueItems as $item)
                                        <a
                                            href="{{ $item['href'] }}"
                                            wire:navigate
                                            @click="open = false"
                                            class="block rounded-xl px-3 py-2 text-sm font-medium {{ $item['active'] ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#23483F] hover:bg-[#F8F0E2]' }}"
                                        >
                                            {{ __($item['label']) }}
                                        </a>
                                    @endforeach
                                </div>
                            </div>

                            <div class="relative" x-data="{ open: false }" @keydown.escape.window="open = false">
                                <button
                                    type="button"
                                    @click="open = !open"
                                    :aria-expanded="open"
                                    aria-controls="admin-insights-menu"
                                    class="inline-flex items-center gap-1 rounded-full px-3 py-2 text-sm font-semibold transition {{ $adminInsightsActive ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#547067] hover:bg-[#F8F0E2] hover:text-[#23483F]' }}"
                                >
                                    <span>Insights</span>
                                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.12l3.71-3.89a.75.75 0 111.08 1.04l-4.25 4.46a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
                                    </svg>
                                </button>

                                <div
                                    id="admin-insights-menu"
                                    x-cloak
                                    x-show="open"
                                    x-transition
                                    @click.outside="open = false"
                                    class="absolute left-0 z-50 mt-2 w-64 rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.99)] p-2 shadow-xl"
                                    style="display: none;"
                                >
                                    <div class="px-3 pb-2 pt-1">
                                        <p class="text-xs font-bold uppercase tracking-[0.14em] text-[#6E746F]">Insights</p>
                                        <p class="mt-1 text-xs leading-5 text-[#6E746F]">Performance, acquisition, and coverage.</p>
                                    </div>
                                    @foreach ($adminInsightItems as $item)
                                        <a
                                            href="{{ $item['href'] }}"
                                            wire:navigate
                                            @click="open = false"
                                            class="block rounded-xl px-3 py-2 text-sm font-medium {{ $item['active'] ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#23483F] hover:bg-[#F8F0E2]' }}"
                                        >
                                            {{ __($item['label']) }}
                                        </a>
                                    @endforeach
                                </div>
                            </div>

                            <div class="relative" x-data="{ open: false, query: '' }" @keydown.escape.window="open = false; query = ''">
                                <button
                                    type="button"
                                    data-admin-all-tools
                                    @click="open = !open; if (open) { $nextTick(() => $refs.adminToolSearch.focus()) }"
                                    :aria-expanded="open"
                                    aria-controls="admin-all-tools-menu"
                                    class="inline-flex items-center gap-1.5 rounded-full px-3 py-2 text-sm font-semibold transition {{ $adminAllToolsActive ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#547067] hover:bg-[#F8F0E2] hover:text-[#23483F]' }}"
                                >
                                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                                        <path stroke-linecap="round" d="M3.5 5.5h13M3.5 10h13M3.5 14.5h13" />
                                    </svg>
                                    <span>All tools</span>
                                </button>

                                <div
                                    x-cloak
                                    x-show="open"
                                    x-transition.opacity
                                    @click="open = false; query = ''"
                                    data-admin-tools-backdrop
                                    class="fixed inset-x-0 bottom-0 top-[4.5rem] z-40 bg-[#173F36]/20 backdrop-blur-[1px]"
                                    style="display: none; background-color: rgba(23, 63, 54, 0.2);"
                                    aria-hidden="true"
                                ></div>

                                <div
                                    id="admin-all-tools-menu"
                                    x-cloak
                                    x-show="open"
                                    x-transition
                                    @click.outside="open = false; query = ''"
                                    class="fixed left-1/2 top-[4.75rem] z-50 w-[60rem] max-w-[calc(100vw-2rem)] -translate-x-1/2 overflow-hidden rounded-[1.5rem] border border-[#D8CBB9] bg-[#FFFDFA] shadow-[0_24px_70px_rgba(23,63,54,0.24)]"
                                    style="display: none; background-color: #FFFDFA; box-shadow: 0 24px 70px rgba(23, 63, 54, 0.24);"
                                >
                                    <div class="flex items-start justify-between gap-6 border-b border-[#E3D6C5] px-5 py-4">
                                        <div>
                                            <p class="font-serif text-xl font-semibold text-[#173F36]">All admin tools</p>
                                            <p class="mt-1 text-sm text-[#6E746F]">Search or browse every admin destination.</p>
                                        </div>
                                        <button type="button" @click="open = false; query = ''" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-[#6E746F] hover:bg-[#F8F0E2] hover:text-[#23483F]" aria-label="Close all tools">
                                            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" d="M5 5l10 10M15 5L5 15" /></svg>
                                        </button>
                                    </div>

                                    <div class="border-b border-[#E3D6C5] px-5 py-4">
                                        <label for="admin-tool-search" class="sr-only">Search admin tools</label>
                                        <div class="relative">
                                            <svg class="pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-[#6E746F]" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="8.5" cy="8.5" r="5.25" /><path stroke-linecap="round" d="m12.5 12.5 4 4" /></svg>
                                            <input
                                                id="admin-tool-search"
                                                x-ref="adminToolSearch"
                                                x-model.debounce.100ms="query"
                                                type="search"
                                                autocomplete="off"
                                                placeholder="Search admin tools…"
                                                class="h-11 w-full rounded-xl border border-[#D8CBB9] bg-white pl-11 pr-4 text-sm text-[#23483F] placeholder:text-[#8A8F8B] focus:border-[#0F6B5B] focus:ring-[#0F6B5B]"
                                            >
                                        </div>
                                    </div>

                                    <div class="grid max-h-[calc(100dvh-15rem)] grid-cols-3 gap-x-3 gap-y-5 overflow-y-auto p-5">
                                        @foreach ($adminNavGroups as $group)
                                            <section
                                                x-show="query === '' || Array.from($el.querySelectorAll('[data-admin-tool]')).some((item) => item.dataset.adminTool.includes(query.toLowerCase()))"
                                            >
                                                <p class="px-3 text-xs font-bold uppercase tracking-[0.14em] text-[#6E746F]">{{ $group['label'] }}</p>
                                                <div class="mt-1 space-y-0.5">
                                                    @foreach ($group['items'] as $item)
                                                        <a
                                                            href="{{ $item['href'] }}"
                                                            @unless($item['full_navigation'] ?? false) wire:navigate @endunless
                                                            data-admin-tool="{{ Illuminate\Support\Str::lower($group['label'].' '.$item['label']) }}"
                                                            x-show="query === '' || $el.dataset.adminTool.includes(query.toLowerCase())"
                                                            @click="open = false; query = ''"
                                                            class="block rounded-xl px-3 py-2 text-sm font-medium {{ $item['active'] ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#23483F] hover:bg-[#F8F0E2]' }}"
                                                        >
                                                            {{ __($item['label']) }}
                                                        </a>
                                                    @endforeach
                                                </div>
                                            </section>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                    @else
                        <x-nav-link :href="$adminCrmLink['href']" :active="$adminCrmLink['active']" wire:navigate>
                            {{ __($adminCrmLink['label']) }}
                        </x-nav-link>
                    @endif
                @elseif ($isSdr)
                    <x-nav-link :href="$adminCrmLink['href']" :active="$adminCrmLink['active']" wire:navigate>CRM</x-nav-link>
                    @foreach (['Customer care' => $customerCareNavLinks, 'Outreach' => array_slice($sdrNavLinks, 2)] as $groupLabel => $links)
                        <div class="relative" x-data="{ menuOpen: false }" @click.outside="menuOpen = false" @keydown.escape.stop="menuOpen = false; $refs.trigger.focus()">
                            <button x-ref="trigger" type="button" @click="menuOpen = !menuOpen" :aria-expanded="menuOpen" aria-controls="sdr-tools-{{ $loop->index }}" class="inline-flex min-h-11 items-center gap-2 rounded-full px-4 text-sm font-semibold {{ collect($links)->contains(fn ($link) => $link['active']) ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#547067] hover:bg-[#F8F0E2]' }}">{{ $groupLabel }} <span aria-hidden="true">⌄</span></button>
                            <div id="sdr-tools-{{ $loop->index }}" x-cloak x-show="menuOpen" class="absolute left-0 z-50 mt-2 w-64 rounded-2xl border border-[#E3D6C5] bg-[#FFFDFA] p-2 shadow-xl">
                                @foreach ($links as $link)
                                    <a href="{{ $link['href'] }}" class="block rounded-xl px-3 py-3 text-sm font-medium {{ $link['active'] ? 'bg-[#23483F] text-[#FFFBF4]' : 'text-[#23483F] hover:bg-[#F8F0E2]' }}" @if($link['active']) aria-current="page" @endif>{{ $link['label'] }}</a>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                @else
                    @foreach ($primaryLinks as $link)
                        @if (!empty($link['primary']))
                            <a
                                href="{{ $link['href'] }}"
                                wire:navigate
                                class="inline-flex items-center justify-center rounded-full px-4 py-2 text-sm font-semibold transition {{ $link['active'] ? 'bg-[#C96B55] text-white shadow-sm' : 'bg-[#23483F] text-[#FFFBF4] shadow-sm hover:bg-[#1B3D35]' }}"
                            >
                                {{ __($link['label']) }}
                            </a>
                        @else
                            <x-nav-link :href="$link['href']" :active="$link['active']" wire:navigate>
                                {{ __($link['label']) }}
                            </x-nav-link>
                        @endif
                    @endforeach
                @endif
            </div>

            <div class="ml-auto flex items-center gap-2 lg:hidden" @if ($isAdmin) wire:poll.10s.visible @endif>
                @if ($notificationHref)
                    <a
                        href="{{ $notificationHref }}"
                        wire:navigate
                        aria-label="{{ $notificationUnread > 0 ? $notificationUnread.' unread notifications' : 'Notifications' }}"
                        title="Notifications"
                        class="relative inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-2xl border border-[#E3D6C5] text-[#23483F] shadow-sm transition {{ request()->routeIs('family.notifications.*', 'caregiver.notifications.*') ? 'bg-[#F8F0E2]' : 'bg-[rgba(255,253,250,0.98)] hover:bg-[#F8F0E2]' }}"
                    >
                        <svg class="h-[20px] w-[20px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9a6 6 0 00-12 0v.75a8.967 8.967 0 01-2.312 6.022 23.848 23.848 0 005.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                        </svg>
                        @if ($notificationUnread > 0)
                            <span class="absolute -right-1 -top-1 inline-flex min-h-5 min-w-5 items-center justify-center rounded-full bg-[#C96B55] px-1 text-[10px] font-bold leading-none text-white">
                                {{ $notificationUnread > 99 ? '99+' : $notificationUnread }}
                            </span>
                        @endif
                    </a>
                @endif
                @if ($isAdmin)
                    <a
                        href="{{ route('admin.support.tickets') }}"
                        wire:navigate
                        aria-label="{{ $supportUnread > 0 ? $supportUnread.' unread support tickets' : 'Support notifications' }}"
                        class="relative inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.98)] text-[#23483F] shadow-sm hover:bg-[#F8F0E2]"
                    >
                        <svg class="h-[20px] w-[20px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9a6 6 0 00-12 0v.75a8.967 8.967 0 01-2.312 6.022 23.848 23.848 0 005.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                        </svg>
                        @if ($supportUnread > 0)
                            <span class="absolute -right-1 -top-1 inline-flex min-h-5 min-w-5 items-center justify-center rounded-full bg-[#C96B55] px-1 text-[10px] font-bold leading-none text-white">
                                {{ $supportUnread > 99 ? '99+' : $supportUnread }}
                            </span>
                        @endif
                    </a>
                @endif
                <button
                    type="button"
                    @click="open = ! open"
                    :aria-expanded="open"
                    aria-controls="mobile-primary-navigation"
                    aria-label="Toggle navigation menu"
                    class="inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.98)] text-[#23483F] shadow-sm hover:bg-[#F8F0E2]"
                >
                    <svg class="h-[24px] w-[24px]" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                        <path :class="{'hidden': open, 'inline-flex': !open}" class="inline-flex" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        <path :class="{'hidden': !open, 'inline-flex': open}" class="hidden" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </div>

        <div class="absolute right-0 top-1/2 hidden -translate-y-1/2 items-center gap-2 lg:flex" x-data="{ accountOpen: false, supportOpen: false }">
            @if ($user)
                @if ($isAdmin)
                    <div class="relative" wire:poll.10s.visible>
                        <button
                            type="button"
                            @click="supportOpen = !supportOpen; accountOpen = false"
                            :aria-expanded="supportOpen"
                            aria-controls="admin-support-notifications"
                            aria-label="{{ $supportUnread > 0 ? $supportUnread.' unread support tickets' : 'Support notifications' }}"
                            title="Support notifications"
                            class="relative inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.98)] text-[#23483F] shadow-sm transition hover:border-[#23483F]/12 hover:bg-[#F8F0E2]"
                        >
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9a6 6 0 00-12 0v.75a8.967 8.967 0 01-2.312 6.022 23.848 23.848 0 005.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                            </svg>
                            @if ($supportUnread > 0)
                                <span class="absolute -right-1 -top-1 inline-flex min-h-5 min-w-5 items-center justify-center rounded-full bg-[#C96B55] px-1 text-[10px] font-bold leading-none text-white">
                                    {{ $supportUnread > 99 ? '99+' : $supportUnread }}
                                </span>
                            @endif
                        </button>

                        <div
                            id="admin-support-notifications"
                            x-cloak
                            x-show="supportOpen"
                            x-transition
                            @click.outside="supportOpen = false"
                            class="absolute right-0 z-50 mt-2 w-[24rem] overflow-hidden rounded-[1.4rem] border border-[#E3D6C5] bg-[rgba(255,253,250,0.99)] shadow-xl"
                            style="display: none;"
                        >
                            <div class="flex items-center justify-between border-b border-[#E3D6C5] px-4 py-3">
                                <div>
                                    <p class="text-sm font-semibold text-[#23483F]">Support activity</p>
                                    <p class="mt-0.5 text-xs text-[#6E746F]">New customer and caregiver replies</p>
                                </div>
                                @if ($supportUnread > 0)
                                    <span class="rounded-full bg-[#F5E7E1] px-2.5 py-1 text-xs font-semibold text-[#A84F3B]">{{ $supportUnread }} unread</span>
                                @endif
                            </div>

                            <div class="max-h-[22rem] overflow-y-auto p-2">
                                @forelse ($supportUnreadTickets as $unreadTicket)
                                    <a
                                        href="{{ route('admin.support.tickets.show', $unreadTicket) }}"
                                        wire:navigate
                                        class="block rounded-2xl px-3 py-3 text-left transition hover:bg-[#F8F0E2]"
                                    >
                                        <div class="flex items-start justify-between gap-3">
                                            <p class="min-w-0 truncate text-sm font-semibold text-[#23483F]">#{{ $unreadTicket->id }} {{ $unreadTicket->subject }}</p>
                                            <span class="mt-1 h-2 w-2 shrink-0 rounded-full bg-[#C96B55]" aria-hidden="true"></span>
                                        </div>
                                        <p class="mt-1 text-xs text-[#6E746F]">
                                            {{ $unreadTicket->opener?->name ?: 'Former user' }}
                                            · {{ $unreadTicket->assignedAdmin?->name ? 'Assigned to '.$unreadTicket->assignedAdmin->name : 'Unassigned' }}
                                        </p>
                                        <p class="mt-1 truncate text-xs text-[#547067]">
                                            {{ $unreadTicket->latestPublicMessage?->body ?: $unreadTicket->description }}
                                        </p>
                                        <p class="mt-1 text-[11px] text-[#8A8F8B]">{{ $unreadTicket->last_public_message_at?->diffForHumans() }}</p>
                                    </a>
                                @empty
                                    <div class="px-4 py-8 text-center">
                                        <p class="text-sm font-semibold text-[#23483F]">You’re all caught up</p>
                                        <p class="mt-1 text-xs text-[#6E746F]">New support replies will appear here.</p>
                                    </div>
                                @endforelse
                            </div>

                            <a
                                href="{{ route('admin.support.tickets') }}"
                                wire:navigate
                                class="block border-t border-[#E3D6C5] px-4 py-3 text-center text-sm font-semibold text-[#0F6B5B] hover:bg-[#F8F0E2]"
                            >
                                View all support tickets
                            </a>
                        </div>
                    </div>
                @endif

                @if ($notificationHref)
                    <a
                        href="{{ $notificationHref }}"
                        wire:navigate
                        aria-label="{{ $notificationUnread > 0 ? $notificationUnread.' unread notifications' : 'Notifications' }}"
                        title="Notifications"
                        class="relative inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-[#E3D6C5] text-[#23483F] shadow-sm transition {{ request()->routeIs('family.notifications.*', 'caregiver.notifications.*') ? 'bg-[#F8F0E2]' : 'bg-[rgba(255,253,250,0.98)] hover:border-[#23483F]/12 hover:bg-[#F8F0E2]' }}"
                    >
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9a6 6 0 00-12 0v.75a8.967 8.967 0 01-2.312 6.022 23.848 23.848 0 005.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                        </svg>
                        @if ($notificationUnread > 0)
                            <span class="absolute -right-1 -top-1 inline-flex min-h-5 min-w-5 items-center justify-center rounded-full bg-[#C96B55] px-1 text-[10px] font-bold leading-none text-white">
                                {{ $notificationUnread > 99 ? '99+' : $notificationUnread }}
                            </span>
                        @endif
                    </a>
                @endif

                <button
                    type="button"
                    @click="accountOpen = !accountOpen; supportOpen = false"
                    :aria-expanded="accountOpen"
                    aria-controls="account-navigation-menu"
                    @if ($isAdmin) aria-label="Account menu for {{ $user->name }}" @endif
                    class="inline-flex items-center gap-3 rounded-2xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.98)] px-3 py-2 text-sm text-[#23483F] shadow-sm transition hover:border-[#23483F]/12 hover:bg-[#F8F0E2]"
                >
                    @if ($avatarUrl)
                        <img src="{{ $avatarUrl }}" alt="{{ $user->name }}" class="h-9 w-9 rounded-full object-cover border border-[#E3D6C5]">
                    @else
                        <span class="inline-flex h-9 w-9 items-center justify-center rounded-full bg-[#F5E7E1] text-xs font-semibold text-[#C96B55]">
                            {{ $initials }}
                        </span>
                    @endif

                    <span class="text-left {{ $isAdmin ? 'hidden xl:block' : 'hidden md:block' }}">
                        <span class="block text-sm font-semibold leading-tight text-[#23483F]">{{ $user->name }}</span>
                        <span class="block text-xs text-[#6E746F] leading-tight">{{ ucwords(str_replace('_', ' ', (string) $user->role)) }}</span>
                    </span>

                    <svg class="h-4 w-4 text-[#6E746F]" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.12l3.71-3.89a.75.75 0 111.08 1.04l-4.25 4.46a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
                    </svg>
                </button>

                <div
                    id="account-navigation-menu"
                    x-show="accountOpen"
                    x-transition
                    @click.outside="accountOpen = false"
                    class="absolute right-0 top-full z-50 mt-2 max-h-[calc(100dvh-5.5rem)] w-72 space-y-1 overflow-y-auto overscroll-contain rounded-[1.4rem] border border-[#E3D6C5] bg-[rgba(255,253,250,0.98)] p-2 shadow-xl"
                    style="display: none;"
                >
                    @if ($usesAdminOrSalesNavigation)
                        <div class="rounded-2xl border border-[#E3D6C5] bg-[#F8F0E2] px-3 py-3 text-sm text-[#23483F]">
                            <p class="font-semibold text-[#23483F]">{{ $user->name }}</p>
                            <p class="mt-1 text-xs text-[#6E746F]">{{ $user->email }}</p>
                            <p class="mt-2 text-xs font-medium uppercase tracking-[0.14em] text-[#6E746F]">{{ $isAdmin ? 'Admin account' : 'Sales account' }}</p>
                        </div>
                    @elseif ($isSdr)
                        <div class="rounded-2xl border border-[#E3D6C5] bg-[#F8F0E2] px-3 py-3 text-sm text-[#23483F]">
                            <p class="font-semibold text-[#23483F]">{{ $user->name }}</p>
                            <p class="mt-1 text-xs text-[#6E746F]">{{ $user->email }}</p>
                            <p class="mt-2 text-xs font-medium uppercase tracking-[0.14em] text-[#6E746F]">SDR account</p>
                        </div>
                        <a href="{{ route('admin.crm.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm font-semibold text-[#23483F] hover:bg-[#F8F0E2]">CRM</a>
                        <a href="{{ route('admin.customer-onboarding.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm font-semibold text-[#23483F] hover:bg-[#F8F0E2]">Customer onboarding</a>
                        <a href="{{ $careAssistanceLink['href'] }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm font-semibold text-[#23483F] hover:bg-[#F8F0E2]">Care assistance</a>
                        <a href="{{ route('sdr.family-calling') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm font-semibold text-[#23483F] hover:bg-[#F8F0E2]">Family calling console</a>
                        <a href="{{ route('admin.family-acquisition.leads') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Family leads CRM</a>
                        <a href="{{ route('sdr.calling') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Referral outreach</a>
                    @else
                        @if ($isCaregiver && $caregiverOnboardingMode)
                            <a href="{{ route('caregiver.setup.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Setup Hub</a>
                        @endif
                        <a href="{{ $myProfileHref }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">{{ $myProfileLabel }}</a>

                        @if ($publicProfileHref)
                            <a href="{{ $publicProfileHref }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">View Public Profile</a>
                        @endif

                        <a href="{{ route('profile') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Account Settings</a>
                        <a href="{{ $securityHref }}" class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Change Password</a>
                        <a href="{{ route('support.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">{{ $supportUnread > 0 ? 'Support Center ('.$supportUnread.')' : 'Support Center' }}</a>
                        @if (! ($isCaregiver && $caregiverOnboardingMode))
                            <a href="{{ route('messages.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                {{ $messageUnread > 0 ? 'Messages ('.$messageUnread.')' : 'Messages' }}
                            </a>
                        @endif
                        @if ($isFamily)
                            <a href="{{ route('family.care-profiles.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Care profiles</a>
                            <a href="{{ route('family.access') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Family access</a>
                            <a href="{{ route('family.billing.show') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Billing & Payments</a>
                            <a href="{{ route('family.notifications.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                {{ $notificationUnread > 0 ? 'Notifications ('.$notificationUnread.')' : 'Notifications' }}
                            </a>
                        @endif

                        @if ($isCaregiver && ! $caregiverOnboardingMode)
                            <a href="{{ route('caregiver.work-inbox.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                {{ $invitationUnread > 0 ? 'Work Inbox ('.$invitationUnread.')' : 'Work Inbox' }}
                            </a>
                            <a href="{{ route('caregiver.notifications.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                {{ $notificationUnread > 0 ? 'Notifications ('.$notificationUnread.')' : 'Notifications' }}
                            </a>
                            <a href="{{ route('caregiver.shifts.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                My Visits
                            </a>
                            <a href="{{ route('caregiver.earnings.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                My Earnings
                            </a>
                            <a href="{{ route('caregiver.payouts.connect.show') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                Payout Setup
                            </a>
                            <a href="{{ route('caregiver.verification.show') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                {{ $identityApproved ? 'Identity Verified' : 'Verify Identity' }}
                            </a>
                            <a href="{{ route('caregiver.invitations.index') }}" wire:navigate class="block rounded-xl px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">
                                {{ $invitationUnread > 0 ? 'Invitations ('.$invitationUnread.')' : 'Invitations' }}
                            </a>
                        @endif
                    @endif

                    <button wire:click="logout" data-clear-support-chat class="w-full rounded-xl px-3 py-2 text-left text-sm text-rose-700 hover:bg-rose-50">Log Out</button>
                </div>
            @else
                <div class="flex items-center gap-2">
                    <a href="{{ route('landing') }}" class="inline-flex items-center rounded-xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.96)] px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Families</a>
                    <a href="{{ route('landing.caregiver') }}" class="inline-flex items-center rounded-xl border border-[#E3D6C5] bg-[rgba(255,253,250,0.96)] px-3 py-2 text-sm text-[#23483F] hover:bg-[#F8F0E2]">Caregivers</a>
                    <a href="{{ route('login') }}" class="inline-flex items-center rounded-xl bg-[#23483F] px-3 py-2 text-sm font-semibold text-[#FFFBF4] shadow-sm hover:bg-[#1B3D35]">Sign in</a>
                </div>
            @endif
        </div>

    </div>

    <div
        id="mobile-primary-navigation"
        x-cloak
        x-show="open"
        x-transition.opacity
        class="max-h-[calc(100dvh-4.5rem)] overflow-y-auto overscroll-contain border-t border-[#E3D6C5]/80 bg-[rgba(255,253,250,0.98)] backdrop-blur lg:hidden"
    >
        <div class="space-y-1 px-2 pb-3 pt-2">
            @if ($isContentTeam && ! $isAdmin)
                <div class="px-2 pt-2 text-xs font-semibold uppercase tracking-[0.14em] text-[#6E746F]">Content</div>
                @foreach($contentNavItems as $item)
                    <x-responsive-nav-link :href="$item['href']" :active="$item['active']" wire:navigate>{{ __($item['label']) }}</x-responsive-nav-link>
                @endforeach
            @endif
            @if ($usesAdminOrSalesNavigation)
                <x-responsive-nav-link :href="$adminCrmLink['href']" :active="$adminCrmLink['active']" wire:navigate>
                    {{ __($isAdmin ? 'Dashboard' : $adminCrmLink['label']) }}
                </x-responsive-nav-link>

                @if ($isAdmin)
                    @foreach ($adminNavGroups as $group)
                        <div class="px-2 pt-3 text-xs font-semibold uppercase tracking-[0.14em] text-[#6E746F]">{{ $group['label'] }}</div>
                        @foreach ($group['items'] as $item)
                            @if ($item['full_navigation'] ?? false)
                                <x-responsive-nav-link :href="$item['href']" :active="$item['active']">{{ __($item['label']) }}</x-responsive-nav-link>
                            @else
                                <x-responsive-nav-link :href="$item['href']" :active="$item['active']" wire:navigate>{{ __($item['label']) }}</x-responsive-nav-link>
                            @endif
                        @endforeach
                    @endforeach
                @endif
            @elseif ($isSdr)
                @foreach ($primaryLinks as $link)
                    <x-responsive-nav-link :href="$link['href']" :active="$link['active']" wire:navigate>
                        {{ __($link['label']) }}
                    </x-responsive-nav-link>
                @endforeach
            @else
                @foreach ($primaryLinks as $link)
                    @if (!empty($link['primary']))
                        <a
                            href="{{ $link['href'] }}"
                            wire:navigate
                            class="mt-2 flex min-h-12 items-center justify-center rounded-2xl bg-[#23483F] px-4 text-base font-semibold text-[#FFFBF4] shadow-sm"
                        >
                            {{ __($link['label']) }}
                        </a>
                    @else
                        <x-responsive-nav-link :href="$link['href']" :active="$link['active']" wire:navigate>
                            {{ __($link['label']) }}
                        </x-responsive-nav-link>
                    @endif
                @endforeach
            @endif
        </div>

        <div class="border-t border-[#E3D6C5]/80 pb-3 pt-4">
            @if ($user)
                <div class="px-4">
                    <div class="font-medium text-base text-[#23483F]">{{ $user->name }}</div>
                    <div class="font-medium text-sm text-[#6E746F]">{{ $user->email }}</div>
                    <div class="mt-1 text-xs font-medium text-[#6E746F]">{{ ucwords(str_replace('_', ' ', (string) $user->role)) }}</div>
                </div>

                <div class="mt-3 space-y-1 px-2">
                    @if ($isSdr)
                        <x-responsive-nav-link :href="route('admin.crm.index')" wire:navigate>{{ __('CRM') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('admin.customer-onboarding.index')" wire:navigate>{{ __('Customer onboarding') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="$careAssistanceLink['href']" wire:navigate>{{ __('Care assistance') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('sdr.family-calling')" wire:navigate>{{ __('Family calling console') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('admin.family-acquisition.leads')" wire:navigate>{{ __('Family leads CRM') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('sdr.calling')" wire:navigate>{{ __('Referral outreach') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="$myProfileHref" wire:navigate>{{ __($myProfileLabel) }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('profile')" wire:navigate>{{ __('Account Settings') }}</x-responsive-nav-link>
                    @elseif (! $usesAdminOrSalesNavigation)
                        @if ($isCaregiver && $caregiverOnboardingMode)
                            <x-responsive-nav-link :href="route('caregiver.setup.index')" wire:navigate>{{ __('Setup Hub') }}</x-responsive-nav-link>
                        @endif
                        <x-responsive-nav-link :href="$myProfileHref" wire:navigate>{{ __($myProfileLabel) }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('profile')" wire:navigate>{{ __('Account Settings') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="$securityHref">{{ __('Change Password') }}</x-responsive-nav-link>
                        <x-responsive-nav-link :href="route('support.index')" wire:navigate>{{ $supportUnread > 0 ? __('Support Center').' ('.$supportUnread.')' : __('Support Center') }}</x-responsive-nav-link>
                        @if (! ($isCaregiver && $caregiverOnboardingMode))
                            <x-responsive-nav-link :href="route('messages.index')" wire:navigate>
                                {{ $messageUnread > 0 ? __('Messages').' ('.$messageUnread.')' : __('Messages') }}
                            </x-responsive-nav-link>
                        @endif
                        @if ($isFamily)
                            <x-responsive-nav-link :href="route('family.care-profiles.index')" wire:navigate>{{ __('Care profiles') }}</x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('family.access')" wire:navigate>{{ __('Family access') }}</x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('family.billing.show')" wire:navigate>{{ __('Billing & Payments') }}</x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('family.notifications.index')" wire:navigate>
                                {{ $notificationUnread > 0 ? __('Notifications').' ('.$notificationUnread.')' : __('Notifications') }}
                            </x-responsive-nav-link>
                        @endif
                        @if ($isCaregiver && ! $caregiverOnboardingMode)
                            <x-responsive-nav-link :href="route('caregiver.work-inbox.index')" wire:navigate>
                                {{ $invitationUnread > 0 ? __('Work Inbox').' ('.$invitationUnread.')' : __('Work Inbox') }}
                            </x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('caregiver.notifications.index')" wire:navigate>
                                {{ $notificationUnread > 0 ? __('Notifications').' ('.$notificationUnread.')' : __('Notifications') }}
                            </x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('caregiver.shifts.index')" wire:navigate>
                                {{ __('My Visits') }}
                            </x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('caregiver.earnings.index')" wire:navigate>
                                {{ __('My Earnings') }}
                            </x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('caregiver.payouts.connect.show')" wire:navigate>
                                {{ __('Payout Setup') }}
                            </x-responsive-nav-link>
                            <x-responsive-nav-link :href="route('caregiver.verification.show')" wire:navigate>
                                {{ $identityApproved ? __('Identity Verified') : __('Verify Identity') }}
                            </x-responsive-nav-link>
                        @endif
                    @endif
                    <button wire:click="logout" data-clear-support-chat class="w-full text-start">
                        <x-responsive-nav-link>{{ __('Log Out') }}</x-responsive-nav-link>
                    </button>
                </div>
            @else
                <div class="space-y-1 px-2">
                    <x-responsive-nav-link :href="route('landing')" wire:navigate>{{ __('Families') }}</x-responsive-nav-link>
                    <x-responsive-nav-link :href="route('landing.caregiver')" wire:navigate>{{ __('Caregivers') }}</x-responsive-nav-link>
                    <x-responsive-nav-link :href="route('login')" wire:navigate>{{ __('Sign in') }}</x-responsive-nav-link>
                </div>
            @endif
        </div>
    </div>
</nav>
