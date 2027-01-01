<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFamilyAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class CareBooking extends Model
{
    // Internal compensation is accessed explicitly by authorized services, never serialized to clients.
    protected $hidden = ['caregiver_gross_rate_cents', 'caregiver_fee_policy', 'caregiver_pay_override_cents',
        'caregiver_pay_revision', 'caregiver_pay_key', 'agreement_snapshot',
        'auto_approval_enrolled_at', 'auto_approval_attempted_at'];

    use BelongsToFamilyAccount, HasFactory;

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_REVIEWED = 'reviewed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'financial_reference',
        'pricing_version',
        'pricing_agreement_id',
        'family_care_rate_cents',
        'family_processing_fee_rate_cents',
        'caregiver_gross_rate_cents',
        'caregiver_fee_policy',
        'pricing_snapshotted_at',
        'care_request_id',
        'care_plan_id',
        'occurrence_key',
        'occurrence_revision',
        'plan_visit_kind',
        'plan_schedule_version',
        'care_request_application_id',
        'family_account_id',
        'family_user_id',
        'caregiver_user_id',
        'agreement_snapshot',
        'family_terms_accepted_at',
        'caregiver_terms_accepted_at',
        'check_in_override_at',
        'check_in_override_by_user_id',
        'check_in_override_reason',
        'status',
        'scheduled_start_at',
        'scheduled_end_at',
        'started_at',
        'check_in_lat',
        'check_in_lng',
        'check_in_accuracy_meters',
        'check_in_source',
        'check_in_note',
        'paused_at',
        'total_paused_seconds',
        'completed_at',
        'check_out_lat',
        'check_out_lng',
        'check_out_accuracy_meters',
        'check_out_source',
        'check_out_note',
        'timesheet_submitted_at',
        'expected_minutes',
        'worked_minutes',
        'family_confirmed_at',
        'family_confirmed_by_user_id',
        'dispute_opened_at',
        'dispute_opened_by_user_id',
        'dispute_reason',
        'dispute_status',
        'no_show_flag',
        'late_cancel_flag',
        'reviewed_at',
        'cancelled_at',
        'cancelled_by_user_id',
        'cancellation_reason',
        'replacement_released_at',
        'last_rescheduled_at',
        'last_reschedule_reason',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'family_care_rate_cents' => 'integer',
            'family_processing_fee_rate_cents' => 'integer',
            'caregiver_gross_rate_cents' => 'integer',
            'caregiver_pay_override_cents' => 'integer',
            'caregiver_pay_revision' => 'integer',
            'pricing_snapshotted_at' => 'datetime',
            'agreement_snapshot' => 'array',
            'family_terms_accepted_at' => 'datetime',
            'caregiver_terms_accepted_at' => 'datetime',
            'check_in_override_at' => 'datetime',
            'plan_schedule_version' => 'integer',
            'started_at' => 'datetime',
            'check_in_lat' => 'decimal:7',
            'check_in_lng' => 'decimal:7',
            'check_in_accuracy_meters' => 'decimal:2',
            'paused_at' => 'datetime',
            'total_paused_seconds' => 'integer',
            'completed_at' => 'datetime',
            'check_out_lat' => 'decimal:7',
            'check_out_lng' => 'decimal:7',
            'check_out_accuracy_meters' => 'decimal:2',
            'timesheet_submitted_at' => 'datetime',
            'family_confirmed_at' => 'datetime',
            'dispute_opened_at' => 'datetime',
            'no_show_flag' => 'boolean',
            'late_cancel_flag' => 'boolean',
            'reviewed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'replacement_released_at' => 'datetime',
            'last_rescheduled_at' => 'datetime',
        ];
    }

    public function careHourSettlement(): HasOne
    {
        return $this->hasOne(CareHourSettlement::class);
    }

    public function careHourFunding(): HasOne
    {
        return $this->hasOne(CareHourBookingFunding::class)->whereNotNull('committed_at');
    }

    public function careRequest(): BelongsTo
    {
        return $this->belongsTo(CareRequest::class);
    }

    public function carePlan(): BelongsTo
    {
        return $this->belongsTo(CarePlan::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(CareRequestApplication::class, 'care_request_application_id');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(User::class, 'family_user_id');
    }

    public function caregiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caregiver_user_id');
    }

    public function checkInOverrideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'check_in_override_by_user_id');
    }

    public function checkInWindowOpensAt(): ?\Illuminate\Support\Carbon
    {
        return $this->scheduled_start_at?->copy()->subMinutes(
            max(0, (int) config('marketplace.regular_care.check_in_opens_minutes_before', 30))
        );
    }

    public function checkInWindowClosesAt(): ?\Illuminate\Support\Carbon
    {
        return $this->scheduled_start_at?->copy()->addMinutes(
            self::regularCareCheckInGraceMinutes()
        );
    }

    public static function regularCareCheckInGraceMinutes(): int
    {
        return max(0, (int) config('marketplace.regular_care.check_in_closes_minutes_after', 120));
    }

    public function checkInWindowHasClosed(?Carbon $at = null): bool
    {
        if (! $this->care_plan_id || $this->hasCheckInOverride() || ! $this->checkInWindowClosesAt()) {
            return false;
        }

        return ($at ?? now())->gt($this->checkInWindowClosesAt());
    }

    public function scopeWhereScheduledCheckInNotExpired(Builder $query, ?Carbon $at = null): Builder
    {
        $cutoff = ($at ?? now())->copy()->subMinutes(self::regularCareCheckInGraceMinutes());

        return $query->where(function (Builder $bookingQuery) use ($cutoff): void {
            $bookingQuery
                ->whereNull('care_plan_id')
                ->orWhereNull('scheduled_start_at')
                ->orWhere('scheduled_start_at', '>=', $cutoff)
                ->orWhere(function (Builder $overrideQuery): void {
                    $overrideQuery
                        ->whereNotNull('check_in_override_at')
                        ->whereNotNull('check_in_override_by_user_id');
                });
        });
    }

    public function hasCheckInOverride(): bool
    {
        return $this->check_in_override_at !== null && $this->check_in_override_by_user_id !== null;
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    public function disputeOpenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispute_opened_by_user_id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(CareBookingChangeRequest::class)->latest();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CareReview::class);
    }

    public function isEligibleForFamilyReview(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_REVIEWED], true)
            && $this->family_confirmed_at !== null
            && $this->dispute_status !== 'open';
    }

    public function familyReviewForCaregiver(): ?CareReview
    {
        // A shared family account can have more than one person managing this visit.
        return $this->reviews->firstWhere('reviewee_user_id', $this->caregiver_user_id);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CareBookingEvent::class)->orderByDesc('happened_at');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(CareBookingCorrection::class)->latest();
    }

    public function timeCorrections(): HasMany
    {
        return $this->hasMany(CareBookingTimeCorrection::class)->latest('version');
    }

    public function latestTimeCorrection(): HasOne
    {
        return $this->hasOne(CareBookingTimeCorrection::class)->latestOfMany('version');
    }

    public function taskChecks(): HasMany
    {
        return $this->hasMany(CareBookingTaskCheck::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(CareBookingIncident::class)->orderByDesc('reported_at');
    }

    public function payoutItem(): HasOne
    {
        return $this->hasOne(CaregiverPayoutItem::class, 'care_booking_id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(CareBookingPayment::class, 'care_booking_id');
    }

    public function paymentOperations(): HasMany
    {
        return $this->hasMany(CareBookingPaymentOperation::class, 'care_booking_id');
    }

    public function completedExtraVisitRequest(): HasOne
    {
        return $this->hasOne(CompletedExtraVisitRequest::class, 'care_booking_id');
    }

    protected static function booted(): void
    {
        static::creating(function (CareBooking $booking): void {
            $booking->financial_reference ??= 'SHIFT-'.Str::upper((string) Str::ulid());
            // Enroll once at creation. Never opt existing visits in on edit or resubmission.
            $booking->auto_approval_enrolled_at = $booking->status === self::STATUS_SCHEDULED
                && ! $booking->started_at && ! $booking->completed_at && ! $booking->timesheet_submitted_at
                ? now() : null;

            if ($booking->pricing_version) {
                return;
            }

            $pricing = app(\App\Support\MarketplacePricing::class);
            if ($pricing->currentPricingEnabled() || $pricing->hasUnappliedAgreement($booking)) {
                $booking->forceFill($pricing->currentSnapshotAttributes($booking));
            }
        });
    }
}
