<?php
declare(strict_types=1);

final class ContactService
{
    /** Relation of $me to $other: none | pending_out | pending_in | accepted | blocked_by_me | blocked_me */
    public static function relation(int $me, int $other): array
    {
        $row = Database::one(
            'SELECT * FROM contacts WHERE (requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?)',
            [$me, $other, $other, $me]
        );
        if (!$row) {
            return ['status' => 'none', 'id' => null];
        }
        $mine = (int)$row['requester_id'] === $me;
        $status = match ($row['status']) {
            'accepted' => 'accepted',
            'blocked' => $mine ? 'blocked_by_me' : 'blocked_me',
            default => $mine ? 'pending_out' : 'pending_in',
        };
        return ['status' => $status, 'id' => (int)$row['id']];
    }

    public static function isBlockedEitherWay(int $a, int $b): bool
    {
        return (bool)Database::val(
            "SELECT 1 FROM contacts WHERE status = 'blocked' AND ((requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?)) LIMIT 1",
            [$a, $b, $b, $a]
        );
    }

    public static function areContacts(int $a, int $b): bool
    {
        return (bool)Database::val(
            "SELECT 1 FROM contacts WHERE status = 'accepted' AND ((requester_id = ? AND addressee_id = ?) OR (requester_id = ? AND addressee_id = ?)) LIMIT 1",
            [$a, $b, $b, $a]
        );
    }
}
