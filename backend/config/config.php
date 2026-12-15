<?php
declare(strict_types=1);

return [
    'name'  => Env::get('APP_NAME', 'Synora'),
    'env'   => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),
    'key'   => Env::get('APP_KEY', ''),
    'upload_max_bytes' => (int)Env::get('UPLOAD_MAX_MB', '20') * 1024 * 1024,
    'require_email_verification' => Env::bool('REQUIRE_EMAIL_VERIFICATION', false),
];
