<?php

namespace App\Support;

use App\Models\CaregiverProfile;
use Illuminate\Support\Str;

final class CaregiverPublicIdentity
{
    public static function displayName(?string $fullName): string
    {
        $parts = self::nameParts($fullName);
        if ($parts === []) {
            return 'Caregiver';
        }

        return count($parts) === 1 ? $parts[0]
            : $parts[0].' '.Str::upper(Str::substr(end($parts), 0, 1)).'.';
    }

    public static function initials(?string $fullName): string
    {
        $parts = self::nameParts($fullName);
        if ($parts === []) {
            return 'CG';
        }

        return Str::upper(Str::substr($parts[0], 0, 1)
            .(count($parts) > 1 ? Str::substr(end($parts), 0, 1) : ''));
    }

    /** Public facts only: a declined gender and missing birthdate stay omitted. */
    public static function demographics(CaregiverProfile $profile): string
    {
        $gender = match ($profile->gender) {
            'male' => 'Male',
            'female' => 'Female',
            default => null,
        };
        $age = $profile->age();

        return implode(' · ', array_filter([$gender, $age !== null ? $age.' years old' : null]));
    }

    /** @return list<string> */
    private static function nameParts(?string $fullName): array
    {
        $name = Str::squish(strip_tags(html_entity_decode($fullName ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $parts = $name === '' ? [] : preg_split('/\s+/u', $name);
        if (count($parts) > 1 && in_array(strtolower(rtrim($parts[0], '.')), ['mr', 'mrs', 'ms', 'miss', 'mx', 'dr'], true)) {
            array_shift($parts);
        }
        while (count($parts) > 2 && in_array(strtolower(rtrim(end($parts), '.,')), ['jr', 'sr', 'ii', 'iii', 'iv'], true)) {
            array_pop($parts);
        }

        return $parts;
    }
}
