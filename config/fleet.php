<?php

$isVercel = (string) env('VERCEL') === '1' || (string) env('VERCEL_ENV') !== '';
$proxies = array_values(array_filter(array_map('trim', explode(',', (string) env('FLEET_TRUSTED_PROXIES', '')))));
if ($proxies === [] && $isVercel) {
    $proxies = ['*'];
}

return [
    'vite_hot_file' => env('VITE_HOT_FILE'),
    'timezone' => 'America/Porto_Velho',
    'trusted_proxies' => $proxies,
    'review_enabled' => (bool) env('FLEET_REVIEW_ENABLED', false),
    'recovery_mail_enabled' => (bool) env('FLEET_RECOVERY_MAIL_ENABLED', false),
    'recovery_queue_enabled' => (bool) env('FLEET_RECOVERY_QUEUE_ENABLED', false),
    'recovery_queue_connection' => env('FLEET_RECOVERY_QUEUE_CONNECTION', 'database'),
    'session_reauthentication_minutes' => (int) env('FLEET_SESSION_REAUTHENTICATION_MINUTES', 30),
    'session_max_lifetime_minutes' => (int) env('FLEET_SESSION_MAX_LIFETIME_MINUTES', 720),
    'session_activity_write_seconds' => (int) env('FLEET_SESSION_ACTIVITY_WRITE_SECONDS', 60),
];
