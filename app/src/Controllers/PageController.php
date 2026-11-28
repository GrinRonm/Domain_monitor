<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\DomainService;
use App\Services\ShortDomainService;
use App\Services\StatsService;
use App\Support\Csrf;
use App\Support\DB;
use App\Support\HttpException;
use App\Support\Response;
use App\Support\Session;
use App\Support\Settings;
use App\Support\View;

final class PageController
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

    public function overview(): Response
    {
        $data = $this->stats->overview();
        $data['title'] = 'Обзор';
        $data['pageTitle'] = 'Обзор';
        $data['pageSubtitle'] = 'Статистика проверок, ближайшие сроки и состояние мониторинга';
        $data['active'] = 'overview';
        return Response::html(View::render('pages/overview', $data));
    }

    public function check(): Response
    {
        $domainInput = trim((string) ($_GET['domain'] ?? $_POST['domain'] ?? ''));
        $error = null;
        $result = null;
        $alternatives = [];
        $statusCode = 200;

        if ($domainInput !== '') {
            try {
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                    Csrf::requireValid();
                }
                $result = $this->domains->check($domainInput, client_ip());
                $alternatives = $this->domains->alternatives($result['domain']);
            } catch (HttpException $e) {
                $error = $e->getMessage();
                $statusCode = $e->status;
            }
        }

        $data = [
            'title' => 'Проверить домен',
            'pageTitle' => 'Проверить домен',
            'pageSubtitle' => 'RDAP и WHOIS в реальном времени, DNS-записи и сохранение истории',
            'active' => 'check',
            'domainInput' => $domainInput,
            'result' => $result,
            'alternatives' => $alternatives,
            'error' => $error,
        ];
        return Response::html(View::render('pages/check', $data), $statusCode === 429 ? 429 : 200);
    }

    public function expiring(): Response
    {
        $filters = $_GET;
        $error = null;
        $result = [
            'items' => [],
            'total' => 0,
            'page' => 1,
            'per_page' => 50,
            'pages' => 1,
            'filters' => [
                'days' => 30, 'min_days' => 0, 'max_days' => 30, 'include_expired' => false,
                'tld' => '', 'status' => '', 'registrar' => 0, 'date_from' => null,
                'date_to' => null, 'sort' => 'expires_asc',
            ],
        ];
        try {
            $result = $this->domains->listExpiring($filters);
        } catch (HttpException $e) {
            $error = $e->getMessage();
        }

        $data = [
            'title' => 'Домен скоро закончится',
            'pageTitle' => 'Домен скоро закончится',
            'pageSubtitle' => 'Домены с приближающейся датой окончания регистрации',
            'active' => 'expiring',
            'result' => $result,
            'error' => $error,
            'tlds' => DB::fetchAll('SELECT tld FROM tlds ORDER BY tld'),
            'registrars' => $this->domains->registrarsWithDomains(),
            'periods' => [7, 14, 30, 60, 90],
            'feeds' => DB::fetchAll('SELECT * FROM expiring_feeds ORDER BY enabled DESC, name ASC'),
            'feedAutoEnabled' => (string) Settings::get('expiring_auto_enabled', '1') === '1',
            'feedInterval' => Settings::int('expiring_feed_interval_minutes', 360),
        ];
        return Response::html(View::render('pages/expiring', $data));
    }

    public function available(): Response
    {
        $zones = $this->short->zones();
        $enabled = array_map(static fn (array $row): string => strtolower((string) $row['tld']), $zones);

        $tld = strtolower(ltrim(trim((string) ($_GET['tld'] ?? '')), '.'));
        if ($tld === '' || !in_array($tld, $enabled, true)) {
            $tld = in_array('net', $enabled, true) ? 'net' : ($enabled[0] ?? 'com');
        }
        $length = (int) ($_GET['length'] ?? 5);
        if (!in_array($length, ShortDomainService::LENGTHS, true)) {
            $length = 5;
        }

        $scan = $this->short->scanFor($tld, $length);
        $results = $this->short->results($tld, $length, $_GET);

        return Response::html(View::render('pages/available', [
            'title' => 'Незанятые домены',
            'pageTitle' => 'Незанятые домены',
            'pageSubtitle' => 'Фоновый поиск свободных 3-, 4- и 5-символьных имён в выбранной зоне',
            'active' => 'available',
            'zones' => $zones,
            'tld' => $tld,
            'length' => $length,
            'lengths' => ShortDomainService::LENGTHS,
            'scan' => $scan,
            'results' => $results,
            'counts' => $this->short->counts($tld, $length),
            'activeScans' => $this->short->activeScans(),
            'scanEnabled' => (string) Settings::get('short_scan_enabled', '1') === '1',
        ]));
    }

    public function startAvailable(): Response
    {
        Csrf::requireValid();
        $tld = strtolower(ltrim(trim((string) ($_POST['tld'] ?? '')), '.'));
        $length = (int) ($_POST['length'] ?? 5);
        $mode = (string) ($_POST['mode'] ?? 'dns');

        try {
            $scan = $this->short->start($tld, $length, $mode);
            if (($scan['status'] ?? '') === 'completed') {
                Session::flash('success', 'Этот диапазон уже просканирован. Запустите повторный проход кнопкой «Начать заново».');
            } else {
                Session::flash(
                    'success',
                    'Сканирование .' . $scan['tld'] . ' (' . $scan['length'] . ' символов) выполняется в фоне.'
                );
            }
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }

        return Response::redirect($this->availableUrl($tld, $length));
    }

    public function controlAvailable(): Response
    {
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        $action = (string) ($_POST['action'] ?? '');
        $tld = strtolower(ltrim(trim((string) ($_POST['tld'] ?? '')), '.'));
        $length = (int) ($_POST['length'] ?? 5);

        try {
            $this->short->control($id, $action);
            $message = match ($action) {
                'pause' => 'Сканирование приостановлено.',
                'resume' => 'Сканирование продолжено.',
                'restart' => 'Сканирование начато заново.',
                default => 'Статус сканирования обновлён.',
            };
            Session::flash('success', $message);
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }

        return Response::redirect($this->availableUrl($tld, $length));
    }

    private function availableUrl(string $tld, int $length): string
    {
        $length = in_array($length, ShortDomainService::LENGTHS, true) ? $length : 5;
        $params = ['length' => $length];
        if (preg_match('/^[a-z0-9.-]+$/', $tld)) {
            $params = ['tld' => $tld] + $params;
        }
        return '/available?' . http_build_query($params);
    }

    public function domains(): Response
    {
        $data = [
            'title' => 'Мои домены',
            'pageTitle' => 'Мои домены',
            'pageSubtitle' => 'Избранные домены и быстрый доступ к истории',
            'active' => 'domains',
            'items' => $this->domains->watchlist(),
        ];
        return Response::html(View::render('pages/domains', $data));
    }

    public function history(): Response
    {
        $filters = $_GET;
        $result = ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => 50, 'pages' => 1];
        $error = null;
        try {
            $result = $this->domains->history($filters);
        } catch (HttpException $e) {
            $error = $e->getMessage();
        }
        $data = [
            'title' => 'История проверок',
            'pageTitle' => 'История проверок',
            'pageSubtitle' => 'Все обращения к RDAP, WHOIS и DNS с результатами и ошибками',
            'active' => 'history',
            'result' => $result,
            'error' => $error,
            'tlds' => DB::fetchAll('SELECT tld FROM tlds ORDER BY tld'),
            'sources' => DB::fetchAll(
                "SELECT DISTINCT source FROM domain_checks WHERE source IS NOT NULL AND source <> '' ORDER BY source"
            ),
        ];
        return Response::html(View::render('pages/history', $data));
    }

    public function sources(): Response
    {
        $data = [
            'title' => 'Источники данных',
            'pageTitle' => 'Источники данных',
            'pageSubtitle' => 'RDAP, WHOIS и публичные списки доменов для Domain Discovery',
            'active' => 'sources',
            'sources' => DB::fetchAll('SELECT * FROM sources ORDER BY is_discovery DESC, name ASC'),
        ];
        return Response::html(View::render('pages/sources', $data));
    }

    public function settings(): Response
    {
        $data = [
            'title' => 'Настройки',
            'pageTitle' => 'Настройки',
            'pageSubtitle' => 'Интервалы мониторинга, доменные зоны и состояние фонового обработчика',
            'active' => 'settings',
            'settings' => Settings::publicSettings(),
            'allSettings' => Settings::all(),
            'tlds' => DB::fetchAll('SELECT * FROM tlds ORDER BY tld'),
            'sourcesCount' => (int) (DB::fetch('SELECT COUNT(*) AS c FROM sources')['c'] ?? 0),
            'watchlistCount' => (int) (DB::fetch('SELECT COUNT(*) AS c FROM watchlist')['c'] ?? 0),
        ];
        return Response::html(View::render('pages/settings', $data));
    }

    public function domain(array $params): Response
    {
        $domain = (string) ($params['domain'] ?? '');
        try {
            $item = $this->domains->find($domain);
        } catch (HttpException $e) {
            throw HttpException::notFound($e->getMessage());
        }
        if ($item === null) {
            throw HttpException::notFound('Домен ещё не проверялся. Запустите проверку на главной странице.');
        }
        $data = [
            'title' => $item['domain'],
            'pageTitle' => $item['domain'],
            'pageSubtitle' => 'Подробная информация, DNS и история проверок',
            'active' => 'domain',
            'item' => $item,
            'alternatives' => $this->domains->alternatives($item['domain']),
        ];
        return Response::html(View::render('pages/domain', $data));
    }

    public function addWatchlist(): Response
    {
        Csrf::requireValid();
        $domain = (string) ($_POST['domain'] ?? '');
        $note = trim((string) ($_POST['note'] ?? ''));
        try {
            $this->domains->addWatchlist($domain, client_ip(), $note !== '' ? $note : null);
            Session::flash('success', 'Домен ' . $domain . ' добавлен в отслеживаемые.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/domains');
    }

    public function removeWatchlist(): Response
    {
        Csrf::requireValid();
        try {
            $this->domains->removeWatchlist((string) ($_POST['domain'] ?? ''));
            Session::flash('success', 'Домен удалён из избранного.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/domains');
    }

    public function health(): Response
    {
        $db = false;
        try {
            DB::fetch('SELECT 1 AS ok');
            $db = true;
        } catch (\Throwable) {
        }
        return Response::json([
            'ok' => $db,
            'database' => $db,
            'version' => Settings::get('app_version', '1.0.0'),
            'time' => now_iso(),
        ], $db ? 200 : 503);
    }
}
