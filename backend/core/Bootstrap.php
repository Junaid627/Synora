<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    foreach (['core', 'app/Controllers', 'app/Services'] as $dir) {
        $file = BASE_PATH . "/$dir/$class.php";
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});

Env::load(BASE_PATH . '/.env');
// Secrets kept in a plain file (some hosting file managers cannot edit dot-files). Values here override .env.
Env::load(BASE_PATH . '/config/secrets.txt');
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', '0');

set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});

set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof HttpException) {
        Response::json(['ok' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode, 'errors' => $e->errors], $e->status);
        return;
    }
    Logger::error($e);
    $debug = Env::bool('APP_DEBUG', false);
    Response::json(['ok' => false, 'error' => $debug ? $e->getMessage() : 'Server error', 'code' => 'server_error'], 500);
});
