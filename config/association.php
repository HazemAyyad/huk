<?php

return [
    'enabled' => (bool) env('HAQ_ASSOCIATION_ENABLED', true),
    'enforce_devices' => (bool) env('HAQ_ASSOCIATION_ENFORCE_DEVICES', true),
    'attachment_max_kb' => env('HAQ_ASSOCIATION_ATTACHMENT_MAX_KB') === null || env('HAQ_ASSOCIATION_ATTACHMENT_MAX_KB') === ''
        ? null : (int) env('HAQ_ASSOCIATION_ATTACHMENT_MAX_KB'),
    'upload_chunk_bytes' => 512 * 1024,
    'offline_batch_limit' => 50,
    'import_row_limit' => 5000,
    'export_row_limit' => 50000,
    'presence_minutes' => 5,
    'event_duration_hours' => 24,
    'legacy_wheelchair_event_id' => 20,
    'event_reminder_minutes' => 60,
    'call_ring_seconds' => 60,
    'email_otp_enabled' => (bool) env('HAQ_ASSOCIATION_EMAIL_OTP_ENABLED', false),
    'beneficiary_allowed_countries' => ['PS', 'EG', 'PK', 'TR'],
    'chat_live' => [
        'enabled' => (bool) env('HAQ_CHAT_PUSHER_ENABLED', false),
        'app_id' => env('HAQ_CHAT_PUSHER_APP_ID'),
        'key' => env('HAQ_CHAT_PUSHER_KEY'),
        'secret' => env('HAQ_CHAT_PUSHER_SECRET'),
        'cluster' => env('HAQ_CHAT_PUSHER_CLUSTER'),
    ],
    'voice' => [
        'enabled' => (bool) env('HAQ_VOICE_ENABLED', false),
        'test_accounts' => array_values(array_filter(array_map('intval', explode(',', (string) env('HAQ_VOICE_TEST_ACCOUNTS', ''))))),
        'agora_app_id' => env('HAQ_AGORA_APP_ID'),
        'agora_certificate' => env('HAQ_AGORA_APP_CERTIFICATE'),
        'apns_key_path' => env('HAQ_VOIP_APNS_KEY_PATH'),
        'apns_key_id' => env('HAQ_VOIP_APNS_KEY_ID'),
        'apns_team_id' => env('HAQ_VOIP_APNS_TEAM_ID'),
        'apns_topic' => env('HAQ_VOIP_APNS_TOPIC', 'com.haqfoundation.haqApp.voip'),
        'apns_sandbox' => (bool) env('HAQ_VOIP_APNS_SANDBOX', false),
    ],
    'rtc' => [
        'driver' => env('HAQ_RTC_DRIVER', 'livekit'),
        'url' => env('LIVEKIT_URL'),
        'api_key' => env('LIVEKIT_API_KEY'),
        'api_secret' => env('LIVEKIT_API_SECRET'),
    ],
];
