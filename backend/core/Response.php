<?php
declare(strict_types=1);

final class Response
{
    public static function json(array $data, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function ok(array $data = [], int $status = 200): void
    {
        self::json(['ok' => true] + $data, $status);
    }

    /** Request body as array (JSON or form fields). */
    public static function body(): array
    {
        static $body = null;
        if ($body !== null) {
            return $body;
        }
        $type = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($type, 'application/json') !== false) {
            $decoded = json_decode(file_get_contents('php://input') ?: '[]', true);
            $body = is_array($decoded) ? $decoded : [];
        } else {
            $body = $_POST;
        }
        return $body;
    }
}
