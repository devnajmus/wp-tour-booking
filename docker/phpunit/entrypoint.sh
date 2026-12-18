#!/usr/bin/env bash
# Entry point of the `phpunit` service.
#   docker compose run --rm phpunit                       -> PHPUnit suite
#   docker compose run --rm phpunit vendor/bin/phpunit --filter Foo
#   docker compose run --rm phpunit php tests/adversarial/run.php
set -euo pipefail
cd /repo

if [[ ! -f vendor/autoload.php || composer.json -nt vendor/autoload.php ]]; then
	echo "[phpunit] installing dev dependencies"
	if ! composer install --no-interaction --no-progress --prefer-dist --quiet; then
		echo "[phpunit] composer install failed; re-running verbosely:" >&2
		composer install --no-interaction --no-progress --prefer-dist >&2
		exit 1
	fi
fi

# The test database is created by docker/db-init.sql on a fresh volume; recreate it
# if it was dropped (the app user is granted CREATE on this database name).
php -r '
$db = @new mysqli("db", getenv("WORDPRESS_DB_USER"), getenv("WORDPRESS_DB_PASSWORD"));
if ($db->connect_errno) { fwrite(STDERR, "[phpunit] cannot connect to db\n"); exit(1); }
$db->query("CREATE DATABASE IF NOT EXISTS `wordpress_test` CHARACTER SET utf8mb4");
'

if [[ $# -eq 0 ]]; then
	exec vendor/bin/phpunit
fi
exec "$@"
