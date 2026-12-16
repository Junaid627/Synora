<?php
declare(strict_types=1);

final class ChatService
{
    private const MSG_SELECT = 'SELECT m.*, u.username, p.display_name, p.avatar_file_id AS sender_avatar
        FROM messages m JOIN users u ON u.id = m.sender_id JOIN user_profiles p ON p.user_id = u.id';

    // ---------- access ----------

    public static function requireMember(int $convId, int $me): array
    {
        $row = Database::one(
            'SELECT c.*, cm.role AS member_role, cm.last_read_message_id FROM conversations c
             JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? AND cm.left_at IS NULL
             WHERE c.id = ?',
            [$me, $convId]
        );
        if (!$row) {
            throw new HttpException('Conversation not found', 404, 'not_found');
        }
        return $row;
    }

    public static function peerId(int $convId, int $me): ?int
    {
        $v = Database::val('SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id <> ? AND left_at IS NULL LIMIT 1', [$convId, $me]);
        return $v === null ? null : (int)$v;
    }

    public static function maxMessageId(int $convId): int
    {
        return (int)Database::val('SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ?', [$convId]);
    }

    // ---------- conversations ----------

    public static function directConversation(int $me, int $other): int
    {
        if ($me === $other) {
            throw new HttpException('You cannot chat with yourself', 400);
        }
        if (ContactService::isBlockedEitherWay($me, $other)) {
            throw new HttpException('You cannot message this user', 403, 'blocked');
        }
        if (!ContactService::areContacts($me, $other)) {
            throw new HttpException('Add this user as a contact first', 403, 'not_contact');
        }
        $key = min($me, $other) . '-' . max($me, $other);
        $existing = Database::val('SELECT id FROM conversations WHERE direct_key = ?', [$key]);
        if ($existing) {
            return (int)$existing;
        }
        return Database::transaction(static function () use ($me, $other, $key): int {
            Database::run('INSERT IGNORE INTO conversations (type, created_by, direct_key) VALUES (?,?,?)', ['direct', $me, $key]);
            $id = (int)Database::val('SELECT id FROM conversations WHERE direct_key = ?', [$key]);
            Database::run('INSERT IGNORE INTO conversation_members (conversation_id, user_id) VALUES (?,?),(?,?)', [$id, $me, $id, $other]);
            return $id;
        });
    }

    public static function createGroup(int $me, string $title, array $memberIds): int
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        $memberIds = array_values(array_filter($memberIds, static fn ($id) => $id !== $me));
        if (!$memberIds) {
            throw new HttpException('Choose at least one contact', 422, 'validation', ['member_ids' => 'Choose at least one contact']);
        }
        if (count($memberIds) > 49) {
            throw new HttpException('A group can have up to 50 members', 422);
        }
        foreach ($memberIds as $id) {
            if (!ContactService::areContacts($me, $id)) {
                throw new HttpException('Only your contacts can be added', 403, 'not_contact');
            }
        }
        return Database::transaction(static function () use ($me, $title, $memberIds): int {
            $id = Database::insert("INSERT INTO conversations (type, title, created_by) VALUES ('group', ?, ?)", [$title, $me]);
            Database::run("INSERT INTO conversation_members (conversation_id, user_id, role) VALUES (?, ?, 'admin')", [$id, $me]);
            foreach ($memberIds as $uid) {
                Database::run('INSERT INTO conversation_members (conversation_id, user_id) VALUES (?, ?)', [$id, $uid]);
            }
            self::systemMessage($id, $me, 'created the group');
            return $id;
        });
    }

    public static function addMembers(int $convId, int $me, array $ids): void
    {
        $conv = self::requireMember($convId, $me);
        if ($conv['type'] !== 'group' || $conv['member_role'] !== 'admin') {
            throw new HttpException('Only group admins can add members', 403, 'forbidden');
        }
        $count = (int)Database::val('SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL', [$convId]);
        $users = UserService::findMany(array_map('intval', $ids));
        foreach ($users as $u) {
            $uid = (int)$u['id'];
            if (!ContactService::areContacts($me, $uid) || $count >= 50) {
                continue;
            }
            $max = self::maxMessageId($convId);
            $added = Database::run(
                'INSERT INTO conversation_members (conversation_id, user_id, last_read_message_id) VALUES (?,?,?)
                 ON DUPLICATE KEY UPDATE left_at = NULL, last_read_message_id = IF(left_at IS NULL, last_read_message_id, VALUES(last_read_message_id))',
                [$convId, $uid, $max]
            );
            if ($added > 0) {
                $count++;
                self::systemMessage($convId, $me, 'added ' . $u['display_name']);
                NotificationService::create($uid, 'group_added', 'Added to a group', (string)$conv['title'], ['conversation_id' => $convId]);
            }
        }
    }

    public static function leave(int $convId, int $me): void
    {
        $conv = self::requireMember($convId, $me);
        if ($conv['type'] !== 'group') {
            throw new HttpException('Only groups can be left', 400);
        }
        Database::run('UPDATE conversation_members SET left_at = ? WHERE conversation_id = ? AND user_id = ?', [Database::now(), $convId, $me]);
        self::systemMessage($convId, $me, 'left the group');
    }

    public static function systemMessage(int $convId, int $actor, string $text): void
    {
        Database::run("INSERT INTO messages (conversation_id, sender_id, type, body) VALUES (?, ?, 'system', ?)", [$convId, $actor, $text]);
        Database::run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [Database::now(), $convId]);
    }

    public static function listConversations(int $me): array
    {
        $rows = Database::all(
            "SELECT c.id, c.type, c.title, c.created_at, c.last_message_at, cm.last_read_message_id,
                (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id AND m.id > cm.last_read_message_id
                    AND m.sender_id <> ? AND m.deleted_at IS NULL AND m.type IN ('text','file','voice')) AS unread,
                (SELECT MAX(id) FROM messages WHERE conversation_id = c.id) AS last_id
             FROM conversations c
             JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? AND cm.left_at IS NULL
             WHERE c.type IN ('direct','group')
             ORDER BY COALESCE(c.last_message_at, c.created_at) DESC, c.id DESC",
            [$me, $me]
        );
        if (!$rows) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $members = Database::all(
            'SELECT cm.conversation_id, cm.user_id FROM conversation_members cm WHERE cm.left_at IS NULL AND cm.conversation_id IN (' . Database::in($ids) . ')',
            $ids
        );
        $byConv = [];
        $userIds = [];
        foreach ($members as $m) {
            $byConv[(int)$m['conversation_id']][] = (int)$m['user_id'];
            $userIds[(int)$m['user_id']] = true;
        }
        $users = UserService::findMany(array_keys($userIds));
        $lastIds = array_values(array_filter(array_column($rows, 'last_id')));
        $last = [];
        if ($lastIds) {
            foreach (Database::all(self::MSG_SELECT . ' WHERE m.id IN (' . Database::in($lastIds) . ')', $lastIds) as $m) {
                $last[(int)$m['id']] = $m;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $cid = (int)$r['id'];
            $memberIds = $byConv[$cid] ?? [];
            $item = [
                'id' => $cid,
                'type' => $r['type'],
                'title' => $r['title'],
                'unread' => (int)$r['unread'],
                'last_message_at' => Util::iso($r['last_message_at'] ?? $r['created_at']),
                'member_count' => count($memberIds),
            ];
            if ($r['type'] === 'direct') {
                $peerId = current(array_diff($memberIds, [$me])) ?: null;
                $peer = $peerId && isset($users[$peerId]) ? UserService::public($users[$peerId]) : null;
                $item['peer'] = $peer;
                $item['title'] = $peer['display_name'] ?? 'Unknown';
            }
            $lm = $last[(int)($r['last_id'] ?? 0)] ?? null;
            $item['last_message'] = $lm ? [
                'id' => (int)$lm['id'],
                'type' => $lm['type'],
                'mine' => (int)$lm['sender_id'] === $me,
                'sender_name' => $lm['display_name'],
                'body' => $lm['deleted_at'] ? null : mb_substr((string)$lm['body'], 0, 90),
                'deleted' => $lm['deleted_at'] !== null,
            ] : null;
            $out[] = $item;
        }
        return $out;
    }

    public static function details(int $convId, int $me): array
    {
        $conv = self::requireMember($convId, $me);
        $members = Database::all(
            'SELECT user_id, role FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL',
            [$convId]
        );
        $users = UserService::findMany(array_column($members, 'user_id'));
        $list = [];
        foreach ($members as $m) {
            if (isset($users[$m['user_id']])) {
                $list[] = UserService::public($users[$m['user_id']]) + ['role' => $m['role']];
            }
        }
        $out = ['id' => (int)$conv['id'], 'type' => $conv['type'], 'title' => $conv['title'], 'members' => $list, 'my_role' => $conv['member_role']];
        if ($conv['type'] === 'direct') {
            $peer = current(array_filter($list, static fn ($m) => $m['id'] !== $me)) ?: null;
            $out['peer'] = $peer;
            $out['title'] = $peer['display_name'] ?? 'Unknown';
            if ($peer) {
                $out['relation'] = ContactService::relation($me, $peer['id'])['status'];
            }
        }
        return $out;
    }

    // ---------- messages ----------

    public static function send(int $convId, int $me, array $in): array
    {
        $conv = self::requireMember($convId, $me);
        if ($conv['type'] === 'ai') {
            throw new HttpException('Use the AI assistant for this chat', 400);
        }
        if ($conv['type'] === 'direct') {
            $peer = self::peerId($convId, $me);
            if (!$peer || ContactService::isBlockedEitherWay($me, $peer)) {
                throw new HttpException('You cannot message this user', 403, 'blocked');
            }
        }
        $fileId = isset($in['file_id']) ? (int)$in['file_id'] : null;
        $type = $fileId ? (($in['type'] ?? '') === 'voice' ? 'voice' : 'file') : 'text';
        $body = Validator::str($in, 'body', $type === 'text' ? 1 : 0, 5000, $type === 'text');
        if ($fileId) {
            $ok = Database::val(
                "SELECT 1 FROM files f WHERE f.id = ? AND f.owner_id = ? AND f.purpose IN ('attachment','voice')
                 AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.file_id = f.id)",
                [$fileId, $me]
            );
            if (!$ok) {
                throw new HttpException('Invalid attachment', 422, 'validation', ['file_id' => 'Invalid attachment']);
            }
        }
        $replyTo = null;
        if (!empty($in['reply_to_message_id'])) {
            $replyTo = (int)$in['reply_to_message_id'];
            if (!Database::val('SELECT 1 FROM messages WHERE id = ? AND conversation_id = ?', [$replyTo, $convId])) {
                throw new HttpException('Reply target not found', 422);
            }
        }
        $id = Database::transaction(static function () use ($convId, $me, $type, $body, $fileId, $replyTo): int {
            $id = Database::insert(
                'INSERT INTO messages (conversation_id, sender_id, type, body, file_id, reply_to_message_id) VALUES (?,?,?,?,?,?)',
                [$convId, $me, $type, $body === '' ? null : $body, $fileId, $replyTo]
            );
            Database::run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [Database::now(), $convId]);
            Database::run('UPDATE conversation_members SET last_read_message_id = ?, typing_at = NULL WHERE conversation_id = ? AND user_id = ?', [$id, $convId, $me]);
            return $id;
        });
        return self::one($id, $me);
    }

    /** Stores a user's message inside an AI conversation (the assistant reply is stored by AiController). */
    public static function send2(array $conv, int $me, string $text): array
    {
        $id = Database::insert("INSERT INTO messages (conversation_id, sender_id, type, body) VALUES (?, ?, 'text', ?)", [$conv['id'], $me, $text]);
        Database::run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [Database::now(), $conv['id']]);
        Database::run('UPDATE conversation_members SET last_read_message_id = ? WHERE conversation_id = ? AND user_id = ?', [$id, $conv['id'], $me]);
        return self::one($id, $me);
    }

    public static function one(int $messageId, int $me): array
    {
        $row = Database::one(self::MSG_SELECT . ' WHERE m.id = ?', [$messageId]);
        return self::format([$row], $me)[0];
    }

    /** Returns formatted messages. Own messages get a delivery status. */
    public static function format(array $rows, int $me): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int)$r['id'], $rows);
        $fileIds = array_values(array_filter(array_map(static fn ($r) => $r['file_id'] ? (int)$r['file_id'] : null, $rows)));
        $replyIds = array_values(array_filter(array_map(static fn ($r) => $r['reply_to_message_id'] ? (int)$r['reply_to_message_id'] : null, $rows)));

        $files = [];
        if ($fileIds) {
            foreach (Database::all('SELECT id, original_name, mime, size_bytes FROM files WHERE id IN (' . Database::in($fileIds) . ')', $fileIds) as $f) {
                $files[(int)$f['id']] = ['id' => (int)$f['id'], 'name' => $f['original_name'], 'mime' => $f['mime'], 'size' => (int)$f['size_bytes'], 'url' => 'api/v1/files/' . $f['id']];
            }
        }
        $replies = [];
        if ($replyIds) {
            foreach (Database::all(
                'SELECT m.id, m.type, m.body, m.deleted_at, p.display_name FROM messages m JOIN user_profiles p ON p.user_id = m.sender_id WHERE m.id IN (' . Database::in($replyIds) . ')',
                $replyIds
            ) as $r) {
                $replies[(int)$r['id']] = ['id' => (int)$r['id'], 'type' => $r['type'], 'sender_name' => $r['display_name'], 'body' => $r['deleted_at'] ? null : mb_substr((string)$r['body'], 0, 100)];
            }
        }
        $reactions = [];
        foreach (Database::all(
            'SELECT message_id, emoji, COUNT(*) AS c, SUM(user_id = ?) AS mine FROM message_reactions WHERE message_id IN (' . Database::in($ids) . ') GROUP BY message_id, emoji',
            array_merge([$me], $ids)
        ) as $r) {
            $reactions[(int)$r['message_id']][] = ['emoji' => $r['emoji'], 'count' => (int)$r['c'], 'mine' => (int)$r['mine'] > 0];
        }
        $convIds = array_unique(array_map(static fn ($r) => (int)$r['conversation_id'], $rows));
        $others = [];
        foreach ($convIds as $cid) {
            $others[$cid] = max(0, (int)Database::val('SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL', [$cid]) - 1);
        }
        $statuses = self::statuses(
            array_values(array_filter($rows, static fn ($r) => (int)$r['sender_id'] === $me && in_array($r['type'], ['text', 'file', 'voice'], true))),
            $others
        );

        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $deleted = $r['deleted_at'] !== null;
            $out[] = [
                'id' => $id,
                'conversation_id' => (int)$r['conversation_id'],
                'type' => $r['type'],
                'mine' => (int)$r['sender_id'] === $me,
                'sender' => ['id' => (int)$r['sender_id'], 'display_name' => $r['display_name'], 'avatar_url' => Util::fileUrl($r['sender_avatar'] ? (int)$r['sender_avatar'] : null)],
                'body' => $deleted ? null : $r['body'],
                'deleted' => $deleted,
                'file' => !$deleted && $r['file_id'] ? ($files[(int)$r['file_id']] ?? null) : null,
                'reply_to' => $r['reply_to_message_id'] ? ($replies[(int)$r['reply_to_message_id']] ?? null) : null,
                'reactions' => $deleted ? [] : ($reactions[$id] ?? []),
                'edited_at' => Util::iso($r['edited_at']),
                'created_at' => Util::iso($r['created_at']),
                'status' => $statuses[$id] ?? null,
            ];
        }
        return $out;
    }

    /** @return array<int,string> message id => sent|delivered|read */
    public static function statuses(array $ownRows, array $othersByConv): array
    {
        if (!$ownRows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int)$r['id'], $ownRows);
        $counts = [];
        foreach (Database::all(
            'SELECT message_id, COUNT(delivered_at) AS d, COUNT(read_at) AS r FROM message_receipts WHERE message_id IN (' . Database::in($ids) . ') GROUP BY message_id',
            $ids
        ) as $c) {
            $counts[(int)$c['message_id']] = [(int)$c['d'], (int)$c['r']];
        }
        $out = [];
        foreach ($ownRows as $r) {
            $id = (int)$r['id'];
            $need = max(1, $othersByConv[(int)$r['conversation_id']] ?? 1);
            [$d, $rd] = $counts[$id] ?? [0, 0];
            $out[$id] = $rd >= $need ? 'read' : ($d >= $need || $rd > 0 ? 'delivered' : 'sent');
        }
        return $out;
    }

    public static function fetch(int $convId, int $me, array $q): array
    {
        $conv = self::requireMember($convId, $me);
        $serverTime = Util::iso(Database::now());
        $limit = max(1, min(100, (int)($q['limit'] ?? 40)));
        $after = (int)($q['after'] ?? 0);
        $before = (int)($q['before'] ?? 0);
        if ($after > 0) {
            $rows = Database::all(self::MSG_SELECT . " WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id ASC LIMIT 100", [$convId, $after]);
        } elseif ($before > 0) {
            $rows = array_reverse(Database::all(self::MSG_SELECT . " WHERE m.conversation_id = ? AND m.id < ? ORDER BY m.id DESC LIMIT $limit", [$convId, $before]));
        } else {
            $rows = array_reverse(Database::all(self::MSG_SELECT . " WHERE m.conversation_id = ? ORDER BY m.id DESC LIMIT $limit", [$convId]));
        }
        $result = ['messages' => self::format($rows, $me), 'server_time' => $serverTime, 'has_more' => !$after && count($rows) === $limit];

        if ($after > 0) {
            $since = !empty($q['since']) ? gmdate('Y-m-d H:i:s', (int)strtotime((string)$q['since'])) : null;
            if ($since) {
                $changed = Database::all(self::MSG_SELECT . ' WHERE m.conversation_id = ? AND m.id <= ? AND m.updated_at >= ? ORDER BY m.id DESC LIMIT 50', [$convId, $after, $since]);
                $result['changed'] = self::format($changed, $me);
            }
            $own = Database::all(
                "SELECT id, conversation_id, sender_id, type FROM messages WHERE conversation_id = ? AND sender_id = ? AND type IN ('text','file','voice') AND deleted_at IS NULL ORDER BY id DESC LIMIT 30",
                [$convId, $me]
            );
            $result['statuses'] = (object)self::statuses($own, [$convId => max(0, (int)Database::val('SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND left_at IS NULL', [$convId]) - 1)]);
        }
        $typing = Database::all(
            'SELECT p.display_name FROM conversation_members cm JOIN user_profiles p ON p.user_id = cm.user_id
             WHERE cm.conversation_id = ? AND cm.user_id <> ? AND cm.typing_at IS NOT NULL AND cm.typing_at > ?',
            [$convId, $me, gmdate('Y-m-d H:i:s', time() - 5)]
        );
        $result['typing'] = array_column($typing, 'display_name');
        // Messages delivered to me by this fetch
        if ($conv['type'] !== 'ai') {
            self::markDelivered($me);
        }
        return $result;
    }

    public static function markDelivered(int $me): void
    {
        Database::run(
            "INSERT IGNORE INTO message_receipts (message_id, user_id, delivered_at)
             SELECT m.id, ?, ? FROM messages m
             JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ? AND cm.left_at IS NULL
             JOIN conversations c ON c.id = m.conversation_id AND c.type <> 'ai'
             WHERE m.sender_id <> ? AND m.id > cm.last_read_message_id AND m.type IN ('text','file','voice') AND m.deleted_at IS NULL",
            [$me, Database::now(), $me, $me]
        );
    }

    public static function markRead(int $convId, int $me, int $upTo): void
    {
        $conv = self::requireMember($convId, $me);
        $upTo = min($upTo, self::maxMessageId($convId));
        $prev = (int)$conv['last_read_message_id'];
        if ($upTo <= $prev) {
            return;
        }
        Database::run('UPDATE conversation_members SET last_read_message_id = ? WHERE conversation_id = ? AND user_id = ?', [$upTo, $convId, $me]);
        $now = Database::now();
        $share = (int)Database::val('SELECT show_read_receipts FROM user_settings WHERE user_id = ?', [$me]) === 1;
        Database::run(
            "INSERT INTO message_receipts (message_id, user_id, delivered_at, read_at)
             SELECT m.id, ?, ?, ? FROM messages m
             WHERE m.conversation_id = ? AND m.sender_id <> ? AND m.id > ? AND m.id <= ? AND m.type IN ('text','file','voice')
             ON DUPLICATE KEY UPDATE delivered_at = COALESCE(delivered_at, VALUES(delivered_at)), read_at = COALESCE(read_at, VALUES(read_at))",
            [$me, $now, $share ? $now : null, $convId, $me, $prev, $upTo]
        );
    }

    public static function typing(int $convId, int $me): void
    {
        self::requireMember($convId, $me);
        Database::run('UPDATE conversation_members SET typing_at = ? WHERE conversation_id = ? AND user_id = ?', [Database::now(), $convId, $me]);
    }

    public static function edit(int $messageId, int $me, string $body): array
    {
        $m = Database::one('SELECT * FROM messages WHERE id = ?', [$messageId]);
        if (!$m || (int)$m['sender_id'] !== $me || $m['deleted_at'] !== null || $m['type'] !== 'text') {
            throw new HttpException('Message cannot be edited', 403, 'forbidden');
        }
        self::requireMember((int)$m['conversation_id'], $me);
        Database::run('UPDATE messages SET body = ?, edited_at = ? WHERE id = ?', [$body, Database::now(), $messageId]);
        return self::one($messageId, $me);
    }

    public static function delete(int $messageId, int $me): void
    {
        $m = Database::one('SELECT * FROM messages WHERE id = ?', [$messageId]);
        if (!$m || (int)$m['sender_id'] !== $me || $m['type'] === 'system') {
            throw new HttpException('Message cannot be deleted', 403, 'forbidden');
        }
        self::requireMember((int)$m['conversation_id'], $me);
        Database::run('UPDATE messages SET deleted_at = ?, body = NULL, file_id = NULL WHERE id = ?', [Database::now(), $messageId]);
    }

    public static function toggleReaction(int $messageId, int $me, string $emoji): void
    {
        $m = Database::one('SELECT conversation_id, deleted_at FROM messages WHERE id = ?', [$messageId]);
        if (!$m || $m['deleted_at'] !== null) {
            throw new HttpException('Message not found', 404);
        }
        self::requireMember((int)$m['conversation_id'], $me);
        if (mb_strlen($emoji) < 1 || mb_strlen($emoji) > 8) {
            throw Validator::fail('emoji', 'Invalid emoji');
        }
        $removed = Database::run('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ? AND emoji = ?', [$messageId, $me, $emoji]);
        if ($removed === 0) {
            Database::run('INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (?,?,?)', [$messageId, $me, $emoji]);
        }
        Database::run('UPDATE messages SET updated_at = ? WHERE id = ?', [Database::now(), $messageId]);
    }

    public static function search(int $me, string $q, ?int $convId): array
    {
        $params = [$me, '%' . Util::likeEscape($q) . '%'];
        $sql = self::MSG_SELECT . " JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ? AND cm.left_at IS NULL
            WHERE m.deleted_at IS NULL AND m.type IN ('text','file','voice') AND m.body LIKE ?";
        if ($convId) {
            $sql .= ' AND m.conversation_id = ?';
            $params[] = $convId;
        }
        $rows = Database::all($sql . ' ORDER BY m.id DESC LIMIT 30', $params);
        return self::format($rows, $me);
    }
}
