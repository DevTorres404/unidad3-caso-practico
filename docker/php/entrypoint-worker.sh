#!/usr/bin/env bash
set -euo pipefail

/usr/local/bin/ensure-vendor.sh

export APP_CONFIG_CACHE="/tmp/laravel-config.php"
export APP_ROUTES_CACHE="/tmp/laravel-routes.php"
export APP_EVENTS_CACHE="/tmp/laravel-events.php"
rm -f "${APP_CONFIG_CACHE}" "${APP_ROUTES_CACHE}" "${APP_EVENTS_CACHE}"

if [ -f "/var/www/html/artisan" ]; then
    exec "$@"
else
    echo "[worker-bootstrap] artisan not found yet for ${SERVICE_NAME:-worker}. Waiting for service scaffold..."
    exec tail -f /dev/null
fi
