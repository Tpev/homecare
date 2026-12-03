<?php

namespace App\Services\Partners;

use App\Models\PartnerLead;
use App\Models\PartnerLeadActivity;
use App\Models\PartnerProfile;
use App\Models\User;
use App\Support\LeadPhone;
use App\Support\PartnerCrmOptions;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PartnerCrmService
{
    public function createManual(User $actor, array $input): PartnerLead
    {
        [$actor, $profile] = $this->account($actor);
        $attributes = $this->contactAttributes($input);
        $followUp = $this->followUp($input['follow_up_on'] ?? null);

        return DB::transaction(function () use ($actor, $profile, $attributes, $followUp): PartnerLead {
            $lead = $profile->leads()->create($attributes + [
                'origin' => 'manual', 'sales_status' => 'new', 'follow_up_on' => $followUp,
                'source_lead_id' => null, 'lead_id' => null, 'partner_lead_credit_id' => null,
                'assigned_by_user_id' => null, 'assigned_at' => now(),
                'sharing_confirmed_at' => null, 'geography_confirmed_at' => null,
            ]);
            $lead->activities()->create([
                'user_id' => $actor->id, 'type' => 'created',
                'metadata' => ['origin' => 'manual', 'follow_up_on' => $followUp],
            ]);

            return $lead;
        });
    }

    public function updateManual(User $actor, int $leadId, array $input): PartnerLead
    {
        [, $profile] = $this->account($actor);

        return DB::transaction(function () use ($profile, $leadId, $input): PartnerLead {
            $lead = $profile->leads()->lockForUpdate()->findOrFail($leadId);
            abort_unless($lead->isManual(), 403, 'Only your own leads can have their contact details edited.');
            $lead->update($this->contactAttributes($input));

            return $lead;
        });
    }

    public function updateStatus(User $actor, int $leadId, string $status): PartnerLead
    {
        [$actor, $profile] = $this->account($actor);
        Validator::make(['sales_status' => $status], [
            'sales_status' => ['required', Rule::in(array_keys(PartnerCrmOptions::statuses()))],
        ])->validate();

        return DB::transaction(function () use ($actor, $profile, $leadId, $status): PartnerLead {
            $lead = $profile->leads()->lockForUpdate()->findOrFail($leadId);
            $from = $lead->sales_status;
            if ($from !== $status) {
                $lead->update(['sales_status' => $status]);
                $lead->activities()->create([
                    'user_id' => $actor->id, 'type' => 'status',
                    'metadata' => ['from' => $from, 'to' => $status],
                ]);
            }

            return $lead;
        });
    }

    public function updateFollowUp(User $actor, int $leadId, ?string $date): PartnerLead
    {
        [$actor, $profile] = $this->account($actor);
        $date = $this->followUp($date);

        return DB::transaction(function () use ($actor, $profile, $leadId, $date): PartnerLead {
            $lead = $profile->leads()->lockForUpdate()->findOrFail($leadId);
            $from = $lead->follow_up_on?->toDateString();
            if ($from !== $date) {
                $lead->update(['follow_up_on' => $date]);
                $lead->activities()->create([
                    'user_id' => $actor->id, 'type' => 'follow_up',
                    'metadata' => ['from' => $from, 'to' => $date],
                ]);
            }

            return $lead;
        });
    }

    public function addNote(User $actor, int $leadId, string $body): PartnerLeadActivity
    {
        [$actor, $profile] = $this->account($actor);
        $body = trim($body);
        Validator::make(['note' => $body], ['note' => ['required', 'string', 'max:5000']])->validate();

        return DB::transaction(function () use ($actor, $profile, $leadId, $body): PartnerLeadActivity {
            $lead = $profile->leads()->lockForUpdate()->findOrFail($leadId);

            return $lead->activities()->create(['user_id' => $actor->id, 'type' => 'note', 'body' => $body]);
        });
    }

    /** @return array{User, PartnerProfile} */
    private function account(User $actor): array
    {
        $actor = $actor->fresh();
        abort_unless($actor?->role === 'partner' && StaffAccess::allowsUser($actor), 403);

        return [$actor, PartnerProfile::query()->where('user_id', $actor->id)->firstOrFail()];
    }

    /** Only explicit contact fields can be changed through manual lead entry. */
    private function contactAttributes(array $input): array
    {
        $fields = ['contact_name', 'contact_email', 'contact_phone', 'category', 'location', 'zip', 'service_context'];
        $attributes = [];
        foreach ($fields as $field) {
            $value = $input[$field] ?? null;
            $attributes[$field] = is_string($value) ? trim($value) : $value;
            if ($attributes[$field] === '' && $field !== 'service_context') {
                $attributes[$field] = null;
            }
        }
        $attributes['service_context'] ??= '';

        $attributes = Validator::make($attributes, [
            'contact_name' => ['required', 'string', 'max:200'],
            'category' => ['required', Rule::in(array_keys(PartnerCrmOptions::categories()))],
            'contact_email' => ['nullable', 'required_without:contact_phone', 'string', 'email:rfc', 'max:254'],
            'contact_phone' => ['nullable', 'required_without:contact_email', 'string', 'max:40',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && ! LeadPhone::key($value)) {
                        $fail('Enter a complete, valid phone number.');
                    }
                }],
            'location' => ['nullable', 'string', 'max:255'],
            'zip' => ['nullable', 'string', 'max:20'],
            'service_context' => ['nullable', 'string', 'max:5000'],
        ], [
            'contact_email.required_without' => 'Add an email address or phone number for this lead.',
            'contact_phone.required_without' => 'Add an email address or phone number for this lead.',
        ])->validate();

        $attributes['contact_email'] = $attributes['contact_email'] !== null ? mb_strtolower($attributes['contact_email']) : null;
        $attributes['contact_phone'] = LeadPhone::key($attributes['contact_phone']);

        return $attributes;
    }

    private function followUp(mixed $date): ?string
    {
        if (is_string($date)) {
            $date = trim($date) ?: null;
        }
        Validator::make(['follow_up_on' => $date], ['follow_up_on' => ['nullable', 'date_format:Y-m-d']])->validate();

        return $date;
    }
}
