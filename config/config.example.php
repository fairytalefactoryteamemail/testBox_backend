<?php
declare(strict_types=1);

return [
    'app' => [
        'name' => 'TestBox Auth API',
        'env' => 'local', // local | production
        'force_https' => false, // Set true on the live cPanel server.
        'base_path' => '/testbox-auth/public', // Use '' when API is hosted at the subdomain root.
        'app_key' => 'REPLACE_WITH_64_OR_MORE_RANDOM_HEX_CHARACTERS',
        'max_request_bytes' => 16384,
        'log_file' => __DIR__ . '/../storage/logs/app.log',
        'dev_otp_log_file' => __DIR__ . '/../storage/logs/otp-dev.log',
    ],

    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'testbox_auth',
        'username' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
    ],

    'sms' => [
        // local: writes OTP to a private log file. production: use amoot.
        'driver' => 'log', // log | amoot
        'amoot_token' => '',
        'amoot_endpoint' => 'https://portal.amootsms.com/rest/SendQuickOTP',
        'timeout_seconds' => 12,
        'otp_length' => 5,
    ],

    'auth' => [
        'access_ttl_seconds' => 600,       // 10 minutes
        'refresh_ttl_seconds' => 2592000, // 30 days, sliding up to absolute expiry
        'session_absolute_ttl_seconds' => 7776000, // 90 days maximum
        'otp_ttl_seconds' => 300,         // 5 minutes
        'otp_max_attempts' => 5,
        'registration_phone_cooldown' => 60,
        'registration_phone_hour_limit' => 3,
        'registration_ip_hour_limit' => 10,
        'login_phone_ip_limit' => 8,
        'login_ip_limit' => 30,
        'login_window_seconds' => 900,
    ],
];
