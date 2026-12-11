<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Fixed-window counters stored in MySQL (works across PHP processes and
 * survives Apache restarts; no APCu/Redis needed on the phone).
 */
final class RateLimitRepository extends BaseRepository
{
    /**
     * Registers one hit and returns the hit count in the current window.
     */
    public function hit(string $bucket, int $windowSeconds): int
    {
        $windowStart = intdiv(time(), $windowSeconds) * $windowSeconds;
        // "hits" must be assigned before "window_start" (MySQL evaluates left to right).
        $this->db->execute(
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)'
            . ' ON DUPLICATE KEY UPDATE hits = IF(window_start = VALUES(window_start), hits + 1, 1),'
            . ' window_start = VALUES(window_start)',
            [$bucket, $windowStart]
        );
        if (random_int(1, 200) === 1) {
            $this->purge();
        }
        return (int) $this->db->fetchValue('SELECT hits FROM rate_limits WHERE bucket = ?', [$bucket]);
    }

    /**
     * Hit count in the current window without registering a hit.
     */
    public function current(string $bucket, int $windowSeconds): int
    {
        $windowStart = intdiv(time(), $windowSeconds) * $windowSeconds;
        return (int) $this->db->fetchValue(
            'SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?',
            [$bucket, $windowStart]
        );
    }

    public function reset(string $bucket): void
    {
        $this->db->execute('DELETE FROM rate_limits WHERE bucket = ?', [$bucket]);
    }

    /**
     * Removes counters older than one day.
     */
    public function purge(): void
    {
        $this->db->execute('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
    }
}
