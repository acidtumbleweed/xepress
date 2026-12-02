<?php

namespace Xepress\Security;

use Xepress\Database\Database;

/**
 * Counts attempts at things worth limiting (signing in, signing up, commenting) in the rate_limits table:
 * `Allowed("signin:1.2.3.4", 10, 900)` = fewer than 10 attempts in the last 15 minutes, then `Hit(...)` records one.
 */
final class RateLimit
{
    /** The longest window anything uses: older rows are pruned. */
    private const KEEP_SECONDS = 86400;

    /** Tests set this to turn limits off where they'd get in the way. */
    public static bool $enabled = true;

    public function __construct(private readonly Database $db) {}

    public function Allowed(string $bucket, int $max, int $seconds): bool
    {
        if (!self::$enabled)
            return true;
        return (int)$this->db->Value('SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND created_at > ?', [$bucket, gmdate('Y-m-d H:i:s', time() - $seconds)]) < $max;
    }

    public function Hit(string $bucket): void
    {
        $this->db->Insert('INSERT INTO rate_limits (bucket, created_at) VALUES (?, ?)', [$bucket, gmdate('Y-m-d H:i:s')]);
        if (random_int(1, 50) === 1)
            $this->db->Run('DELETE FROM rate_limits WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - self::KEEP_SECONDS)]);
    }

    /** Forgets a bucket's attempts (after a successful sign-in, say). */
    public function Clear(string $bucket): void
    {
        $this->db->Run('DELETE FROM rate_limits WHERE bucket = ?', [$bucket]);
    }
}
