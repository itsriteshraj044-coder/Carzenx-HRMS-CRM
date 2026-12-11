<?php
use App\Core\Env;

return [
    'host' => Env::get('DB_HOST', 'localhost'),
    'port' => (int) Env::get('DB_PORT', 3306),
    'name' => Env::get('DB_DATABASE', ''),
    'user' => Env::get('DB_USERNAME', ''),
    'pass' => (string) Env::get('DB_PASSWORD', ''),
];
