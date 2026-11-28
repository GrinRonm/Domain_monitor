-- Performance tuning for faster domain checks and short-domain scans.

UPDATE settings SET value = '12', updated_at = datetime('now')
WHERE key = 'worker_batch_size' AND value = '3';

UPDATE settings SET value = '500', updated_at = datetime('now')
WHERE key = 'short_scan_batch_dns' AND value = '200';

UPDATE settings SET value = '25', updated_at = datetime('now')
WHERE key = 'short_scan_concurrency' AND value = '40';

UPDATE settings SET value = '15', updated_at = datetime('now')
WHERE key = 'short_scan_verify_batch' AND value = '5';
