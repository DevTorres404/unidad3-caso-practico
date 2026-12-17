#!/bin/sh
set -eu

if [ "${1:-}" = "rabbitmq-server" ]; then
    if [ -z "${RABBITMQ_DEFAULT_USER:-}" ]; then
        echo "error: RABBITMQ_DEFAULT_USER must be set and non-empty" >&2
        exit 1
    fi

    if [ -z "${RABBITMQ_DEFAULT_PASS:-}" ]; then
        echo "error: RABBITMQ_DEFAULT_PASS must be set and non-empty" >&2
        exit 1
    fi

    export RABBITMQ_DEFAULT_VHOST="${RABBITMQ_DEFAULT_VHOST:-/}"

    python3 - <<'PY'
import base64
import grp
import hashlib
import json
import os
import pwd
import tempfile

user = os.environ["RABBITMQ_DEFAULT_USER"]
password = os.environ["RABBITMQ_DEFAULT_PASS"]
vhost = os.environ.get("RABBITMQ_DEFAULT_VHOST") or "/"

with open("/etc/rabbitmq/definitions.json", "r", encoding="utf-8") as src:
    definitions = json.load(src)

salt = os.urandom(4)
digest = hashlib.sha256(salt + password.encode("utf-8")).digest()
password_hash = base64.b64encode(salt + digest).decode("ascii")

definitions["users"] = [
    {
        "name": user,
        "password_hash": password_hash,
        "hashing_algorithm": "rabbit_password_hashing_sha256",
        "tags": ["administrator"],
    }
]
definitions["vhosts"] = [{"name": vhost}]
definitions["permissions"] = [
    {
        "user": user,
        "vhost": vhost,
        "configure": ".*",
        "write": ".*",
        "read": ".*",
    }
]

for section in ("exchanges", "queues", "bindings"):
    for item in definitions.get(section, []):
        if isinstance(item, dict) and "vhost" in item:
            item["vhost"] = vhost

target_path = "/tmp/definitions.json"
fd, staging_path = tempfile.mkstemp(prefix=".definitions-", suffix=".json", dir="/tmp")
try:
    with os.fdopen(fd, "w", encoding="utf-8", newline="\n") as dst:
        json.dump(definitions, dst, indent=2)
        dst.write("\n")

    os.chmod(staging_path, 0o600)
    if os.geteuid() == 0:
        rmq_uid = pwd.getpwnam("rabbitmq").pw_uid
        rmq_gid = grp.getgrnam("rabbitmq").gr_gid
        os.chown(staging_path, rmq_uid, rmq_gid)

    os.replace(staging_path, target_path)
except Exception:
    if os.path.exists(staging_path):
        os.unlink(staging_path)
    raise
PY
fi

exec /usr/local/bin/docker-entrypoint.sh "$@"
