<?php

return [
    // ... keep Laravel's other default entries (mailgun, postmark, ses, slack, etc.) here too.

    'payment_webhook' => [
        'secret' => env('PAYMENT_WEBHOOK_SECRET'),
    ],
];
