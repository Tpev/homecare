<?php

namespace App\Support;

final class PartnerCrmOptions
{
    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [
            'new' => 'New',
            'contacted' => 'Contacted',
            'in_progress' => 'In progress',
            'won' => 'Won',
            'lost' => 'Lost',
        ];
    }

    /** @return array<string, string> */
    public static function categories(): array
    {
        return PartnerOptions::categories() + ['other' => 'Other service'];
    }

    /** @return array<string, string> */
    public static function origins(): array
    {
        return ['lolo' => 'LoLo lead', 'manual' => 'Your own lead'];
    }
}
