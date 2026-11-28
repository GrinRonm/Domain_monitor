<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\DB;
use App\Support\HttpException;
use App\Support\RateLimiter;
use App\Support\Settings;
use App\Support\Validator;

final class DomainService
{
    private PythonClient $python;

    public function __construct()
    {
        $this->python = new PythonClient();
    }

    public function check(string $input, string $ip, bool $isRefresh = false): array
    {
        $validated = Validator::domain($input);
        $domain = $validated['domain'];

        $limit = Settings::int('rate_limit_check_per_minute', 30);
        RateLimiter::require(($isRefresh ? 'refresh:' : 'check:') . $ip, $limit, 60);

        try {
            $this->python->check($domain);
        } catch (HttpException $e) {
            $this->recordFailure($domain, $validated['tld'], $e->getMessage());
            throw $e;
        }

        $result = $this->find($domain);
        if ($result === null) {
            throw HttpException::server('Результат проверки не сохранился в базе данных.');
        }
        return $result;
    }

    public function find(string $input): ?array
    {
        $validated = Validator::domain($input);
        $domain = $validated['domain'];

        $row = DB::fetch(
            'SELECT d.*,
                    r.name AS registrar_name, r.iana_id AS registrar_iana_id,
                    r.country AS registrar_country, r.website AS registrar_website,
                    t.rdap_url AS tld_rdap_url, t.whois_server AS tld_whois_server,
                    t.enabled AS tld_enabled,
                    w.note AS watchlist_note, w.created_at AS watchlisted_at
             FROM domains d
             LEFT JOIN registrars r ON r.id = d.registrar_id
             LEFT JOIN tlds t ON t.tld = d.tld
             LEFT JOIN watchlist w ON w.domain_id = d.id
             WHERE d.domain = :domain',
            ['domain' => $domain]
        );

        if ($row === null) {
            return null;
        }

        $statuses = DB::fetchAll(
            'SELECT status FROM domain_statuses WHERE domain_id = :id ORDER BY status',
            ['id' => $row['id']]
        );
        $dns = DB::fetchAll(
            'SELECT record_type, name, value, ttl, priority, source, fetched_at
             FROM dns_records WHERE domain_id = :id
             ORDER BY CASE record_type
                WHEN \'A\' THEN 1 WHEN \'AAAA\' THEN 2 WHEN \'CNAME\' THEN 3
                WHEN \'MX\' THEN 4 WHEN \'NS\' THEN 5 WHEN \'TXT\' THEN 6 ELSE 9 END, name, value',
            ['id' => $row['id']]
        );
        $checks = DB::fetchAll(
            'SELECT * FROM domain_checks WHERE domain_id = :id ORDER BY checked_at DESC LIMIT 100',
            ['id' => $row['id']]
        );
        $history = DB::fetchAll(
            'SELECT * FROM domain_history WHERE domain_id = :id ORDER BY changed_at DESC, id DESC LIMIT 150',
            ['id' => $row['id']]
        );

        return $this->mapDomain($row, $statuses, $dns, $checks, $history);
    }

    public function listExpiring(array $filters): array
    {
        $days = isset($filters['days']) && $filters['days'] !== '' ? (int) $filters['days'] : 30;
        $days = max(0, min(3650, $days));
        $includeExpired = !empty($filters['include_expired']);
        $minDays = isset($filters['min_days']) && $filters['min_days'] !== '' ? (int) $filters['min_days'] : ($includeExpired ? -3650 : 0);
        $maxDays = isset($filters['max_days']) && $filters['max_days'] !== '' ? (int) $filters['max_days'] : $days;
        $minDays = max(-3650, min(3650, $minDays));
        $maxDays = max(-3650, min(3650, $maxDays));
        if ($minDays > $maxDays) {
            [$minDays, $maxDays] = [$maxDays, $minDays];
        }

        $onlyWithExpiry = !array_key_exists('only_with_expiry', $filters)
            || (string) $filters['only_with_expiry'] !== '0';

        $where = ['d.available = 0'];
        $params = ['min_days' => $minDays, 'max_days' => $maxDays];
        if ($onlyWithExpiry) {
            $where[] = "d.expiration_date IS NOT NULL";
            $where[] = "d.expiration_date <> ''";
            $where[] = "d.status <> 'unknown'";
            $where[] = "date(d.expiration_date) >= date('now', '+' || :min_days || ' days')";
            $where[] = "date(d.expiration_date) <= date('now', '+' || :max_days || ' days')";
        } else {
            $where[] = "(d.expiration_date IS NULL OR d.expiration_date = '' OR (date(d.expiration_date) >= date('now', '+' || :min_days || ' days') AND date(d.expiration_date) <= date('now', '+' || :max_days || ' days')))";
        }

        $tld = strtolower(trim((string) ($filters['tld'] ?? '')));
        if ($tld !== '') {
            if (!preg_match('/^[a-z0-9.-]+$/', $tld)) {
                throw HttpException::validation('Некорректная доменная зона.');
            }
            $where[] = 'd.tld = :tld';
            $params['tld'] = $tld;
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, ['registered', 'expiring', 'expired', 'unknown', 'error', 'available'], true)) {
            $where[] = 'd.status = :status';
            $params['status'] = $status;
        }

        $registrar = (int) ($filters['registrar'] ?? 0);
        if ($registrar > 0) {
            $where[] = 'd.registrar_id = :registrar';
            $params['registrar'] = $registrar;
        }

        $dateFrom = Validator::date($filters['date_from'] ?? null, 'Дата окончания «от»');
        if ($dateFrom !== null) {
            $where[] = 'date(d.expiration_date) >= date(:date_from)';
            $params['date_from'] = $dateFrom;
        }
        $dateTo = Validator::date($filters['date_to'] ?? null, 'Дата окончания «до»');
        if ($dateTo !== null) {
            $where[] = 'date(d.expiration_date) <= date(:date_to)';
            $params['date_to'] = $dateTo;
        }

        $sort = (string) ($filters['sort'] ?? 'expires_asc');
        $orderBy = match ($sort) {
            'expires_desc' => 'date(d.expiration_date) DESC, d.domain ASC',
            'domain_asc' => 'd.domain ASC',
            'domain_desc' => 'd.domain DESC',
            'checked_desc' => 'd.last_checked_at DESC',
            default => 'date(d.expiration_date) ASC, d.domain ASC',
        };

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $whereSql = implode(' AND ', $where);

        $totalRow = DB::fetch(
            'SELECT COUNT(*) AS total FROM domains d WHERE ' . $whereSql,
            $params
        );
        $total = (int) ($totalRow['total'] ?? 0);

        $items = DB::fetchAll(
            'SELECT d.*, r.name AS registrar_name, r.country AS registrar_country,
                    (SELECT GROUP_CONCAT(value, \', \') FROM dns_records
                     WHERE domain_id = d.id AND record_type = \'NS\') AS nameservers_csv
             FROM domains d
             LEFT JOIN registrars r ON r.id = d.registrar_id
             WHERE ' . $whereSql . '
             ORDER BY ' . $orderBy . '
             LIMIT :limit OFFSET :offset',
            $params + ['limit' => $perPage, 'offset' => $offset]
        );

        return [
            'items' => array_map(fn (array $row): array => $this->mapDomain($row, [], [], [], [], false), $items),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'filters' => [
                'days' => $days,
                'min_days' => $minDays,
                'max_days' => $maxDays,
                'include_expired' => $includeExpired,
                'tld' => $tld,
                'status' => $status,
                'registrar' => $registrar,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'sort' => $sort,
                'only_with_expiry' => $onlyWithExpiry,
            ],
        ];
    }

    public function listDomains(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = 'd.domain LIKE :q';
            $params['q'] = '%' . strtolower($q) . '%';
        }
        $tld = strtolower(trim((string) ($filters['tld'] ?? '')));
        if ($tld !== '') {
            $where[] = 'd.tld = :tld';
            $params['tld'] = $tld;
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['available', 'registered', 'expiring', 'expired', 'unknown', 'error'], true)) {
            $where[] = 'd.status = :status';
            $params['status'] = $status;
        }
        if (!empty($filters['watchlist'])) {
            $where[] = 'EXISTS (SELECT 1 FROM watchlist w2 WHERE w2.domain_id = d.id)';
        }
        if (isset($filters['monitored']) && $filters['monitored'] !== '') {
            $where[] = 'd.monitored = :monitored';
            $params['monitored'] = (int) (bool) $filters['monitored'];
        }

        $sort = (string) ($filters['sort'] ?? 'updated_desc');
        $orderBy = match ($sort) {
            'expires_asc' => 'date(d.expiration_date) ASC',
            'expires_desc' => 'date(d.expiration_date) DESC',
            'domain_asc' => 'd.domain ASC',
            'checked_desc' => 'd.last_checked_at DESC',
            default => 'd.updated_at DESC',
        };

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $whereSql = implode(' AND ', $where);

        $totalRow = DB::fetch('SELECT COUNT(*) AS total FROM domains d WHERE ' . $whereSql, $params);
        $total = (int) ($totalRow['total'] ?? 0);

        $items = DB::fetchAll(
            'SELECT d.*, r.name AS registrar_name, r.country AS registrar_country,
                    (SELECT GROUP_CONCAT(value, \', \') FROM dns_records
                     WHERE domain_id = d.id AND record_type = \'NS\') AS nameservers_csv,
                    EXISTS (SELECT 1 FROM watchlist w WHERE w.domain_id = d.id) AS watchlisted
             FROM domains d
             LEFT JOIN registrars r ON r.id = d.registrar_id
             WHERE ' . $whereSql . '
             ORDER BY ' . $orderBy . '
             LIMIT :limit OFFSET :offset',
            $params + ['limit' => $perPage, 'offset' => $offset]
        );

        return [
            'items' => array_map(fn (array $row): array => $this->mapDomain($row, [], [], [], [], false), $items),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    public function history(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = 'd.domain LIKE :q';
            $params['q'] = '%' . strtolower($q) . '%';
        }
        $tld = strtolower(trim((string) ($filters['tld'] ?? '')));
        if ($tld !== '') {
            $where[] = 'd.tld = :tld';
            $params['tld'] = $tld;
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['available', 'registered', 'expiring', 'expired', 'unknown', 'error'], true)) {
            $where[] = 'c.status = :status';
            $params['status'] = $status;
        }
        $source = trim((string) ($filters['source'] ?? ''));
        if ($source !== '') {
            $where[] = 'c.source LIKE :source';
            $params['source'] = '%' . $source . '%';
        }
        if (isset($filters['success']) && $filters['success'] !== '') {
            $where[] = 'c.success = :success';
            $params['success'] = (int) (bool) $filters['success'];
        }
        $dateFrom = Validator::date($filters['date_from'] ?? null, 'Дата «от»');
        if ($dateFrom !== null) {
            $where[] = 'date(c.checked_at) >= date(:date_from)';
            $params['date_from'] = $dateFrom;
        }
        $dateTo = Validator::date($filters['date_to'] ?? null, 'Дата «до»');
        if ($dateTo !== null) {
            $where[] = 'date(c.checked_at) <= date(:date_to)';
            $params['date_to'] = $dateTo;
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(10, min(200, (int) ($filters['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $whereSql = implode(' AND ', $where);

        $totalRow = DB::fetch(
            'SELECT COUNT(*) AS total FROM domain_checks c JOIN domains d ON d.id = c.domain_id WHERE ' . $whereSql,
            $params
        );
        $total = (int) ($totalRow['total'] ?? 0);
        $items = DB::fetchAll(
            'SELECT c.*, d.domain, d.tld, d.status AS domain_status
             FROM domain_checks c JOIN domains d ON d.id = c.domain_id
             WHERE ' . $whereSql . '
             ORDER BY c.checked_at DESC, c.id DESC
             LIMIT :limit OFFSET :offset',
            $params + ['limit' => $perPage, 'offset' => $offset]
        );

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    public function domainChecks(string $domain, int $limit = 100): array
    {
        $row = DB::fetch('SELECT id FROM domains WHERE domain = :domain', ['domain' => strtolower($domain)]);
        if ($row === null) {
            return [];
        }
        return DB::fetchAll(
            'SELECT * FROM domain_checks WHERE domain_id = :id ORDER BY checked_at DESC LIMIT :limit',
            ['id' => $row['id'], 'limit' => max(1, min(500, $limit))]
        );
    }

    public function dns(string $domain): array
    {
        $row = DB::fetch('SELECT id FROM domains WHERE domain = :domain', ['domain' => strtolower($domain)]);
        if ($row === null) {
            return [];
        }
        return DB::fetchAll(
            'SELECT record_type, name, value, ttl, priority, source, fetched_at
             FROM dns_records WHERE domain_id = :id
             ORDER BY record_type, name, value',
            ['id' => $row['id']]
        );
    }

    public function historyChanges(string $domain): array
    {
        $row = DB::fetch('SELECT id FROM domains WHERE domain = :domain', ['domain' => strtolower($domain)]);
        if ($row === null) {
            return [];
        }
        return DB::fetchAll(
            'SELECT * FROM domain_history WHERE domain_id = :id ORDER BY changed_at DESC, id DESC LIMIT 300',
            ['id' => $row['id']]
        );
    }

    public function watchlist(): array
    {
        $items = DB::fetchAll(
            'SELECT d.*, r.name AS registrar_name, r.country AS registrar_country,
                    w.note AS watchlist_note, w.created_at AS watchlisted_at,
                    (SELECT GROUP_CONCAT(value, \', \') FROM dns_records
                     WHERE domain_id = d.id AND record_type = \'NS\') AS nameservers_csv
             FROM watchlist w
             JOIN domains d ON d.id = w.domain_id
             LEFT JOIN registrars r ON r.id = d.registrar_id
             ORDER BY w.created_at DESC'
        );
        return array_map(fn (array $row): array => $this->mapDomain($row, [], [], [], [], false), $items);
    }

    public function isWatchlisted(string $domain): bool
    {
        return DB::fetch(
            'SELECT 1 FROM watchlist w JOIN domains d ON d.id = w.domain_id WHERE d.domain = :domain',
            ['domain' => strtolower($domain)]
        ) !== null;
    }

    public function addWatchlist(string $input, string $ip, ?string $note = null): array
    {
        $validated = Validator::domain($input);
        $domain = $validated['domain'];
        $existing = DB::fetch('SELECT id FROM domains WHERE domain = :domain', ['domain' => $domain]);
        if ($existing === null) {
            $this->check($domain, $ip);
        }
        $row = DB::fetch('SELECT id FROM domains WHERE domain = :domain', ['domain' => $domain]);
        if ($row === null) {
            throw HttpException::server('Не удалось добавить домен в отслеживаемые.');
        }
        $note = $note !== null ? trim($note) : null;
        if ($note !== null && strlen($note) > 500) {
            throw HttpException::validation('Заметка не должна быть длиннее 500 символов.');
        }
        DB::execute(
            'INSERT INTO watchlist (domain_id, note, created_at) VALUES (:domain_id, :note, :created_at)
             ON CONFLICT(domain_id) DO UPDATE SET note = excluded.note',
            ['domain_id' => $row['id'], 'note' => $note, 'created_at' => now_iso()]
        );
        return $this->find($domain) ?? [];
    }

    public function removeWatchlist(string $input): void
    {
        $validated = Validator::domain($input);
        DB::execute(
            'DELETE FROM watchlist WHERE domain_id = (SELECT id FROM domains WHERE domain = :domain)',
            ['domain' => $validated['domain']]
        );
    }

    public function alternatives(string $domain): array
    {
        $parts = explode('.', $domain, 2);
        $label = $parts[0] ?? '';
        $currentTld = $parts[1] ?? '';
        $rows = DB::fetchAll('SELECT tld FROM tlds WHERE enabled = 1 ORDER BY tld');
        $result = [];
        foreach ($rows as $row) {
            $tld = (string) $row['tld'];
            if ($tld === $currentTld) {
                continue;
            }
            $result[] = ['domain' => $label . '.' . $tld, 'tld' => $tld];
            if (count($result) >= 6) {
                break;
            }
        }
        return $result;
    }

    public function enqueueCheck(int $domainId, string $reason = 'manual', int $priority = 1): int
    {
        $existing = DB::fetch(
            "SELECT id FROM check_queue WHERE domain_id = :domain_id AND status = 'pending'",
            ['domain_id' => $domainId]
        );
        if ($existing !== null) {
            return (int) $existing['id'];
        }
        $now = now_iso();
        return DB::insert(
            'INSERT INTO check_queue (domain_id, reason, status, priority, attempts, available_at, created_at, updated_at)
             VALUES (:domain_id, :reason, \'pending\', :priority, 0, :available_at, :created_at, :updated_at)',
            [
                'domain_id' => $domainId,
                'reason' => $reason,
                'priority' => $priority,
                'available_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    public function registrarsWithDomains(): array
    {
        return DB::fetchAll(
            'SELECT r.id, r.name, r.country, COUNT(d.id) AS domains_count
             FROM registrars r JOIN domains d ON d.registrar_id = r.id
             GROUP BY r.id, r.name, r.country
             ORDER BY r.name'
        );
    }

    public function recordFailure(string $domain, string $tld, string $error): void
    {
        $now = now_iso();
        $next = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $message = substr($error, 0, 1000);

        DB::beginImmediate();
        try {
            $row = DB::fetch('SELECT id, consecutive_failures, check_count FROM domains WHERE domain = :domain', ['domain' => $domain]);
            if ($row === null) {
                $id = DB::insert(
                    'INSERT INTO domains (domain, tld, status, available, last_error, last_checked_at,
                        next_check_at, consecutive_failures, check_count, monitored, created_at, updated_at)
                     VALUES (:domain, :tld, \'error\', NULL, :error, :checked_at, :next_check_at, 1, 1, 1, :created_at, :updated_at)',
                    [
                        'domain' => $domain, 'tld' => $tld, 'error' => $message,
                        'checked_at' => $now, 'next_check_at' => $next,
                        'created_at' => $now, 'updated_at' => $now,
                    ]
                );
            } else {
                $id = (int) $row['id'];
                DB::execute(
                    'UPDATE domains SET last_error = :error, last_checked_at = :checked_at,
                        next_check_at = :next_check_at, consecutive_failures = consecutive_failures + 1,
                        check_count = check_count + 1, updated_at = :updated_at
                     WHERE id = :id',
                    [
                        'error' => $message, 'checked_at' => $now, 'next_check_at' => $next,
                        'updated_at' => $now, 'id' => $id,
                    ]
                );
            }
            DB::execute(
                'INSERT INTO domain_checks (domain_id, checked_at, status, available, success, source, error)
                 VALUES (:domain_id, :checked_at, \'error\', NULL, 0, \'internal\', :error)',
                ['domain_id' => $id, 'checked_at' => $now, 'error' => $message]
            );
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }
    }

    private function mapDomain(
        array $row,
        array $statuses = [],
        array $dns = [],
        array $checks = [],
        array $history = [],
        bool $withDetails = true
    ): array {
        $available = $row['available'] === null || $row['available'] === '' ? null : (bool) (int) $row['available'];
        $dnssec = $row['dnssec'] === null || $row['dnssec'] === '' ? null : (bool) (int) $row['dnssec'];
        $nameservers = [];
        foreach ($dns as $record) {
            if (($record['record_type'] ?? '') === 'NS') {
                $nameservers[] = (string) $record['value'];
            }
        }
        if ($nameservers === [] && !empty($row['nameservers_csv'])) {
            $nameservers = array_values(array_filter(array_map('trim', explode(',', (string) $row['nameservers_csv']))));
        }
        $nameservers = array_values(array_unique($nameservers));
        sort($nameservers);

        $dnsByType = [];
        foreach ($dns as $record) {
            $dnsByType[(string) $record['record_type']][] = $record;
        }

        $statusList = array_values(array_map(static fn (array $s): string => (string) $s['status'], $statuses));
        $watchlisted = !empty($row['watchlisted']) || !empty($row['watchlisted_at']);

        $mapped = [
            'id' => (int) $row['id'],
            'domain' => (string) $row['domain'],
            'tld' => (string) $row['tld'],
            'status' => (string) $row['status'],
            'available' => $available,
            'registration_date' => $row['registration_date'] ?: null,
            'updated_date' => $row['updated_date'] ?: null,
            'expiration_date' => $row['expiration_date'] ?: null,
            'deletion_date' => $row['deletion_date'] ?: null,
            'redemption_until' => $row['redemption_until'] ?: null,
            'registrar_id' => $row['registrar_id'] !== null ? (int) $row['registrar_id'] : null,
            'registrar_name' => $row['registrar_name'] ?? null,
            'registrar_iana_id' => $row['registrar_iana_id'] ?? null,
            'registrar_country' => $row['registrar_country'] ?? null,
            'registrar_website' => $row['registrar_website'] ?? null,
            'dnssec' => $dnssec,
            'source' => $row['source'] ?? null,
            'rdap_url' => $row['rdap_url'] ?: ($row['tld_rdap_url'] ?? null),
            'whois_server' => $row['whois_server'] ?: ($row['tld_whois_server'] ?? null),
            'last_checked_at' => $row['last_checked_at'] ?: null,
            'next_check_at' => $row['next_check_at'] ?: null,
            'last_error' => $row['last_error'] ?: null,
            'consecutive_failures' => (int) ($row['consecutive_failures'] ?? 0),
            'check_count' => (int) ($row['check_count'] ?? 0),
            'monitored' => (bool) (int) ($row['monitored'] ?? 1),
            'discovered_source_id' => $row['discovered_source_id'] !== null ? (int) $row['discovered_source_id'] : null,
            'discovered_at' => $row['discovered_at'] ?: null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'watchlisted' => $watchlisted,
            'watchlist_note' => $row['watchlist_note'] ?? null,
            'watchlisted_at' => $row['watchlisted_at'] ?? null,
            'days_until_expiry' => days_until($row['expiration_date'] ?: null),
            'statuses' => $statusList,
            'nameservers' => $nameservers,
            'dns' => $dns,
            'dns_by_type' => $dnsByType,
            'checks' => $checks,
            'history' => $history,
            'expiration_history' => array_values(array_filter(
                $history,
                static fn (array $item): bool => ($item['change_type'] ?? '') === 'expiration'
            )),
            'latest_check' => $checks[0] ?? null,
            'tld_rdap_url' => $row['tld_rdap_url'] ?? null,
            'tld_whois_server' => $row['tld_whois_server'] ?? null,
            'tld_enabled' => isset($row['tld_enabled']) ? (bool) (int) $row['tld_enabled'] : true,
        ];

        if (!$withDetails) {
            unset($mapped['history'], $mapped['expiration_history'], $mapped['checks'], $mapped['latest_check']);
        }

        return $mapped;
    }
}
