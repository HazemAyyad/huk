<?php

return [
    // Public OAuth client ID, never a client secret. Empty means unavailable.
    'google_client_id' => env('RELIGIOUS_GOOGLE_WEB_CLIENT_ID', ''),
    'recovery_enabled' => (bool) env('RELIGIOUS_ACCOUNT_RECOVERY_ENABLED', false),
    'facebook_app_id' => env('RELIGIOUS_FACEBOOK_APP_ID', ''),
    'facebook_app_secret' => env('RELIGIOUS_FACEBOOK_APP_SECRET', ''),
    'facebook_graph_version' => env('RELIGIOUS_FACEBOOK_GRAPH_VERSION', 'v24.0'),
];
