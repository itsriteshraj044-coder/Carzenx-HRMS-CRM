<?php
use App\Core\Env;

// SMTP values can also be managed from Settings > Email (stored in system_settings);
// those take priority when present.
return [
    'host' => Env::get('MAIL_HOST', ''),
    'port' => (int) Env::get('MAIL_PORT', 465),
    'username' => Env::get('MAIL_USERNAME', ''),
    'password' => (string) Env::get('MAIL_PASSWORD', ''),
    'encryption' => Env::get('MAIL_ENCRYPTION', 'ssl'),
    'from_address' => Env::get('MAIL_FROM_ADDRESS', ''),
    'from_name' => Env::get('MAIL_FROM_NAME', 'Carzenx Business Suite'),
];
