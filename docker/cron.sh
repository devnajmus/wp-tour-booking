#!/bin/sh
# System cron for the local WordPress (the `cron` compose service).
# WP-Cron is disabled in wp-config (DISABLE_WP_CRON) because its loopback HTTP request
# cannot reach the site from inside the container. This loop replaces it.
#
# It does not depend on the setup container (so `bin/up.sh` still reports setup's own
# exit code). Instead it runs no WordPress code until provisioning has completed at least
# once and is not in progress (markers written by docker/setup.sh). The marker check skips
# plugins and themes, so it cannot start WooCommerce's first-run routine while setup is
# writing options (that race once put a fresh store back into "coming soon" mode).
set -u
WP="wp --path=/var/www/html --url=${WP_URL}"
BARE="$WP --skip-plugins --skip-themes"
interval="${CRON_INTERVAL:-60}"
echo "[cron] running WP-Cron and Action Scheduler every ${interval}s once setup has finished"
while true; do
	if $BARE option get docker_setup_completed >/dev/null 2>&1 \
		&& ! $BARE option get docker_setup_running >/dev/null 2>&1; then
		$WP cron event run --due-now --quiet 2>&1 | grep -v '^$' || true
		if $BARE plugin is-active woocommerce >/dev/null 2>&1; then
			$WP action-scheduler run --batch-size=50 --batches=2 --quiet 2>&1 | grep -v '^$' || true
		fi
	fi
	sleep "$interval"
done
