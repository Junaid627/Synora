<?php
declare(strict_types=1);

/** Minimal HS256 JWT (used for short-lived tokens that browsers present to the AI worker / relay). */
final class Jwt
{
    public static function encode(array $claims, string $secret): string
    {
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64(json_encode($claims, JSON_UNESCAPED_UNICODE));
        return "$h.$p." . self::b64(hash_hmac('sha256', "$h.$p", $secret, true));
    }

    public static function decode(string $jwt, string $secret): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$h, $p, $s] = $parts;
        $header = json_decode((string)base64_decode(strtr($h, '-_', '+/')), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            return null;
        }
        if (!hash_equals(self::b64(hash_hmac('sha256', "$h.$p", $secret, true)), $s)) {
            return null;
        }
        $claims = json_decode((string)base64_decode(strtr($p, '-_', '+/')), true);
        if (!is_array($claims) || (isset($claims['exp']) && (int)$claims['exp'] < time())) {
            return null;
        }
        return $claims;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
