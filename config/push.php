<?php

// Push notifications (see App\Services\Push).
return [
    // Web push keys. Leave empty to use the ones in the settings table (created automatically, same as the old app).
    'vapid_public_key' => env('VAPID_PUBLIC_KEY'),
    'vapid_private_key' => env('VAPID_PRIVATE_KEY'),
    'vapid_subject' => env('VAPID_SUBJECT', 'mailto:admin@example.com'), // identifies the sender to push services

    // Mobile app: path to the Firebase service-account JSON (Firebase -> Project settings -> Service accounts).
    'fcm_service_account_file' => env('FCM_SERVICE_ACCOUNT_FILE'),
];
