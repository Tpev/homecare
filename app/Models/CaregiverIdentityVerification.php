<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CaregiverIdentityVerification extends Model
{
    use HasFactory;

    public const STATUS_NOT_STARTED = 'not_started';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_ABANDONED = 'abandoned';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_KYC_EXPIRED = 'kyc_expired';

    public const STATUS_ERROR = 'error';

    protected $fillable = [
        'caregiver_profile_id',
        'user_id',
        'didit_session_id',
        'status',
        'verification_url',
        'vendor_data',
        'session_payload',
        'decision_payload',
        'webhook_payload',
        'started_at',
        'completed_at',
        'approved_at',
        'declined_at',
        'last_webhook_at',
        'failure_reason',
        'provider_confirmed_at',
        'provider_decision_payload',
    ];

    protected function casts(): array
    {
        return [
            'session_payload' => 'array',
            'decision_payload' => 'array',
            'webhook_payload' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'approved_at' => 'datetime',
            'declined_at' => 'datetime',
            'last_webhook_at' => 'datetime',
            'provider_confirmed_at' => 'datetime',
            'provider_decision_payload' => 'array',
        ];
    }

    public static function normalizeDiditStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'approved' => self::STATUS_APPROVED,
            'declined' => self::STATUS_DECLINED,
            'in review' => self::STATUS_IN_REVIEW,
            'in progress' => self::STATUS_IN_PROGRESS,
            'abandoned' => self::STATUS_ABANDONED,
            'expired' => self::STATUS_EXPIRED,
            'kyc expired' => self::STATUS_KYC_EXPIRED,
            'not started' => self::STATUS_NOT_STARTED,
            default => self::STATUS_ERROR,
        };
    }

    public function hasUnrevokedApproval(): bool
    {
        return $this->approved_at
            && (! $this->declined_at || $this->approved_at->gt($this->declined_at));
    }

    /** Provider session expiry does not expire a completed LoLo identity check. */
    public function identityStatus(): string
    {
        if (in_array($this->status, [self::STATUS_EXPIRED, self::STATUS_KYC_EXPIRED], true)
            && $this->hasUnrevokedApproval()) {
            return self::STATUS_APPROVED;
        }

        return $this->status;
    }

    public function caregiverProfile(): BelongsTo
    {
        return $this->belongsTo(CaregiverProfile::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
