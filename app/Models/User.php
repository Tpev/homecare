<?php

namespace App\Models;

use App\Notifications\Auth\LoLoCareResetPasswordNotification;
use App\Notifications\Auth\LoLoCareVerifyEmailNotification;
use App\Notifications\MarketplaceEventNotification;
use App\Services\Messaging\TwilioSmsClient;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'stripe_customer_id',
        'password',
        'role',
        'content_role',
        'phone',
        'sms_opt_in',
        'sms_opted_in_at',
        'sms_opt_in_phone',
        'city',
        'state',
        'date_of_birth',
        'onboarding_completed_at',
        'family_reliability_score',
        'family_completed_bookings_count',
        'family_cancellation_count',
        'family_dispute_count',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'access_revoked_at' => 'datetime',
            'sms_opt_in' => 'boolean',
            'sms_opted_in_at' => 'datetime',
            'password' => 'hashed',
            'date_of_birth' => 'date',
            'onboarding_completed_at' => 'datetime',
            'family_reliability_score' => 'decimal:2',
            'family_completed_bookings_count' => 'integer',
            'family_cancellation_count' => 'integer',
            'family_dispute_count' => 'integer',
        ];
    }

    public function setPhoneAttribute(?string $phone): void
    {
        $this->attributes['phone'] = $phone;
        $this->attributes['sms_phone'] = TwilioSmsClient::validPhone($phone);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new LoLoCareResetPasswordNotification($token));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new LoLoCareVerifyEmailNotification);
    }

    public function routeNotificationForMail($notification): string
    {
        if ($notification instanceof MarketplaceEventNotification
            && $this->isAdministrator()
            && filled($this->notification_email)) {
            return trim((string) $this->notification_email);
        }

        return (string) $this->email;
    }

    public function isAdministrator(): bool
    {
        return $this->access_revoked_at === null && $this->role === 'admin';
    }

    public function canAccessCrm(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'sales', 'sdr'], true);
    }

    public function canAccessCaregiverCrm(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'sdr'], true);
    }

    public function canAccessCustomerOnboarding(): bool
    {
        return $this->canManageCustomerCare();
    }

    public function canAccessCareAssistance(): bool
    {
        return $this->canManageCustomerCare();
    }

    public function canManageCustomerCare(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'sdr', 'customer_success'], true);
    }

    public function canRecordFamilyReview(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'customer_success'], true);
    }

    public function canUseCareRoster(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'customer_success'], true);
    }

    public function canUseContactCenter(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'customer_success'], true);
    }

    public function canCleanUpCare(): bool
    {
        return $this->access_revoked_at === null && in_array($this->role, ['admin', 'customer_success'], true);
    }

    public function canAccessCareRequests(): bool
    {
        return $this->access_revoked_at === null
            && (in_array($this->role, ['admin', 'customer_success'], true)
                || ($this->role === 'sdr' && in_array(
                    strtolower(trim((string) $this->email)),
                    config('marketplace.care_request_staff_emails', []),
                    true,
                )));
    }

    public function canViewAiSupportPilot(): bool
    {
        return $this->isAdministrator();
    }

    public function canManageAiSupportPilot(): bool
    {
        return $this->isAdministrator();
    }

    public function canManageAiSupportControls(): bool
    {
        return $this->isAdministrator();
    }

    public function canManageKnowledgeBase(): bool
    {
        return $this->isAdministrator();
    }

    public function isContentTeamMember(): bool
    {
        return $this->access_revoked_at === null && ($this->isAdministrator()
            || in_array($this->content_role, ['author', 'editor', 'publisher'], true));
    }

    public function canReviewContent(): bool
    {
        return $this->access_revoked_at === null && ($this->isAdministrator()
            || in_array($this->content_role, ['editor', 'publisher'], true));
    }

    public function canPublishContent(): bool
    {
        return $this->access_revoked_at === null && ($this->isAdministrator() || $this->content_role === 'publisher');
    }

    public function caregiverProfile(): HasOne
    {
        return $this->hasOne(CaregiverProfile::class);
    }

    public function partnerProfile(): HasOne
    {
        return $this->hasOne(PartnerProfile::class);
    }

    public function careRequests(): HasMany
    {
        return $this->hasMany(CareRequest::class, 'family_user_id');
    }

    public function familyCareRelationships(): HasMany
    {
        return $this->hasMany(CareRelationship::class, 'family_user_id');
    }

    public function caregiverCareRelationships(): HasMany
    {
        return $this->hasMany(CareRelationship::class, 'caregiver_user_id');
    }

    public function familyCarePlans(): HasMany
    {
        return $this->hasMany(CarePlan::class, 'family_user_id');
    }

    public function caregiverCarePlans(): HasMany
    {
        return $this->hasMany(CarePlan::class, 'caregiver_user_id');
    }

    public function careRequestApplications(): HasMany
    {
        return $this->hasMany(CareRequestApplication::class, 'caregiver_user_id');
    }

    public function familyConversations(): HasMany
    {
        return $this->hasMany(CareRequestConversation::class, 'family_user_id');
    }

    public function caregiverConversations(): HasMany
    {
        return $this->hasMany(CareRequestConversation::class, 'caregiver_user_id');
    }

    public function sentCareRequestMessages(): HasMany
    {
        return $this->hasMany(CareRequestMessage::class, 'sender_user_id');
    }

    public function sentCareRequestInvitations(): HasMany
    {
        return $this->hasMany(CareRequestInvitation::class, 'family_user_id');
    }

    public function receivedCareRequestInvitations(): HasMany
    {
        return $this->hasMany(CareRequestInvitation::class, 'caregiver_user_id');
    }

    public function familyBookings(): HasMany
    {
        return $this->hasMany(CareBooking::class, 'family_user_id');
    }

    public function caregiverBookings(): HasMany
    {
        return $this->hasMany(CareBooking::class, 'caregiver_user_id');
    }

    public function familyCompletedExtraVisitRequests(): HasMany
    {
        return $this->hasMany(CompletedExtraVisitRequest::class, 'family_user_id');
    }

    public function caregiverCompletedExtraVisitRequests(): HasMany
    {
        return $this->hasMany(CompletedExtraVisitRequest::class, 'caregiver_user_id');
    }

    public function givenCareReviews(): HasMany
    {
        return $this->hasMany(CareReview::class, 'reviewer_user_id');
    }

    public function receivedCareReviews(): HasMany
    {
        return $this->hasMany(CareReview::class, 'reviewee_user_id');
    }

    public function openedSupportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'opener_user_id');
    }

    public function familyFavorites(): HasMany
    {
        return $this->hasMany(FamilyCaregiverFavorite::class, 'family_user_id');
    }

    public function favoritedByFamilies(): HasMany
    {
        return $this->hasMany(FamilyCaregiverFavorite::class, 'caregiver_user_id');
    }

    public function caregiverIdentityVerifications(): HasMany
    {
        return $this->hasMany(CaregiverIdentityVerification::class);
    }

    public function caregiverPayouts(): HasMany
    {
        return $this->hasMany(CaregiverPayout::class, 'caregiver_user_id');
    }

    public function caregiverPayoutItems(): HasMany
    {
        return $this->hasMany(CaregiverPayoutItem::class, 'caregiver_user_id');
    }

    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(UserNotificationPreference::class);
    }

    public function notificationDeliveries(): HasMany
    {
        return $this->hasMany(MarketplaceNotificationDelivery::class);
    }

    public function sentSmsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class, 'sent_by_user_id');
    }

    public function familyBookingPayments(): HasMany
    {
        return $this->hasMany(CareBookingPayment::class, 'family_user_id');
    }

    public function caregiverBookingPayments(): HasMany
    {
        return $this->hasMany(CareBookingPayment::class, 'caregiver_user_id');
    }

    public function familyHouseholdProfile(): HasOne
    {
        return $this->hasOne(FamilyHouseholdProfile::class, 'family_user_id');
    }

    public function familyRecipientProfile(): HasOne
    {
        return $this->hasOne(FamilyRecipientProfile::class, 'family_user_id');
    }

    public function createdCareRecipientProfiles(): HasMany
    {
        return $this->hasMany(CareRecipientProfile::class, 'created_by_user_id');
    }

    public function ownedFamilyAccount(): HasOne
    {
        return $this->hasOne(FamilyAccount::class, 'owner_user_id');
    }

    public function familyAccountMemberships(): HasMany
    {
        return $this->hasMany(FamilyAccountMember::class);
    }

    public function activeFamilyAccountMembership(): HasOne
    {
        return $this->hasOne(FamilyAccountMember::class)
            ->where('status', FamilyAccountMember::STATUS_ACTIVE);
    }

    public function aiSupportPilotGrants(): HasMany
    {
        return $this->hasMany(AiSupportPilotGrant::class);
    }

    public function familyAccountInvitationsSent(): HasMany
    {
        return $this->hasMany(FamilyAccountInvitation::class, 'invited_by_user_id');
    }

    public function familyConversationReads(): HasMany
    {
        return $this->hasMany(FamilyConversationRead::class);
    }
}
