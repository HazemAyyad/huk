<?php

return [
    // Public OAuth client ID, never a client secret. Empty means unavailable.
    'google_client_id' => env('RELIGIOUS_GOOGLE_WEB_CLIENT_ID', ''),
    'recovery_enabled' => (bool) env('RELIGIOUS_ACCOUNT_RECOVERY_ENABLED', false),
    'recovery_mailer' => env('RELIGIOUS_ACCOUNT_RECOVERY_MAILER', env('MAIL_MAILER', 'log')),
    'recovery_from_address' => env('RELIGIOUS_ACCOUNT_RECOVERY_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
    'recovery_from_name' => env('RELIGIOUS_ACCOUNT_RECOVERY_FROM_NAME', 'حق'),
    'facebook_app_id' => env('RELIGIOUS_FACEBOOK_APP_ID', ''),
    'facebook_app_secret' => env('RELIGIOUS_FACEBOOK_APP_SECRET', ''),
    'facebook_graph_version' => env('RELIGIOUS_FACEBOOK_GRAPH_VERSION', 'v24.0'),
];
