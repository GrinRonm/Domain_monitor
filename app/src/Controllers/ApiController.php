<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\DomainService;
use App\Services\ShortDomainService;
use App\Services\StatsService;
use App\Support\Csrf;
use App\Support\DB;
use App\Support\HttpException;
use App\Support\RateLimiter;
use App\Support\Response;
use App\Support\Settings;
use App\Support\Validator;

final class ApiController
{
    private DomainService $domains;
    private StatsService $stats;
    private ShortDomainService $short;

    public function __construct()
    {
        $this->domains = new DomainService();
        $this->stats = new StatsService();
        $this->short = new ShortDomainService();
    }

    public function check(): Response
    {
        $this->guardWrite();
        RateLimiter::require('check:' . client_ip(), Settings::int('rate_limit_check_per_minute', 30), 60);
        $payload = $this->payload();
        $domain = (string) ($payload['domain'] ?? '');
        $item = $this->domains->check($domain, client_ip());
        return $this->ok($item);
    }

    public function getDomain(array $params): Response
    {
        $this->guardRead();
        $item = $this->domains->find((string) ($params['domain'] ?? ''));
        if ($item === null) {
            throw HttpException::notFound('Домен не найден в базе. Выполните проверку.');
        }
        return $this->ok($item);
    }

    public function domains(): Response
    {
        $this->guardRead();
        $result = $this->domains->listDomains($_GET);
        return $this->ok($result);
    }

    public function expiring(): Response
    {
        $this->guardRead();
        $result = $this->domains->listExpiring($_GET);
        return $this->ok($result);
    }

    public function availableStatus(): Response
    {
        $this->guardRead();
        $tld = strtolower(ltrim(trim((string) ($_GET['tld'] ?? '')), '.'));
        $length = (int) ($_GET['length'] ?? 5);
        return $this->ok([
            'scan' => $this->short->scanFor($tld, $length),
            'counts' => $this->short->counts($tld, $length),
        ]);
    }

    public function availableResults(): Response
    {
        $this->guardRead();
        $tld = strtolower(ltrim(trim((string) ($_GET['tld'] ?? '')), '.'));
        $length = (int) ($_GET['length'] ?? 5);
        return $this->ok($this->short->results($tld, $length, $_GET));
    }

    public function startAvailable(): Response
    {
        $this->guardWrite();
        $payload = $this->payload();
        $scan = $this->short->start(
            (string) ($payload['tld'] ?? ''),
            (int) ($payload['length'] ?? 5),
            (string) ($payload['mode'] ?? 'dns')
        );
        return $this->ok($scan, 201);
    }

    public function controlAvailable(): Response
    {
        $this->guardWrite();
        $payload = $this->payload();
        return $this->ok(
            $this->short->control(
                (int) ($payload['id'] ?? 0),
                (string) ($payload['action'] ?? '')
            )
        );
    }

    public function history(array $params): Response
    {
        $this->guardRead();
        $domain = (string) ($params['domain'] ?? '');
        $item = $this->domains->find($domain);
        if ($item === null) {
            throw HttpException::notFound('Домен не найден в базе.');
        }
        return $this->ok([
            'domain' => $item['domain'],
            'checks' => $this->domains->domainChecks($item['domain'], 200),
            'changes' => $this->domains->historyChanges($item['domain']),
        ]);
    }

    public function dns(array $params): Response
    {
        $this->guardRead();
        $domain = (string) ($params['domain'] ?? '');
        $item = $this->domains->find($domain);
        if ($item === null) {
            throw HttpException::notFound('Домен не найден в базе.');
        }
        return $this->ok([
            'domain' => $item['domain'],
            'nameservers' => $item['nameservers'],
            'records' => $this->domains->dns($item['domain']),
        ]);
    }

    public function refresh(array $params): Response
    {
        $this->guardWrite();
        RateLimiter::require('refresh:' . client_ip(), Settings::int('rate_limit_check_per_minute', 30), 60);
        $item = $this->domains->check((string) ($params['domain'] ?? ''), client_ip(), true);
        return $this->ok($item);
    }

    public function stats(): Response
    {
        $this->guardRead();
        return $this->ok($this->stats->overview());
    }

    public function sources(): Response
    {
        $this->guardRead();
        $sources = DB::fetchAll(
            'SELECT id, name, type, url, description, enabled, is_discovery, last_run_at,
                    last_success_at, last_error, created_at, updated_at
             FROM sources ORDER BY is_discovery DESC, name ASC'
        );
        return $this->ok($sources);
    }

    public function settings(): Response
    {
        $this->guardRead();
        return $this->ok(Settings::publicSettings());
    }

    public function addWatchlist(array $params): Response
    {
        $this->guardWrite();
        $payload = $this->payload();
        $item = $this->domains->addWatchlist(
            (string) ($params['domain'] ?? ''),
            client_ip(),
            isset($payload['note']) ? (string) $payload['note'] : null
        );
        return $this->ok($item, 201);
    }

    public function removeWatchlist(array $params): Response
    {
        $this->guardWrite();
        $this->domains->removeWatchlist((string) ($params['domain'] ?? ''));
        return $this->ok(['removed' => true]);
    }

    private function guardRead(): void
    {
        RateLimiter::require('api:' . client_ip(), Settings::int('rate_limit_api_per_minute', 60), 60);
    }

    private function guardWrite(): void
    {
        Csrf::requireValid();
        $this->guardRead();
    }

    private function payload(): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            $decoded = json_decode((string) $raw, true);
            if (!is_array($decoded)) {
                throw HttpException::validation('Тело запроса должно быть корректным JSON-объектом.');
            }
            return $decoded;
        }
        return $_POST;
    }

    private function ok(mixed $data, int $status = 200): Response
    {
        return Response::json(['ok' => true, 'data' => $data], $status);
    }
}
