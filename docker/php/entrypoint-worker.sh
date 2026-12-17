#!/usr/bin/env bash
set -euo pipefail

if [ -z "${APP_KEY:-}" ]; then
    export APP_KEY="$(php -r 'echo "base64:" . base64_encode(random_bytes(32));')"
fi

export APP_CONFIG_CACHE="/tmp/laravel-config.php"
export APP_ROUTES_CACHE="/tmp/laravel-routes.php"
export APP_EVENTS_CACHE="/tmp/laravel-events.php"
rm -f "${APP_CONFIG_CACHE}" "${APP_ROUTES_CACHE}" "${APP_EVENTS_CACHE}"

exec "$@"
