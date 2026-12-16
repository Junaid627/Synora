<?php
declare(strict_types=1);

final class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $life = 60 * 60 * 24 * 30;
        $dir = BASE_PATH . '/storage/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        ini_set('session.gc_maxlifetime', (string)$life);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name(Env::get('SESSION_NAME', 'aurevo_sid'));
        session_set_cookie_params(['lifetime' => $life, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    public static function ip(): string
    {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    /** Current user row (users + profile) or null. Suspended users are signed out. */
    public static function user(): ?array
    {
        if (self::$loaded) {
            return self::$user;
        }
        self::start();
        self::$loaded = true;
        $uid = (int)($_SESSION['uid'] ?? 0);
        if ($uid <= 0) {
            return null;
        }
        $row = Database::one(
            'SELECT u.*, p.display_name, p.bio, p.avatar_file_id, p.timezone
             FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.id = ?',
            [$uid]
        );
        if (!$row || $row['status'] !== 'active' || $row['role'] === 'bot') {
            self::logout();
            return null;
        }
        // Server-side session revocation: a deleted user_sessions row signs that device out.
        $hash = hash('sha256', session_id());
        if (!Database::val('SELECT 1 FROM user_sessions WHERE session_hash = ? AND user_id = ?', [$hash, $uid])) {
            self::logout();
            return null;
        }
        // Idle sessions expire (SESSION_IDLE_DAYS, default 14): a forgotten device does not stay signed in forever.
        $idle = max(1, (int)Env::get('SESSION_IDLE_DAYS', '14'));
        $sess = Database::one('SELECT last_active_at FROM user_sessions WHERE session_hash = ?', [$hash]);
        if ($sess && strtotime($sess['last_active_at'] . ' UTC') < time() - $idle * 86400) {
            self::logout();
            return null;
        }
        if ($row['last_seen_at'] === null || strtotime($row['last_seen_at'] . ' UTC') < time() - 30) {
            Database::run('UPDATE users SET last_seen_at = ? WHERE id = ?', [Database::now(), $uid]);
            Database::run('UPDATE user_sessions SET last_active_at = ? WHERE session_hash = ?', [Database::now(), $hash]);
        }
        return self::$user = $row;
    }

    public static function id(): int
    {
        return (int)(self::user()['id'] ?? 0);
    }

    public static function require(): array
    {
        $u = self::user();
        if (!$u) {
            throw new HttpException('Please sign in', 401, 'unauthenticated');
        }
        return $u;
    }

    public static function requireAdmin(): array
    {
        $u = self::require();
        if ($u['role'] !== 'admin') {
            throw new HttpException('Administrator access required', 403, 'forbidden');
        }
        return $u;
    }

    /** Moderators and administrators. */
    public static function requireStaff(): array
    {
        $u = self::require();
        if (!in_array($u['role'], ['admin', 'moderator'], true)) {
            throw new HttpException('Staff access required', 403, 'forbidden');
        }
        return $u;
    }

    public static function login(int $userId): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION['uid'] = $userId;
        self::$loaded = false;
        self::$user = null;
        Database::run('UPDATE users SET last_login_at = ?, last_login_ip = ? WHERE id = ?', [Database::now(), self::ip(), $userId]);
        Database::run(
            'INSERT INTO user_sessions (user_id, session_hash, ip_address, user_agent) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE last_active_at = CURRENT_TIMESTAMP',
            [$userId, hash('sha256', session_id()), self::ip(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]
        );
    }

    public static function logout(): void
    {
        self::start();
        if (session_id() !== '') {
            Database::run('DELETE FROM user_sessions WHERE session_hash = ?', [hash('sha256', session_id())]);
        }
        $_SESSION = [];
        session_regenerate_id(true);
        self::$user = null;
        self::$loaded = true;
    }
}
