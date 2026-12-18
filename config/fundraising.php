<?php

return [
    // The dashboard is available on deployment. Each round starts in draft.
    'enabled' => true,

    // LoLo's owner account must also be an active, unblocked administrator.
    'founder_ids' => ['1'],

    // Defaults to the sole founder. Select a recipient explicitly when multiple people manage the room.
    'notification_founder_id' => null,

    // Visible to approved investors. Never expose an administrator's login address by default.
    'contact_email' => 'hello@carelolo.com',
];
