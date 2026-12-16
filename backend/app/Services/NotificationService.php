<?php
declare(strict_types=1);

final class NotificationService
{
    public static function create(int $userId, string $type, string $title, string $body = '', array $data = []): void
    {
        Database::run(
            'INSERT INTO notifications (user_id, type, title, body, data) VALUES (?,?,?,?,?)',
            [$userId, $type, mb_substr($title, 0, 150), mb_substr($body, 0, 255), $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null]
        );
    }

    public static function unreadCount(int $userId): int
    {
        return (int)Database::val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }
}
