<?php
declare(strict_types=1);

// The ONLY database configuration in the whole project. One database: synora.
return [
    'host' => Env::get('DB_HOST', '127.0.0.1'),
    'port' => (int)Env::get('DB_PORT', '3306'),
    'name' => Env::get('DB_NAME', 'synora'),
    'user' => Env::get('DB_USER', 'root'),
    'pass' => Env::get('DB_PASS', ''),
];
