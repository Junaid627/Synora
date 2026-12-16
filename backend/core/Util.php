<?php
declare(strict_types=1);

final class Util
{
    /** MySQL UTC datetime -> ISO-8601 string for JavaScript. */
    public static function iso(?string $dt): ?string
    {
        return $dt === null ? null : str_replace(' ', 'T', $dt) . 'Z';
    }

    public static function fileUrl(?int $fileId): ?string
    {
        return $fileId ? 'api/v1/files/' . $fileId : null;
    }

    /** Original request URI (IIS rewrites expose it as X-Original-URL). */
    public static function requestUri(): string
    {
        return (string)($_SERVER['HTTP_X_ORIGINAL_URL'] ?? $_SERVER['HTTP_X_REWRITE_URL'] ?? $_SERVER['REQUEST_URI'] ?? '/');
    }

    /** Public base URL of the site (used in emailed links). */
    public static function appUrl(): string
    {
        if ($fixed = Env::get('APP_URL')) {
            return rtrim($fixed, '/');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $path = (string)parse_url(self::requestUri(), PHP_URL_PATH);
        $pos = strpos($path, '/api/v1/');
        $prefix = $pos === false ? '' : substr($path, 0, $pos);
        return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $prefix;
    }

    public static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    public static function audit(?int $userId, string $action, ?string $entity = null, ?int $entityId = null, array $details = []): void
    {
        Database::run(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address, details) VALUES (?,?,?,?,?,?)',
            [$userId, $action, $entity, $entityId, Auth::ip(), $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null]
        );
    }
}
