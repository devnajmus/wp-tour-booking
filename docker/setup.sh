#!/usr/bin/env bash
# Idempotent provisioning for the local environment. Safe to run any number of times:
#   docker compose run --rm setup
#
# Although docker-compose gates this container on db/wordpress health checks, the
# script still verifies readiness itself (bounded) so it never hangs and always
# fails loudly with a non-zero exit code.
#
# Never print credentials here: output ends up in CI logs and transcripts.
# Local demo access is documented in RUN.md.
set -euo pipefail

# --url gives WP-CLI an HTTP_HOST (avoids core's wp_guess_url() warning during install).
WP="wp --path=/var/www/html --url=${WP_URL}"
log() { printf '[setup] %s\n' "$*"; }
fail() { printf '[setup] ERROR: %s\n' "$*" >&2; exit 1; }

tries="${SETUP_DB_WAIT_TRIES:-60}"

# 1. wp-config.php is written by the wordpress container's entrypoint.
for ((i = 1; i <= tries; i++)); do
	[[ -f /var/www/html/wp-config.php ]] && break
	(( i == tries )) && fail "wp-config.php not found after ${tries} attempts - is the wordpress service running?"
	sleep 2
done

# 2. Database reachable with the app credentials.
for ((i = 1; i <= tries; i++)); do
	if $WP db check --quiet >/dev/null 2>&1; then
		log "database is reachable"
		break
	fi
	(( i == tries )) && fail "database not reachable after ${tries} attempts (host: ${WORDPRESS_DB_HOST})"
	log "waiting for database (${i}/${tries})..."
	sleep 2
done

# 3. Core install.
if $WP core is-installed 2>/dev/null; then
	log "WordPress already installed"
else
	log "installing WordPress"
	$WP core install \
		--url="${WP_URL}" \
		--title="${WP_TITLE}" \
		--admin_user="${WP_ADMIN_USER}" \
		--admin_password="${WP_ADMIN_PASSWORD}" \
		--admin_email="${WP_ADMIN_EMAIL}" \
		--skip-email >/dev/null
	log "WordPress installed"
fi

# 4. Site settings (all idempotent).
$WP option update timezone_string "${WP_TIMEZONE}" --quiet
$WP rewrite structure '/%postname%/' --quiet

# 5. Plugin.
if $WP plugin is-active tour-booking; then
	log "tour-booking already active"
else
	log "activating tour-booking"
	$WP plugin activate tour-booking >/dev/null
fi
$WP rewrite flush --quiet

# 6. Demo data (idempotent: tours matched by slug, bookings by fixed idempotency keys).
$WP tour-booking seed --file=/fixtures/tours.json

# 7. Demo site dressing (home page, menu, footer; NOT part of the plugin). DEMO_SITE=0 skips it.
if [[ "${DEMO_SITE:-1}" == "1" ]]; then
	$WP eval-file /demo/site.php
fi

log "READY site: ${WP_URL}/  admin: ${WP_URL}/wp-admin/  mail: http://localhost:${MAILPIT_UI_PORT:-8025}/"
