<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Support\DB;
use App\Support\Env;

$dbPath = (string) Env::get('DB_PATH', '/data/domain_monitor.sqlite');
$dir = dirname($dbPath);
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create database directory: {$dir}\n");
    exit(1);
}

try {
    $pdo = DB::pdo();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            version TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL
        )'
    );

    $applied = [];
    foreach ($pdo->query('SELECT version FROM schema_migrations') as $row) {
        $applied[$row['version']] = true;
    }

    $files = glob(BASE_PATH . '/../database/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);
    $count = 0;

    foreach ($files as $file) {
        $version = basename($file);
        if (isset($applied[$version])) {
            continue;
        }
        $sql = file_get_contents($file);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException('Empty migration: ' . $version);
        }
        echo "Applying {$version}...\n";
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec($sql);
            $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)');
            $stmt->execute(['version' => $version, 'applied_at' => gmdate('Y-m-d\TH:i:s\Z')]);
            $pdo->exec('COMMIT');
            $count++;
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    $integrity = $pdo->query('PRAGMA quick_check')->fetchColumn();
    if ($integrity !== 'ok') {
        fwrite(STDERR, "SQLite quick_check failed: {$integrity}\n");
        exit(1);
    }

    echo $count === 0 ? "Database is up to date.\n" : "Applied {$count} migration(s).\n";
    echo "Database: {$dbPath}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
