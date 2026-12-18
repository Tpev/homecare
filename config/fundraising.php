<?php

return [
    'enabled' => env('FUNDRAISING_ENABLED', false),

    // Only active administrators on this list can manage fundraising.
    'founder_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('FUNDRAISING_FOUNDER_IDS', ''))))),

    // Defaults to the sole founder. Select a recipient explicitly when multiple people manage the room.
    'notification_founder_id' => env('FUNDRAISING_NOTIFICATION_FOUNDER_ID'),

    // Visible to approved investors. Never expose an administrator's login address by default.
    'contact_email' => env('FUNDRAISING_CONTACT_EMAIL', 'hello@carelolo.com'),
];
