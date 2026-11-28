<?php
declare(strict_types=1);

use App\Support\Env;
use App\Support\Session;

define('BASE_PATH', dirname(__DIR__));
define('PROJECT_PATH', dirname(BASE_PATH));

require BASE_PATH . '/src/Support/Env.php';
Env::load(PROJECT_PATH . '/.env');

$timezone = Env::get('APP_TIMEZONE', 'Europe/Moscow');
date_default_timezone_set($timezone ?? 'UTC');
ini_set('display_errors', Env::bool('APP_DEBUG', false) ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', 'php://stderr');
error_reporting(E_ALL);

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = BASE_PATH . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require BASE_PATH . '/src/helpers.php';

if (PHP_SAPI !== 'cli') {
    Session::start();
}
