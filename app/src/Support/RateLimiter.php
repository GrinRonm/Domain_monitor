<?php
declare(strict_types=1);

namespace App\Support;

final class RateLimiter
{
    /**
     * Fixed-window limiter backed by SQLite. Returns allowed, remaining and retry_after.
     */
    public static function hit(string $key, int $limit, int $windowSeconds): array
    {
        $limit = max(1, $limit);
        $windowSeconds = max(1, $windowSeconds);
        $now = time();
        $key = substr($key, 0, 190);

        DB::beginImmediate();
        try {
            $row = DB::fetch('SELECT * FROM rate_limits WHERE key = :key', ['key' => $key]);
            if ($row === null) {
                DB::execute(
                    'INSERT INTO rate_limits (key, count, window_start, blocked_until) VALUES (:key, 1, :start, 0)',
                    ['key' => $key, 'start' => $now]
                );
                $count = 1;
                $windowStart = $now;
                $blockedUntil = 0;
            } else {
                $windowStart = (int) $row['window_start'];
                $blockedUntil = (int) $row['blocked_until'];
                if ($now - $windowStart >= $windowSeconds) {
                    $count = 1;
                    $windowStart = $now;
                    $blockedUntil = 0;
                } else {
                    $count = (int) $row['count'] + 1;
                }
                DB::execute(
                    'UPDATE rate_limits SET count = :count, window_start = :start, blocked_until = :blocked WHERE key = :key',
                    ['count' => $count, 'start' => $windowStart, 'blocked' => $blockedUntil, 'key' => $key]
                );
            }

            $allowed = $count <= $limit;
            $retryAfter = max(1, ($windowStart + $windowSeconds) - $now);
            if (!$allowed) {
                $blockedUntil = $windowStart + $windowSeconds;
                DB::execute(
                    'UPDATE rate_limits SET blocked_until = :blocked WHERE key = :key',
                    ['blocked' => $blockedUntil, 'key' => $key]
                );
                $retryAfter = max(1, $blockedUntil - $now);
            }

            if (random_int(1, 100) === 1) {
                DB::execute('DELETE FROM rate_limits WHERE window_start < :cutoff', ['cutoff' => $now - 86400]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }

        return [
            'allowed' => $allowed,
            'remaining' => max(0, $limit - $count),
            'retry_after' => $retryAfter,
            'count' => $count,
        ];
    }

    public static function reset(string $key): void
    {
        DB::execute('DELETE FROM rate_limits WHERE key = :key', ['key' => substr($key, 0, 190)]);
    }

    public static function require(string $key, int $limit, int $windowSeconds): void
    {
        $result = self::hit($key, $limit, $windowSeconds);
        if (!$result['allowed']) {
            header('Retry-After: ' . $result['retry_after']);
            throw HttpException::tooMany(
                'Слишком много запросов. Повторите через ' . $result['retry_after'] . ' сек.',
                $result['retry_after']
            );
        }
    }
}
