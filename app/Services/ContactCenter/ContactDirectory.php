<?php

namespace App\Services\ContactCenter;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContactDirectory
{
    public const TYPES = ['client', 'caregiver', 'lead', 'other', 'unknown'];

    public function __construct(private ContactResolver $resolver) {}

    public static function displayPhone(string $phone): string
    {
        return preg_replace('/^\+1(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $phone);
    }

    public function search(string $term, User $actor): array
    {
        $literal = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $tagged = DB::table('contact_center_contacts')
            ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", ['%'.$literal.'%'])->pluck('phone');

        return $tagged->merge($this->resolver->search($term, $actor))->unique()->values()->all();
    }

    public function contacts(array $phones, User $actor): array
    {
        if (! $phones) {
            return [];
        }
        $labels = DB::table('contact_center_contacts')->whereIn('phone', $phones)->get()->keyBy('phone');
        $resolved = $this->resolver->resolve($phones, $actor);
        $contacts = [];
        foreach ($phones as $phone) {
            $matches = collect($resolved[$phone] ?? [])->keyBy(fn ($match) => $match['type'].':'.$match['id']);
            $label = $labels->get($phone);
            // Never substitute a different person for a saved link when a number changes hands.
            $key = $label ? ($label->record_id ? $label->type.':'.$label->record_id : '')
                : ($matches->count() === 1 ? $matches->keys()->first() : '');
            $record = $matches->get($key);
            $stale = $key !== '' && ! $record;
            $contacts[$phone] = [
                'name' => $record['name'] ?? ($stale ? null : $label?->name),
                'type' => $record['type'] ?? ($stale ? 'unknown' : ($label?->type ?? 'unknown')),
                'url' => $record['url'] ?? null,
                'key' => $stale ? '' : $key,
                'matches' => $matches,
                'tagged' => (bool) $label,
                'stale' => $stale,
                'phone' => self::displayPhone($phone),
            ];
        }

        return $contacts;
    }

    public function save(string $phone, User $actor, string $matchKey, string $contactName, string $contactType): void
    {
        $match = null;
        if ($matchKey !== '') {
            $match = $this->contacts([$phone], $actor)[$phone]['matches']->get($matchKey);
            if (! $match) {
                throw ValidationException::withMessages(['matchKey' => 'This profile no longer matches the number. Choose another contact.']);
            }
        } else {
            Validator::make(compact('contactName', 'contactType'), [
                'contactName' => ['nullable', 'string', 'max:120'],
                'contactType' => ['required', Rule::in(self::TYPES)],
            ])->validate();
        }

        DB::table('contact_center_contacts')->upsert([[
            'phone' => $phone, 'record_id' => $match['id'] ?? null,
            'type' => $match['type'] ?? $contactType, 'name' => $match ? null : ($contactName ?: null),
            'updated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]], ['phone'], ['record_id', 'type', 'name', 'updated_by', 'updated_at']);
    }
}
