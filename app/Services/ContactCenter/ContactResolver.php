<?php

namespace App\Services\ContactCenter;

use App\Models\Lead;
use App\Models\User;
use App\Services\Messaging\TwilioSmsClient;
use App\Services\Screening\CaregiverWorkEligibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ContactResolver
{
    /**
     * Keep all matches for shared numbers. A phone number alone cannot identify
     * which person wrote a particular message.
     *
     * @param  list<string>  $phones
     * @return array<string, list<array{type: string, id: int, name: string, url: string}>>
     */
    public function resolve(array $phones, User $actor): array
    {
        abort_unless($actor->canUseContactCenter(), 403);

        $matches = [];
        foreach ($phones as $phone) {
            if ($number = TwilioSmsClient::validPhone($phone)) {
                $matches[$number] = [];
            }
        }
        if ($matches === []) {
            return [];
        }

        $numbers = array_keys($matches);
        $accounts = $this->matchingPhones($this->accounts(), $numbers)
            ->select(['id', 'name', 'role', 'phone']);
        if ($actor->canAccessCaregiverCrm()) {
            $accounts->withExists([
                'caregiverProfile as in_caregiver_crm' => fn (Builder $profiles) => app(CaregiverWorkEligibility::class)->constrain($profiles),
            ]);
        }

        foreach ($accounts->orderBy('id')->get() as $user) {
            $number = TwilioSmsClient::validPhone($user->phone);
            if (! isset($matches[$number])) {
                continue;
            }
            $type = $user->role === 'family' ? 'client' : 'caregiver';
            $matches[$number][] = [
                'type' => $type,
                'id' => $user->id,
                'name' => trim((string) $user->name) ?: ucfirst($type).' #'.$user->id,
                'url' => match (true) {
                    $type === 'client' => route('customer-care.customer', $user->id),
                    $actor->canAccessCaregiverCrm() && $user->in_caregiver_crm => route('admin.crm.index', ['pipeline' => 'caregivers', 'caregiver' => $user->id]),
                    default => route('customer-care.contact-center.card', ['type' => 'caregiver', 'id' => $user->id]),
                },
            ];
        }

        $leads = $this->matchingPhones(Lead::query(), $numbers)->orderBy('id')
            ->get(['id', 'name', 'company', 'phone', 'lead_type']);
        foreach ($leads as $lead) {
            $number = TwilioSmsClient::validPhone($lead->phone);
            if (! isset($matches[$number])) {
                continue;
            }
            $matches[$number][] = [
                'type' => 'lead',
                'id' => $lead->id,
                'name' => trim((string) $lead->name) ?: trim((string) $lead->company) ?: 'Lead #'.$lead->id,
                'url' => $actor->canAccessCrm() && in_array($lead->lead_type, [Lead::TYPE_FAMILY, Lead::TYPE_REFERRAL], true)
                    ? route('admin.crm.index', ['pipeline' => $lead->lead_type, 'lead' => $lead->id])
                    : route('customer-care.contact-center.card', ['type' => 'lead', 'id' => $lead->id]),
            ];
        }

        return $matches;
    }

    /** @return list<string> */
    public function search(string $name, User $actor): array
    {
        abort_unless($actor->canUseContactCenter(), 403);

        $name = trim($name);
        if ($name === '') {
            return [];
        }

        $pattern = '%'.strtr(mb_strtolower($name), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $users = $this->accounts()->select('phone')->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern]);
        $leads = Lead::query()->select('phone')
            ->whereRaw("LOWER(name) LIKE ? ESCAPE '!' OR LOWER(company) LIKE ? ESCAPE '!'", [$pattern, $pattern]);

        return $users->union($leads)->pluck('phone')
            ->map(fn ($phone) => TwilioSmsClient::validPhone($phone))
            ->filter()->unique()->values()->all();
    }

    private function accounts(): Builder
    {
        return User::query()->whereIn('role', ['family', 'caregiver'])->whereNull('access_revoked_at');
    }

    /** @param  list<string>  $numbers */
    private function matchingPhones(Builder $query, array $numbers): Builder
    {
        // Use the phone indexes for ordinary records. Older imports may have
        // populated only the original, formatted phone column.
        return $query->where(fn (Builder $phones) => $phones->whereIn('sms_phone', $numbers)
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('sms_phone')->whereNotNull('phone')
                ->whereIn(DB::raw(ThreadHistory::canonicalPhoneSql('phone')), $numbers)));
    }
}
