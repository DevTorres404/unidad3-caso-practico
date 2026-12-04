#!/usr/bin/env bash
set -euo pipefail

/usr/local/bin/ensure-vendor.sh

if [ -f "/var/www/html/artisan" ] && [ -f "/var/www/html/vendor/autoload.php" ]; then
    php /var/www/html/artisan config:cache --no-interaction >/dev/null 2>&1 || true
    php /var/www/html/artisan route:cache --no-interaction >/dev/null 2>&1 || true
    php /var/www/html/artisan event:cache --no-interaction >/dev/null 2>&1 || true
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
