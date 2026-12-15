<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', env('GOOGLE_CLIENT_IDS', env('GOOGLE_CLIENT_ID', '')))
        ))),
        'maps_key' => env('GOOGLE_MAPS_KEY'),
        'distance_matrix_batch_size' => env('GOOGLE_DISTANCE_MATRIX_BATCH_SIZE', 25),
        'distance_matrix_max_batches' => env('GOOGLE_DISTANCE_MATRIX_MAX_BATCHES', 1),
        'distance_matrix_daily_element_limit' => env('GOOGLE_DISTANCE_MATRIX_DAILY_ELEMENT_LIMIT', 1000),
        'distance_matrix_dashboard_enabled' => env('GOOGLE_DISTANCE_MATRIX_DASHBOARD_ENABLED', false),
    ],

    'turnstile' => [
        'enabled' => env(
            'TURNSTILE_ENABLED',
            filled(env('TURNSTILE_SITE_KEY')) && filled(env('TURNSTILE_SECRET')),
        ),
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET'),
        'verify_url' => env(
            'TURNSTILE_VERIFY_URL',
            'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        ),
    ],

    'delivery' => [
        'rate' => env('DELIVERY_STARTING_RATE', 45),
        'additional_km_rate' => env('ADDITIONAL_KM_RATE', 15),
        'max_distance_km' => env('DELIVERY_MAX_DISTANCE_KM', 10),
        'preparation_min_minutes' => env('DELIVERY_PREPARATION_MIN_MINUTES', 30),
        'preparation_max_minutes' => env('DELIVERY_PREPARATION_MAX_MINUTES', 45),
        'fast_speed_kph' => env('DELIVERY_FAST_SPEED_KPH', 30),
        'slow_speed_kph' => env('DELIVERY_SLOW_SPEED_KPH', 20),
    ],
    'firebase' => [
        'server_key' => env('FIREBASE_SERVER_KEY'),
        'service_account' => env('GOOGLE_APPLICATION_CREDENTIALS'),
    ],

    'rider_call_relay' => [
        'number' => env('RIDER_CALL_RELAY_NUMBER'),
    ],

    'rider_cod' => [
        'method' => env('RIDER_COD_REMITTANCE_METHOD', 'contact_support'),
        'account_name' => env('RIDER_COD_ACCOUNT_NAME'),
        'account_number' => env('RIDER_COD_ACCOUNT_NUMBER'),
        'notes' => env(
            'RIDER_COD_REMITTANCE_NOTES',
            'Contact Pahatud support for the current COD remittance destination.',
        ),
    ],

    'quickpay' => [
        'merchant_keys' => json_decode((string) env('QUICKPAY_MERCHANT_KEYS', '{}'), true) ?: [],
    ],

    'qr_ordering' => [
        'url' => env(
            'QR_ORDERING_URL',
            rtrim(env('APP_URL', 'http://localhost'), '/').'/qr-ordering',
        ),
        'session_ttl_minutes' => env('QR_ORDERING_SESSION_TTL_MINUTES', 720),
    ],

    'semaphore' => [
        'enabled' => env('SEMAPHORE_ENABLED', true),
        'otp_test_mode' => env('SEMAPHORE_OTP_TEST_MODE', false),
        // Regular messages (notices). Rate limited by Semaphore to 120/min.
        'url' => env('SEMAPHORE_API_URL', 'https://api.semaphore.co/api/v4/messages'),
        // Dedicated OTP route: priority delivery, not rate limited, 2 credits per SMS.
        'otp_url' => env('SEMAPHORE_OTP_URL', 'https://api.semaphore.co/api/v4/otp'),
        'key' => env('SEMAPHORE_API_KEY'),
        'sender' => env('SEMAPHORE_SENDER_NAME', 'PahatudFood'),
        // Staff number that receives new-booking alerts; unset = no alerts.
        'alert_number' => env('SEMAPHORE_ALERT_NUMBER'),
        'timeout' => env('SEMAPHORE_TIMEOUT_SECONDS', 10),
        // Spend guard: total SMS the app may send in a rolling 24 hours.
        'daily_limit' => env('SEMAPHORE_DAILY_LIMIT', 500),
        // Codes one email address or number may receive, whatever the purpose.
        'per_destination_hourly' => env('OTP_PER_DESTINATION_HOURLY', 5),
        'per_destination_daily' => env('OTP_PER_DESTINATION_DAILY', 10),
    ],

];
