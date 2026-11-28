<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Services\DomainService;
use App\Support\HttpException;

$domain = $argv[1] ?? '';
if ($domain === '') {
    fwrite(STDERR, "Usage: php bin/check.php example.com\n");
    exit(1);
}

try {
    $service = new DomainService();
    $item = $service->check($domain, '127.0.0.1');
    echo json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} catch (HttpException $e) {
    fwrite(STDERR, 'Check failed: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Check failed: ' . $e->getMessage() . "\n");
    exit(1);
}
