#!/usr/bin/env bash
set -euo pipefail

if [ -f "/var/www/html/composer.json" ]; then
    mkdir -p /var/www/html/vendor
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
fi
