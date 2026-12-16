<?php
declare(strict_types=1);

/** 1:1 audio/video calls. Signaling is stored per participant (call_participants.signal_inbox) and polled; the SignalR relay replaces polling in the realtime phase. */
final class CallService
{
    private const RING_SECONDS = 45;
    private const PEER_TIMEOUT = 30;

    public static function iceServers(int $userId): array
    {
        $servers = [];
        $stun = array_filter(array_map('trim', explode(',', (string)Env::get('STUN_URLS', 'stun:stun.l.google.com:19302'))));
        if ($stun) {
            $servers[] = ['urls' => array_values($stun)];
        }
        $turn = array_filter(array_map('trim', explode(',', (string)Env::get('TURN_URLS', ''))));
        if ($turn) {
            $secret = Env::get('TURN_SECRET');
            if ($secret) {
                $username = (time() + 86400) . ':' . $userId;
                $servers[] = ['urls' => array_values($turn), 'username' => $username, 'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true))];
            } elseif (Env::get('TURN_USERNAME')) {
                $servers[] = ['urls' => array_values($turn), 'username' => Env::get('TURN_USERNAME'), 'credential' => Env::get('TURN_CREDENTIAL', '')];
            }
        }
        return $servers;
    }

    public static function start(int $me, int $convId, string $type): array
    {
        $conv = ChatService::requireMember($convId, $me);
        if ($conv['type'] !== 'direct') {
            throw new HttpException('Calls are available in direct chats', 400);
        }
        $peer = ChatService::peerId($convId, $me);
        if (!$peer || ContactService::isBlockedEitherWay($me, $peer) || !ContactService::areContacts($me, $peer)) {
            throw new HttpException('You cannot call this user', 403, 'blocked');
        }
        if ((UserService::settings($peer)['allow_calls_from'] ?? 'contacts') === 'nobody') {
            throw new HttpException('This person is not accepting calls right now', 403, 'calls_off');
        }
        self::cleanup();
        $busy = Database::val(
            "SELECT cp.user_id FROM call_participants cp JOIN calls c ON c.id = cp.call_id
             WHERE cp.user_id IN (?, ?) AND c.status IN ('ringing','active') AND cp.state IN ('invited','joined') LIMIT 1",
            [$me, $peer]
        );
        if ($busy) {
            throw new HttpException((int)$busy === $me ? 'You are already in a call' : 'This user is busy on another call', 409, 'busy');
        }
        $callId = Database::transaction(static function () use ($me, $peer, $convId, $type): int {
            $id = Database::insert('INSERT INTO calls (conversation_id, caller_id, type) VALUES (?,?,?)', [$convId, $me, $type]);
            foreach ([[$me, 'caller', 'joined'], [$peer, 'callee', 'invited']] as [$uid, $role, $state]) {
                $s = UserService::settings($uid);
                Database::run(
                    'INSERT INTO call_participants (call_id, user_id, role, state, joined_at, last_ping_at, ai_translation_mode, spoken_language, target_language) VALUES (?,?,?,?,?,?,?,?,?)',
                    [$id, $uid, $role, $state, $state === 'joined' ? Database::now() : null, $state === 'joined' ? Database::now() : null, $s['ai_translation_mode'], $s['spoken_language'], $s['target_language']]
                );
            }
            return $id;
        });
        return self::get($callId, $me);
    }

    private static function load(int $callId, int $me): array
    {
        $call = Database::one(
            'SELECT c.*, cp.role AS my_role, cp.state AS my_state FROM calls c JOIN call_participants cp ON cp.call_id = c.id AND cp.user_id = ? WHERE c.id = ?',
            [$me, $callId]
        );
        if (!$call) {
            throw new HttpException('Call not found', 404, 'not_found');
        }
        return $call;
    }

    public static function get(int $callId, int $me): array
    {
        $call = self::load($callId, $me);
        $parts = Database::all('SELECT user_id, role, state, ai_translation_mode, spoken_language, target_language FROM call_participants WHERE call_id = ?', [$callId]);
        $peerPart = current(array_filter($parts, static fn ($p) => (int)$p['user_id'] !== $me)) ?: null;
        $peer = $peerPart ? UserService::find((int)$peerPart['user_id']) : null;
        return [
            'id' => (int)$call['id'],
            'conversation_id' => (int)$call['conversation_id'],
            'type' => $call['type'],
            'status' => $call['status'],
            'role' => $call['my_role'],
            'direction' => $call['my_role'] === 'caller' ? 'outgoing' : 'incoming',
            'answered_at' => Util::iso($call['answered_at']),
            'created_at' => Util::iso($call['created_at']),
            'duration_seconds' => (int)$call['duration_seconds'],
            'peer' => $peer ? UserService::public($peer) : null,
            'participants' => array_map(static fn ($p) => [
                'user_id' => (int)$p['user_id'], 'role' => $p['role'], 'state' => $p['state'],
                'ai_translation_mode' => $p['ai_translation_mode'], 'spoken_language' => $p['spoken_language'], 'target_language' => $p['target_language'],
            ], $parts),
        ];
    }

    public static function answer(int $callId, int $me): array
    {
        self::cleanup();
        $call = self::load($callId, $me);
        if ($call['my_role'] !== 'callee') {
            throw new HttpException('Only the callee can answer', 403, 'forbidden');
        }
        $now = Database::now();
        $ok = Database::transaction(static function () use ($callId, $me, $now): bool {
            $n = Database::run("UPDATE calls SET status = 'active', answered_at = ? WHERE id = ? AND status = 'ringing'", [$now, $callId]);
            if ($n === 0) {
                return false;
            }
            Database::run("UPDATE call_participants SET state = 'joined', joined_at = ?, last_ping_at = ? WHERE call_id = ? AND user_id = ?", [$now, $now, $callId, $me]);
            Database::run('UPDATE call_participants SET last_ping_at = ? WHERE call_id = ?', [$now, $callId]);
            return true;
        });
        if (!$ok) {
            throw new HttpException('This call is no longer available', 409, 'call_gone');
        }
        return self::get($callId, $me);
    }

    public static function reject(int $callId, int $me): void
    {
        $call = self::load($callId, $me);
        if ($call['my_role'] !== 'callee' || $call['status'] !== 'ringing') {
            return;
        }
        self::finish($call, 'rejected');
    }

    public static function end(int $callId, int $me): array
    {
        $call = self::load($callId, $me);
        if ($call['status'] === 'ringing') {
            self::finish($call, $call['my_role'] === 'caller' ? 'missed' : 'rejected');
        } elseif ($call['status'] === 'active') {
            self::finish($call, 'ended');
        }
        return self::get($callId, $me);
    }

    private static function finish(array $call, string $status): void
    {
        $now = Database::now();
        $duration = 0;
        if ($status === 'ended' && $call['answered_at']) {
            $duration = max(0, time() - (int)strtotime($call['answered_at'] . ' UTC'));
        }
        $changed = Database::run(
            "UPDATE calls SET status = ?, ended_at = ?, duration_seconds = ? WHERE id = ? AND status IN ('ringing','active')",
            [$status, $now, $duration, $call['id']]
        );
        if ($changed === 0) {
            return;
        }
        Database::run("UPDATE call_participants SET state = IF(state = 'invited', 'rejected', 'left'), left_at = ?, signal_inbox = NULL WHERE call_id = ?", [$now, $call['id']]);
        Database::run(
            "INSERT INTO messages (conversation_id, sender_id, type, body) VALUES (?, ?, 'call', ?)",
            [$call['conversation_id'], $call['caller_id'], json_encode(['call_id' => (int)$call['id'], 'type' => $call['type'], 'status' => $status, 'duration' => $duration])]
        );
        Database::run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [$now, $call['conversation_id']]);
        if ($status === 'missed') {
            $callee = (int)Database::val("SELECT user_id FROM call_participants WHERE call_id = ? AND role = 'callee'", [$call['id']]);
            $caller = UserService::find((int)$call['caller_id']);
            NotificationService::create($callee, 'missed_call', 'Missed ' . $call['type'] . ' call', 'from ' . ($caller['display_name'] ?? 'someone'), ['call_id' => (int)$call['id'], 'conversation_id' => (int)$call['conversation_id']]);
        }
    }

    /** Expires unanswered calls and calls whose peer stopped responding. */
    public static function cleanup(): void
    {
        $ringCut = gmdate('Y-m-d H:i:s', time() - self::RING_SECONDS);
        foreach (Database::all("SELECT * FROM calls WHERE status = 'ringing' AND created_at < ?", [$ringCut]) as $c) {
            self::finish($c, 'missed');
        }
        $pingCut = gmdate('Y-m-d H:i:s', time() - self::PEER_TIMEOUT);
        $stale = Database::all(
            "SELECT DISTINCT c.* FROM calls c JOIN call_participants cp ON cp.call_id = c.id
             WHERE c.status = 'active' AND cp.state = 'joined' AND (cp.last_ping_at IS NULL OR cp.last_ping_at < ?)",
            [$pingCut]
        );
        foreach ($stale as $c) {
            self::finish($c, 'ended');
        }
    }

    public static function signal(int $callId, int $me, array $payload): void
    {
        $call = self::load($callId, $me);
        if (!in_array($call['status'], ['active', 'ringing'], true)) {
            throw new HttpException('Call has ended', 409, 'call_gone');
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 60000 || !isset($payload['description']) && !isset($payload['candidate'])) {
            throw new HttpException('Invalid signal', 422);
        }
        Database::transaction(static function () use ($callId, $me, $payload): void {
            $peer = (int)Database::val('SELECT user_id FROM call_participants WHERE call_id = ? AND user_id <> ?', [$callId, $me]);
            $inbox = json_decode((string)Database::val('SELECT signal_inbox FROM call_participants WHERE call_id = ? AND user_id = ? FOR UPDATE', [$callId, $peer]), true);
            $inbox = is_array($inbox) ? $inbox : [];
            $inbox[] = $payload;
            $inbox = array_slice($inbox, -300);
            Database::run('UPDATE call_participants SET signal_inbox = ? WHERE call_id = ? AND user_id = ?', [json_encode($inbox, JSON_UNESCAPED_UNICODE), $callId, $peer]);
        });
    }

    public static function poll(int $callId, int $me): array
    {
        $now = Database::now();
        self::load($callId, $me);
        Database::run('UPDATE call_participants SET last_ping_at = ? WHERE call_id = ? AND user_id = ?', [$now, $callId, $me]);
        self::cleanup();
        $signals = Database::transaction(static function () use ($callId, $me): array {
            $raw = Database::val('SELECT signal_inbox FROM call_participants WHERE call_id = ? AND user_id = ? FOR UPDATE', [$callId, $me]);
            if ($raw === null || $raw === '') {
                return [];
            }
            Database::run('UPDATE call_participants SET signal_inbox = NULL WHERE call_id = ? AND user_id = ?', [$callId, $me]);
            $d = json_decode($raw, true);
            return is_array($d) ? $d : [];
        });
        $call = self::get($callId, $me);
        return ['call' => $call, 'signals' => $signals];
    }

    public static function setTranslation(int $callId, int $me, array $in): array
    {
        self::load($callId, $me);
        $settings = UserService::updateSettings($me, array_intersect_key($in, array_flip(['ai_translation_mode', 'spoken_language', 'target_language'])));
        Database::run(
            'UPDATE call_participants SET ai_translation_mode = ?, spoken_language = ?, target_language = ? WHERE call_id = ? AND user_id = ?',
            [$settings['ai_translation_mode'], $settings['spoken_language'], $settings['target_language'], $callId, $me]
        );
        return $settings;
    }

    public static function incoming(int $me): ?array
    {
        $id = Database::val(
            "SELECT c.id FROM calls c JOIN call_participants cp ON cp.call_id = c.id AND cp.user_id = ? AND cp.role = 'callee' AND cp.state = 'invited'
             WHERE c.status = 'ringing' ORDER BY c.id DESC LIMIT 1",
            [$me]
        );
        return $id ? self::get((int)$id, $me) : null;
    }

    public static function activeCallId(int $me): ?int
    {
        $id = Database::val(
            "SELECT c.id FROM calls c JOIN call_participants cp ON cp.call_id = c.id AND cp.user_id = ? AND cp.state = 'joined'
             WHERE c.status IN ('ringing','active') ORDER BY c.id DESC LIMIT 1",
            [$me]
        );
        return $id ? (int)$id : null;
    }

    public static function history(int $me): array
    {
        $rows = Database::all(
            'SELECT c.id, c.conversation_id, c.type, c.status, c.created_at, c.duration_seconds, cp.role
             FROM calls c JOIN call_participants cp ON cp.call_id = c.id AND cp.user_id = ? ORDER BY c.id DESC LIMIT 100',
            [$me]
        );
        if (!$rows) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $peers = [];
        foreach (Database::all('SELECT call_id, user_id FROM call_participants WHERE user_id <> ? AND call_id IN (' . Database::in($ids) . ')', array_merge([$me], $ids)) as $p) {
            $peers[(int)$p['call_id']] = (int)$p['user_id'];
        }
        $users = UserService::findMany(array_values($peers));
        $out = [];
        foreach ($rows as $r) {
            $peerId = $peers[(int)$r['id']] ?? 0;
            $status = $r['status'];
            if ($status === 'missed') {
                $status = $r['role'] === 'callee' ? 'missed' : 'no_answer';
            } elseif ($status === 'rejected') {
                $status = $r['role'] === 'callee' ? 'declined' : 'declined_by_peer';
            }
            $out[] = [
                'id' => (int)$r['id'], 'conversation_id' => (int)$r['conversation_id'], 'type' => $r['type'],
                'direction' => $r['role'] === 'caller' ? 'outgoing' : 'incoming', 'status' => $status,
                'duration_seconds' => (int)$r['duration_seconds'], 'created_at' => Util::iso($r['created_at']),
                'peer' => isset($users[$peerId]) ? UserService::public($users[$peerId]) : null,
            ];
        }
        return $out;
    }
}
