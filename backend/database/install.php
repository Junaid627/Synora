<?php
declare(strict_types=1);

/**
 * Creates the single database (synora), imports the schema and seed data, and creates the first admin.
 *
 *   php database/install.php --admin-email=you@example.com --admin-user=admin --admin-pass=StrongPass123
 *   php database/install.php --fresh ...   (DROPS all tables first - local development only)
 */
if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/core/Bootstrap.php';

$o = getopt('', ['admin-email:', 'admin-user:', 'admin-pass:', 'admin-name::', 'fresh']);
$cfg = require BASE_PATH . '/config/database.php';
$fresh = isset($o['fresh']);

try {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $cfg['host'], $cfg['port']), $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    exit('Cannot connect to MySQL: ' . $e->getMessage() . "\nCheck DB_HOST / DB_USER / DB_PASS in .env\n");
}
$name = str_replace('`', '', $cfg['name']);
try {
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) {
    echo "Note: could not create the database ({$e->getMessage()}). Assuming it already exists (hosting panels create it for you).\n";
}
$pdo->exec("USE `$name`");

$exists = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
if ($exists && $fresh) {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $pdo->exec('DROP TABLE `' . str_replace('`', '', $t) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $exists = false;
    echo "Dropped existing tables.\n";
}

$run = static function (PDO $pdo, string $file): int {
    $sql = (string)file_get_contents($file);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $n = 0;
    foreach (preg_split('/;\s*[\r\n]+/', $sql) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt !== '') {
            $pdo->exec($stmt);
            $n++;
        }
    }
    return $n;
};

if ($exists) {
    echo "Tables already exist - schema import skipped (use --fresh to rebuild).\n";
} else {
    echo 'Schema imported: ' . $run($pdo, __DIR__ . '/schema.sql') . " statements.\n";
    echo 'Seed data imported: ' . $run($pdo, __DIR__ . '/seeds/seed.sql') . " statements.\n";
}
$tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
echo "Database '$name' now has $tables tables.\n";

if (isset($o['admin-email'], $o['admin-user'], $o['admin-pass'])) {
    $email = strtolower($o['admin-email']);
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? OR username = ?');
    $stmt->execute([$email, $o['admin-user']]);
    if ($stmt->fetchColumn()) {
        echo "Admin already exists - skipped.\n";
    } else {
        $pdo->prepare("INSERT INTO users (username, email, password_hash, role, email_verified_at) VALUES (?,?,?,'admin',NOW())")
            ->execute([$o['admin-user'], $email, password_hash($o['admin-pass'], PASSWORD_DEFAULT)]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_profiles (user_id, display_name) VALUES (?, ?)')->execute([$id, $o['admin-name'] ?? 'Administrator']);
        $pdo->prepare('INSERT INTO user_settings (user_id) VALUES (?)')->execute([$id]);
        echo "Admin account created: {$o['admin-user']} ({$email}).\n";
    }
}
echo "Done.\n";
