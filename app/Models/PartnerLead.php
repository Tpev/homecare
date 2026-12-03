<?php

namespace App\Models;

use App\Support\PartnerCrmOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PartnerLead extends Model
{
    protected $fillable = [
        'partner_profile_id', 'lead_id', 'source_lead_id', 'partner_lead_credit_id',
        'category', 'contact_name', 'contact_email', 'contact_phone', 'location', 'zip',
        'service_context', 'assigned_by_user_id', 'assigned_at', 'sharing_confirmed_at',
        'geography_confirmed_at', 'origin', 'sales_status', 'follow_up_on',
    ];

    protected $hidden = ['source_lead_id', 'assigned_by_user_id'];

    protected $attributes = ['origin' => 'lolo', 'sales_status' => 'new'];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'sharing_confirmed_at' => 'datetime',
            'geography_confirmed_at' => 'datetime',
            'follow_up_on' => 'date:Y-m-d',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(PartnerProfile::class, 'partner_profile_id');
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(PartnerLeadCredit::class, 'partner_lead_credit_id');
    }

    public function categoryLabel(): string
    {
        return PartnerCrmOptions::categories()[$this->category] ?? $this->category;
    }

    public function statusLabel(): string
    {
        return PartnerCrmOptions::statuses()[$this->sales_status] ?? $this->sales_status;
    }

    public function originLabel(): string
    {
        return PartnerCrmOptions::origins()[$this->origin] ?? $this->origin;
    }

    public function isManual(): bool
    {
        return $this->origin === 'manual';
    }

    public function activities(): HasMany
    {
        return $this->hasMany(PartnerLeadActivity::class);
    }

    public function scopeDelivered(Builder $query): Builder
    {
        return $query->where('origin', 'lolo');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotIn('sales_status', ['won', 'lost']);
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->active()->whereDate('follow_up_on', '<=', today()->toDateString());
    }
}
