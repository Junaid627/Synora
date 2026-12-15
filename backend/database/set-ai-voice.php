<?php
declare(strict_types=1);

/**
 * Turns the "Translated AI voice in calls" switch ON or OFF (the same switch as Admin > Settings).
 *   php database/set-ai-voice.php on        php database/set-ai-voice.php off
 */
if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/core/Bootstrap.php';
$v = strtolower($argv[1] ?? '');
if (!in_array($v, ['on', 'off'], true)) {
    exit("Usage: php database/set-ai-voice.php on|off\n");
}
$cfg = require BASE_PATH . '/config/database.php';
try {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['name']), $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ai.voice_enabled', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$v === 'on' ? '1' : '0']);
} catch (Throwable $e) {
    exit('Failed: ' . $e->getMessage() . "\n");
}
echo "Translated AI voice in calls is now " . strtoupper($v) . ".\nRefresh the browser (Ctrl+F5) and reopen the call menu.\n";
