<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerLeadCredit extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['source' => 'stripe'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'used_quantity' => 'integer', 'amount_cents' => 'integer',
            'period_start' => 'datetime', 'period_end' => 'datetime', 'paid_at' => 'datetime', 'suspended_at' => 'datetime',
            'granted_at' => 'datetime'];
    }

    public function partnerProfile(): BelongsTo
    {
        return $this->belongsTo(PartnerProfile::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PartnerSubscription::class, 'partner_subscription_id');
    }

    public function scopeAvailable(Builder $query): void
    {
        $query->whereNull('suspended_at')->whereColumn('used_quantity', '<', 'quantity');
    }

    public function adminGrantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }

    /** A paid purchase or an explicitly recorded manual grant can fund delivery. */
    public function scopeUsable(Builder $query): void
    {
        $query->available()->where(function (Builder $query): void {
            $query->where(fn (Builder $paid) => $paid->where('source', 'stripe')->whereNotNull('paid_at'))
                ->orWhere(fn (Builder $manual) => $manual->where('source', 'manual')
                    ->whereNotNull('granted_at')->whereNotNull('manual_grant_key'));
        });
    }

    public function remainingQuantity(): int
    {
        return $this->suspended_at ? 0 : max(0, $this->quantity - $this->used_quantity);
    }
}
