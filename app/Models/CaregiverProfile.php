<?php

namespace App\Models;

use App\Services\Marketplace\CaregiverCertificationPresenter;
use App\Services\Screening\CaregiverWorkEligibility;
use App\Support\CaregiverCertificationCriteria;
use App\Support\CaregiverDemographics;
use App\Support\MarketplacePricing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class CaregiverProfile extends Model
{
    use HasFactory;

    public const INSURANCE_NOT_PROVIDED = 'not_provided';

    public const INSURANCE_NO = 'no_insurance';

    public const INSURANCE_YES = 'insured';

    protected $fillable = [
        'user_id',
        'slug',
        'profile_photo_path',
        'intro_video_path',
        'intro_video_uploaded_at',
        'bio',
        'hourly_rate',
        'pricing_tier',
        'platform_hourly_rate',
        'years_experience',
        'gender',
        'demographics_schema_version',
        'care_background_schema_version',
        'care_experience_notes',
        'care_experience_answered_at',
        'certifications_answered_at',
        'service_area_zip',
        'service_radius_miles',
        'is_accepting_new_clients',
        'insurance_status',
        'insurance_document_path',
        'insurance_verified_at',
        'status',
        'screening_legacy_at',
        'screening_legacy_access',
        'screening_initial_approved_at',
        'screening_suspended_at',
        'screening_suspension_case_id',
        'screening_next_due_at',
        'review_submitted_at',
        'reviewed_at',
        'reviewed_by',
        'rejection_reason',
        'average_rating',
        'reviews_count',
        'identity_verified_at',
        'identity_verification_status',
        'identity_verification_session_id',
        'identity_verification_checked_at',
        'stripe_connect_account_id',
        'stripe_connect_onboarding_completed_at',
        'stripe_charges_enabled',
        'stripe_payouts_enabled',
        'stripe_connect_last_synced_at',
        'background_check_verified_at',
        'top_caregiver',
        'invite_response_rate',
        'avg_invite_response_minutes',
        'response_metrics_updated_at',
        'reliability_score',
        'completed_bookings_count',
        'cancellation_count',
        'dispute_count',
        'on_time_check_in_count',
    ];

    protected function casts(): array
    {
        return [
            'hourly_rate' => 'decimal:2',
            'platform_hourly_rate' => 'decimal:2',
            'care_background_schema_version' => 'integer',
            'demographics_schema_version' => 'integer',
            'care_experience_answered_at' => 'datetime',
            'certifications_answered_at' => 'datetime',
            'is_accepting_new_clients' => 'boolean',
            'intro_video_uploaded_at' => 'datetime',
            'insurance_verified_at' => 'datetime',
            'review_submitted_at' => 'datetime',
            'screening_legacy_at' => 'datetime',
            'screening_legacy_access' => 'boolean',
            'screening_initial_approved_at' => 'datetime',
            'screening_suspended_at' => 'datetime',
            'screening_suspension_case_id' => 'integer',
            'screening_next_due_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'identity_verified_at' => 'datetime',
            'identity_verification_checked_at' => 'datetime',
            'stripe_connect_onboarding_completed_at' => 'datetime',
            'stripe_charges_enabled' => 'boolean',
            'stripe_payouts_enabled' => 'boolean',
            'stripe_connect_last_synced_at' => 'datetime',
            'background_check_verified_at' => 'datetime',
            'top_caregiver' => 'boolean',
            'invite_response_rate' => 'decimal:2',
            'avg_invite_response_minutes' => 'integer',
            'response_metrics_updated_at' => 'datetime',
            'reliability_score' => 'decimal:2',
            'completed_bookings_count' => 'integer',
            'cancellation_count' => 'integer',
            'dispute_count' => 'integer',
            'on_time_check_in_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $profile): void {
            if (blank($profile->slug) && $profile->user_id) {
                $name = $profile->relationLoaded('user') ? $profile->user?->name : $profile->user()->value('name');
                $base = (Str::slug(Str::substr((string) $name, 0, 180)) ?: 'caregiver').'-'.$profile->user_id;
                $slug = $base;
                $suffix = 2;
                while (static::query()->where('slug', $slug)
                    ->when($profile->exists, fn (Builder $query) => $query->whereKeyNot($profile->getKey()))->exists()) {
                    $slug = $base.'-'.$suffix++;
                }
                $profile->slug = $slug;
            }

            $pricing = app(MarketplacePricing::class);
            $profile->pricing_tier = $pricing->normalizeTier($profile->pricing_tier);

            if (! $profile->platform_hourly_rate || (float) $profile->platform_hourly_rate <= 0) {
                $profile->platform_hourly_rate = $pricing->rateForTier($profile->pricing_tier);
            }

            if (! $profile->insurance_status) {
                $profile->insurance_status = self::INSURANCE_NOT_PROVIDED;
            }
        });
    }

    public function scopeDiscoverable(Builder $query): Builder
    {
        $excludedSlugs = config('marketplace.caregiver_discovery_excluded_slugs', []);

        // A broken profile URL must never take down the whole discovery page.
        return app(CaregiverWorkEligibility::class)->constrain($query)
            ->whereNotNull('caregiver_profiles.slug')
            ->whereRaw("TRIM(caregiver_profiles.slug) <> ''")
            ->whereNotIn('caregiver_profiles.slug', $excludedSlugs);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function genderLabel(): ?string
    {
        return CaregiverDemographics::genderOptions()[$this->gender] ?? null;
    }

    public function age(): ?int
    {
        return CaregiverDemographics::age(($this->user?->getAttributes() ?? [])['date_of_birth'] ?? null);
    }

    public function requiresDemographics(): bool
    {
        return (int) $this->demographics_schema_version >= CaregiverDemographics::SCHEMA_VERSION;
    }

    public function demographicsAreAnswered(): bool
    {
        return $this->genderLabel() !== null && $this->age() !== null;
    }

    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'caregiver_skill')->withTimestamps();
    }

    public function languages(): BelongsToMany
    {
        return $this->belongsToMany(Language::class, 'caregiver_language')->withTimestamps();
    }

    public function availabilities(): HasMany
    {
        return $this->hasMany(CaregiverAvailability::class);
    }

    public function careExperiences(): BelongsToMany
    {
        return $this->belongsToMany(
            CaregiverExperienceType::class,
            'caregiver_profile_experience'
        )->withTimestamps();
    }

    public function certifications(): HasMany
    {
        return $this->hasMany(CaregiverCertification::class);
    }

    public function publicCertifications(): HasMany
    {
        return $this->hasMany(CaregiverCertification::class)
            ->select(CaregiverCertification::PUBLIC_DETAIL_COLUMNS)
            ->publiclyVisible()
            ->with('type:id,slug,label,sort_order');
    }

    public function publicSearchCertifications(): HasMany
    {
        return $this->hasMany(CaregiverCertification::class)
            ->select(CaregiverCertification::PUBLIC_TAG_COLUMNS)
            ->publiclyVisible()
            ->with('type:id,slug,label,sort_order');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(CaregiverProfileVersion::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function moderationLogs(): HasMany
    {
        return $this->hasMany(CaregiverModerationLog::class);
    }

    public function identityVerifications(): HasMany
    {
        return $this->hasMany(CaregiverIdentityVerification::class);
    }

    public function latestIdentityVerification(): HasOne
    {
        return $this->hasOne(CaregiverIdentityVerification::class)->latestOfMany();
    }

    public function hasIdentityVerifiedBadge(): bool
    {
        return (bool) $this->identity_verified_at
            || $this->identity_verification_status === CaregiverIdentityVerification::STATUS_APPROVED;
    }

    public function hasBackgroundCheckBadge(): bool
    {
        return (bool) $this->background_check_verified_at;
    }

    public function hasTopCaregiverBadge(): bool
    {
        if ((bool) $this->top_caregiver) {
            return true;
        }

        return $this->status === 'active'
            && (int) $this->reviews_count >= 8
            && (float) $this->average_rating >= 4.8;
    }

    public function marketplaceReadinessChecks(): array
    {
        return [
            'bio' => filled($this->bio),
            'years_experience' => ! is_null($this->years_experience),
            'service_area_zip' => filled($this->service_area_zip),
            'service_radius_miles' => ! is_null($this->service_radius_miles),
            'tasks' => $this->relationLoaded('skills') ? $this->skills->isNotEmpty() : $this->skills()->exists(),
            'languages' => $this->relationLoaded('languages') ? $this->languages->isNotEmpty() : $this->languages()->exists(),
            'availability' => $this->relationLoaded('availabilities') ? $this->availabilities->isNotEmpty() : $this->availabilities()->exists(),
            'identity_verification' => $this->hasIdentityVerifiedBadge(),
        ];
    }

    public function marketplaceCompletenessPercent(): int
    {
        $checks = $this->marketplaceReadinessChecks();

        return (int) round((collect($checks)->filter()->count() / count($checks)) * 100);
    }

    public function isMarketplaceReady(): bool
    {
        return app(CaregiverWorkEligibility::class)->allowsNewWork($this)
            && $this->marketplaceCompletenessPercent() >= 100;
    }

    public function isReadyForInvitation(): bool
    {
        // The invitation contains the requested hours; saved availability is
        // optional when the caregiver decides whether to accept that visit.
        return app(CaregiverWorkEligibility::class)->allowsNewWork($this)
            && collect($this->marketplaceReadinessChecks())->except('availability')->every(fn (bool $ready) => $ready);
    }

    public function insuranceIsComplete(): bool
    {
        if ($this->insurance_status === self::INSURANCE_NO) {
            return true;
        }

        if ($this->insurance_status === self::INSURANCE_YES) {
            return filled($this->insurance_document_path);
        }

        return false;
    }

    public function stripeConnectIsReady(): bool
    {
        return filled($this->stripe_connect_account_id)
            && (bool) $this->stripe_charges_enabled
            && (bool) $this->stripe_payouts_enabled;
    }

    public function resolvePlatformHourlyRate(): float
    {
        if ($this->platform_hourly_rate && (float) $this->platform_hourly_rate > 0) {
            return (float) $this->platform_hourly_rate;
        }

        return app(MarketplacePricing::class)->rateForTier($this->pricing_tier);
    }

    public function platformRateLabel(): string
    {
        return app(MarketplacePricing::class)->labelForTier($this->pricing_tier);
    }

    public function requiresCareBackground(): bool
    {
        return (int) $this->care_background_schema_version >= 1;
    }

    public function careBackgroundIsAnswered(): bool
    {
        return (bool) $this->care_experience_answered_at
            && (bool) $this->certifications_answered_at;
    }

    /**
     * @return array<int, array{label:string, verified:bool, kind:string}>
     */
    public function publicCareBackgroundTags(int $limit = 3): array
    {
        $experiences = $this->relationLoaded('careExperiences')
            ? $this->careExperiences
            : $this->careExperiences()->where('active', true)->orderBy('sort_order')->get();
        $certificationTags = collect($this->publicCertificationSummary(null, $limit)['tags'])
            ->map(fn (array $tag): array => [
                'label' => $tag['label'],
                'verified' => $tag['verified'],
                'kind' => 'certification',
            ]);

        $experienceTags = $experiences
            ->sortBy('sort_order')
            ->map(fn (CaregiverExperienceType $experience): array => [
                'label' => $experience->label,
                'verified' => false,
                'kind' => 'experience',
            ]);

        return $certificationTags
            ->concat($experienceTags)
            ->filter(fn (array $tag) => filled($tag['label']))
            ->unique(fn (array $tag) => mb_strtolower($tag['label']))
            ->take(max(0, $limit))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{label:string,verified:bool,kind:string}>
     */
    public function publicCareExperienceTags(int $limit = 3): array
    {
        $experiences = $this->relationLoaded('careExperiences')
            ? $this->careExperiences
            : $this->careExperiences()->where('active', true)->orderBy('sort_order')->get();

        return $experiences
            ->where('active', true)
            ->sortBy('sort_order')
            ->map(fn (CaregiverExperienceType $experience): array => [
                'label' => $experience->label,
                'verified' => false,
                'kind' => 'experience',
            ])
            ->filter(fn (array $tag): bool => filled($tag['label']))
            ->take(max(0, $limit))
            ->values()
            ->all();
    }

    /**
     * @return array{tags:array<int, array{type_id:int,type_slug:string,label:string,status_label:string,verified:bool,matches_filter:bool,sort_order:int}>,hidden_count:int,total:int}
     */
    public function publicCertificationSummary(
        ?CaregiverCertificationCriteria $criteria = null,
        int $limit = 3,
    ): array {
        return app(CaregiverCertificationPresenter::class)->summary($this, $criteria, $limit);
    }
}
