<?php
declare(strict_types=1);

namespace App\Support;

use PDO;
use PDOException;

final class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $path = Env::get('DB_PATH', '/data/domain_monitor.sqlite');
        $dir = dirname((string) $path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 15000');
            $pdo->exec('PRAGMA temp_store = MEMORY');
            self::$pdo = $pdo;
        } catch (PDOException $e) {
            throw new \RuntimeException('Не удалось открыть базу данных: ' . $e->getMessage(), 0, $e);
        }

        return self::$pdo;
    }

    public static function fetch(string $sql, array $params = []): ?array
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        self::execute($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    public static function beginImmediate(): void
    {
        self::pdo()->exec('BEGIN IMMEDIATE');
    }

    public static function commit(): void
    {
        self::pdo()->exec('COMMIT');
    }

    public static function rollback(): void
    {
        try {
            self::pdo()->exec('ROLLBACK');
        } catch (\Throwable) {
            // Nothing to roll back.
        }
    }

    public static function transaction(callable $callback): mixed
    {
        self::beginImmediate();
        try {
            $result = $callback(self::pdo());
            self::commit();
            return $result;
        } catch (\Throwable $e) {
            self::rollback();
            throw $e;
        }
    }
}
