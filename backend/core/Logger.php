<?php
declare(strict_types=1);

final class Logger
{
    public static function info(string $message): void
    {
        self::write('INFO', $message);
    }

    public static function error(Throwable|string $e): void
    {
        $text = $e instanceof Throwable
            ? get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()
            : $e;
        self::write('ERROR', $text);
    }

    private static function write(string $level, string $message): void
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', gmdate('c') . " [$level] $message\n", FILE_APPEND | LOCK_EX);
    }
}
