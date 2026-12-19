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

# Provisioning in progress: the `cron` service runs no WordPress code until this is cleared
# (docker/cron.sh). Concurrent WP-CLI processes would otherwise race setup's option writes:
# WooCommerce's first-run routine add_option()s defaults from a stale per-process cache, and
# add_option() overwrites (INSERT ... ON DUPLICATE KEY UPDATE) - seen as the store switching
# itself back to "coming soon" on a fresh install. Plugins are skipped: no plugin code runs here.
$WP option update docker_setup_running "$(date -u +%FT%TZ)" --skip-plugins --skip-themes --quiet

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

# 5b. WooCommerce (Task 2): pinned version, configured without the onboarding wizard.
#     WOOCOMMERCE=0 skips it (the plugin then works as in Task 0/1: requests, no payments).
if [[ "${WOOCOMMERCE:-1}" == "1" ]]; then
	wc_version="${WC_VERSION:-11.4.1}"
	installed=""
	if $WP plugin is-installed woocommerce 2>/dev/null; then
		installed="$($WP plugin get woocommerce --field=version 2>/dev/null || true)"
	fi
	if [[ "$installed" != "$wc_version" ]]; then
		log "installing WooCommerce ${wc_version}"
		$WP plugin install woocommerce --version="${wc_version}" --force --quiet \
			|| fail "could not download WooCommerce ${wc_version} from wordpress.org"
	fi
	if ! $WP plugin is-active woocommerce; then
		$WP plugin activate woocommerce --quiet
	fi
	log "WooCommerce ${wc_version} active"

	# Store basics (idempotent option writes).
	$WP option update woocommerce_currency USD --quiet
	$WP option update woocommerce_default_country 'US:NY' --quiet
	$WP option update woocommerce_store_address '1 Demo Street' --quiet
	$WP option update woocommerce_store_city 'New York' --quiet
	$WP option update woocommerce_store_postcode '10001' --quiet
	$WP option update woocommerce_calc_taxes no --quiet
	# No onboarding wizard, task list, coming-soon page, tracking or upsells.
	$WP option update woocommerce_onboarding_profile '{"skipped":true}' --format=json --quiet
	# (Task list visibility is stored in woocommerce_task_list_hidden_lists since WC 6.x.)
	$WP option update woocommerce_task_list_hidden_lists '["setup","extended"]' --format=json --quiet
	$WP option update woocommerce_coming_soon no --quiet
	$WP option update woocommerce_store_pages_only no --quiet
	$WP option update woocommerce_allow_tracking no --quiet
	$WP option update woocommerce_show_marketplace_suggestions no --quiet
	# Accounts: tour bookings require one; customers create it at checkout.
	$WP option update woocommerce_enable_guest_checkout no --quiet
	$WP option update woocommerce_enable_signup_and_login_from_checkout yes --quiet
	$WP option update woocommerce_enable_myaccount_registration yes --quiet
	$WP option update woocommerce_registration_generate_username yes --quiet
	$WP option update woocommerce_registration_generate_password no --quiet
	# Shop pages (Cart, Checkout, My account...) - creates only the missing ones.
	$WP wc tool run install_pages --user="${WP_ADMIN_USER}" --quiet >/dev/null 2>&1 \
		|| $WP eval 'WC_Install::create_pages();'
	# HPOS: order data in WooCommerce's own tables, no compatibility sync to posts.
	$WP option update woocommerce_custom_orders_table_enabled yes --quiet
	$WP option update woocommerce_custom_orders_table_data_sync_enabled no --quiet
	$WP option update woocommerce_feature_custom_order_tables_enabled yes --quiet 2>/dev/null || true
	# Development-only fake gateway (docker/mu-plugins/dev-test-gateway.php).
	$WP option update woocommerce_wptb_test_settings '{"enabled":"yes","title":"Test card (development only)"}' --format=json --quiet
	# Tour Booking: pay through WooCommerce; booking product + My Account endpoint.
	$WP option update wptb_payments 1 --quiet
	$WP tour-booking wc-setup
	$WP rewrite flush --quiet
fi

# 6. Demo data (idempotent: tours matched by slug, bookings by fixed idempotency keys).
#    Task 3 (SUPPLIER=1): tours sold from the supplier are mapped to its products and their
#    departures imported from it; demo bookings on them get real supplier holds.
if [[ "${WPTB_SUPPLIER:-1}" == "1" ]]; then
	if ! $WP eval 'exit( defined( "WPTB_SUPPLIER_KEY" ) && "" !== WPTB_SUPPLIER_KEY ? 0 : 1 );' --skip-plugins --skip-themes; then
		log "ERROR: supplier credentials not found in /run/wptb-supplier (is the supplier service healthy?)"
		exit 9
	fi
	$WP tour-booking supplier-setup --file=/fixtures/tours.json
fi
$WP tour-booking seed --file=/fixtures/tours.json
if [[ "${WPTB_SUPPLIER:-1}" == "1" ]]; then
	# The cron service is held back during setup: converge demo bookings here, then verify.
	$WP tour-booking supplier-reconcile --fix --converge-all
fi

# 7. Demo site dressing (home page, menu, footer; NOT part of the plugin). DEMO_SITE=0 skips it.
if [[ "${DEMO_SITE:-1}" == "1" ]]; then
	$WP eval-file /demo/site.php
fi

# 8. The store must be public: re-assert WooCommerce's visibility settings last and verify them.
if [[ "${WOOCOMMERCE:-1}" == "1" ]]; then
	$WP option update woocommerce_coming_soon no --quiet
	$WP option update woocommerce_store_pages_only no --quiet
	visibility="$($WP option get woocommerce_coming_soon)"
	if [[ "$visibility" != "no" ]]; then
		log "ERROR: WooCommerce is still in coming-soon mode (woocommerce_coming_soon=${visibility})"
		exit 8
	fi
fi

# Provisioning finished: let the cron service start (see the marker above).
$WP option update docker_setup_completed "$(date -u +%FT%TZ)" --skip-plugins --skip-themes --quiet
$WP option delete docker_setup_running --skip-plugins --skip-themes --quiet

log "READY site: ${WP_URL}/  admin: ${WP_URL}/wp-admin/  mail: http://localhost:${MAILPIT_UI_PORT:-8025}/"
