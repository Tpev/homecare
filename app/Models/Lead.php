<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lead extends Model
{
    public function save(array $options = [])
    {
        return app(\App\Services\Crm\LeadDeduplicator::class)->save($this, $options);
    }

    /** Internal persistence hook; callers should use save() to enforce phone identity. */
    public function saveWithoutDeduplication(array $options = []): bool
    {
        return parent::save($options);
    }

    public function scopeMatchingPhone(\Illuminate\Database\Eloquent\Builder $query, ?string $phone): void
    {
        $key = \App\Support\LeadPhone::key($phone);
        $key ? $query->where('phone_key', $key) : $query->whereRaw('1 = 0');
    }

    public function scopeExternalIdentity(\Illuminate\Database\Eloquent\Builder $query, string $source, string $id): void
    {
        $query->where(function ($query) use ($source, $id) {
            $query->where(function ($query) use ($source, $id) {
                $query->where('external_source', $source)->where('external_id', $id);
            })->orWhereIn('id', \Illuminate\Support\Facades\DB::table('lead_external_identities')
                ->select('lead_id')->where('external_source', $source)->where('external_id', $id));
        });
    }

    public function setPhoneAttribute(?string $phone): void
    {
        $this->attributes['phone'] = $phone;
        $this->attributes['sms_phone'] = \App\Services\Messaging\TwilioSmsClient::validPhone($phone);
    }

    public const TYPE_FAMILY = 'family';

    public const TYPE_REFERRAL = 'referral';

    public const TYPE_ASSESSMENT = 'assessment';

    public const PRIORITY_LOW = 'low';

    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_HIGH = 'high';

    public const PRIORITY_URGENT = 'urgent';

    public const FAMILY_STAGES = [
        'new' => 'New',
        'attempting_contact' => 'Trying to reach',
        'callback_scheduled' => 'Callback scheduled',
        'contacted' => 'Contacted',
        'qualified' => 'Qualified',
        'assessment_scheduled' => 'Assessment scheduled',
        'intake_scheduled' => 'Intake scheduled',
        'onboarding_visit_completed' => 'Onboarding visit completed',
        'converted' => 'Converted',
        'nurture' => 'Nurture',
        'unreachable' => 'Unreachable after 7',
        'not_fit' => 'Not a fit',
        'lost' => 'Lost',
        'closed' => 'Closed',
    ];

    public const REFERRAL_STAGES = [
        'new' => 'New source',
        'outreach' => 'Outreach',
        'meeting_scheduled' => 'Meeting scheduled',
        'qualified' => 'Qualified',
        'need_to_drop_material' => 'Need to drop material',
        'need_to_email_material' => 'Need to email material',
        'material_dropped_sent' => 'Material dropped/sent',
        'active_referral' => 'Active referral source',
        'nurturing' => 'Nurturing',
        'not_fit' => 'Not a fit',
        'lost' => 'Lost',
        'closed' => 'Closed',
    ];

    protected $fillable = [
        'family_account_id',
        'lead_type',
        'name',
        'email',
        'phone',
        'company',
        'location',
        'zip',
        'data',
        'status',
        'assigned_admin_id',
        'priority',
        'source',
        'source_detail',
        'external_source',
        'external_id',
        'contact_role',
        'submitted_at',
        'first_call_at',
        'first_connected_at',
        'call_attempt_count',
        'unanswered_attempt_count',
        'last_contacted_at',
        'next_follow_up_at',
        'converted_at',
        'do_not_contact_at',
        'new_lead_alerted_at',
        'first_call_escalated_at',
        'closed_reason',
        'source_url',
        'referrer_url',
        'ip',
        'user_agent',
    ];

    protected $casts = [
        'data' => 'array',
        'submitted_at' => 'datetime',
        'first_call_at' => 'datetime',
        'first_connected_at' => 'datetime',
        'call_attempt_count' => 'integer',
        'unanswered_attempt_count' => 'integer',
        'last_contacted_at' => 'datetime',
        'next_follow_up_at' => 'datetime',
        'converted_at' => 'datetime',
        'do_not_contact_at' => 'datetime',
        'new_lead_alerted_at' => 'datetime',
        'first_call_escalated_at' => 'datetime',
    ];

    /** @return list<string> */
    public function additionalServices(): array
    {
        return \App\Support\AdditionalServiceAnswers::fromLeadData(is_array($this->data) ? $this->data : []);
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_admin_id');
    }

    public function familyAccount(): BelongsTo
    {
        return $this->belongsTo(FamilyAccount::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LeadActivity::class)->latest('occurred_at')->latest();
    }

    public function welcomeEmail(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(LeadWelcomeEmail::class);
    }

    public function scopeFacebook(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where('lead_type', self::TYPE_FAMILY)->where(function ($query) {
            $query->whereIn('source', ['meta_lead_ads', 'facebook_lead_ad', 'facebook_lead_ads'])
                ->orWhere('external_source', 'facebook_lead_ads');
        });
    }

    public function isFacebookLead(): bool
    {
        return $this->lead_type === self::TYPE_FAMILY && (
            in_array($this->source, ['meta_lead_ads', 'facebook_lead_ad', 'facebook_lead_ads'], true)
            || $this->external_source === 'facebook_lead_ads'
        );
    }

    public function isReferralPipeline(): bool
    {
        return in_array($this->lead_type, [self::TYPE_REFERRAL, 'pcp', 'case_manager'], true);
    }

    public function pipelineLabel(): string
    {
        return $this->isReferralPipeline() ? 'Referral source' : 'Family lead';
    }

    /** @return array<string, string> */
    public function stageOptions(): array
    {
        return $this->isReferralPipeline() ? self::REFERRAL_STAGES : self::FAMILY_STAGES;
    }

    public function stageLabel(): string
    {
        return $this->stageOptions()[$this->status] ?? str((string) $this->status)->replace('_', ' ')->title()->toString();
    }

    public function sourceLabel(): string
    {
        $source = $this->source ?: data_get($this->data, 'source');

        return $source
            ? str((string) $source)->replace('_', ' ')->title()->toString()
            : 'Unknown source';
    }
}
