<?php
declare(strict_types=1);

// REST API front controller. All requests under /api/v1/ end up here.
require dirname(__DIR__, 3) . '/backend/core/Bootstrap.php';

$path = (string)parse_url(Util::requestUri(), PHP_URL_PATH);
$pos = strpos($path, '/api/v1/');
$route = $pos === false ? '/' : substr($path, $pos + 7);

header_remove('X-Powered-By');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

$isWorker = str_starts_with($route, '/ai/worker/');       // worker routes use HMAC signatures instead of browser sessions / CSRF
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
header('Permissions-Policy: camera=(self), microphone=(self), display-capture=(self), geolocation=()');
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {   // also behind a tunnel / proxy
    header('Strict-Transport-Security: max-age=15552000');
}
if (!$isWorker) {
    // Cross-site request forgery, second layer: a state-changing request from a browser must come from this same site.
    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && !empty($_SERVER['HTTP_ORIGIN'])) {
        $oh = (string)parse_url((string)$_SERVER['HTTP_ORIGIN'], PHP_URL_HOST);
        $op = parse_url((string)$_SERVER['HTTP_ORIGIN'], PHP_URL_PORT);
        $host = strtolower((string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? ''));
        $host = trim(explode(',', $host)[0]);
        $origin = strtolower($oh . ($op ? ':' . $op : ''));
        if ($origin !== $host && $oh !== preg_replace('/:\d+$/', '', $host)) {
            throw new HttpException('Cross-site request blocked', 403, 'bad_origin');
        }
    }
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 1048576 && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
        throw new HttpException('Request body too large', 413, 'too_large');
    }
    RateLimiter::check('api_ip', Auth::ip(), 1500, 60);        // generous: a browser polling every 1-3 s stays far below this
    Csrf::verify();
}
$router = new Router();
(require BASE_PATH . '/config/routes.php')($router);
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $route);
