#!/bin/sh
# Mock supplier container: initialise (schema, credentials, seed), then run the
# background notifier and the HTTP API (PHP's built-in server with several workers, so
# concurrent requests from different agencies really run in parallel).
set -eu

mkdir -p /data /secrets/agency /secrets/sim
php /app/init.php

# Files written above belong to root; the server runs as www-data (uid 33).
chown -R 33:33 /data /secrets/sim
chown 33:33 /secrets/agency
chmod 0750 /secrets/agency /secrets/sim

DROP="setpriv --reuid=33 --regid=33 --clear-groups"
$DROP php /app/notifier.php &
exec $DROP env PHP_CLI_SERVER_WORKERS="${SUPPLIER_WORKERS:-8}" php -d variables_order=EGPCS -S 0.0.0.0:8080 /app/index.php
