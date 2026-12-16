<?php
declare(strict_types=1);

/** Admin-managed key/value settings (system_settings table). */
final class SettingsService
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = array_column(Database::all('SELECT setting_key, setting_value FROM system_settings'), 'setting_value', 'setting_key');
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $v = self::all()[$key] ?? null;
        return $v === null ? $default : $v;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        return $v === null ? $default : in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    public static function json(string $key, array $default = []): array
    {
        $v = json_decode((string)self::get($key, ''), true);
        return is_array($v) ? $v : $default;
    }

    public static function set(string $key, string $value): void
    {
        Database::run(
            'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$key, $value]
        );
        self::$cache = null;
    }

    /** Configured languages. Roman Urdu (Urdu written in English letters) is built in: always offered right after Urdu. */
    public static function languages(): array
    {
        $list = self::json('ai.languages');
        foreach ($list as $l) {
            if (($l['code'] ?? '') === RomanUrdu::CODE) {
                return $list;
            }
        }
        $out = [];
        $added = false;
        foreach ($list as $l) {
            $out[] = $l;
            if (($l['code'] ?? '') === 'ur') {
                $out[] = ['code' => RomanUrdu::CODE, 'name' => RomanUrdu::NAME, 'native' => 'Roman Urdu'];
                $added = true;
            }
        }
        return $added ? $out : array_merge($out, [['code' => RomanUrdu::CODE, 'name' => RomanUrdu::NAME, 'native' => 'Roman Urdu']]);
    }

    public static function languageCodes(): array
    {
        return array_column(self::languages(), 'code');
    }
}
