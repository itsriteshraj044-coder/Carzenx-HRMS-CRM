<?php
use App\Core\Env;

return [
    'name' => Env::get('APP_NAME', 'Carzenx Business Suite'),
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => Env::get('APP_DEBUG', false) === true,
    'url' => rtrim((string) Env::get('APP_URL', ''), '/'),
    'key' => (string) Env::get('APP_KEY', ''),
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Kolkata'),
    'currency' => Env::get('APP_CURRENCY', 'INR'),
    'force_https' => Env::get('FORCE_HTTPS', true) === true,
    'installed' => is_file(BASE_PATH . '/storage/installed.lock'),
    'setup_secret' => (string) Env::get('SETUP_SECRET', ''),
    'session' => [
        'name' => 'czx_session',
        'idle_minutes' => (int) Env::get('SESSION_IDLE_MINUTES', 60),
        'absolute_hours' => (int) Env::get('SESSION_ABSOLUTE_HOURS', 12),
    ],
    'uploads' => [
        'max_mb' => (int) Env::get('UPLOAD_MAX_MB', 8),
        'allowed' => [
            'pdf' => ['application/pdf'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
            'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
            'doc' => ['application/msword'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        ],
    ],
    'polling_seconds' => (int) Env::get('POLLING_SECONDS', 60),
];
