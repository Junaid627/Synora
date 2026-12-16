<?php
declare(strict_types=1);

/** One lightweight call that the browser makes every few seconds to stay up to date. */
final class SyncController
{
    public static function index(array $p): void
    {
        $me = Auth::id();
        CallService::cleanup();
        ChatService::markDelivered($me);
        $unread = (int)Database::val(
            "SELECT COUNT(*) FROM messages m
             JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ? AND cm.left_at IS NULL
             JOIN conversations c ON c.id = m.conversation_id AND c.type <> 'ai'
             WHERE m.id > cm.last_read_message_id AND m.sender_id <> ? AND m.deleted_at IS NULL AND m.type IN ('text','file','voice')",
            [$me, $me]
        );
        $sig = Database::one(
            'SELECT COALESCE(MAX(m.id), 0) AS max_id, COUNT(DISTINCT cm.conversation_id) AS convs
             FROM conversation_members cm LEFT JOIN messages m ON m.conversation_id = cm.conversation_id WHERE cm.user_id = ? AND cm.left_at IS NULL',
            [$me]
        );
        $incoming = CallService::incoming($me);
        Response::ok([
            'server_time' => Util::iso(Database::now()),
            'unread_messages' => $unread,
            'conversations_signature' => $sig['max_id'] . ':' . $sig['convs'] . ':' . $unread,
            'notifications_unread' => NotificationService::unreadCount($me),
            'pending_requests' => (int)Database::val("SELECT COUNT(*) FROM contacts WHERE addressee_id = ? AND status = 'pending'", [$me]),
            'incoming_call' => $incoming,
            'active_call_id' => CallService::activeCallId($me),
        ]);
    }
}
