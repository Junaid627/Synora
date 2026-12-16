<?php
declare(strict_types=1);

/** Fixed-window rate limiter stored in the rate_limits table (no Redis needed on shared hosting). */
final class RateLimiter
{
    public static function check(string $name, string $subject, int $limit, int $windowSeconds): void
    {
        $window = intdiv(time(), $windowSeconds);
        $key = hash('sha256', "$name|$subject|$window");
        Database::run(
            'INSERT INTO rate_limits (rl_key, hits, expires_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = hits + 1',
            [$key, ($window + 1) * $windowSeconds]
        );
        $hits = (int)Database::val('SELECT hits FROM rate_limits WHERE rl_key = ?', [$key]);
        if ($hits > $limit) {
            throw new HttpException('Too many attempts. Please wait a moment and try again.', 429, 'rate_limited');
        }
        if (random_int(1, 100) === 1) {
            Database::run('DELETE FROM rate_limits WHERE expires_at < ?', [time()]);
        }
    }
}
