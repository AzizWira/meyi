<?php

return [
    'owners' => ['rusellhoney@gmail.com', 'wira123widodo@gmail.com'],
    'storage_limit' => (int) env('PORTAL_STORAGE_LIMIT', 1000000000),
    'retention_days' => 7, 'support' => '6281215750925',
    'vapid_public' => env('VAPID_PUBLIC_KEY'), 'vapid_private' => env('VAPID_PRIVATE_KEY'),
];
