#!/usr/bin/env bash
set -euo pipefail

/usr/local/bin/ensure-vendor.sh

if [ -f "/var/www/html/artisan" ]; then
    exec "$@"
else
    echo "[worker-bootstrap] artisan not found yet for ${SERVICE_NAME:-worker}. Waiting for service scaffold..."
    exec tail -f /dev/null
fi
