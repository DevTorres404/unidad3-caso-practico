#!/usr/bin/env bash
set -euo pipefail

if [ -f "/var/www/html/composer.json" ]; then
    mkdir -p \
        /var/www/html/bootstrap/cache \
        /var/www/html/storage/app/private \
        /var/www/html/storage/app/public \
        /var/www/html/storage/framework/cache/data \
        /var/www/html/storage/framework/sessions \
        /var/www/html/storage/framework/testing \
        /var/www/html/storage/framework/views \
        /var/www/html/storage/logs \
        /var/www/html/vendor

    chmod -R ug+rwX /var/www/html/bootstrap/cache /var/www/html/storage 2>/dev/null || true
    chown -R www-data:www-data /var/www/html/bootstrap/cache /var/www/html/storage 2>/dev/null || true

    LOCK_HASH=""
    if [ -f "/var/www/html/composer.lock" ]; then
        LOCK_HASH="$(sha256sum /var/www/html/composer.lock | awk '{print $1}')"
    fi
    CURRENT_HASH="$(cat /var/www/html/vendor/.lock-hash 2>/dev/null || true)"
    if [ ! -f "/var/www/html/vendor/autoload.php" ] || [ "${LOCK_HASH}" != "${CURRENT_HASH}" ]; then
        flock /var/www/html/vendor/.composer.lock bash -c '
            set -euo pipefail
            LOCK_HASH="$1"
            CURRENT_HASH="$(cat /var/www/html/vendor/.lock-hash 2>/dev/null || true)"
            if [ ! -f "/var/www/html/vendor/autoload.php" ] || [ "${LOCK_HASH}" != "${CURRENT_HASH}" ]; then
                echo "[bootstrap] Hydrating native Linux vendor volume..."
                composer install --no-interaction --prefer-dist --optimize-autoloader --no-progress
                printf "%s" "${LOCK_HASH}" > /var/www/html/vendor/.lock-hash
            fi
        ' _ "${LOCK_HASH}"
    fi

    if [ -f "/var/www/html/artisan" ] && [ -f "/var/www/html/vendor/autoload.php" ]; then
        flock /var/www/html/vendor/.env.lock bash -c '
            set -euo pipefail
            if [ ! -f "/var/www/html/.env" ] && [ -f "/var/www/html/.env.example" ]; then
                cp /var/www/html/.env.example /var/www/html/.env
            fi
            if [ -z "${APP_KEY:-}" ] && [ -f "/var/www/html/.env" ] && ! grep -qE "^APP_KEY=.+" /var/www/html/.env; then
                php /var/www/html/artisan key:generate --force --no-interaction >/dev/null 2>&1 || true
            fi
        '
    fi
fi
