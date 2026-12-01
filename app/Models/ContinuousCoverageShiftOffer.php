<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContinuousCoverageShiftOffer extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $offer) {
            $shift = ContinuousCoverageShift::lockForUpdate()->findOrFail($offer->continuous_coverage_shift_id);
            $quote = app(\App\Services\ContinuousCoverage\ContinuousCoveragePricingService::class)->quoteForShift($shift, $offer->caregiver);
            $offer->forceFill(['caregiver_accepted_rate_cents' => $quote['caregiver_gross_rate_cents'],
                'caregiver_accepted_fee_policy' => $quote['caregiver_fee_policy'], 'caregiver_pay_revision' => (int) $shift->caregiver_pay_revision]);
        });
    }

    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_NOT_SELECTED = 'not_selected';

    protected $fillable = [
        'replacement_case_id', 'continuous_coverage_shift_id',
        'roster_member_id', 'caregiver_user_id', 'status', 'expires_at',
        'responded_at',
    ];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'responded_at' => 'datetime', 'caregiver_accepted_rate_cents' => 'integer', 'caregiver_pay_revision' => 'integer'];
    }

    public function replacementCase(): BelongsTo
    {
        return $this->belongsTo(ContinuousCoverageReplacementCase::class, 'replacement_case_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ContinuousCoverageShift::class, 'continuous_coverage_shift_id');
    }

    public function rosterMember(): BelongsTo
    {
        return $this->belongsTo(ContinuousCoverageRosterMember::class, 'roster_member_id');
    }

    public function caregiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caregiver_user_id');
    }
}
