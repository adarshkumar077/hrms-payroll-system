<?php

/*
| Stateless API: no session guard and no Laravel user provider. The HRMS uses its own
| JWT access tokens + refresh_tokens table (ported from Nest's auth module). The auth port
| registers a custom guard here (see README "Auth").
*/

return [
    'defaults' => [
        'guard' => 'api',
        'passwords' => null,
    ],

    'guards' => [
        // 'api' => ['driver' => 'jwt'],  // registered by the auth module
    ],

    'providers' => [],

    'passwords' => [],

    'password_timeout' => 10800,

    /*
    | EITF auth port (apps/api/src/auth). Same env keys as the Node API; read through config()
    | so `php artisan config:cache` works on the host.
    */
    'eitf' => [
        'jwt_refresh_ttl' => env('JWT_REFRESH_TTL', '7d'),
        'api_prefix' => env('API_PREFIX', 'api/v1'),
        'cookie_secure' => env('COOKIE_SECURE', 'true'),
        // Web first-run setup: allowed unless production (APP_ENV or NODE_ENV) without ALLOW_WEB_SETUP=true.
        'node_env' => env('NODE_ENV'),
        'allow_web_setup' => env('ALLOW_WEB_SETUP'),
        // Per-IP limits (common/rate-limits.ts).
        'login_per_minute' => env('AUTH_LOGIN_LIMIT_PER_MINUTE', 60),
        'refresh_per_minute' => env('AUTH_REFRESH_LIMIT_PER_MINUTE', 120),
        'otp_request_per_minute' => env('OTP_REQUEST_LIMIT_PER_MINUTE', 30),
        'otp_verify_per_minute' => env('OTP_VERIFY_LIMIT_PER_MINUTE', 60),
        'otp_max_per_ip_per_hour' => env('OTP_MAX_PER_IP_PER_HOUR', 300),
        'failed_login_limit' => env('AUTH_FAILED_LOGIN_LIMIT', 10),
        // OTP
        'otp_hash_secret' => env('OTP_HASH_SECRET'),
        'otp_ttl_minutes' => env('OTP_TTL_MINUTES'),
        'support_contact' => env('SUPPORT_CONTACT'),
        // SMS gateway (sms/sms.service.ts)
        'sms_gateway_url' => env('SMS_GATEWAY_URL'),
        'sms_auth_key' => env('SMS_AUTH_KEY'),
        'sms_sender_id' => env('SMS_SENDER_ID'),
        'sms_route' => env('SMS_ROUTE'),
        'sms_template_id' => env('SMS_TEMPLATE_ID'),
        'sms_otp_message' => env('SMS_OTP_MESSAGE'),
        // SMTP (mail/mail.service.ts); the Laravel `smtp` mailer reads the same keys (config/mail.php).
        'smtp_host' => env('SMTP_HOST'),
        'smtp_from_email' => env('SMTP_FROM_EMAIL'),
        'smtp_from_name' => env('SMTP_FROM_NAME'),
        'mail_max_per_minute' => env('MAIL_MAX_PER_MINUTE', 60),
    ],
];
