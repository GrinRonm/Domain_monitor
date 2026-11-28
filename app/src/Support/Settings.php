<?php
declare(strict_types=1);

namespace App\Support;

final class Settings
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $rows = DB::fetchAll('SELECT key, value FROM settings');
        $result = [];
        foreach ($rows as $row) {
            $result[$row['key']] = $row['value'];
        }
        self::$cache = $result;
        return $result;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function float(string $key, float $default): float
    {
        $value = self::get($key);
        return is_numeric($value) ? (float) $value : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function set(string $key, mixed $value): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        DB::execute(
            'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            ['key' => $key, 'value' => (string) $value, 'updated_at' => $now]
        );
        self::$cache = null;
    }

    public static function publicSettings(): array
    {
        $keys = [
            'monitor_enabled', 'monitor_paused', 'monitor_interval_gt90_days',
            'monitor_interval_30_90_days', 'monitor_interval_7_30_days',
            'monitor_interval_lt7_days', 'monitor_interval_expired_days',
            'monitor_interval_unknown_hours', 'monitor_interval_available_days',
            'expiry_warning_days', 'worker_poll_seconds', 'worker_batch_size',
            'discovery_default_limit', 'discovery_check_limit', 'app_version',
            'worker_heartbeat', 'worker_last_run_at', 'last_discovery_at',
        ];
        $all = self::all();
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $all[$key] ?? null;
        }
        return $result;
    }
}
