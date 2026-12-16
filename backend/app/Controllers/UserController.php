<?php
declare(strict_types=1);

final class UserController
{
    public static function search(array $p): void
    {
        $me = Auth::id();
        $q = trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            Response::ok(['users' => []]);
            return;
        }
        RateLimiter::check('user_search', (string)$me, 60, 60);
        $like = '%' . Util::likeEscape($q) . '%';
        $rows = Database::all(
            "SELECT u.id FROM users u JOIN user_profiles p ON p.user_id = u.id
             LEFT JOIN user_settings us ON us.user_id = u.id
             WHERE u.id <> ? AND u.role IN ('user','moderator') AND u.status = 'active' AND u.email_verified_at IS NOT NULL
               AND COALESCE(us.discoverable, 1) = 1
               AND (u.username LIKE ? OR p.display_name LIKE ? OR u.email = ?)
               AND NOT EXISTS (SELECT 1 FROM contacts c WHERE c.status = 'blocked' AND c.requester_id = u.id AND c.addressee_id = ?)
             ORDER BY p.display_name LIMIT 20",
            [$me, $like, $like, strtolower($q), $me]
        );
        $users = UserService::findMany(array_column($rows, 'id'));
        $out = [];
        foreach ($rows as $r) {
            $u = $users[$r['id']];
            $out[] = UserService::public($u) + ['relation' => ContactService::relation($me, (int)$u['id'])['status']];
        }
        Response::ok(['users' => $out]);
    }

    public static function show(array $p): void
    {
        $me = Auth::id();
        $u = UserService::find((int)$p['id']);
        if (!$u || $u['status'] !== 'active' || ContactService::relation($me, (int)$u['id'])['status'] === 'blocked_me') {
            throw new HttpException('User not found', 404, 'not_found');
        }
        Response::ok(['user' => UserService::public($u, (int)$u['id'] === $me) + ['relation' => ContactService::relation($me, (int)$u['id'])['status']]]);
    }

    public static function updateProfile(array $p): void
    {
        $me = Auth::id();
        $d = Response::body();
        $name = Validator::str($d, 'display_name', 2, 60);
        $bio = Validator::str($d, 'bio', 0, 255, false);
        $tz = (string)($d['timezone'] ?? 'UTC');
        if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            throw Validator::fail('timezone', 'Unknown timezone');
        }
        $availability = Validator::enum($d, 'availability', ['available', 'away', 'busy', 'invisible'], 'available');
        Database::run('UPDATE user_profiles SET display_name = ?, bio = ?, timezone = ? WHERE user_id = ?', [$name, $bio, $tz, $me]);
        Database::run('UPDATE users SET availability = ? WHERE id = ?', [$availability, $me]);
        Response::ok(['user' => UserService::me(['id' => $me])]);
    }

    public static function avatar(array $p): void
    {
        $me = Auth::id();
        if (empty($_FILES['file'])) {
            throw new HttpException('Choose an image', 422);
        }
        $old = Database::val('SELECT avatar_file_id FROM user_profiles WHERE user_id = ?', [$me]);
        $file = Uploader::store($_FILES['file'], 'avatar', $me);
        Database::run('UPDATE user_profiles SET avatar_file_id = ? WHERE user_id = ?', [$file['id'], $me]);
        if ($old) {
            FileService::remove((int)$old);
        }
        Response::ok(['user' => UserService::me(['id' => $me])]);
    }

    public static function getSettings(array $p): void
    {
        Response::ok(['settings' => UserService::settings(Auth::id())]);
    }

    public static function putSettings(array $p): void
    {
        Response::ok(['settings' => UserService::updateSettings(Auth::id(), Response::body())]);
    }

    public static function password(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('password_change', (string)$me, 8, 3600);
        $d = Response::body();
        $row = Database::one('SELECT password_hash FROM users WHERE id = ?', [$me]);
        if (!password_verify((string)($d['current_password'] ?? ''), $row['password_hash'])) {
            throw Validator::fail('current_password', 'Current password is incorrect');
        }
        $who = Database::one('SELECT username, email FROM users WHERE id = ?', [$me]);
        $new = Validator::password($d, 'new_password', [$who['username'], strstr($who['email'], '@', true)]);
        if (hash_equals((string)($d['current_password'] ?? ''), $new)) {
            throw Validator::fail('new_password', 'Choose a different password from the current one');
        }
        Database::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $me]);
        Database::run('DELETE FROM user_sessions WHERE user_id = ? AND session_hash <> ?', [$me, hash('sha256', session_id())]);
        Util::audit($me, 'password_changed', 'user', $me);
        Response::ok(['message' => 'Password updated. Other devices were signed out.']);
    }

    /** Change e-mail address (needs the current password). */
    public static function changeEmail(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('email_change', (string)$me, 5, 3600);
        $d = Response::body();
        $row = Database::one('SELECT password_hash, email FROM users WHERE id = ?', [$me]);
        if (!password_verify((string)($d['password'] ?? ''), $row['password_hash'])) {
            throw Validator::fail('password', 'Password is incorrect');
        }
        $email = Validator::email($d, 'email');
        if ($email === $row['email']) {
            throw Validator::fail('email', 'That is already your address');
        }
        if (Database::val('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $me])) {
            throw Validator::fail('email', 'That e-mail address cannot be used');
        }
        $needs = filter_var(Env::get('REQUIRE_EMAIL_VERIFICATION', 'false'), FILTER_VALIDATE_BOOLEAN);
        Database::run('UPDATE users SET email = ?, email_verified_at = ? WHERE id = ?', [$email, $needs ? null : Database::now(), $me]);
        Util::audit($me, 'email_changed', 'user', $me);
        if ($needs) {
            AuthController::sendVerification($me, $email, (string)Auth::user()['display_name']);
        }
        Response::ok(['user' => UserService::me(['id' => $me]), 'message' => $needs ? 'Check your new address to verify it.' : 'E-mail updated.']);
    }

    /** Devices that are signed in to this account. */
    public static function sessions(array $p): void
    {
        $me = Auth::id();
        $cur = hash('sha256', session_id());
        $rows = Database::all('SELECT id, session_hash, ip_address, user_agent, last_active_at, created_at FROM user_sessions WHERE user_id = ? ORDER BY last_active_at DESC', [$me]);
        Response::ok(['sessions' => array_map(static fn ($r) => [
            'id' => (int)$r['id'], 'current' => hash_equals($cur, $r['session_hash']), 'ip' => $r['ip_address'],
            'device' => substr((string)$r['user_agent'], 0, 120), 'last_active_at' => Util::iso($r['last_active_at']), 'created_at' => Util::iso($r['created_at']),
        ], $rows)]);
    }

    public static function revokeSession(array $p): void
    {
        $me = Auth::id();
        $n = Database::run('DELETE FROM user_sessions WHERE id = ? AND user_id = ? AND session_hash <> ?', [(int)$p['id'], $me, hash('sha256', session_id())]);
        Util::audit($me, 'session_revoked', 'user', $me);
        Response::ok(['revoked' => (int)$n]);
    }

    public static function revokeOthers(array $p): void
    {
        $me = Auth::id();
        $n = Database::run('DELETE FROM user_sessions WHERE user_id = ? AND session_hash <> ?', [$me, hash('sha256', session_id())]);
        Util::audit($me, 'sessions_revoked_all', 'user', $me);
        Response::ok(['revoked' => (int)$n]);
    }

    public static function report(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('report', (string)$me, 10, 3600);
        $d = Response::body();
        $target = (int)($d['reported_user_id'] ?? 0);
        if ($target === $me || !UserService::find($target)) {
            throw new HttpException('User not found', 404);
        }
        $reason = Validator::str($d, 'reason', 5, 500);
        $messageId = !empty($d['message_id']) ? (int)$d['message_id'] : null;
        $excerpt = null;
        if ($messageId) {
            $m = Database::one('SELECT m.body, m.sender_id FROM messages m JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ? WHERE m.id = ?', [$me, $messageId]);
            if (!$m || (int)$m['sender_id'] !== $target) {
                $messageId = null;                                  // only a message really written by the reported person can be attached
            } else {
                $excerpt = mb_substr((string)$m['body'], 0, 1000);  // kept as evidence even if the sender later deletes or edits the message
            }
        }
        if (Database::val("SELECT 1 FROM reports WHERE reporter_id = ? AND reported_user_id = ? AND status = 'open' AND (message_id <=> ?) LIMIT 1", [$me, $target, $messageId])) {
            throw new HttpException('You have already reported this. A moderator will review it.', 409, 'duplicate_report');
        }
        Database::run('INSERT INTO reports (reporter_id, reported_user_id, message_id, reason, message_excerpt) VALUES (?,?,?,?,?)', [$me, $target, $messageId, $reason, $excerpt]);
        Util::audit($me, 'report_created', 'user', $target);
        Response::ok(['message' => 'Report sent. Thank you.'], 201);
    }
}
