<?php
declare(strict_types=1);

final class NotificationController
{
    public static function index(array $p): void
    {
        $me = Auth::id();
        $rows = Database::all('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$me]);
        Response::ok([
            'unread' => NotificationService::unreadCount($me),
            'notifications' => array_map(static fn ($r) => [
                'id' => (int)$r['id'], 'type' => $r['type'], 'title' => $r['title'], 'body' => $r['body'],
                'data' => $r['data'] ? json_decode($r['data'], true) : null, 'read' => $r['read_at'] !== null, 'created_at' => Util::iso($r['created_at']),
            ], $rows),
        ]);
    }

    public static function read(array $p): void
    {
        $me = Auth::id();
        $ids = Response::body()['ids'] ?? null;
        if (is_array($ids) && $ids) {
            $ids = array_map('intval', $ids);
            Database::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND id IN (' . Database::in($ids) . ')', array_merge([Database::now(), $me], $ids));
        } else {
            Database::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [Database::now(), $me]);
        }
        Response::ok(['unread' => NotificationService::unreadCount($me)]);
    }
}
