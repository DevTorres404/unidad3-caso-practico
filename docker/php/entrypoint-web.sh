#!/usr/bin/env bash
set -euo pipefail

/usr/local/bin/ensure-vendor.sh

# Isolate container caches in /tmp so workers/schedulers sharing the host bind-mount
# never load web-specific cached config, and clean up any legacy host cache files.
rm -f \
    /var/www/html/bootstrap/cache/config.php \
    /var/www/html/bootstrap/cache/routes-v7.php \
    /var/www/html/bootstrap/cache/events.php

export APP_CONFIG_CACHE="/tmp/laravel-config.php"
export APP_ROUTES_CACHE="/tmp/laravel-routes.php"
export APP_EVENTS_CACHE="/tmp/laravel-events.php"

if [ -f "/var/www/html/artisan" ] && [ -f "/var/www/html/vendor/autoload.php" ]; then
    php /var/www/html/artisan config:cache --no-interaction >/dev/null 2>&1 || true
    php /var/www/html/artisan route:cache --no-interaction >/dev/null 2>&1 || true
    php /var/www/html/artisan event:cache --no-interaction >/dev/null 2>&1 || true
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
