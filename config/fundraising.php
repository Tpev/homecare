<?php

return [
    // The dashboard is available on deployment. Each round starts in draft.
    'enabled' => true,

    // Both accounts must also be active, unblocked administrators.
    'founder_ids' => ['1', '2'],

    // Founder alerts have one private destination, independent of dashboard login emails.
    'notification_founder_id' => '1',
    'notification_email' => 'peverelli.t@gmail.com',

    // Visible to approved investors. Never expose an administrator's login address by default.
    'contact_email' => 'hello@carelolo.com',
];
