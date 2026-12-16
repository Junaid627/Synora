<?php
declare(strict_types=1);

final class ContactController
{
    public static function index(array $p): void
    {
        $me = Auth::id();
        $rows = Database::all('SELECT * FROM contacts WHERE requester_id = ? OR addressee_id = ? ORDER BY updated_at DESC', [$me, $me]);
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int)$r['requester_id'] === $me ? (int)$r['addressee_id'] : (int)$r['requester_id'];
        }
        $users = UserService::findMany($ids);
        $out = ['contacts' => [], 'incoming' => [], 'outgoing' => [], 'blocked' => []];
        foreach ($rows as $r) {
            $mine = (int)$r['requester_id'] === $me;
            $uid = $mine ? (int)$r['addressee_id'] : (int)$r['requester_id'];
            if (!isset($users[$uid])) {
                continue;
            }
            $item = ['contact_id' => (int)$r['id'], 'since' => Util::iso($r['updated_at']), 'user' => UserService::public($users[$uid])];
            if ($r['status'] === 'accepted') {
                $out['contacts'][] = $item;
            } elseif ($r['status'] === 'pending') {
                $out[$mine ? 'outgoing' : 'incoming'][] = $item;
            } elseif ($mine) {
                $out['blocked'][] = $item;
            }
        }
        usort($out['contacts'], static fn ($a, $b) => strcasecmp($a['user']['display_name'], $b['user']['display_name']));
        Response::ok($out);
    }

    public static function request(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('contact_request', (string)$me, 30, 3600);
        $target = (int)(Response::body()['user_id'] ?? 0);
        $u = UserService::find($target);
        if ($target === $me || !$u || $u['status'] !== 'active' || !in_array($u['role'], ['user', 'moderator'], true)) {
            throw new HttpException('User not found', 404, 'not_found');
        }
        $rel = ContactService::relation($me, $target);
        switch ($rel['status']) {
            case 'accepted':
                throw new HttpException('Already in your contacts', 409);
            case 'pending_out':
                throw new HttpException('Request already sent', 409);
            case 'blocked_by_me':
                throw new HttpException('Unblock this user first', 409);
            case 'blocked_me':
                throw new HttpException('User not found', 404, 'not_found');
            case 'pending_in':
                self::accept(['id' => (string)$rel['id']]);
                return;
        }
        $id = Database::insert("INSERT INTO contacts (requester_id, addressee_id, status) VALUES (?,?,'pending')", [$me, $target]);
        $meRow = UserService::find($me);
        NotificationService::create($target, 'contact_request', 'New contact request', $meRow['display_name'] . ' wants to connect', ['contact_id' => $id, 'user_id' => $me]);
        Response::ok(['contact_id' => $id], 201);
    }

    public static function accept(array $p): void
    {
        $me = Auth::id();
        $row = Database::one("SELECT * FROM contacts WHERE id = ? AND addressee_id = ? AND status = 'pending'", [(int)$p['id'], $me]);
        if (!$row) {
            throw new HttpException('Request not found', 404, 'not_found');
        }
        Database::run("UPDATE contacts SET status = 'accepted' WHERE id = ?", [$row['id']]);
        $meRow = UserService::find($me);
        NotificationService::create((int)$row['requester_id'], 'contact_accepted', 'Request accepted', $meRow['display_name'] . ' is now your contact', ['user_id' => $me]);
        Response::ok(['accepted' => true]);
    }

    public static function reject(array $p): void
    {
        $n = Database::run("DELETE FROM contacts WHERE id = ? AND addressee_id = ? AND status = 'pending'", [(int)$p['id'], Auth::id()]);
        if ($n === 0) {
            throw new HttpException('Request not found', 404, 'not_found');
        }
        Response::ok();
    }

    /** Cancels an outgoing request or removes an accepted contact. */
    public static function remove(array $p): void
    {
        $me = Auth::id();
        $n = Database::run(
            "DELETE FROM contacts WHERE id = ? AND status IN ('pending','accepted') AND (requester_id = ? OR addressee_id = ?)",
            [(int)$p['id'], $me, $me]
        );
        if ($n === 0) {
            throw new HttpException('Contact not found', 404, 'not_found');
        }
        Response::ok();
    }

    public static function block(array $p): void
    {
        $me = Auth::id();
        $target = (int)(Response::body()['user_id'] ?? 0);
        $u = UserService::find($target);
        if ($target === $me || !$u || !in_array($u['role'], ['user', 'moderator'], true)) {
            throw new HttpException('User not found', 404, 'not_found');
        }
        Database::transaction(static function () use ($me, $target): void {
            Database::run('DELETE FROM contacts WHERE (requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?)', [$me, $target, $target, $me]);
            Database::run("INSERT INTO contacts (requester_id, addressee_id, status) VALUES (?,?,'blocked')", [$me, $target]);
        });
        Response::ok();
    }

    public static function unblock(array $p): void
    {
        $n = Database::run("DELETE FROM contacts WHERE requester_id = ? AND addressee_id = ? AND status = 'blocked'", [Auth::id(), (int)(Response::body()['user_id'] ?? 0)]);
        Response::ok(['unblocked' => $n > 0]);
    }
}
