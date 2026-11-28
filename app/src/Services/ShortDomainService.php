<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\DB;
use App\Support\HttpException;

final class ShortDomainService
{
    public const LENGTHS = [3, 4, 5];
    private const ALPHABET_SIZE = 26;

    public function zones(): array
    {
        return DB::fetchAll('SELECT tld, rdap_url FROM tlds WHERE enabled = 1 ORDER BY tld');
    }

    public function enabledTlds(): array
    {
        return array_map(
            static fn (array $row): string => strtolower((string) $row['tld']),
            $this->zones()
        );
    }

    public function totalFor(int $length): int
    {
        return self::ALPHABET_SIZE ** max(1, $length);
    }

    public function scanFor(string $tld, int $length): ?array
    {
        $row = DB::fetch(
            'SELECT * FROM short_scans WHERE tld = :tld AND length = :length',
            ['tld' => strtolower($tld), 'length' => $length]
        );
        return $row === null ? null : $this->mapScan($row);
    }

    public function scanById(int $id): ?array
    {
        $row = DB::fetch('SELECT * FROM short_scans WHERE id = :id', ['id' => $id]);
        return $row === null ? null : $this->mapScan($row);
    }

    public function scans(): array
    {
        $rows = DB::fetchAll('SELECT * FROM short_scans ORDER BY updated_at DESC');
        return array_map(fn (array $row): array => $this->mapScan($row), $rows);
    }

    public function start(string $tld, int $length, string $mode = 'dns'): array
    {
        $tld = $this->assertTld($tld);
        $length = $this->assertLength($length);
        $mode = $this->assertMode($mode, $tld);

        $now = now_iso();
        $existing = DB::fetch(
            'SELECT * FROM short_scans WHERE tld = :tld AND length = :length',
            ['tld' => $tld, 'length' => $length]
        );

        if ($existing === null) {
            $id = DB::insert(
                'INSERT INTO short_scans
                    (tld, length, mode, status, cursor, total, checked, available, registered, errors, created_at, updated_at)
                 VALUES (:tld, :length, :mode, \'pending\', 0, :total, 0, 0, 0, 0, :now, :now)',
                [
                    'tld' => $tld,
                    'length' => $length,
                    'mode' => $mode,
                    'total' => $this->totalFor($length),
                    'now' => $now,
                ]
            );
            return $this->scanById($id) ?? [];
        }

        $status = (string) $existing['status'];
        $id = (int) $existing['id'];
        if ($status === 'completed') {
            // A completed pass is restarted explicitly from the UI.
            return $this->mapScan($existing);
        }
        if (in_array($status, ['paused', 'failed'], true)) {
            DB::execute(
                'UPDATE short_scans SET mode = :mode, status = \'pending\', last_error = NULL, updated_at = :now WHERE id = :id',
                ['mode' => $mode, 'now' => $now, 'id' => $id]
            );
        } elseif ((string) $existing['mode'] !== $mode) {
            DB::execute(
                'UPDATE short_scans SET mode = :mode, updated_at = :now WHERE id = :id',
                ['mode' => $mode, 'now' => $now, 'id' => $id]
            );
        }

        return $this->scanById($id) ?? [];
    }

    public function control(int $id, string $action): array
    {
        $row = DB::fetch('SELECT * FROM short_scans WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw HttpException::notFound('Сканирование не найдено.');
        }
        $now = now_iso();

        switch ($action) {
            case 'pause':
                DB::execute(
                    "UPDATE short_scans SET status = 'paused', updated_at = :now
                     WHERE id = :id AND status IN ('pending', 'running')",
                    ['now' => $now, 'id' => $id]
                );
                break;
            case 'resume':
                DB::execute(
                    "UPDATE short_scans SET status = 'pending', last_error = NULL, updated_at = :now
                     WHERE id = :id AND status IN ('paused', 'failed')",
                    ['now' => $now, 'id' => $id]
                );
                break;
            case 'restart':
                DB::beginImmediate();
                try {
                    DB::execute('DELETE FROM short_domains WHERE scan_id = :id', ['id' => $id]);
                    DB::execute(
                        "UPDATE short_scans SET status = 'pending', cursor = 0, checked = 0,
                            available = 0, registered = 0, errors = 0, started_at = NULL,
                            finished_at = NULL, last_error = NULL, updated_at = :now
                         WHERE id = :id",
                        ['now' => $now, 'id' => $id]
                    );
                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollback();
                    throw $e;
                }
                break;
            default:
                throw HttpException::validation('Неизвестное действие со сканированием.');
        }

        return $this->scanById($id) ?? [];
    }

    public function results(string $tld, int $length, array $filters): array
    {
        $status = (string) ($filters['status'] ?? 'available');
        if (!in_array($status, ['available', 'registered', 'unknown'], true)) {
            $status = 'available';
        }
        if (array_key_exists('confidence', $filters)) {
            $rawConfidence = (string) $filters['confidence'];
            $confidence = in_array($rawConfidence, ['dns', 'rdap'], true) ? $rawConfidence : 'all';
        } else {
            $confidence = $status === 'available' ? 'rdap' : 'all';
        }
        $q = trim((string) ($filters['q'] ?? ''));

        $where = ['tld = :tld', 'length = :length', 'status = :status'];
        $params = ['tld' => strtolower($tld), 'length' => $length, 'status' => $status];
        if ($confidence !== 'all') {
            $where[] = 'confidence = :confidence';
            $params['confidence'] = $confidence;
        }
        if ($q !== '') {
            $where[] = 'domain LIKE :q';
            $params['q'] = '%' . strtolower($q) . '%';
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(10, min(200, (int) ($filters['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $whereSql = implode(' AND ', $where);

        $totalRow = DB::fetch('SELECT COUNT(*) AS total FROM short_domains WHERE ' . $whereSql, $params);
        $total = (int) ($totalRow['total'] ?? 0);

        $items = DB::fetchAll(
            'SELECT * FROM short_domains WHERE ' . $whereSql . '
             ORDER BY CASE confidence WHEN \'rdap\' THEN 0 ELSE 1 END, id DESC
             LIMIT :limit OFFSET :offset',
            $params + ['limit' => $perPage, 'offset' => $offset]
        );

        return [
            'items' => array_map(fn (array $row): array => $this->mapResult($row), $items),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'filters' => [
                'status' => $status,
                'confidence' => $confidence,
                'q' => $q,
            ],
        ];
    }

    public function counts(string $tld, int $length): array
    {
        $rows = DB::fetchAll(
            'SELECT status, confidence, COUNT(*) AS c FROM short_domains
             WHERE tld = :tld AND length = :length
             GROUP BY status, confidence',
            ['tld' => strtolower($tld), 'length' => $length]
        );
        $result = [
            'available' => 0,
            'available_verified' => 0,
            'available_dns' => 0,
            'registered' => 0,
            'unknown' => 0,
        ];
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            $count = (int) $row['c'];
            if ($status === 'available') {
                $result['available'] += $count;
                if ((string) $row['confidence'] === 'rdap') {
                    $result['available_verified'] += $count;
                } else {
                    $result['available_dns'] += $count;
                }
            } elseif ($status === 'registered') {
                $result['registered'] += $count;
            } else {
                $result['unknown'] += $count;
            }
        }
        return $result;
    }

    public function activeScans(): array
    {
        $rows = DB::fetchAll(
            "SELECT * FROM short_scans WHERE status IN ('pending', 'running', 'paused')
             ORDER BY updated_at DESC LIMIT 20"
        );
        return array_map(fn (array $row): array => $this->mapScan($row), $rows);
    }

    private function mapScan(array $row): array
    {
        $total = max(1, (int) $row['total']);
        $checked = (int) $row['checked'];
        $progress = round(min(100.0, $checked / $total * 100.0), 2);

        $eta = null;
        if ($checked > 0 && $checked < $total && !empty($row['started_at'])) {
            $started = strtotime((string) $row['started_at']);
            $elapsed = $started !== false ? max(1, time() - $started) : 0;
            if ($elapsed > 0) {
                $eta = (int) round($elapsed / $checked * ($total - $checked));
            }
        }

        return [
            'id' => (int) $row['id'],
            'tld' => (string) $row['tld'],
            'length' => (int) $row['length'],
            'mode' => (string) $row['mode'],
            'status' => (string) $row['status'],
            'cursor' => (int) $row['cursor'],
            'total' => $total,
            'checked' => $checked,
            'available' => (int) $row['available'],
            'registered' => (int) $row['registered'],
            'errors' => (int) $row['errors'],
            'progress' => $progress,
            'eta_seconds' => $eta,
            'started_at' => $row['started_at'] ?: null,
            'finished_at' => $row['finished_at'] ?: null,
            'last_error' => $row['last_error'] ?: null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    private function mapResult(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'domain' => (string) $row['domain'],
            'tld' => (string) $row['tld'],
            'label' => (string) $row['label'],
            'length' => (int) $row['length'],
            'status' => (string) $row['status'],
            'confidence' => (string) $row['confidence'],
            'checked_at' => $row['checked_at'],
            'verified_at' => $row['verified_at'] ?: null,
        ];
    }

    private function assertTld(string $tld): string
    {
        $tld = strtolower(ltrim(trim($tld), '.'));
        if (!in_array($tld, $this->enabledTlds(), true)) {
            throw HttpException::validation('Выберите включённую доменную зону.');
        }
        return $tld;
    }

    private function assertLength(int $length): int
    {
        if (!in_array($length, self::LENGTHS, true)) {
            throw HttpException::validation('Длина имени должна быть 3, 4 или 5 символов.');
        }
        return $length;
    }

    private function assertMode(string $mode, string $tld): string
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['dns', 'rdap'], true)) {
            $mode = 'dns';
        }
        if ($mode === 'rdap') {
            $row = DB::fetch('SELECT rdap_url FROM tlds WHERE tld = :tld', ['tld' => $tld]);
            if ($row === null || trim((string) ($row['rdap_url'] ?? '')) === '') {
                throw HttpException::validation(
                    'Для зоны .' . $tld . ' нет публичного RDAP. Используйте быстрый DNS-режим.'
                );
            }
        }
        return $mode;
    }
}
