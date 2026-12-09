<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

final class CaregiverDemographics
{
    public const SCHEMA_VERSION = 1;

    /** @return array<string, string> */
    public static function genderOptions(): array
    {
        return ['male' => 'Male', 'female' => 'Female', 'prefer_not_to_say' => 'Prefer not to say'];
    }

    /** Keep malformed historical dates from breaking profile rendering. */
    public static function birthDate(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d');
        }
        // Eloquent's date cast uses midnight timestamps in SQLite and model attributes.
        if (! is_string($value) || ! preg_match('/^(\d{4}-\d{2}-\d{2})(?: 00:00:00)?$/D', $value, $parts)) {
            return null;
        }
        $value = $parts[1];
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

            return $date && $date->format('Y-m-d') === $value ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function age(DateTimeInterface|string|null $value): ?int
    {
        $date = self::birthDate($value);
        $today = CarbonImmutable::today(config('app.timezone'));
        if (! $date || $date->isAfter($today)) {
            return null;
        }
        $age = (int) $date->diffInYears($today);

        return $age >= 18 && $age <= 120 ? $age : null;
    }
}
