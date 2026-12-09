<?php

return [
    'license' => [
        'enforce' => filter_var(env('A2POS_LICENSE_ENFORCE', true), FILTER_VALIDATE_BOOLEAN),
        'private_key' => env('A2POS_LICENSE_PRIVATE_KEY'),
        'public_key' => env('A2POS_LICENSE_PUBLIC_KEY'),
        'offline_grace_days' => (int) env('A2POS_LICENSE_OFFLINE_GRACE_DAYS', 7),
    ],
    'idempotency' => [
        'ttl_hours' => (int) env('A2POS_IDEMPOTENCY_TTL_HOURS', 48),
    ],
];
