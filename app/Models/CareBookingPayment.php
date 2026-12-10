<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFamilyAccount;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CareBookingPayment extends Model
{
    protected $hidden = ['caregiver_gross_rate_cents', 'caregiver_fee_policy', 'caregiver_pay_revision',
        'caregiver_gross_amount_cents', 'caregiver_amount_cents', 'platform_margin_cents', 'platform_contribution_cents',
        'platform_fee_cents', 'stripe_processing_fee_cents', 'metadata'];

    use BelongsToFamilyAccount, HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_AUTHORIZATION_REQUIRED = 'authorization_required';

    public const STATUS_REAUTH_REQUIRED = 'reauth_required';

    public const STATUS_AUTHORIZED = 'authorized';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_TRANSFERRED = 'transferred';

    public const STATUS_TRANSFER_FAILED = 'transfer_failed';

    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const FAMILY_ACTION_REQUIRED_STATUSES = [
        self::STATUS_AUTHORIZATION_REQUIRED,
        self::STATUS_REAUTH_REQUIRED,
        self::STATUS_FAILED,
    ];

    protected $fillable = [
        'care_booking_id',
        'financial_reference',
        'pricing_version',
        'caregiver_pay_revision',
        'platform_margin_cents',
        'platform_contribution_cents',
        'pricing_agreement_id',
        'caregiver_fee_policy',
        'worked_minutes',
        'family_care_rate_cents',
        'family_processing_fee_rate_cents',
        'caregiver_gross_rate_cents',
        'family_account_id',
        'family_user_id',
        'initiated_by_user_id',
        'caregiver_user_id',
        'status',
        'currency',
        'stripe_customer_id',
        'stripe_payment_method_id',
        'stripe_payment_intent_id',
        'stripe_payment_intent_client_secret',
        'stripe_overage_payment_intent_id',
        'stripe_primary_charge_id',
        'stripe_overage_charge_id',
        'stripe_transfer_group',
        'stripe_transfer_id',
        'stripe_last_refund_id',
        'stripe_last_transfer_reversal_id',
        'amount_authorized_cents',
        'amount_captured_cents',
        'family_care_amount_cents',
        'family_processing_fee_cents',
        'amount_refunded_cents',
        'amount_overage_cents',
        'overage_pending_cents',
        'platform_fee_cents',
        'caregiver_gross_amount_cents',
        'stripe_processing_fee_cents',
        'caregiver_amount_cents',
        'fee_finalization_status',
        'fee_finalized_at',
        'authorization_expires_at',
        'authorized_at',
        'reauthorized_at',
        'captured_at',
        'transferred_at',
        'failed_at',
        'last_error',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'worked_minutes' => 'integer',
            'caregiver_pay_revision' => 'integer',
            'platform_margin_cents' => 'integer',
            'platform_contribution_cents' => 'integer',
            'family_care_rate_cents' => 'integer',
            'family_processing_fee_rate_cents' => 'integer',
            'caregiver_gross_rate_cents' => 'integer',
            'family_care_amount_cents' => 'integer',
            'family_processing_fee_cents' => 'integer',
            'caregiver_gross_amount_cents' => 'integer',
            'stripe_processing_fee_cents' => 'integer',
            'authorization_expires_at' => 'datetime',
            'authorized_at' => 'datetime',
            'reauthorized_at' => 'datetime',
            'captured_at' => 'datetime',
            'transferred_at' => 'datetime',
            'failed_at' => 'datetime',
            'fee_finalized_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(CareBooking::class, 'care_booking_id');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(User::class, 'family_user_id');
    }

    public function caregiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caregiver_user_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CareBookingPaymentAttempt::class, 'care_booking_payment_id');
    }

    public function operations(): HasMany
    {
        return $this->hasMany(CareBookingPaymentOperation::class, 'care_booking_payment_id');
    }

    public function requiresFamilyAction(): bool
    {
        return in_array($this->status, self::FAMILY_ACTION_REQUIRED_STATUSES, true);
    }

    public function hasPrepaidVisitHold(): bool
    {
        return data_get($this->metadata, 'prepaid_visit_recovery.state') === 'held';
    }
}
