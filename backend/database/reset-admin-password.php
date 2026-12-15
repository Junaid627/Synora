<?php
declare(strict_types=1);

/**
 * Sets a new password for an administrator account and clears any login lock-out.
 *   php database/reset-admin-password.php --email=admin@example.com --pass=NewStrongPass123
 * If the database has no admin at all, the account with that email is promoted (or created). Otherwise add --make-admin or --create.
 * Run on your own computer only.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/core/Bootstrap.php';

$o = getopt('', ['email:', 'pass:']);
$email = strtolower(trim((string)($o['email'] ?? '')));
$pass = (string)($o['pass'] ?? '');
if ($email === '' || $pass === '') {
    exit("Usage: php database/reset-admin-password.php --email=admin@example.com --pass=NewPassword123\n");
}
if (strlen($pass) < 8 || !preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) {
    exit("The password needs at least 8 characters with a letter and a number.\n");
}
$cfg = require BASE_PATH . '/config/database.php';
try {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['name']), $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    exit('Cannot connect to the database: ' . $e->getMessage() . "\n");
}
$st = $pdo->prepare("SELECT id, username, role, status FROM users WHERE email = ?");
$st->execute([$email]);
$u = $st->fetch(PDO::FETCH_ASSOC);
$noAdmin = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() === 0;
$force = $noAdmin || isset($o['make-admin']) || isset($o['create']);
if (!$u) {
    if (!$force) {
        $admins = $pdo->query("SELECT email FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
        exit("No user with that email. Admin emails in this database: " . implode(', ', $admins) . "\nAdd --create to create a new admin with this email.\n");
    }
    $name = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($o['username'] ?? strtok($email, '@'))));
    $name = strlen($name) >= 3 ? substr($name, 0, 30) : 'admin';
    $try = $name; $n = 1;
    while ($pdo->query('SELECT COUNT(*) FROM users WHERE username = ' . $pdo->quote($try))->fetchColumn()) { $try = $name . (++$n); }
    $pdo->prepare("INSERT INTO users (username, email, password_hash, role, email_verified_at) VALUES (?,?,?,'admin',NOW())")->execute([$try, $email, password_hash($pass, PASSWORD_DEFAULT)]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_profiles (user_id, display_name) VALUES (?, ?)')->execute([$id, 'Administrator']);
    $pdo->prepare('INSERT INTO user_settings (user_id) VALUES (?)')->execute([$id]);
    try { $pdo->exec('DELETE FROM rate_limits'); } catch (Throwable $e) {}
    exit("Done. A new admin was created: $try ($email). Sign in with that email and the password you gave.\n");
}
if ($u['role'] !== 'admin') {
    if (!$force) {
        exit("That account is a '{$u['role']}', not an admin. Nothing was changed. Add --make-admin to promote it.\n");
    }
    $pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$u['id']]);
    echo "Account {$u['username']} was promoted to admin.\n";
}
$pdo->prepare("UPDATE users SET password_hash = ?, status = 'active' WHERE id = ?")->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
try { $pdo->exec('DELETE FROM user_sessions WHERE user_id = ' . (int)$u['id']); } catch (Throwable $e) {}
try { $pdo->exec('DELETE FROM rate_limits'); } catch (Throwable $e) {}
echo "Done. You can now sign in as {$u['username']} ({$email}) with the new password.\n";
