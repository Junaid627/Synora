<?php
declare(strict_types=1);

final class AdminController
{
    public static function stats(array $p): void
    {
        $online = gmdate('Y-m-d H:i:s', time() - 120);
        $day = gmdate('Y-m-d H:i:s', time() - 86400);
        $totals = [
            'users' => (int)Database::val("SELECT COUNT(*) FROM users WHERE role <> 'bot'"),
            'online_users' => (int)Database::val("SELECT COUNT(*) FROM users WHERE role <> 'bot' AND availability <> 'invisible' AND last_seen_at > ?", [$online]),
            'active_24h' => (int)Database::val("SELECT COUNT(*) FROM users WHERE role <> 'bot' AND last_seen_at > ?", [$day]),
            'suspended_users' => (int)Database::val("SELECT COUNT(*) FROM users WHERE status = 'suspended'"),
            'calls' => (int)Database::val('SELECT COUNT(*) FROM calls'),
            'calls_active' => (int)Database::val("SELECT COUNT(*) FROM calls WHERE status IN ('ringing','active')"),
            'messages' => (int)Database::val("SELECT COUNT(*) FROM messages WHERE type IN ('text','file','voice')"),
            'conversations' => (int)Database::val('SELECT COUNT(*) FROM conversations'),
            'reports_open' => (int)Database::val("SELECT COUNT(*) FROM reports WHERE status = 'open'"),
            'moderators' => (int)Database::val("SELECT COUNT(*) FROM users WHERE role = 'moderator'"),
            'logins_24h' => (int)Database::val("SELECT COUNT(*) FROM audit_logs WHERE action = 'login' AND created_at > ?", [$day]),
            'failed_logins_24h' => (int)Database::val("SELECT COUNT(*) FROM audit_logs WHERE action IN ('login_failed','login_locked') AND created_at > ?", [$day]),
            'ai_jobs_24h' => (int)Database::val('SELECT COUNT(*) FROM ai_jobs WHERE created_at > ?', [$day]),
        ];
        $series = [];
        foreach (['users' => "SELECT DATE(created_at) d, COUNT(*) c FROM users WHERE role <> 'bot' AND created_at >= ? GROUP BY d",
                  'messages' => "SELECT DATE(created_at) d, COUNT(*) c FROM messages WHERE type IN ('text','file','voice') AND created_at >= ? GROUP BY d",
                  'calls' => 'SELECT DATE(created_at) d, COUNT(*) c FROM calls WHERE created_at >= ? GROUP BY d'] as $name => $sql) {
            $map = array_column(Database::all($sql, [gmdate('Y-m-d', time() - 6 * 86400)]), 'c', 'd');
            $points = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = gmdate('Y-m-d', time() - $i * 86400);
                $points[] = ['date' => $d, 'count' => (int)($map[$d] ?? 0)];
            }
            $series[$name] = $points;
        }
        Response::ok(['totals' => $totals, 'series' => $series, 'ai' => AiService::status()]);
    }

    private static function userRow(array $r): array
    {
        return [
            'id' => (int)$r['id'], 'username' => $r['username'], 'email' => $r['email'], 'display_name' => $r['display_name'], 'role' => $r['role'],
            'status' => $r['status'], 'suspended_reason' => $r['suspended_reason'] ?? null, 'verified' => $r['email_verified_at'] !== null,
            'last_seen_at' => Util::iso($r['last_seen_at']), 'last_login_at' => Util::iso($r['last_login_at'] ?? null), 'created_at' => Util::iso($r['created_at']),
            'reports_against' => (int)($r['reports_against'] ?? 0),
        ];
    }

    public static function users(array $p): void
    {
        RateLimiter::check('admin_read', (string)Auth::id(), 240, 60);
        $q = trim((string)($_GET['q'] ?? ''));
        $like = '%' . Util::likeEscape($q) . '%';
        $status = in_array($_GET['status'] ?? '', ['active', 'suspended'], true) ? $_GET['status'] : '';
        $role = in_array($_GET['role'] ?? '', ['user', 'moderator', 'admin'], true) ? $_GET['role'] : '';
        $per = 25;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $where = "u.role <> 'bot' AND (? = '' OR u.username LIKE ? OR u.email LIKE ? OR p.display_name LIKE ?) AND (? = '' OR u.status = ?) AND (? = '' OR u.role = ?)";
        $args = [$q, $like, $like, $like, $status, $status, $role, $role];
        $total = (int)Database::val("SELECT COUNT(*) FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE $where", $args);
        $rows = Database::all(
            "SELECT u.id, u.username, u.email, u.role, u.status, u.suspended_reason, u.last_seen_at, u.last_login_at, u.created_at, u.email_verified_at, p.display_name,
                    (SELECT COUNT(*) FROM reports r WHERE r.reported_user_id = u.id) AS reports_against
             FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE $where ORDER BY u.id DESC LIMIT $per OFFSET " . (($page - 1) * $per),
            $args
        );
        Response::ok(['users' => array_map([self::class, 'userRow'], $rows), 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per))]);
    }

    public static function userDetail(array $p): void
    {
        $id = (int)$p['id'];
        $r = Database::one(
            "SELECT u.id, u.username, u.email, u.role, u.status, u.suspended_reason, u.suspended_at, u.last_seen_at, u.last_login_at, u.last_login_ip, u.created_at, u.email_verified_at, p.display_name, p.bio,
                    (SELECT COUNT(*) FROM reports r WHERE r.reported_user_id = u.id) AS reports_against
             FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.id = ? AND u.role <> 'bot'",
            [$id]
        );
        if (!$r) {
            throw new HttpException('User not found', 404, 'not_found');
        }
        $isAdmin = Auth::user()['role'] === 'admin';
        $out = self::userRow($r) + ['bio' => $r['bio'], 'suspended_at' => Util::iso($r['suspended_at']), 'last_login_ip' => $isAdmin ? $r['last_login_ip'] : null];
        $out['sessions'] = (int)Database::val('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$id]);
        $out['messages'] = (int)Database::val("SELECT COUNT(*) FROM messages WHERE sender_id = ? AND type IN ('text','file','voice')", [$id]);
        $out['reports_filed'] = (int)Database::val('SELECT COUNT(*) FROM reports WHERE reporter_id = ?', [$id]);
        $out['recent_reports'] = array_map(static fn ($x) => ['id' => (int)$x['id'], 'reason' => $x['reason'], 'status' => $x['status'], 'created_at' => Util::iso($x['created_at'])],
            Database::all('SELECT id, reason, status, created_at FROM reports WHERE reported_user_id = ? ORDER BY id DESC LIMIT 5', [$id]));
        $out['recent_activity'] = array_map(static fn ($x) => ['action' => $x['action'], 'created_at' => Util::iso($x['created_at'])],
            Database::all('SELECT action, created_at FROM audit_logs WHERE user_id = ? ORDER BY id DESC LIMIT 8', [$id]));
        Response::ok(['user' => $out]);
    }

    /** Suspend or re-activate. Moderators may act on regular users only; administrators also on moderators. Nobody can act on an administrator or themselves. */
    public static function setStatus(array $p): void
    {
        $me = Auth::user();
        RateLimiter::check('admin_action', (string)$me['id'], 120, 60);
        $d = Response::body();
        $status = Validator::enum($d, 'status', ['active', 'suspended']);
        $reason = Validator::str($d, 'reason', 0, 255, false);
        $target = Database::one('SELECT id, role, status FROM users WHERE id = ?', [(int)$p['id']]);
        $allowed = $me['role'] === 'admin' ? ['user', 'moderator'] : ['user'];
        if (!$target || (int)$target['id'] === (int)$me['id'] || !in_array($target['role'], $allowed, true)) {
            throw new HttpException($me['role'] === 'admin' ? 'Only regular users and moderators can be suspended' : 'Moderators can only suspend regular users', 403, 'forbidden');
        }
        if ($status === 'suspended') {
            Database::run('UPDATE users SET status = ?, suspended_reason = ?, suspended_at = ? WHERE id = ?', ['suspended', $reason !== '' ? $reason : null, Database::now(), $target['id']]);
            Database::run('DELETE FROM user_sessions WHERE user_id = ?', [$target['id']]);
            Database::run("UPDATE calls c JOIN call_participants cp ON cp.call_id = c.id SET c.status = 'ended' WHERE cp.user_id = ? AND c.status IN ('ringing','active')", [$target['id']]);
        } else {
            Database::run('UPDATE users SET status = ?, suspended_reason = NULL, suspended_at = NULL WHERE id = ?', ['active', $target['id']]);
        }
        Util::audit((int)$me['id'], 'user_' . $status, 'user', (int)$target['id'], $reason !== '' ? ['reason' => $reason] : []);
        Response::ok();
    }

    public static function setRole(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('admin_action', (string)$me, 120, 60);
        $role = Validator::enum(Response::body(), 'role', ['user', 'moderator', 'admin']);
        $target = Database::one('SELECT id, role FROM users WHERE id = ?', [(int)$p['id']]);
        if (!$target || $target['role'] === 'bot') {
            throw new HttpException('User not found', 404, 'not_found');
        }
        if ((int)$target['id'] === $me) {
            throw new HttpException('You cannot change your own role', 403, 'forbidden');
        }
        if ($target['role'] === 'admin' && $role !== 'admin' && (int)Database::val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id <> ?", [$target['id']]) < 1) {
            throw new HttpException('There must always be at least one active administrator', 409, 'last_admin');
        }
        Database::run('UPDATE users SET role = ? WHERE id = ?', [$role, $target['id']]);
        Util::audit($me, 'role_changed', 'user', (int)$target['id'], ['from' => $target['role'], 'to' => $role]);
        Response::ok();
    }

    public static function signOutUser(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('admin_action', (string)$me, 120, 60);
        $id = (int)$p['id'];
        if (!Database::val("SELECT 1 FROM users WHERE id = ? AND role <> 'bot'", [$id])) {
            throw new HttpException('User not found', 404, 'not_found');
        }
        $n = Database::run('DELETE FROM user_sessions WHERE user_id = ?', [$id]);
        Util::audit($me, 'user_signed_out', 'user', $id, ['sessions' => (int)$n]);
        Response::ok(['signed_out' => (int)$n]);
    }

    public static function verifyUser(array $p): void
    {
        $me = Auth::id();
        $id = (int)$p['id'];
        if (!Database::val("SELECT 1 FROM users WHERE id = ? AND role <> 'bot'", [$id])) {
            throw new HttpException('User not found', 404, 'not_found');
        }
        Database::run('UPDATE users SET email_verified_at = COALESCE(email_verified_at, ?) WHERE id = ?', [Database::now(), $id]);
        Util::audit($me, 'user_verified', 'user', $id);
        Response::ok();
    }

    public static function reports(array $p): void
    {
        RateLimiter::check('admin_read', (string)Auth::id(), 240, 60);
        $filter = in_array($_GET['status'] ?? '', ['open', 'reviewed', 'dismissed'], true) ? $_GET['status'] : '';
        $per = 25;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $total = (int)Database::val('SELECT COUNT(*) FROM reports WHERE (? = \'\' OR status = ?)', [$filter, $filter]);
        $rows = Database::all(
            "SELECT r.*, a.username AS reporter, b.username AS reported, b.status AS reported_status, b.role AS reported_role, m.body AS message_body, rv.username AS reviewer,
                    (SELECT COUNT(*) FROM reports x WHERE x.reported_user_id = r.reported_user_id) AS total_against
             FROM reports r JOIN users a ON a.id = r.reporter_id JOIN users b ON b.id = r.reported_user_id LEFT JOIN messages m ON m.id = r.message_id LEFT JOIN users rv ON rv.id = r.reviewed_by
             WHERE (? = '' OR r.status = ?) ORDER BY (r.status = 'open') DESC, r.id DESC LIMIT $per OFFSET " . (($page - 1) * $per),
            [$filter, $filter]
        );
        Response::ok(['total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per)), 'reports' => array_map(static fn ($r) => [
            'id' => (int)$r['id'], 'reporter' => $r['reporter'], 'reported' => $r['reported'], 'reported_user_id' => (int)$r['reported_user_id'],
            'reported_status' => $r['reported_status'], 'reported_role' => $r['reported_role'], 'total_against' => (int)$r['total_against'],
            'reason' => $r['reason'], 'message' => $r['message_excerpt'] ?? $r['message_body'], 'status' => $r['status'], 'resolution_note' => $r['resolution_note'],
            'reviewer' => $r['reviewer'], 'created_at' => Util::iso($r['created_at']), 'reviewed_at' => Util::iso($r['reviewed_at']),
        ], $rows)]);
    }

    public static function resolveReport(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('admin_action', (string)$me, 120, 60);
        $d = Response::body();
        $status = Validator::enum($d, 'status', ['open', 'reviewed', 'dismissed']);
        $note = Validator::str($d, 'note', 0, 500, false);
        if (!Database::val('SELECT 1 FROM reports WHERE id = ?', [(int)$p['id']])) {
            throw new HttpException('Report not found', 404, 'not_found');
        }
        Database::run('UPDATE reports SET status = ?, reviewed_by = ?, reviewed_at = ?, resolution_note = ? WHERE id = ?',
            [$status, $status === 'open' ? null : $me, $status === 'open' ? null : Database::now(), $note !== '' ? $note : null, (int)$p['id']]);
        Util::audit($me, 'report_' . $status, 'report', (int)$p['id'], $note !== '' ? ['note' => $note] : []);
        Response::ok();
    }

    public static function getSettings(array $p): void
    {
        $all = SettingsService::all();
        Response::ok(['settings' => [
            'site_name' => $all['site_name'] ?? 'Synora',
            'registration_open' => ($all['registration_open'] ?? '1') === '1',
            'ai_enabled' => ($all['ai_enabled'] ?? '1') === '1',
            'ai.chat_model' => $all['ai.chat_model'] ?? '',
            'ai.languages' => $all['ai.languages'] ?? '[]',
            'ai.voices' => $all['ai.voices'] ?? '[]',
            'ai.voice_enabled' => ($all['ai.voice_enabled'] ?? '0') === '1',
        ]]);
    }

    public static function putSettings(array $p): void
    {
        $d = Response::body();
        if (array_key_exists('site_name', $d)) {
            SettingsService::set('site_name', Validator::str($d, 'site_name', 2, 60));
        }
        foreach (['registration_open', 'ai_enabled', 'ai.voice_enabled'] as $k) {
            if (array_key_exists($k, $d)) {
                SettingsService::set($k, filter_var($d[$k], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
            }
        }
        if (array_key_exists('ai.chat_model', $d)) {
            SettingsService::set('ai.chat_model', Validator::str($d, 'ai.chat_model', 0, 80, false));
        }
        if (array_key_exists('ai.languages', $d)) {
            $list = json_decode((string)$d['ai.languages'], true);
            if (!is_array($list) || !$list) {
                throw Validator::fail('ai.languages', 'Must be a JSON list of languages');
            }
            foreach ($list as $l) {
                if (!is_array($l) || !preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', (string)($l['code'] ?? '')) || empty($l['name'])) {
                    throw Validator::fail('ai.languages', 'Each language needs a code (e.g. "ur") and a name');
                }
            }
            SettingsService::set('ai.languages', json_encode($list, JSON_UNESCAPED_UNICODE));
        }
        if (array_key_exists('ai.voices', $d)) {
            $list = json_decode((string)$d['ai.voices'], true);
            if (!is_array($list)) {
                throw Validator::fail('ai.voices', 'Must be a JSON list of voices');
            }
            foreach ($list as $v) {
                if (!is_array($v) || !preg_match('/^[A-Za-z0-9_\-\.]{1,64}$/', (string)($v['id'] ?? '')) || empty($v['name']) || empty($v['language'])) {
                    throw Validator::fail('ai.voices', 'Each voice needs id, name and language');
                }
            }
            SettingsService::set('ai.voices', json_encode($list, JSON_UNESCAPED_UNICODE));
        }
        Util::audit(Auth::id(), 'settings_updated', 'system_settings', null, ['keys' => array_keys($d)]);
        self::getSettings([]);
    }

    private static function auditWhere(): array
    {
        $action = trim((string)($_GET['action'] ?? ''));
        $user = trim((string)($_GET['user'] ?? ''));
        $where = '(? = \'\' OR a.action LIKE ?) AND (? = \'\' OR u.username LIKE ?)';
        return [$where, [$action, Util::likeEscape($action) . '%', $user, Util::likeEscape($user) . '%']];
    }

    public static function audit(array $p): void
    {
        RateLimiter::check('admin_read', (string)Auth::id(), 240, 60);
        [$where, $args] = self::auditWhere();
        $per = 50;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $total = (int)Database::val("SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE $where", $args);
        $rows = Database::all("SELECT a.*, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE $where ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
        Response::ok(['total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per)), 'logs' => array_map(static fn ($r) => [
            'id' => (int)$r['id'], 'user' => $r['username'], 'action' => $r['action'], 'entity' => $r['entity_type'], 'entity_id' => $r['entity_id'],
            'ip' => $r['ip_address'], 'details' => $r['details'] ? json_decode($r['details'], true) : null, 'created_at' => Util::iso($r['created_at']),
        ], $rows)]);
    }

    /** CSV download of the (filtered) audit log, last 5000 rows. Cells that start with = + - @ are neutralised against spreadsheet formula injection. */
    public static function auditExport(array $p): void
    {
        RateLimiter::check('audit_export', (string)Auth::id(), 10, 600);
        [$where, $args] = self::auditWhere();
        $rows = Database::all("SELECT a.id, a.created_at, u.username, a.action, a.entity_type, a.entity_id, a.ip_address, a.details FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE $where ORDER BY a.id DESC LIMIT 5000", $args);
        Util::audit(Auth::id(), 'audit_exported', 'audit_logs', null, ['rows' => count($rows)]);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="meetx-audit-' . gmdate('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['id', 'time_utc', 'user', 'action', 'entity', 'entity_id', 'ip', 'details']);
        $safe = static fn ($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
        foreach ($rows as $r) {
            fputcsv($out, array_map($safe, [$r['id'], $r['created_at'], $r['username'] ?? '', $r['action'], $r['entity_type'] ?? '', $r['entity_id'] ?? '', $r['ip_address'], $r['details'] ?? '']));
        }
        fclose($out);
        exit;
    }

    /** Self-check of the installation. Never returns a secret, only whether it is set and strong enough. */
    public static function security(array $p): void
    {
        $checks = [];
        $add = static function (string $id, string $title, string $status, string $detail) use (&$checks): void {
            $checks[] = compact('id', 'title', 'status', 'detail');
        };
        $debug = filter_var(Env::get('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN);
        $add('debug', 'Debug mode', $debug ? 'fail' : 'ok', $debug ? 'APP_DEBUG is on. Turn it off when the site is used by real people.' : 'Off');
        $key = (string)Env::get('APP_KEY', '');
        $add('app_key', 'APP_KEY', strlen($key) >= 32 && !str_contains(strtolower($key), 'change') ? 'ok' : 'fail', strlen($key) >= 32 ? 'Set (length ' . strlen($key) . ')' : 'Missing or too short. Generate a 64-character random value.');
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $local = in_array(parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST), ['localhost', '127.0.0.1', '::1'], true);
        $add('https', 'HTTPS', $https ? 'ok' : ($local ? 'info' : 'fail'), $https ? 'Connection is encrypted; cookies are marked Secure' : ($local ? 'Plain http on localhost is fine for development. Use HTTPS on the internet.' : 'This site is not using HTTPS. Passwords and calls need it.'));
        $add('display_errors', 'PHP error display', ini_get('display_errors') && !in_array(strtolower((string)ini_get('display_errors')), ['0', 'off', 'stderr'], true) ? 'warn' : 'ok', 'Errors are written to the log, not shown to visitors');
        $worker = (string)Env::get('AI_WORKER_KEY', '');
        $add('worker_key', 'AI worker key', $worker === '' ? 'info' : (strlen($worker) >= 32 ? 'ok' : 'fail'), $worker === '' ? 'No AI worker configured (Ollama is used directly)' : (strlen($worker) >= 32 ? 'Set and long enough' : 'Too short: use at least 32 random characters'));
        $dbRoot = Env::get('DB_USER', '') === 'root' && Env::get('DB_PASS', '') === '';
        $add('db_user', 'Database account', $dbRoot ? ($local ? 'info' : 'fail') : 'ok', $dbRoot ? 'Using root without a password: fine on XAMPP, unsafe on a hosted server. Create a limited MySQL user.' : 'A dedicated database account is used');
        $uploads = realpath(BASE_PATH . '/storage/files') ?: BASE_PATH . '/storage/files';
        $add('uploads', 'Uploaded files location', str_starts_with($uploads, (string)realpath(dirname(BASE_PATH) . '/frontend')) ? 'fail' : 'ok', 'Files are stored outside the public web folder and served only after a permission check');
        $weak = 0;
        foreach (Database::all("SELECT password_hash FROM users WHERE role IN ('admin','moderator')") as $r) {
            foreach (['Admin12345', 'admin', 'password', 'Password1', 'ChangeMe123'] as $guess) {
                if (password_verify($guess, $r['password_hash'])) {
                    $weak++;
                    break;
                }
            }
        }
        $add('staff_passwords', 'Staff passwords', $weak ? 'fail' : 'ok', $weak ? "$weak staff account(s) still use a default or well-known password. Change it now (Settings → Security)." : 'No default password found');
        $add('admins', 'Administrators', (int)Database::val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'") >= 1 ? 'ok' : 'fail', (int)Database::val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'") . ' active administrator(s)');
        $add('verification', 'E-mail verification', filter_var(Env::get('REQUIRE_EMAIL_VERIFICATION', 'false'), FILTER_VALIDATE_BOOLEAN) ? 'ok' : 'info', 'When off, new accounts are verified automatically. Turn it on once e-mail sending works.');
        $add('registration', 'Open registration', SettingsService::bool('registration_open', true) ? 'info' : 'ok', SettingsService::bool('registration_open', true) ? 'Anyone can create an account (Admin → Settings to close it)' : 'Closed');
        // Can the private files be fetched over HTTP? (server asks itself, 3 s timeout)
        $scheme = $https ? 'https' : 'http';
        $path = (string)parse_url(Util::requestUri(), PHP_URL_PATH);
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . (($pos = strpos($path, '/api/v1/')) !== false ? substr($path, 0, $pos) : '');
        $exposed = [];
        $tested = 0;
        foreach (['/.env', '/config/database.php', '/storage/logs/app.log', '/database/schema.sql'] as $f) {
            $ch = curl_init($base . $f);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOBODY => false]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body !== false && $code > 0) {
                $tested++;
                if ($code === 200 && trim((string)$body) !== '' && stripos((string)$body, '<!DOCTYPE html') !== 0) {
                    $exposed[] = $f;
                }
            }
        }
        $add('private_files', 'Private files not reachable from the web', $exposed ? 'fail' : ($tested ? 'ok' : 'info'), $exposed ? 'Reachable over HTTP: ' . implode(', ', $exposed) . '. Fix the web server rules (.htaccess / web.config).' : ($tested ? "Checked $tested private paths: all blocked or missing" : 'Could not test from the server itself'));
        $rank = ['fail' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        $summary = ['fail' => 0, 'warn' => 0, 'info' => 0, 'ok' => 0];
        foreach ($checks as $c) {
            $summary[$c['status']]++;
        }
        Util::audit(Auth::id(), 'security_check_run', 'system', null, $summary);
        Response::ok(['checks' => $checks, 'summary' => $summary]);
    }
}
