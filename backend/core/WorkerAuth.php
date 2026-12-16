<?php
declare(strict_types=1);

/**
 * HMAC authentication between the PHP app and the AI worker (both directions).
 * signature = hex(HMAC_SHA256(AI_WORKER_KEY, timestamp "\n" nonce "\n" METHOD "\n" path "\n" body)); the random nonce is single-use.
 */
final class WorkerAuth
{
    private const MAX_SKEW = 60;

    public static function key(): string
    {
        $key = (string)Env::get('AI_WORKER_KEY', '');
        if (strlen($key) < 32) {
            throw new HttpException('AI worker key is not configured (AI_WORKER_KEY must be at least 32 characters)', 503, 'worker_not_configured');
        }
        return $key;
    }

    public static function sign(string $method, string $path, string $body): array
    {
        $ts = (string)time();
        $nonce = bin2hex(random_bytes(8));
        return [
            'X-Synora-Timestamp: ' . $ts,
            'X-Synora-Nonce: ' . $nonce,
            'X-Synora-Signature: ' . hash_hmac('sha256', "$ts\n$nonce\n" . strtoupper($method) . "\n$path\n$body", self::key()),
        ];
    }

    /** Verifies an incoming worker request and returns its raw body. */
    public static function verifyIncoming(string $path): string
    {
        $body = (string)file_get_contents('php://input');
        $ts = (int)($_SERVER['HTTP_X_AUREVO_TIMESTAMP'] ?? 0);
        $sig = (string)($_SERVER['HTTP_X_AUREVO_SIGNATURE'] ?? '');
        $nonce = (string)($_SERVER['HTTP_X_AUREVO_NONCE'] ?? '');
        $key = self::key();
        $expected = hash_hmac('sha256', "$ts\n$nonce\n" . strtoupper($_SERVER['REQUEST_METHOD'] ?? 'POST') . "\n$path\n$body", $key);
        $valid = $ts !== 0 && abs(time() - $ts) <= self::MAX_SKEW && $nonce !== '' && strlen($nonce) <= 64 && hash_equals($expected, $sig);
        // The nonce is only consumed AFTER the signature is proven valid, so forged requests cannot burn real nonces.
        $fresh = $valid && Database::run(
            'INSERT IGNORE INTO rate_limits (rl_key, hits, expires_at) VALUES (?, 1, ?)',
            [hash('sha256', 'nonce|' . $nonce), time() + self::MAX_SKEW * 2]
        ) === 1;
        if (!$valid || !$fresh) {
            RateLimiter::check('worker_auth_fail', Auth::ip(), 10, 600);
            Util::audit(null, 'worker_auth_failed', 'ai_worker', null, ['path' => $path, 'reason' => $valid ? 'replay' : 'bad_signature']);
            throw new HttpException('Invalid worker signature', 401, 'worker_auth');
        }
        return $body;
    }
}
