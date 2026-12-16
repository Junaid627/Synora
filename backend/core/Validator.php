<?php
declare(strict_types=1);

final class Validator
{
    /** Trimmed string with length limits; throws 422 on failure. */
    public static function str(array $d, string $key, int $min, int $max, bool $required = true): string
    {
        $v = $d[$key] ?? '';
        if (!is_string($v)) {
            throw self::fail($key, 'Invalid value');
        }
        $v = trim($v);
        $len = mb_strlen($v);
        if ($v === '' && !$required) {
            return '';
        }
        if ($len < $min || $len > $max) {
            throw self::fail($key, $min > 0 ? "Must be $min-$max characters" : "At most $max characters");
        }
        return $v;
    }

    public static function email(array $d, string $key = 'email'): string
    {
        $v = strtolower(self::str($d, $key, 5, 190));
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
            throw self::fail($key, 'Enter a valid email address');
        }
        return $v;
    }

    public static function username(array $d, string $key = 'username'): string
    {
        $v = self::str($d, $key, 3, 30);
        if (!preg_match('/^[A-Za-z0-9_]+$/', $v)) {
            throw self::fail($key, 'Use letters, numbers and underscores only');
        }
        return $v;
    }

    /** Password policy: 8-200 chars, a letter and a digit, not an obvious password, and not built from the username / e-mail. */
    public static function password(array $d, string $key = 'password', array $avoid = []): string
    {
        $v = $d[$key] ?? '';
        if (!is_string($v) || strlen($v) < 8 || strlen($v) > 200 || !preg_match('/[A-Za-z]/', $v) || !preg_match('/\d/', $v)) {
            throw self::fail($key, 'At least 8 characters with a letter and a number');
        }
        $low = strtolower($v);
        foreach (['password', 'passw0rd', 'qwerty', '12345678', 'letmein', 'iloveyou', 'welcome1', 'admin123', 'abc12345', 'skype123', 'aurevo'] as $bad) {
            if (str_contains($low, $bad)) {
                throw self::fail($key, 'That password is too easy to guess. Choose something less common');
            }
        }
        if (preg_match('/^(.)\1+\d*$/', $v)) {
            throw self::fail($key, 'That password is too easy to guess. Choose something less common');
        }
        foreach ($avoid as $a) {
            $a = strtolower(trim((string)$a));
            if (strlen($a) >= 4 && str_contains($low, $a)) {
                throw self::fail($key, 'Do not use your username or e-mail in your password');
            }
        }
        return $v;
    }

    public static function enum(array $d, string $key, array $allowed, ?string $default = null): string
    {
        $v = $d[$key] ?? $default;
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            throw self::fail($key, 'Invalid choice');
        }
        return $v;
    }

    public static function int(array $d, string $key, int $min, int $max, ?int $default = null): int
    {
        $v = $d[$key] ?? $default;
        if ($v === null || !is_numeric($v) || (int)$v < $min || (int)$v > $max) {
            throw self::fail($key, "Must be between $min and $max");
        }
        return (int)$v;
    }

    public static function fail(string $field, string $message): HttpException
    {
        return new HttpException($message, 422, 'validation', [$field => $message]);
    }
}
