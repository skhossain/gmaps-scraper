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

    // AI replies (Gemini, Google AI Studio) to customers, only inside the free 24-hour customer service window.
    'ai_reply' => [
        'enabled' => env('AI_REPLY_ENABLED', false),
        'knowledge_file' => storage_path('app/ai/knowledge.md'), // products, modules, prices, FAQ: the only facts the AI may use
        'delay_seconds' => 60,         // wait (at least 60 s) for the customer to finish typing, so quick messages get one answer
        'rate_limit_wait_seconds' => 120, // Gemini free tier busy / limit reached: try again after this
        'history' => 20,               // how many latest messages of the chat Gemini reads
        'agent_pause_minutes' => 60,   // the AI stays quiet this long after an agent wrote in the chat
        'media_max_mb' => 15,          // voice notes / photos / PDFs sent to Gemini in one answer, at most this much in all
        'examples' => 20,              // the team's chosen answers (AI training) sent with one answer, newest first
        'open_questions' => 30,        // unanswered questions listed, so the same question is counted as one
        'meet_notice_minutes' => 60,   // a Google Meet time is offered to customers only until this long before it starts
    ],

    'bulk' => [
        'max_recipients' => 5000,
        'run_seconds' => 45, // a bulk job sends for this long, then queues its own continuation
    ],
];
