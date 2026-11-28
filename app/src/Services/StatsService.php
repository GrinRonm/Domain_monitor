<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\DB;
use App\Support\Settings;

final class StatsService
{
    public function overview(): array
    {
        $warningDays = Settings::int('expiry_warning_days', 30);
        $totals = DB::fetch(
            "SELECT
                COUNT(*) AS domains,
                COALESCE(SUM(CASE WHEN available = 1 THEN 1 ELSE 0 END), 0) AS available,
                COALESCE(SUM(CASE WHEN available = 0 THEN 1 ELSE 0 END), 0) AS registered,
                COALESCE(SUM(CASE WHEN status = 'unknown' THEN 1 ELSE 0 END), 0) AS unknown,
                COALESCE(SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END), 0) AS errors,
                COALESCE(SUM(CASE WHEN available = 0 AND expiration_date IS NOT NULL
                    AND date(expiration_date) BETWEEN date('now') AND date('now', '+' || :days || ' days')
                    THEN 1 ELSE 0 END), 0) AS expiring,
                COALESCE(SUM(CASE WHEN available = 0 AND expiration_date IS NOT NULL
                    AND date(expiration_date) < date('now') THEN 1 ELSE 0 END), 0) AS expired,
                COALESCE(SUM(CASE WHEN discovered_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS discovered
             FROM domains",
            ['days' => $warningDays]
        ) ?? [];

        $checks = DB::fetch(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN checked_at >= datetime('now', '-1 day') THEN 1 ELSE 0 END), 0) AS last_24h
             FROM domain_checks"
        ) ?? [];

        $watchlist = DB::fetch('SELECT COUNT(*) AS total FROM watchlist') ?? [];

        $byTld = DB::fetchAll(
            "SELECT tld, COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN available = 1 THEN 1 ELSE 0 END), 0) AS available,
                    COALESCE(SUM(CASE WHEN available = 0 THEN 1 ELSE 0 END), 0) AS registered,
                    COALESCE(SUM(CASE WHEN available = 0 AND expiration_date IS NOT NULL
                        AND date(expiration_date) BETWEEN date('now') AND date('now', '+' || :days || ' days')
                        THEN 1 ELSE 0 END), 0) AS expiring
             FROM domains GROUP BY tld ORDER BY total DESC, tld ASC",
            ['days' => $warningDays]
        );

        $recentChecks = DB::fetchAll(
            'SELECT c.*, d.domain, d.tld, d.status AS domain_status
             FROM domain_checks c JOIN domains d ON d.id = c.domain_id
             ORDER BY c.checked_at DESC, c.id DESC LIMIT 10'
        );

        $nearest = DB::fetchAll(
            "SELECT d.*, r.name AS registrar_name,
                    (SELECT GROUP_CONCAT(value, ', ') FROM dns_records
                     WHERE domain_id = d.id AND record_type = 'NS') AS nameservers_csv
             FROM domains d LEFT JOIN registrars r ON r.id = d.registrar_id
             WHERE d.available = 0 AND d.expiration_date IS NOT NULL AND d.expiration_date <> ''
             ORDER BY date(d.expiration_date) ASC, d.domain ASC LIMIT 8"
        );

        $latestErrors = DB::fetchAll(
            'SELECT c.*, d.domain FROM domain_checks c JOIN domains d ON d.id = c.domain_id
             WHERE c.success = 0 ORDER BY c.checked_at DESC LIMIT 6'
        );

        $shortRadar = [
            'checked' => 0,
            'verified' => 0,
            'dns_candidates' => 0,
            'active_scans' => 0,
        ];
        try {
            $scanAgg = DB::fetch(
                "SELECT COALESCE(SUM(checked), 0) AS checked,
                        COALESCE(SUM(CASE WHEN status IN ('pending', 'running') THEN 1 ELSE 0 END), 0) AS active_scans
                 FROM short_scans"
            );
            $domAgg = DB::fetch(
                "SELECT COALESCE(SUM(CASE WHEN status = 'available' AND confidence = 'rdap' THEN 1 ELSE 0 END), 0) AS verified,
                        COALESCE(SUM(CASE WHEN status = 'available' AND confidence = 'dns' THEN 1 ELSE 0 END), 0) AS dns_candidates
                 FROM short_domains"
            );
            $shortRadar = [
                'checked' => (int) ($scanAgg['checked'] ?? 0),
                'active_scans' => (int) ($scanAgg['active_scans'] ?? 0),
                'verified' => (int) ($domAgg['verified'] ?? 0),
                'dns_candidates' => (int) ($domAgg['dns_candidates'] ?? 0),
            ];
        } catch (\Throwable $e) {
            // Keep overview resilient if migration 003 has not run yet.
        }

        return [
            'totals' => [
                'domains' => (int) ($totals['domains'] ?? 0),
                'available' => (int) ($totals['available'] ?? 0),
                'registered' => (int) ($totals['registered'] ?? 0),
                'expiring' => (int) ($totals['expiring'] ?? 0),
                'expired' => (int) ($totals['expired'] ?? 0),
                'unknown' => (int) ($totals['unknown'] ?? 0),
                'errors' => (int) ($totals['errors'] ?? 0),
                'discovered' => (int) ($totals['discovered'] ?? 0),
                'checks' => (int) ($checks['total'] ?? 0),
                'checks_24h' => (int) ($checks['last_24h'] ?? 0),
                'watchlist' => (int) ($watchlist['total'] ?? 0),
            ],
            'by_tld' => $byTld,
            'recent_checks' => $recentChecks,
            'nearest' => $nearest,
            'latest_errors' => $latestErrors,
            'checks_by_day' => $this->checksByDay(14),
            'warning_days' => $warningDays,
            'worker_heartbeat' => Settings::get('worker_heartbeat'),
            'worker_last_run_at' => Settings::get('worker_last_run_at'),
            'monitor_enabled' => Settings::bool('monitor_enabled', true),
            'monitor_paused' => Settings::bool('monitor_paused', false),
            'short_radar' => $shortRadar,
        ];
    }

    public function checksByDay(int $days = 14): array
    {
        $days = max(2, min(90, $days));
        $rows = DB::fetchAll(
            "SELECT date(checked_at) AS day, COUNT(*) AS total
             FROM domain_checks
             WHERE date(checked_at) >= date('now', '-' || :offset || ' days')
             GROUP BY date(checked_at)
             ORDER BY day ASC",
            ['offset' => $days - 1]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['day']] = (int) $row['total'];
        }
        $result = [];
        $today = new \DateTimeImmutable('today');
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $today->sub(new \DateInterval('P' . $i . 'D'))->format('Y-m-d');
            $result[] = ['date' => $date, 'count' => $map[$date] ?? 0];
        }
        return $result;
    }

    public function queueCounts(): array
    {
        $rows = DB::fetchAll('SELECT status, COUNT(*) AS total FROM check_queue GROUP BY status');
        $result = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($rows as $row) {
            $result[(string) $row['status']] = (int) $row['total'];
        }
        return $result;
    }

    public function jobCounts(): array
    {
        $rows = DB::fetchAll('SELECT status, COUNT(*) AS total FROM discovery_jobs GROUP BY status');
        $result = ['pending' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($rows as $row) {
            $result[(string) $row['status']] = (int) $row['total'];
        }
        return $result;
    }
}
