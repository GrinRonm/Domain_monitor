#!/bin/sh
set -eu

mkdir -p "${SESSION_PATH:-/data/sessions}" 2>/dev/null || true

echo "[php] running database migrations"
php /var/www/app/bin/migrate.php

echo "[php] starting php-fpm"
exec php-fpm -F
