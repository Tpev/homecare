<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFamilyAccount;
use App\Models\Concerns\HasCareAssistancePricing;
use App\Support\WeeklySchedule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CareRequest extends Model
{
    use BelongsToFamilyAccount, HasCareAssistancePricing, HasFactory;

    public const TYPE_ONE_TIME = 'one_time';

    public const TYPE_RECURRING = 'recurring';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_FILLED = 'filled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    protected $hidden = ['caregiver_pay_override_cents', 'caregiver_pay_revision', 'caregiver_pay_key'];

    protected static function booted(): void
    {
        static::creating(fn (self $request) => app(\App\Support\CaregiverCompensation::class)->initializeFamilyRequest($request));
    }

    protected $fillable = [
        'family_account_id',
        'family_user_id',
        'created_by_user_id',
        'staff_managed',
        'staff_archived_at',
        'staff_request_key',
        'care_plan_id',
        'care_arrangement_id',
        'is_system_generated',
        'origin',
        'ai_support_ticket_id',
        'ai_support_action_evidence_id',
        'title',
        'additional_info',
        'scope_of_work',
        'time_expectations',
        'home_access_notes',
        'preferred_response_hours',
        'status',
        'is_private',
        'first_applicant_at',
        'first_shortlist_at',
        'first_hire_at',
        'request_type',
        'budget_min',
        'budget_max',
        'requested_start_at',
        'requested_end_at',
        'recurring_days',
        'recurring_start_time',
        'recurring_end_time',
        'recurring_schedule',
        'recurring_starts_on',
        'recurring_ends_on',
        'address_line1',
        'address_line2',
        'city',
        'state',
        'zip',
        'lat',
        'lng',
    ];

    protected function casts(): array
    {
        return [
            'budget_min' => 'decimal:2',
            'budget_max' => 'decimal:2',
            'preferred_response_hours' => 'integer',
            'is_private' => 'boolean',
            'staff_managed' => 'boolean',
            'caregiver_pay_override_cents' => 'integer',
            'caregiver_pay_revision' => 'integer',
            'staff_archived_at' => 'datetime',
            'requested_start_at' => 'datetime',
            'requested_end_at' => 'datetime',
            'first_applicant_at' => 'datetime',
            'first_shortlist_at' => 'datetime',
            'first_hire_at' => 'datetime',
            'is_system_generated' => 'boolean',
            'recurring_days' => 'array',
            'recurring_schedule' => 'array',
            'recurring_starts_on' => 'date',
            'recurring_ends_on' => 'date',
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(User::class, 'family_user_id');
    }

    public function carePlan(): BelongsTo
    {
        return $this->belongsTo(CarePlan::class);
    }

    public function sourceCarePlans(): HasMany
    {
        return $this->hasMany(CarePlan::class, 'source_care_request_id');
    }

    public function careArrangement(): BelongsTo
    {
        return $this->belongsTo(CareArrangement::class);
    }

    public function recipient(): HasOne
    {
        return $this->hasOne(CareRecipient::class);
    }

    public function thirdPartyContact(): HasOne
    {
        return $this->hasOne(CareRequestThirdPartyContact::class);
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(CareTask::class, 'care_request_task')
            ->withPivot('task_note')
            ->withTimestamps();
    }

    public function applications(): HasMany
    {
        return $this->hasMany(CareRequestApplication::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(CareRequestConversation::class);
    }

    public function booking(): HasOne
    {
        return $this->hasOne(CareBooking::class)->whereNull('replacement_released_at');
    }

    public function releasedBookings(): HasMany
    {
        return $this->hasMany(CareBooking::class)->whereNotNull('replacement_released_at')->latest('id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CareReview::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(CareRequestInvitation::class);
    }

    public function scopeVisibleToCaregiver(Builder $query, User|int $caregiver): Builder
    {
        $caregiverId = $caregiver instanceof User ? (int) $caregiver->id : $caregiver;

        return $query->where(function (Builder $visibility) use ($caregiverId): void {
            $visibility
                ->where('is_private', false)
                ->orWhereHas('invitations', function (Builder $invitations) use ($caregiverId): void {
                    $invitations
                        ->where('caregiver_user_id', $caregiverId)
                        ->where(function (Builder $state): void {
                            $state
                                ->where('status', CareRequestInvitation::STATUS_ACCEPTED)
                                ->orWhere(function (Builder $pending): void {
                                    $pending
                                        ->where('status', CareRequestInvitation::STATUS_PENDING)
                                        ->where(function (Builder $expiry): void {
                                            $expiry->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                                        });
                                });
                        });
                })
                ->orWhereHas('applications', fn (Builder $applications) => $applications
                    ->where('caregiver_user_id', $caregiverId));
        });
    }

    public function scopeAcceptingApplications(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where(function (Builder $availability) use ($at): void {
            $availability
                ->where('request_type', '!=', self::TYPE_ONE_TIME)
                ->orWhere(function (Builder $oneTime) use ($at): void {
                    $oneTime
                        ->where('request_type', self::TYPE_ONE_TIME)
                        ->where(function (Builder $schedule) use ($at): void {
                            $schedule
                                ->where('requested_end_at', '>', $at)
                                ->orWhere(function (Builder $withoutEnd) use ($at): void {
                                    $withoutEnd
                                        ->whereNull('requested_end_at')
                                        ->where('requested_start_at', '>', $at);
                                });
                        });
                });
        });
    }

    public function isAcceptingApplications(?CarbonInterface $at = null): bool
    {
        if ($this->request_type !== self::TYPE_ONE_TIME) {
            return true;
        }

        $endsAt = $this->requested_end_at ?: $this->requested_start_at;

        return $endsAt !== null && $endsAt->gt($at ?? now());
    }

    public function applicationWindowHasEnded(?CarbonInterface $at = null): bool
    {
        return ! $this->isAcceptingApplications($at);
    }

    public function isRecurring(): bool
    {
        return $this->request_type === self::TYPE_RECURRING;
    }

    /** @return list<array{day:int,start_time:string,end_time:string}> */
    public function recurringScheduleSlots(): array
    {
        $slots = WeeklySchedule::normalize($this->recurring_schedule);
        $legacy = WeeklySchedule::normalize(
            null,
            $this->recurring_days,
            $this->recurring_start_time,
            $this->recurring_end_time,
        );

        if ($slots === [] || $legacy === []) {
            return $slots !== [] ? $slots : $legacy;
        }

        $firstSlot = WeeklySchedule::first($slots);
        $firstLegacy = WeeklySchedule::first($legacy);
        $legacyStillMatches = WeeklySchedule::days($slots) === WeeklySchedule::days($legacy)
            && $firstSlot['start_time'] === $firstLegacy['start_time']
            && $firstSlot['end_time'] === $firstLegacy['end_time'];

        return $legacyStillMatches ? $slots : $legacy;
    }

    public function recurringScheduleLabel(): string
    {
        return WeeklySchedule::label($this->recurringScheduleSlots());
    }
}
