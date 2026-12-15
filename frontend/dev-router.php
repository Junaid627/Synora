<?php
// Local development without Apache:  php -S localhost:8000 -t public public/dev-router.php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_starts_with($path, '/api/v1/')) {
    require __DIR__ . '/api/v1/index.php';
    return true;
}
return false;
