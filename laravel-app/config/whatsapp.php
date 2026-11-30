<?php

// WhatsApp Cloud API (Meta). Webhook URL to give Meta: https://<your-domain>/webhooks/whatsapp
// Subscribe the app to the webhook fields "messages" (and "calls" for phase 5).
return [
    'token' => env('WHATSAPP_TOKEN'),                          // permanent System User token
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),      // the Phone Number ID, not the number
    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'), // WABA id, for Meta templates
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),            // any secret; same value in Meta's webhook settings
    'app_secret' => env('WHATSAPP_APP_SECRET'),                // checks the signature of every webhook
    'api_version' => env('WHATSAPP_API_VERSION', 'v26.0'),

    // STUN/TURN servers for the agent's WebRTC connection in calls (RTCIceServer list).
    'ice_servers' => json_decode(env('ICE_SERVERS', '[{"urls":"stun:stun.l.google.com:19302"}]'), true) ?: [['urls' => 'stun:stun.l.google.com:19302']],
    'ring_seconds' => 70, // Meta gives ~30-60 s to answer; a call still ringing after this is closed as missed

    'bulk' => [
        'max_recipients' => 5000,
        'run_seconds' => 45, // a bulk job sends for this long, then queues its own continuation
    ],
];
