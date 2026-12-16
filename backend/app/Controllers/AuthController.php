<?php
declare(strict_types=1);

final class AuthController
{
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public static function csrf(array $p): void
    {
        Response::ok(['csrf' => Csrf::token()]);
    }

    public static function me(array $p): void
    {
        $u = Auth::user();
        $cfg = require BASE_PATH . '/config/config.php';
        Response::ok([
            'csrf' => Csrf::token(),
            'user' => $u ? UserService::me($u) : null,
            'settings' => $u ? UserService::settings((int)$u['id']) : null,
            'config' => [
                'app_name' => (static function ($n) { return (!$n || in_array(strtolower(trim((string)$n)), ['skype', 'meetx'], true)) ? 'Synora' : $n; })(SettingsService::get('site_name', $cfg['name'])),
                'registration_open' => SettingsService::bool('registration_open', true),
                'require_email_verification' => $cfg['require_email_verification'],
                'languages' => SettingsService::languages(),
                'voices' => SettingsService::json('ai.voices'),
                'upload_max_mb' => intdiv($cfg['upload_max_bytes'], 1048576),
            ],
        ]);
    }

    public static function register(array $p): void
    {
        RateLimiter::check('register', Auth::ip(), 10, 3600);
        if (!SettingsService::bool('registration_open', true)) {
            throw new HttpException('Registration is currently closed', 403, 'registration_closed');
        }
        $d = Response::body();
        $username = Validator::username($d);
        $email = Validator::email($d);
        $password = Validator::password($d, 'password', [$username, strstr($email, '@', true)]);
        if (preg_match('/^(admin|administrator|root|support|skype|aurevo|moderator|mod|system|staff|security|help|official|null|undefined|owner)[_\d]*$/i', $username)) {
            throw Validator::fail('username', 'This username is reserved');
        }
        $display = Validator::str($d, 'display_name', 2, 60);
        if (Database::val('SELECT 1 FROM users WHERE username = ?', [$username])) {
            throw Validator::fail('username', 'This username is already taken');
        }
        if (Database::val('SELECT 1 FROM users WHERE email = ?', [$email])) {
            throw Validator::fail('email', 'This email is already registered');
        }
        $cfg = require BASE_PATH . '/config/config.php';
        $verified = !$cfg['require_email_verification'];
        $uid = Database::transaction(static function () use ($username, $email, $password, $display, $verified): int {
            $id = Database::insert(
                'INSERT INTO users (username, email, password_hash, email_verified_at) VALUES (?,?,?,?)',
                [$username, $email, password_hash($password, PASSWORD_DEFAULT), $verified ? Database::now() : null]
            );
            Database::run('INSERT INTO user_profiles (user_id, display_name) VALUES (?, ?)', [$id, $display]);
            Database::run('INSERT INTO user_settings (user_id) VALUES (?)', [$id]);
            return $id;
        });
        Util::audit($uid, 'register', 'user', $uid);
        if ($verified) {
            Auth::login($uid);
            Response::ok(['verified' => true, 'user' => UserService::me(Auth::require())], 201);
            return;
        }
        self::sendVerification($uid, $email, $display);
        Response::ok(['verified' => false, 'message' => 'Account created. Check your email to verify it.'], 201);
    }

    public static function login(array $p): void
    {
        $d = Response::body();
        $id = strtolower(trim((string)($d['identifier'] ?? '')));
        $pw = (string)($d['password'] ?? '');
        if ($id === '' || $pw === '') {
            throw new HttpException('Enter your email/username and password', 422, 'validation');
        }
        try {
            RateLimiter::check('login_ip', Auth::ip(), 30, 900);
            RateLimiter::check('login_id', $id, 8, 900);        // per account, from any address: slows down password guessing
        } catch (HttpException $e) {
            Util::audit(null, 'login_locked', 'user', null, ['identifier' => mb_substr($id, 0, 60)]);
            header('Retry-After: 900');
            throw $e;
        }
        $user = Database::one('SELECT * FROM users WHERE (email = ? OR username = ?) AND role <> ?', [$id, $id, 'bot']);
        $valid = password_verify($pw, $user['password_hash'] ?? self::DUMMY_HASH);
        if (!$user || !$valid) {
            Util::audit($user ? (int)$user['id'] : null, 'login_failed', 'user', $user ? (int)$user['id'] : null, ['identifier' => mb_substr($id, 0, 60)]);
            throw new HttpException('Incorrect email/username or password', 401, 'bad_credentials');
        }
        if ($user['status'] !== 'active') {
            Util::audit((int)$user['id'], 'login_blocked_suspended', 'user', (int)$user['id']);
            throw new HttpException('This account has been suspended' . (!empty($user['suspended_reason']) ? ': ' . $user['suspended_reason'] : '') . '. Contact the administrator.', 403, 'suspended');
        }
        if ($user['email_verified_at'] === null) {
            throw new HttpException('Please verify your email address first', 403, 'email_unverified');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Database::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $user['id']]);
        }
        Auth::login((int)$user['id']);
        Util::audit((int)$user['id'], 'login', 'user', (int)$user['id']);
        Response::ok(['user' => UserService::me(Auth::require()), 'csrf' => Csrf::token()]);
    }

    public static function logout(array $p): void
    {
        if (Auth::id()) {
            Util::audit(Auth::id(), 'logout', 'user', Auth::id());
        }
        Auth::logout();
        Response::ok(['csrf' => Csrf::token()]);
    }

    public static function verify(array $p): void
    {
        $token = (string)(Response::body()['token'] ?? '');
        $row = self::findToken($token, 'verify_email');
        Database::transaction(static function () use ($row): void {
            Database::run('UPDATE users SET email_verified_at = COALESCE(email_verified_at, ?) WHERE id = ?', [Database::now(), $row['user_id']]);
            Database::run('UPDATE auth_tokens SET used_at = ? WHERE id = ?', [Database::now(), $row['id']]);
        });
        Response::ok(['message' => 'Email verified. You can sign in now.']);
    }

    public static function resend(array $p): void
    {
        RateLimiter::check('resend', Auth::ip(), 5, 3600);
        $email = strtolower(trim((string)(Response::body()['email'] ?? '')));
        $u = Database::one('SELECT u.id, u.email, p.display_name FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.email = ? AND u.email_verified_at IS NULL', [$email]);
        if ($u) {
            self::sendVerification((int)$u['id'], $u['email'], $u['display_name']);
        }
        Response::ok(['message' => 'If that account needs verification, a new email has been sent.']);
    }

    public static function forgot(array $p): void
    {
        RateLimiter::check('forgot', Auth::ip(), 6, 3600);
        $email = strtolower(trim((string)(Response::body()['email'] ?? '')));
        $u = Database::one("SELECT u.id, u.email, p.display_name FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.email = ? AND u.role <> 'bot' AND u.status = 'active'", [$email]);
        if ($u) {
            $token = self::issueToken((int)$u['id'], 'reset_password', 3600);
            $link = Util::appUrl() . '/#/reset?token=' . $token;
            Mailer::send($u['email'], 'Reset your Synora password', '<p>Hello ' . htmlspecialchars($u['display_name']) . ',</p><p>Reset your password: <a href="' . $link . '">' . $link . '</a></p><p>This link expires in 1 hour. If you did not request it, ignore this email.</p>');
        }
        Response::ok(['message' => 'If that email is registered, a reset link has been sent.']);
    }

    public static function reset(array $p): void
    {
        RateLimiter::check('reset', Auth::ip(), 10, 3600);
        $d = Response::body();
        $row = self::findToken((string)($d['token'] ?? ''), 'reset_password');
        $who = Database::one('SELECT username, email FROM users WHERE id = ?', [$row['user_id']]);
        $password = Validator::password($d, 'password', [$who['username'] ?? '', strstr((string)($who['email'] ?? ''), '@', true)]);
        Database::transaction(static function () use ($row, $password): void {
            Database::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['user_id']]);
            Database::run('UPDATE auth_tokens SET used_at = ? WHERE id = ?', [Database::now(), $row['id']]);
            Database::run('DELETE FROM user_sessions WHERE user_id = ?', [$row['user_id']]);
        });
        Util::audit((int)$row['user_id'], 'password_reset', 'user', (int)$row['user_id']);
        Response::ok(['message' => 'Password updated. Please sign in.']);
    }

    private static function issueToken(int $userId, string $type, int $ttl): string
    {
        Database::run('DELETE FROM auth_tokens WHERE user_id = ? AND type = ? AND used_at IS NULL', [$userId, $type]);
        $token = bin2hex(random_bytes(32));
        Database::run(
            'INSERT INTO auth_tokens (user_id, type, token_hash, expires_at) VALUES (?,?,?,?)',
            [$userId, $type, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + $ttl)]
        );
        return $token;
    }

    private static function findToken(string $token, string $type): array
    {
        $row = $token === '' ? null : Database::one(
            'SELECT * FROM auth_tokens WHERE token_hash = ? AND type = ? AND used_at IS NULL AND expires_at > ?',
            [hash('sha256', $token), $type, Database::now()]
        );
        if (!$row) {
            throw new HttpException('This link is invalid or has expired', 400, 'bad_token');
        }
        return $row;
    }

    public static function sendVerification(int $userId, string $email, string $name): void
    {
        $token = self::issueToken($userId, 'verify_email', 86400);
        $link = Util::appUrl() . '/#/verify?token=' . $token;
        Mailer::send($email, 'Verify your Synora account', '<p>Welcome ' . htmlspecialchars($name) . ',</p><p>Confirm your email: <a href="' . $link . '">' . $link . '</a></p><p>This link expires in 24 hours.</p>');
    }
}
