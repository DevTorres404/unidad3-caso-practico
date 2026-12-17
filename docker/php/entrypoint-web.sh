#!/usr/bin/env bash
set -euo pipefail

if [ -z "${APP_KEY:-}" ]; then
    export APP_KEY="$(php -r 'echo "base64:" . base64_encode(random_bytes(32));')"
fi

mkdir -p \
    /tmp/nginx/client_body \
    /tmp/nginx/proxy \
    /tmp/nginx/fastcgi \
    /tmp/nginx/uwsgi \
    /tmp/nginx/scgi

export APP_CONFIG_CACHE="/tmp/laravel-config.php"
export APP_ROUTES_CACHE="/tmp/laravel-routes.php"
export APP_EVENTS_CACHE="/tmp/laravel-events.php"
rm -f "${APP_CONFIG_CACHE}" "${APP_ROUTES_CACHE}" "${APP_EVENTS_CACHE}"

if [ -f "/var/www/html/artisan" ] && [ -f "/var/www/html/vendor/autoload.php" ]; then
    php /var/www/html/artisan config:cache --no-interaction >/dev/null 2>&1 || true
    php /var/www/html/artisan route:cache --no-interaction >/dev/null 2>&1 || true
    php /var/www/html/artisan event:cache --no-interaction >/dev/null 2>&1 || true
fi

if [ "${AUTO_MIGRATE:-false}" = "true" ] && [ -f "/var/www/html/artisan" ]; then
    echo "[entrypoint-web] Running migrations (${AUTO_MIGRATE_CONNECTION:-pgsql_admin})..."
    php /var/www/html/artisan migrate --database="${AUTO_MIGRATE_CONNECTION:-pgsql_admin}" --force --no-interaction
fi

if [ "${AUTO_SEED:-false}" = "true" ] && [ -f "/var/www/html/artisan" ]; then
    echo "[entrypoint-web] Running idempotent seeder..."
    php /var/www/html/artisan db:seed --force --no-interaction
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
