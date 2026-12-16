<?php
declare(strict_types=1);

final class UserService
{
    private const SELECT = 'SELECT u.id, u.username, u.email, u.role, u.status, u.availability, u.last_seen_at, u.created_at, u.email_verified_at,
        p.display_name, p.bio, p.avatar_file_id, p.timezone, s.show_last_seen, s.show_online_status, s.discoverable
        FROM users u JOIN user_profiles p ON p.user_id = u.id LEFT JOIN user_settings s ON s.user_id = u.id';

    /** Every on/off preference stored in user_settings. */
    public const BOOLS = ['notifications_enabled', 'notify_messages', 'notify_calls', 'notify_sound', 'notify_preview', 'show_last_seen', 'show_read_receipts',
        'show_online_status', 'discoverable', 'call_start_muted', 'call_start_camera_off', 'echo_cancellation', 'noise_suppression', 'auto_gain',
        'captions_show_original', 'ai_speech_consent'];

    public static function find(int $id): ?array
    {
        return Database::one(self::SELECT . ' WHERE u.id = ?', [$id]);
    }

    public static function findMany(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = Database::all(self::SELECT . ' WHERE u.id IN (' . Database::in($ids) . ')', array_values($ids));
        return array_column($rows, null, 'id');
    }

    public static function presence(array $u, bool $viewerIsSelf = true): string
    {
        if (!$viewerIsSelf && (int)($u['show_online_status'] ?? 1) !== 1) {
            return 'offline';                                   // the person chose not to show when they are online
        }
        if (($u['availability'] ?? 'available') === 'invisible' || empty($u['last_seen_at'])) {
            return 'offline';
        }
        $online = strtotime($u['last_seen_at'] . ' UTC') > time() - 90;
        if (!$online) {
            return 'offline';
        }
        return in_array($u['availability'], ['away', 'busy'], true) ? $u['availability'] : 'online';
    }

    /** Safe public representation (never includes email or password data). */
    public static function public(array $u, bool $viewerIsSelf = false): array
    {
        $showSeen = $viewerIsSelf || (int)($u['show_last_seen'] ?? 1) === 1;
        return [
            'id' => (int)$u['id'],
            'username' => $u['username'],
            'display_name' => $u['display_name'],
            'bio' => $u['bio'] ?? '',
            'avatar_url' => Util::fileUrl($u['avatar_file_id'] ? (int)$u['avatar_file_id'] : null),
            'presence' => self::presence($u, $viewerIsSelf),
            'last_seen_at' => $showSeen ? Util::iso($u['last_seen_at'] ?? null) : null,
            'is_bot' => ($u['role'] ?? '') === 'bot',
        ];
    }

    public static function me(array $u): array
    {
        $full = self::find((int)$u['id']);
        return self::public($full, true) + [
            'email' => $full['email'],
            'role' => $full['role'],
            'availability' => $full['availability'],
            'timezone' => $full['timezone'],
            'email_verified' => $full['email_verified_at'] !== null,
            'created_at' => Util::iso($full['created_at']),
        ];
    }

    public static function settings(int $userId): array
    {
        $row = Database::one('SELECT * FROM user_settings WHERE user_id = ?', [$userId]);
        if (!$row) {
            Database::run('INSERT IGNORE INTO user_settings (user_id) VALUES (?)', [$userId]);
            $row = Database::one('SELECT * FROM user_settings WHERE user_id = ?', [$userId]);
        }
        unset($row['updated_at']);
        foreach (self::BOOLS as $b) {
            $row[$b] = (bool)$row[$b];
        }
        foreach (['original_audio_volume', 'original_duck_volume', 'translated_audio_volume', 'caption_opacity', 'user_id'] as $i) {
            $row[$i] = (int)$row[$i];
        }
        $row['tts_speed'] = (float)$row['tts_speed'];
        return $row;
    }

    public static function updateSettings(int $userId, array $in): array
    {
        $langs = SettingsService::languageCodes();
        $sets = [];
        $vals = [];
        $bool = static function (string $k) use (&$sets, &$vals, $in): void {
            if (array_key_exists($k, $in)) {
                $sets[] = "$k = ?";
                $vals[] = filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
        };
        foreach (array_diff(self::BOOLS, ['ai_speech_consent']) as $k) {      // consent is handled below (it is audited)
            $bool($k);
        }
        foreach ([['allow_calls_from', ['contacts', 'nobody']], ['video_quality', ['auto', 'sd', 'hd']], ['caption_position', ['bottom', 'top']]] as [$k, $allowed]) {
            if (array_key_exists($k, $in)) {
                $sets[] = "$k = ?";
                $vals[] = Validator::enum($in, $k, $allowed);
            }
        }
        if (array_key_exists('caption_opacity', $in)) {
            $sets[] = 'caption_opacity = ?';
            $vals[] = Validator::int($in, 'caption_opacity', 10, 100);
        }
        foreach (['mic_device_id', 'speaker_device_id', 'camera_device_id'] as $k) {        // browser device ids: opaque strings, validated for shape only
            if (array_key_exists($k, $in)) {
                $v = $in[$k];
                if ($v !== null && $v !== '' && (!is_string($v) || strlen($v) > 255 || !preg_match('/^[A-Za-z0-9+\/=_.:{}\-]+$/', $v))) {
                    throw Validator::fail($k, 'Invalid device');
                }
                $sets[] = "$k = ?";
                $vals[] = ($v === '' ? null : $v);
            }
        }
        if (array_key_exists('ai_translation_mode', $in)) {
            $sets[] = 'ai_translation_mode = ?';
            $vals[] = Validator::enum($in, 'ai_translation_mode', ['off', 'captions', 'voice', 'captions_voice']);
        }
        if (array_key_exists('spoken_language', $in)) {
            $sets[] = 'spoken_language = ?';
            $vals[] = Validator::enum($in, 'spoken_language', array_merge(['auto'], $langs));
        }
        if (array_key_exists('target_language', $in)) {
            $sets[] = 'target_language = ?';
            $vals[] = Validator::enum($in, 'target_language', $langs);
        }
        foreach (['original_audio_volume', 'original_duck_volume', 'translated_audio_volume'] as $k) {
            if (array_key_exists($k, $in)) {
                $sets[] = "$k = ?";
                $vals[] = Validator::int($in, $k, 0, 100);
            }
        }
        if (array_key_exists('tts_speed', $in)) {
            $speed = (float)$in['tts_speed'];
            if ($speed < 0.5 || $speed > 2.0) {
                throw Validator::fail('tts_speed', 'Must be between 0.5 and 2.0');
            }
            $sets[] = 'tts_speed = ?';
            $vals[] = round($speed, 2);
        }
        if (array_key_exists('theme', $in)) {
            $sets[] = 'theme = ?';
            $vals[] = Validator::enum($in, 'theme', ['dark', 'light', 'system']);
        }
        if (array_key_exists('caption_size', $in)) {
            $sets[] = 'caption_size = ?';
            $vals[] = Validator::enum($in, 'caption_size', ['small', 'medium', 'large']);
        }
        if (array_key_exists('tts_voice', $in)) {
            $voice = $in['tts_voice'];
            $known = array_merge(
                array_column(SettingsService::json('ai.voices'), 'id'),
                array_column(SettingsService::json('ai.worker.info')['voices'] ?? [], 'id')   // voices the worker last reported as working
            );
            if ($voice !== null && $voice !== '' && !in_array($voice, $known, true)) {
                throw Validator::fail('tts_voice', 'Unknown voice');
            }
            $sets[] = 'tts_voice = ?';
            $vals[] = ($voice === '' ? null : $voice);
        }
        if (array_key_exists('ai_speech_consent', $in)) {
            $consent = filter_var($in['ai_speech_consent'], FILTER_VALIDATE_BOOLEAN);
            $sets[] = 'ai_speech_consent = ?';
            $vals[] = $consent ? 1 : 0;
            $sets[] = 'ai_speech_consent_at = ?';
            $vals[] = $consent ? Database::now() : null;
            Util::audit($userId, 'ai_consent_' . ($consent ? 'granted' : 'revoked'), 'user', $userId);
        }
        if ($sets) {
            $vals[] = $userId;
            Database::run('UPDATE user_settings SET ' . implode(', ', $sets) . ' WHERE user_id = ?', $vals);
        }
        return self::settings($userId);
    }
}
