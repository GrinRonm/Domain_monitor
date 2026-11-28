<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\DomainService;
use App\Services\PythonClient;
use App\Services\StatsService;
use App\Support\Auth;
use App\Support\Csrf;
use App\Support\DB;
use App\Support\Env;
use App\Support\HttpException;
use App\Support\RateLimiter;
use App\Support\Response;
use App\Support\Session;
use App\Support\Settings;
use App\Support\Validator;
use App\Support\View;

final class AdminController
{
    private DomainService $domains;
    private StatsService $stats;

    public function __construct()
    {
        $this->domains = new DomainService();
        $this->stats = new StatsService();
    }

    public function loginForm(): Response
    {
        if (Auth::check()) {
            return Response::redirect('/admin');
        }
        $error = Session::get('login_error');
        Session::remove('login_error');
        return Response::html(View::render('admin/login', [
            'title' => 'Вход в админ-панель',
            'error' => $error,
        ], 'auth'));
    }

    public function login(): Response
    {
        Csrf::requireValid();
        $limit = Settings::int('admin_login_attempts', 10);
        $window = Settings::int('admin_login_window_minutes', 15) * 60;
        $rate = RateLimiter::hit('login:' . client_ip(), $limit, $window);
        if (!$rate['allowed']) {
            Session::flash('error', 'Слишком много попыток входа. Повторите через ' . $rate['retry_after'] . ' сек.');
            return Response::redirect('/admin/login');
        }

        $user = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if (!Auth::attempt($user, $password)) {
            Auth::audit('login_failed', 'user=' . $user);
            Session::set('login_error', 'Неверный логин или пароль.');
            return Response::redirect('/admin/login');
        }

        RateLimiter::reset('login:' . client_ip());
        Session::remove('login_error');
        Auth::audit('login_success');
        return Response::redirect('/admin');
    }

    public function logout(): Response
    {
        $this->guard();
        Csrf::requireValid();
        Auth::audit('logout');
        Auth::logout();
        return Response::redirect('/admin/login');
    }

    public function dashboard(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        $overview = $this->stats->overview();
        $dbPath = (string) Env::get('DB_PATH', '/data/domain_monitor.sqlite');
        $health = (new PythonClient())->health();
        $data = [
            'title' => 'Админ-панель',
            'pageTitle' => 'Админ-панель',
            'pageSubtitle' => 'Управление сервисом и состоянием фоновых задач',
            'active' => 'admin',
            'overview' => $overview,
            'queue' => $this->stats->queueCounts(),
            'jobs' => $this->stats->jobCounts(),
            'recentJobs' => DB::fetchAll(
                'SELECT j.*, s.name AS source_name FROM discovery_jobs j
                 LEFT JOIN sources s ON s.id = j.source_id
                 ORDER BY j.created_at DESC LIMIT 8'
            ),
            'audit' => DB::fetchAll('SELECT * FROM admin_audit ORDER BY created_at DESC LIMIT 15'),
            'pythonHealth' => $health,
            'dbSize' => is_file($dbPath) ? filesize($dbPath) : 0,
            'dbWritable' => is_writable(dirname($dbPath)),
            'workerHeartbeat' => Settings::get('worker_heartbeat'),
            'workerLastRun' => Settings::get('worker_last_run_at'),
            'lastDiscovery' => Settings::get('last_discovery_at'),
        ];
        return Response::html(View::render('admin/dashboard', $data));
    }

    public function tlds(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        $edit = null;
        $editId = (int) ($_GET['edit'] ?? 0);
        if ($editId > 0) {
            $edit = DB::fetch('SELECT * FROM tlds WHERE id = :id', ['id' => $editId]);
        }
        return Response::html(View::render('admin/tlds', [
            'title' => 'Доменные зоны',
            'pageTitle' => 'Доменные зоны',
            'pageSubtitle' => 'RDAP/WHOIS-адаптеры и поддержка новых TLD',
            'active' => 'admin',
            'items' => DB::fetchAll(
                'SELECT t.*,
                        (SELECT COUNT(*) FROM domains d WHERE d.tld = t.tld) AS domains_count
                 FROM tlds t ORDER BY t.tld'
            ),
            'edit' => $edit,
        ]));
    }

    public function saveTld(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        try {
            $tld = Validator::tld((string) ($_POST['tld'] ?? ''));
            $rdap = trim((string) ($_POST['rdap_url'] ?? ''));
            $rdapUrl = $rdap === '' ? null : Validator::publicUrl($rdap, 'RDAP URL');
            $whois = trim((string) ($_POST['whois_server'] ?? ''));
            $whoisServer = $whois === '' ? null : Validator::hostname($whois, 'WHOIS-сервер');
            $enabled = isset($_POST['enabled']) ? 1 : 0;
            $now = now_iso();

            $duplicate = DB::fetch('SELECT id FROM tlds WHERE tld = :tld', ['tld' => $tld]);
            if ($duplicate !== null && (int) $duplicate['id'] !== $id) {
                throw HttpException::validation('Такая доменная зона уже существует.');
            }

            $params = [
                'tld' => $tld,
                'rdap_url' => $rdapUrl,
                'whois_server' => $whoisServer,
                'enabled' => $enabled,
                'now' => $now,
            ];
            if ($id > 0) {
                DB::execute(
                    'UPDATE tlds SET tld = :tld, rdap_url = :rdap_url, whois_server = :whois_server,
                        enabled = :enabled, updated_at = :now WHERE id = :id',
                    $params + ['id' => $id]
                );
                Auth::audit('tld_updated', $tld);
                Session::flash('success', 'Доменная зона обновлена.');
            } else {
                DB::execute(
                    'INSERT INTO tlds (tld, rdap_url, whois_server, enabled, created_at, updated_at)
                     VALUES (:tld, :rdap_url, :whois_server, :enabled, :now, :now)',
                    $params
                );
                Auth::audit('tld_created', $tld);
                Session::flash('success', 'Доменная зона добавлена.');
            }
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        } catch (\PDOException $e) {
            Session::flash('error', 'Не удалось сохранить доменную зону: ' . $e->getMessage());
        }
        return Response::redirect('/admin/tlds');
    }

    public function toggleTld(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        DB::execute(
            'UPDATE tlds SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at = :now WHERE id = :id',
            ['now' => now_iso(), 'id' => $id]
        );
        Auth::audit('tld_toggled', 'id=' . $id);
        Session::flash('success', 'Статус доменной зоны изменён.');
        return Response::redirect('/admin/tlds');
    }

    public function sources(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        $edit = null;
        $editId = (int) ($_GET['edit'] ?? 0);
        if ($editId > 0) {
            $edit = DB::fetch('SELECT * FROM sources WHERE id = :id', ['id' => $editId]);
        }
        return Response::html(View::render('admin/sources', [
            'title' => 'Источники данных',
            'pageTitle' => 'Источники данных',
            'pageSubtitle' => 'RDAP, WHOIS и Discovery-источники',
            'active' => 'admin',
            'items' => DB::fetchAll('SELECT * FROM sources ORDER BY is_discovery DESC, name'),
            'edit' => $edit,
        ]));
    }

    public function saveSource(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        try {
            $name = trim((string) ($_POST['name'] ?? ''));
            if ($name === '' || strlen($name) > 120) {
                throw HttpException::validation('Укажите название источника (до 120 символов).');
            }
            $type = (string) ($_POST['type'] ?? '');
            if (!in_array($type, ['rdap', 'whois', 'dataset', 'list', 'custom'], true)) {
                throw HttpException::validation('Некорректный тип источника.');
            }
            $urlInput = trim((string) ($_POST['url'] ?? ''));
            $url = $urlInput === '' ? null : Validator::publicUrl($urlInput, 'URL источника');
            if ($url === null && in_array($type, ['dataset', 'list'], true)) {
                throw HttpException::validation('Для источника данных требуется URL.');
            }
            $description = trim((string) ($_POST['description'] ?? ''));
            $enabled = isset($_POST['enabled']) ? 1 : 0;
            $isDiscovery = isset($_POST['is_discovery']) ? 1 : 0;
            $config = Validator::jsonObject($_POST['config'] ?? null, 'Config');
            $now = now_iso();

            $duplicate = DB::fetch('SELECT id FROM sources WHERE name = :name', ['name' => $name]);
            if ($duplicate !== null && (int) $duplicate['id'] !== $id) {
                throw HttpException::validation('Источник с таким названием уже существует.');
            }

            if ($id > 0) {
                DB::execute(
                    'UPDATE sources SET name = :name, type = :type, url = :url, description = :description,
                        enabled = :enabled, is_discovery = :is_discovery, config = :config, updated_at = :now
                     WHERE id = :id',
                    [
                        'name' => $name, 'type' => $type, 'url' => $url, 'description' => $description,
                        'enabled' => $enabled, 'is_discovery' => $isDiscovery, 'config' => $config,
                        'now' => $now, 'id' => $id,
                    ]
                );
                Auth::audit('source_updated', $name);
                Session::flash('success', 'Источник обновлён.');
            } else {
                DB::execute(
                    'INSERT INTO sources (name, type, url, description, enabled, is_discovery, config, created_at, updated_at)
                     VALUES (:name, :type, :url, :description, :enabled, :is_discovery, :config, :now, :now)',
                    [
                        'name' => $name, 'type' => $type, 'url' => $url, 'description' => $description,
                        'enabled' => $enabled, 'is_discovery' => $isDiscovery, 'config' => $config, 'now' => $now,
                    ]
                );
                Auth::audit('source_created', $name);
                Session::flash('success', 'Источник добавлен.');
            }
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        } catch (\PDOException $e) {
            Session::flash('error', 'Не удалось сохранить источник: ' . $e->getMessage());
        }
        return Response::redirect('/admin/sources');
    }

    public function toggleSource(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        DB::execute(
            'UPDATE sources SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at = :now WHERE id = :id',
            ['now' => now_iso(), 'id' => $id]
        );
        Auth::audit('source_toggled', 'id=' . $id);
        Session::flash('success', 'Статус источника изменён.');
        return Response::redirect('/admin/sources');
    }

    public function discovery(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        return Response::html(View::render('admin/discovery', [
            'title' => 'Domain Discovery',
            'pageTitle' => 'Domain Discovery',
            'pageSubtitle' => 'Загрузка кандидатов из публичных списков и их проверка',
            'active' => 'admin',
            'sources' => DB::fetchAll('SELECT * FROM sources WHERE is_discovery = 1 ORDER BY name'),
            'jobs' => DB::fetchAll(
                'SELECT j.*, s.name AS source_name FROM discovery_jobs j
                 LEFT JOIN sources s ON s.id = j.source_id
                 ORDER BY j.created_at DESC LIMIT 100'
            ),
            'defaultLimit' => Settings::int('discovery_default_limit', 1000),
            'defaultCheckLimit' => Settings::int('discovery_check_limit', 20),
            'feeds' => DB::fetchAll('SELECT * FROM expiring_feeds ORDER BY enabled DESC, name ASC'),
            'feedAutoEnabled' => (string) Settings::get('expiring_auto_enabled', '1') === '1',
            'feedDefaultLimit' => Settings::int('expiring_feed_limit', 2000),
            'feedCheckLimit' => Settings::int('expiring_feed_check_limit', 50),
        ]));
    }

    public function saveFeeds(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        try {
            if (isset($_POST['update_auto'])) {
                Settings::set('expiring_auto_enabled', isset($_POST['auto_enabled']) ? '1' : '0');
            }

            $submitted = $_POST['feeds'] ?? [];
            if (!is_array($submitted)) {
                $submitted = [];
            }

            foreach ($submitted as $id => $data) {
                $feedId = (int) $id;
                $feed = DB::fetch('SELECT * FROM expiring_feeds WHERE id = :id', ['id' => $feedId]);
                if ($feed === null) {
                    continue;
                }
                $interval = Validator::intInRange(
                    $data['interval_minutes'] ?? $feed['interval_minutes'],
                    5,
                    10080,
                    'Интервал ленты'
                );
                $limit = Validator::intInRange(
                    $data['limit'] ?? 2000,
                    50,
                    100000,
                    'Лимит доменов ленты'
                );
                $config = json_decode((string) ($feed['config'] ?? '{}'), true);
                if (!is_array($config)) {
                    $config = [];
                }
                $config['limit'] = $limit;

                DB::execute(
                    'UPDATE expiring_feeds SET enabled = :enabled, interval_minutes = :interval,
                        config = :config, updated_at = :now WHERE id = :id',
                    [
                        'enabled' => isset($data['enabled']) ? 1 : 0,
                        'interval' => $interval,
                        'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'now' => now_iso(),
                        'id' => $feedId,
                    ]
                );
            }

            if (isset($_POST['feed_check_limit'])) {
                Settings::set('expiring_feed_check_limit', (string) Validator::intInRange(
                    $_POST['feed_check_limit'],
                    0,
                    1000,
                    'Немедленных проверок из ленты'
                ));
            }

            Auth::audit('expiring_feeds_updated');
            Session::flash('success', 'Настройки автоматических лент сохранены.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/admin/discovery');
    }

    public function runFeed(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        DB::execute(
            'UPDATE expiring_feeds SET last_run_at = NULL, updated_at = :now WHERE id = :id',
            ['now' => now_iso(), 'id' => $id]
        );
        Auth::audit('expiring_feed_queued', 'feed=' . $id);
        Session::flash('success', 'Лента будет загружена в ближайшем цикле обработчика.');
        return Response::redirect('/admin/discovery');
    }

    public function startDiscovery(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        try {
            $sourceId = (int) ($_POST['source_id'] ?? 0);
            $source = DB::fetch('SELECT * FROM sources WHERE id = :id AND enabled = 1 AND is_discovery = 1', ['id' => $sourceId]);
            if ($source === null) {
                throw HttpException::validation('Выберите включённый Discovery-источник.');
            }
            $limit = Validator::intInRange($_POST['limit'] ?? 1000, 1, 100000, 'Лимит доменов');
            $checkLimit = Validator::intInRange($_POST['check_limit'] ?? 20, 0, 1000, 'Лимит немедленной проверки');
            $params = json_encode([
                'limit' => $limit,
                'check_limit' => $checkLimit,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $id = DB::insert(
                'INSERT INTO discovery_jobs (source_id, status, params, created_at)
                 VALUES (:source_id, \'pending\', :params, :created_at)',
                ['source_id' => $sourceId, 'params' => $params, 'created_at' => now_iso()]
            );
            Auth::audit('discovery_started', 'job=' . $id . ' source=' . $source['name']);
            Session::flash('success', 'Задание Discovery поставлено в очередь. Обработчик подхватит его в ближайшем цикле.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/admin/discovery');
    }

    public function cancelJob(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        DB::execute(
            "UPDATE discovery_jobs SET status = 'cancelled', finished_at = :now
             WHERE id = :id AND status IN ('pending', 'running')",
            ['now' => now_iso(), 'id' => $id]
        );
        Auth::audit('discovery_cancelled', 'job=' . $id);
        Session::flash('success', 'Задание отменено (если оно ещё не завершилось).');
        return Response::redirect('/admin/discovery');
    }

    public function queue(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        return Response::html(View::render('admin/queue', [
            'title' => 'Очередь задач',
            'pageTitle' => 'Очередь задач',
            'pageSubtitle' => 'Ручные проверки, повторные попытки и ошибки обработчика',
            'active' => 'admin',
            'items' => DB::fetchAll(
                'SELECT q.*, d.domain, d.status AS domain_status FROM check_queue q
                 JOIN domains d ON d.id = q.domain_id
                 ORDER BY CASE q.status WHEN \'running\' THEN 1 WHEN \'pending\' THEN 2 ELSE 3 END,
                          q.priority ASC, q.available_at ASC, q.id DESC LIMIT 300'
            ),
            'counts' => $this->stats->queueCounts(),
        ]));
    }

    public function retryQueue(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        DB::execute(
            "UPDATE check_queue SET status = 'pending', attempts = 0, available_at = :now,
                last_error = NULL, updated_at = :now WHERE id = :id",
            ['now' => now_iso(), 'id' => $id]
        );
        Auth::audit('queue_retry', 'queue=' . $id);
        Session::flash('success', 'Задача возвращена в очередь.');
        return Response::redirect('/admin/queue');
    }

    public function cancelQueue(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $id = (int) ($_POST['id'] ?? 0);
        DB::execute(
            "UPDATE check_queue SET status = 'cancelled', updated_at = :now WHERE id = :id AND status IN ('pending', 'running')",
            ['now' => now_iso(), 'id' => $id]
        );
        Auth::audit('queue_cancelled', 'queue=' . $id);
        Session::flash('success', 'Задача отменена.');
        return Response::redirect('/admin/queue');
    }

    public function triggerCheck(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        try {
            $domain = (string) ($_POST['domain'] ?? '');
            $item = $this->domains->check($domain, client_ip());
            Auth::audit('domain_checked_manually', $item['domain']);
            Session::flash('success', 'Проверка ' . $item['domain'] . ' завершена: ' . status_label($item['status']) . '.');
            return Response::redirect('/domain/' . rawurlencode($item['domain']));
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
            return Response::redirect('/admin/queue');
        }
    }

    public function settings(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        return Response::html(View::render('admin/settings', [
            'title' => 'Настройки системы',
            'pageTitle' => 'Настройки системы',
            'pageSubtitle' => 'Интервалы мониторинга, лимиты и параметры адаптеров',
            'active' => 'admin',
            'settings' => Settings::all(),
        ]));
    }

    public function saveSettings(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        $numeric = [
            'monitor_interval_gt90_days' => [0.1, 365, 'Интервал > 90 дней'],
            'monitor_interval_30_90_days' => [0.1, 365, 'Интервал 30–90 дней'],
            'monitor_interval_7_30_days' => [0.1, 365, 'Интервал 7–30 дней'],
            'monitor_interval_lt7_days' => [0.02, 30, 'Интервал < 7 дней'],
            'monitor_interval_expired_days' => [0.1, 365, 'Интервал для истёкших'],
            'monitor_interval_unknown_hours' => [0.5, 720, 'Интервал для неизвестных'],
            'monitor_interval_available_days' => [0.1, 365, 'Интервал для свободных'],
            'expiry_warning_days' => [1, 365, 'Порог «скоро истекает»'],
            'check_retry_base_minutes' => [1, 1440, 'База задержки повторов'],
            'check_retry_max_attempts' => [1, 20, 'Максимум попыток'],
            'worker_poll_seconds' => [5, 3600, 'Опрос очереди'],
            'worker_batch_size' => [1, 50, 'Размер пакета'],
            'discovery_default_limit' => [1, 100000, 'Лимит Discovery по умолчанию'],
            'discovery_check_limit' => [0, 1000, 'Немедленных проверок после Discovery'],
            'rate_limit_check_per_minute' => [1, 600, 'Лимит проверок в минуту'],
            'rate_limit_api_per_minute' => [1, 2000, 'Лимит API в минуту'],
            'admin_login_attempts' => [1, 100, 'Попыток входа'],
            'admin_login_window_minutes' => [1, 1440, 'Окно попыток входа'],
            'rdap_timeout_seconds' => [1, 60, 'Таймаут RDAP'],
            'whois_timeout_seconds' => [1, 60, 'Таймаут WHOIS'],
            'dns_timeout_seconds' => [1, 30, 'Таймаут DNS'],
        ];
        try {
            foreach ($numeric as $key => [$min, $max, $label]) {
                if (!array_key_exists($key, $_POST)) {
                    continue;
                }
                $value = Validator::floatInRange($_POST[$key], (float) $min, (float) $max, $label);
                Settings::set($key, rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.'));
            }
            Settings::set('monitor_enabled', isset($_POST['monitor_enabled']) ? '1' : '0');
            Settings::set('monitor_paused', isset($_POST['monitor_paused']) ? '1' : '0');
            Auth::audit('settings_updated');
            Session::flash('success', 'Настройки сохранены.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/admin/settings');
    }

    public function watchlist(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        return Response::html(View::render('admin/watchlist', [
            'title' => 'Отслеживаемые домены',
            'pageTitle' => 'Отслеживаемые домены',
            'pageSubtitle' => 'Watchlist и управление мониторингом',
            'active' => 'admin',
            'items' => $this->domains->watchlist(),
        ]));
    }

    public function addWatchlist(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        try {
            $this->domains->addWatchlist((string) ($_POST['domain'] ?? ''), client_ip(), trim((string) ($_POST['note'] ?? '')) ?: null);
            Auth::audit('watchlist_added', (string) ($_POST['domain'] ?? ''));
            Session::flash('success', 'Домен добавлен в watchlist.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/admin/watchlist');
    }

    public function removeWatchlist(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        Csrf::requireValid();
        try {
            $this->domains->removeWatchlist((string) ($_POST['domain'] ?? ''));
            Auth::audit('watchlist_removed', (string) ($_POST['domain'] ?? ''));
            Session::flash('success', 'Домен удалён из watchlist.');
        } catch (HttpException $e) {
            Session::flash('error', $e->getMessage());
        }
        return Response::redirect('/admin/watchlist');
    }

    public function errors(): Response
    {
        if ($response = $this->guard()) {
            return $response;
        }
        return Response::html(View::render('admin/errors', [
            'title' => 'Ошибки',
            'pageTitle' => 'Ошибки и сбои',
            'pageSubtitle' => 'Последние технические ошибки проверок, задач и источников',
            'active' => 'admin',
            'checkErrors' => DB::fetchAll(
                'SELECT c.*, d.domain FROM domain_checks c JOIN domains d ON d.id = c.domain_id
                 WHERE c.success = 0 ORDER BY c.checked_at DESC LIMIT 100'
            ),
            'domainErrors' => DB::fetchAll(
                'SELECT domain, tld, status, last_error, last_checked_at, consecutive_failures
                 FROM domains WHERE last_error IS NOT NULL ORDER BY last_checked_at DESC LIMIT 100'
            ),
            'jobErrors' => DB::fetchAll(
                'SELECT j.*, s.name AS source_name FROM discovery_jobs j
                 LEFT JOIN sources s ON s.id = j.source_id
                 WHERE j.status = \'failed\' OR j.error IS NOT NULL
                 ORDER BY j.created_at DESC LIMIT 100'
            ),
            'sourceErrors' => DB::fetchAll(
                'SELECT name, type, last_error, last_run_at FROM sources WHERE last_error IS NOT NULL ORDER BY last_run_at DESC'
            ),
        ]));
    }

    private function guard(): ?Response
    {
        if (!Auth::check()) {
            if (is_api_request()) {
                throw HttpException::unauthorized();
            }
            return Response::redirect('/admin/login');
        }
        return null;
    }
}
