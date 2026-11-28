<?php
declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\ApiController;
use App\Controllers\PageController;
use App\Support\HttpException;
use App\Support\Logger;
use App\Support\Response;
use App\Support\Router;
use App\Support\View;

require __DIR__ . '/../src/bootstrap.php';

$router = new Router();

// Public pages
$router->get('/', [PageController::class, 'overview']);
$router->get('/dashboard', [PageController::class, 'overview']);
$router->get('/check', [PageController::class, 'check']);
$router->post('/check', [PageController::class, 'check']);
$router->get('/expiring', [PageController::class, 'expiring']);
$router->get('/available', [PageController::class, 'available']);
$router->post('/available/start', [PageController::class, 'startAvailable']);
$router->post('/available/control', [PageController::class, 'controlAvailable']);
$router->get('/domains', [PageController::class, 'domains']);
$router->get('/history', [PageController::class, 'history']);
$router->get('/sources', [PageController::class, 'sources']);
$router->get('/settings', [PageController::class, 'settings']);
$router->get('/domain/{domain}', [PageController::class, 'domain']);
$router->get('/health', [PageController::class, 'health']);
$router->post('/watchlist/add', [PageController::class, 'addWatchlist']);
$router->post('/watchlist/remove', [PageController::class, 'removeWatchlist']);

// Public JSON API
$router->post('/api/domain/check', [ApiController::class, 'check']);
$router->get('/api/domain/{domain}', [ApiController::class, 'getDomain']);
$router->get('/api/domains', [ApiController::class, 'domains']);
$router->get('/api/domains/expiring', [ApiController::class, 'expiring']);
$router->get('/api/available/status', [ApiController::class, 'availableStatus']);
$router->get('/api/available/results', [ApiController::class, 'availableResults']);
$router->post('/api/available/start', [ApiController::class, 'startAvailable']);
$router->post('/api/available/control', [ApiController::class, 'controlAvailable']);
$router->get('/api/domain/{domain}/history', [ApiController::class, 'history']);
$router->get('/api/domain/{domain}/dns', [ApiController::class, 'dns']);
$router->post('/api/domain/{domain}/refresh', [ApiController::class, 'refresh']);
$router->get('/api/stats', [ApiController::class, 'stats']);
$router->get('/api/sources', [ApiController::class, 'sources']);
$router->get('/api/settings', [ApiController::class, 'settings']);
$router->post('/api/watchlist/{domain}', [ApiController::class, 'addWatchlist']);
$router->delete('/api/watchlist/{domain}', [ApiController::class, 'removeWatchlist']);

// Admin
$router->get('/admin/login', [AdminController::class, 'loginForm']);
$router->post('/admin/login', [AdminController::class, 'login']);
$router->post('/admin/logout', [AdminController::class, 'logout']);
$router->get('/admin', [AdminController::class, 'dashboard']);
$router->get('/admin/tlds', [AdminController::class, 'tlds']);
$router->post('/admin/tlds/save', [AdminController::class, 'saveTld']);
$router->post('/admin/tlds/toggle', [AdminController::class, 'toggleTld']);
$router->get('/admin/sources', [AdminController::class, 'sources']);
$router->post('/admin/sources/save', [AdminController::class, 'saveSource']);
$router->post('/admin/sources/toggle', [AdminController::class, 'toggleSource']);
$router->get('/admin/discovery', [AdminController::class, 'discovery']);
$router->post('/admin/discovery/start', [AdminController::class, 'startDiscovery']);
$router->post('/admin/discovery/cancel', [AdminController::class, 'cancelJob']);
$router->post('/admin/feeds/save', [AdminController::class, 'saveFeeds']);
$router->post('/admin/feeds/run', [AdminController::class, 'runFeed']);
$router->get('/admin/queue', [AdminController::class, 'queue']);
$router->post('/admin/queue/retry', [AdminController::class, 'retryQueue']);
$router->post('/admin/queue/cancel', [AdminController::class, 'cancelQueue']);
$router->post('/admin/queue/check', [AdminController::class, 'triggerCheck']);
$router->get('/admin/settings', [AdminController::class, 'settings']);
$router->post('/admin/settings/save', [AdminController::class, 'saveSettings']);
$router->get('/admin/watchlist', [AdminController::class, 'watchlist']);
$router->post('/admin/watchlist/add', [AdminController::class, 'addWatchlist']);
$router->post('/admin/watchlist/remove', [AdminController::class, 'removeWatchlist']);
$router->get('/admin/errors', [AdminController::class, 'errors']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (strtoupper($method) === 'HEAD') {
    // HEAD must behave like GET, but without a response body.
    $method = 'GET';
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) && $path !== '' ? $path : '/';

try {
    $response = $router->dispatch($method, $path);
    $response->send();
} catch (HttpException $e) {
    if ($e->status === 429 && isset($e->details['retry_after'])) {
        header('Retry-After: ' . (int) $e->details['retry_after']);
    }
    if (is_api_request()) {
        Response::json([
            'ok' => false,
            'error' => [
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'details' => $e->details,
            ],
        ], $e->status)->send();
    } else {
        try {
            $body = View::render('pages/error', [
                'title' => 'Ошибка ' . $e->status,
                'pageTitle' => 'Ошибка ' . $e->status,
                'pageSubtitle' => $e->getMessage(),
                'active' => '',
                'status' => $e->status,
                'message' => $e->getMessage(),
            ]);
            Response::html($body, $e->status)->send();
        } catch (\Throwable) {
            Response::html('<!doctype html><html lang="ru"><meta charset="utf-8"><title>Ошибка</title><body style="background:#0B0F19;color:#e5e7eb;font-family:sans-serif;padding:40px"><h1>' . e((string) $e->status) . '</h1><p>' . e($e->getMessage()) . '</p><a style="color:#818cf8" href="/">На главную</a></body></html>', $e->status)->send();
        }
    }
} catch (\Throwable $e) {
    Logger::error('Unhandled exception', [
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => substr($e->getTraceAsString(), 0, 3000),
    ]);
    if (is_api_request()) {
        Response::json([
            'ok' => false,
            'error' => ['code' => 'internal_error', 'message' => 'Внутренняя ошибка сервера.'],
        ], 500)->send();
    } else {
        try {
            $body = View::render('pages/error', [
                'title' => 'Ошибка сервера',
                'pageTitle' => 'Ошибка сервера',
                'pageSubtitle' => 'Не удалось обработать запрос',
                'active' => '',
                'status' => 500,
                'message' => 'Внутренняя ошибка сервера. Подробности записаны в журнал.',
            ]);
            Response::html($body, 500)->send();
        } catch (\Throwable) {
            Response::html('<!doctype html><html lang="ru"><meta charset="utf-8"><title>Ошибка</title><body style="background:#0B0F19;color:#e5e7eb;font-family:sans-serif;padding:40px"><h1>500</h1><p>Внутренняя ошибка сервера.</p><a style="color:#818cf8" href="/">На главную</a></body></html>', 500)->send();
        }
    }
}
