#!/usr/bin/env bash
# Fresh-environment readiness check, in an ISOLATED Docker Compose project.
#
#   ./tests/smoke/fresh-start.sh            # run, then remove the smoke project
#   ./tests/smoke/fresh-start.sh --keep     # leave it running for inspection
#
# It builds a brand-new stack under its own project name, with its own volumes,
# network and ports (default: project "tour-booking-smoke", http://localhost:8180,
# Mailpit 8125), so the development site ("tour-booking", port 8080), its database
# and any manual bookings are never touched. Override with SMOKE_PROJECT,
# SMOKE_WP_PORT and SMOKE_MAILPIT_PORT. The only shared resources are the
# repository's source files (bind mounts) and cached images.
set -uo pipefail
cd "$(dirname "$0")/../.."

keep=0
for arg in "$@"; do
	case "$arg" in
		--keep) keep=1 ;;
		--yes) ;; # Accepted for compatibility; the run no longer touches the dev stack.
		*) echo "usage: $0 [--keep]" >&2; exit 2 ;;
	esac
done

export COMPOSE_PROJECT_NAME="${SMOKE_PROJECT:-tour-booking-smoke}"
export WP_PORT="${SMOKE_WP_PORT:-8180}"
export MAILPIT_UI_PORT="${SMOKE_MAILPIT_PORT:-8125}"
unset COMPOSE_FILE COMPOSE_PATH_SEPARATOR
port="$WP_PORT"

# Guards: never run against the development project or a port something else answers on.
if [[ "$COMPOSE_PROJECT_NAME" == "tour-booking" ]]; then
	echo "Refusing to run: '${COMPOSE_PROJECT_NAME}' is the development project. Use another SMOKE_PROJECT." >&2
	exit 2
fi
if [[ -z "$(docker compose ps -a -q 2>/dev/null)" ]]; then
	for p in "$WP_PORT" "$MAILPIT_UI_PORT"; do
		if curl -s -o /dev/null --max-time 2 "http://localhost:${p}/"; then
			echo "Refusing to run: port ${p} is already in use. Set SMOKE_WP_PORT / SMOKE_MAILPIT_PORT." >&2
			exit 2
		fi
	done
fi

failures=0
pass() { echo "  PASS $*"; }
fail() { echo "  FAIL $*"; failures=$((failures + 1)); }
wpcli() { MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps -T --entrypoint wp setup --path=/var/www/html "$@" 2>/dev/null; }
cards() { grep -o 'class="wptb-tour-card ' <<<"$1" | wc -l | tr -d ' '; }
cleanup() {
	if [[ $keep -eq 0 ]]; then
		docker compose --profile test down -v --remove-orphans >/dev/null 2>&1
		echo "Removed the isolated smoke project '${COMPOSE_PROJECT_NAME}' (containers, network, volumes)."
	else
		echo "Kept '${COMPOSE_PROJECT_NAME}' at http://localhost:${port}/ - remove it with: COMPOSE_PROJECT_NAME=${COMPOSE_PROJECT_NAME} docker compose --profile test down -v"
	fi
}
trap cleanup EXIT

echo "Isolated project '${COMPOSE_PROJECT_NAME}', site http://localhost:${port}/"

echo "1. clean slate (smoke project only)"
docker compose --profile test down -v --remove-orphans >/dev/null 2>&1
[[ -z "$(docker compose ps -a -q)" ]] && pass "no smoke-project containers left" || fail "smoke-project containers remain"
[[ -z "$(docker volume ls -q --filter "label=com.docker.compose.project=${COMPOSE_PROJECT_NAME}")" ]] && pass "no smoke-project volumes left (fresh database)" || fail "smoke-project volumes remain"

echo "2. one-command start"
log=$(mktemp)
bash bin/up.sh >"$log" 2>&1; rc=$?
[[ $rc -eq 0 ]] && pass "bin/up.sh exited 0" || { fail "bin/up.sh exited $rc"; tail -30 "$log"; }
grep -q '^\[setup\] READY' "$log" && pass "READY reported" || fail "no READY line"
grep -qiE 'password|admin / ' "$log" && fail "credentials printed in output" || pass "no credentials in output"

echo "3. clean installation and seeded data"
for path in / /tours/ /tours/lisbon-old-town-walk/ /wp-login.php; do
	code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:${port}${path}")
	[[ "$code" == "200" ]] && pass "GET ${path} -> 200" || fail "GET ${path} -> ${code}"
done
wpcli plugin is-active tour-booking && pass "plugin active" || fail "plugin not active"
[[ "$(wpcli option get wptb_db_version)" == "1.3.0" ]] && pass "schema version 1.3.0" || fail "schema version: $(wpcli option get wptb_db_version)"
tours=$(wpcli post list --post_type=wptb_tour --format=count)
bookings=$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_bookings" --skip-column-names)
[[ "$tours" == "10" ]] && pass "10 tours seeded" || fail "tours seeded: ${tours}"
[[ "$bookings" == "14" ]] && pass "14 bookings seeded (7 requests + 7 paid-flow demo orders)" || fail "bookings seeded: ${bookings}"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_tour_lookup" --skip-column-names)" == "10" ]] && pass "price lookup table backfilled (10 rows)" || fail "price lookup table not filled"
reconcile=$(wpcli tour-booking reconcile)
grep -q 'All seat counters are consistent' <<<"$reconcile" && grep -q 'lookup table matches every tour price' <<<"$reconcile" && pass "reconcile: seat counters and price lookup consistent" || fail "reconcile reported drift"
[[ -n "$(wpcli cron event list --hook=wptb_lookup_rebuild --field=hook)" ]] && pass "daily lookup rebuild scheduled" || fail "lookup rebuild not scheduled"
home=$(curl -s "http://localhost:${port}/")
grep -qF "demo-hero__actions .wp-block-button__link:focus-visible" <<<"$home" && [[ $(wpcli post list --post_type=wp_global_styles --format=count) == 1 ]] && pass "hero button styles applied (one Global Styles post)" || fail "hero button styles missing"
[[ "$(wpcli eval 'echo count(array_filter(get_posts(["post_type"=>"wptb_tour","numberposts"=>-1,"fields"=>"ids"]),"has_post_thumbnail"));')" == "10" ]] && pass "every tour has a photo" || fail "tour photos missing"
[[ "$(wpcli post list --post_type=post,page --name=hello-world --format=count)$(wpcli post list --post_type=page --name=sample-page --format=count)" == "00" ]] && pass "WordPress sample content removed" || fail "sample content still present"

echo "4. Gutenberg blocks"
[[ "$(wpcli eval '$r=WP_Block_Type_Registry::get_instance(); foreach (["tour-booking/tours","tour-booking/tour-search"] as $n) { $t=$r->get_registered($n); echo $t && $t->is_dynamic() && $t->editor_script_handles ? "ok " : "missing "; }')" == "ok ok " ]] && pass "both blocks registered (dynamic, with editor scripts)" || fail "blocks not registered"
[[ $(cards "$home") -ge 6 && $(grep -o 'wp-block-tour-booking-tours' <<<"$home" | wc -l) -eq 2 ]] && pass "home page renders 2 Tours blocks with tour cards" || fail "home page Tours blocks missing"
grep -q 'wp-block-tour-booking-tour-search' <<<"$home" && grep -q 'name="tour_dest"' <<<"$home" && pass "home page renders the Tour search block" || fail "home page search form missing"
week=$(tr -d '\n' <<<"$home" | grep -o 'Departing in the next 7 days.*')
grep -q 'Dates in your search' <<<"$week" && grep -q 'View all matching tours' <<<"$week" && pass "'next 7 days' block shows window dates and a View all link" || fail "'next 7 days' block wrong"
saved=$(wpcli eval '$out=[]; $walk=function($bs) use (&$walk,&$out){ foreach ($bs as $b) { if (str_starts_with((string) $b["blockName"], "tour-booking/")) { $out[] = $b["blockName"] . wp_json_encode($b["attrs"]); } $walk($b["innerBlocks"]); } }; $walk(parse_blocks(get_post(get_option("page_on_front"))->post_content)); echo implode("|", $out);')
[[ "$saved" == 'tour-booking/tour-search{"buttonText":"Find tours"}|tour-booking/tours{"limit":6,"columns":3,"headingLevel":3}|tour-booking/tours{"dateMode":"next","withinDays":7,"orderBy":"price_asc","limit":3,"columns":3,"headingLevel":3,"showViewAll":true}' ]] && pass "home page stores the 3 plugin blocks with their settings" || fail "saved blocks: ${saved}"
render=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:${port}/wp-json/wp/v2/block-renderer/tour-booking/tours?context=edit")
[[ "$render" == "401" || "$render" == "403" ]] && pass "editor preview endpoint refuses anonymous requests (${render})" || fail "block-renderer answered ${render} to an anonymous request"

echo "5. search filters"
r=$(curl -s "http://localhost:${port}/tours/?tour_dest=portugal&tour_max=100")
[[ $(cards "$r") -eq 2 ]] && grep -q 'Lisbon Old Town' <<<"$r" && grep -q 'Porto Wine' <<<"$r" && grep -q 'noindex' <<<"$r" && pass "destination + price: Portugal up to 100 -> Lisbon and Porto, noindex" || fail "Portugal up to 100: $(cards "$r") cards"
from=$(wpcli eval 'echo wp_date("Y-m-d", time() + 4 * DAY_IN_SECONDS);')
to=$(wpcli eval 'echo wp_date("Y-m-d", time() + 6 * DAY_IN_SECONDS);')
r=$(curl -s "http://localhost:${port}/tours/?tour_dest=portugal&tour_from=${from}&tour_to=${to}")
[[ $(cards "$r") -eq 1 ]] && grep -q 'Lisbon Old Town' <<<"$r" && grep -q 'Dates in your search' <<<"$r" && grep -q 'wptb_departure=' <<<"$r" && pass "dates: Portugal ${from}..${to} -> only Lisbon (departs day 5; Porto days 3/10, Douro 14/28)" || fail "date search: $(cards "$r") cards"
r=$(curl -s "http://localhost:${port}/tours/?tour_dest=italy&tour_sort=price_desc")
order=$(grep -o 'wptb-tour-card__price">[^$]*\$[0-9]*' <<<"$(tr -d '\n\t' <<<"$r")" | grep -o '[0-9]*$' | tr '\n' ' ')
[[ "$order" == "85 69 55 " ]] && pass "sort: Italy by price, high to low -> 85 69 55" || fail "price sort order: ${order}"
r=$(curl -s "http://localhost:${port}/tours/?tour_dest=atlantis&tour_min=abc")
[[ $(cards "$r") -eq 0 ]] && grep -q 'We could not find that destination' <<<"$r" && grep -q 'A price was not valid' <<<"$r" && pass "invalid input: unknown destination matches nothing, notices shown" || fail "invalid input handling"
r=$(curl -s "http://localhost:${port}/tours/")
[[ $(cards "$r") -eq 10 ]] && ! grep -q 'noindex' <<<"$r" && pass "unfiltered archive: all 10 tours, indexable" || fail "unfiltered archive changed"

echo "5b. WooCommerce payments (Task 2)"
[[ "$(wpcli option get woocommerce_coming_soon)" == "no" ]] && ! grep -q 'woocommerce-coming-soon' <<<"$(curl -s "http://localhost:${port}/tours/")" && pass "store is public (not in WooCommerce coming-soon mode)" || fail "site shows WooCommerce coming-soon page"
[[ -n "$(wpcli option get docker_setup_completed)" && -z "$(wpcli option get docker_setup_running)" ]] && pass "provisioning marked complete (cron service released)" || fail "provisioning markers wrong"
wpcli plugin is-active woocommerce && [[ "$(wpcli plugin get woocommerce --field=version)" == "11.4.1" ]] && pass "WooCommerce 11.4.1 installed and active" || fail "WooCommerce: $(wpcli plugin get woocommerce --field=version)"
[[ "$(wpcli option get woocommerce_custom_orders_table_enabled)$(wpcli option get woocommerce_custom_orders_table_data_sync_enabled)" == "yesno" ]] && pass "HPOS authoritative, sync off" || fail "HPOS options wrong"
[[ "$(wpcli eval '$c = wc_get_container()->get(\Automattic\WooCommerce\Internal\Features\FeaturesController::class)->get_compatible_plugins_for_feature("custom_order_tables", true, true); echo count($c["incompatible"]) . "/" . (in_array("tour-booking/tour-booking.php", $c["compatible"], true) ? "declared" : "undeclared");')" == "0/declared" ]] && pass "tour-booking declares HPOS compatibility; no incompatible plugins" || fail "HPOS compatibility check failed"
[[ "$(wpcli eval 'foreach (["cart","checkout","myaccount"] as $p) { echo "publish" === get_post_status(wc_get_page_id($p)) ? "ok " : "missing "; }')" == "ok ok ok " ]] && pass "cart, checkout and account pages exist" || fail "WooCommerce pages missing"
[[ "$(wpcli eval '$p = wc_get_product(\TourBooking\Commerce\TourProduct::id()); echo $p ? $p->get_catalog_visibility() . "/" . ($p->is_virtual() ? "virtual" : "physical") : "none";')" == "hidden/virtual" ]] && pass "hidden virtual booking product exists" || fail "booking product missing or visible"
[[ "$(wpcli option get wptb_payments)" == "1" ]] && pass "paid booking flow switched on" || fail "wptb_payments not on"
[[ "$(wpcli eval 'echo implode(",", array_keys(WC()->payment_gateways()->get_available_payment_gateways()));')" == "wptb_test" ]] && pass "only the local test gateway is available" || fail "unexpected gateways"
[[ "$(MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps -T -e WPTB_DEV_GATEWAY=0 --entrypoint wp setup --path=/var/www/html eval 'echo function_exists("wptb_dev_gateway_signature") || isset(WC()->payment_gateways()->payment_gateways()["wptb_test"]) ? "loaded" : "off";' 2>/dev/null)" == "off" ]] && pass "test gateway does not load at all without WPTB_DEV_GATEWAY=1" || fail "test gateway (partly) loads without its switch"
[[ "$(docker compose ps cron --format '{{.State}}')" == "running" ]] && pass "cron sidecar running" || fail "cron sidecar not running"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_bookings WHERE order_id IS NOT NULL" --skip-column-names)" == "7" ]] && pass "7 demo orders linked to bookings" || fail "demo orders not linked"
grep -q 'Bookings and WooCommerce orders are consistent' <<<"$(wpcli tour-booking reconcile)" && pass "reconcile: bookings and orders consistent" || fail "reconcile reported order problems"
grep -q 'Continue to payment' <<<"$(curl -s "http://localhost:${port}/tours/florence-uffizi/")" && pass "tour page offers the paid flow" || fail "tour page not in payment mode"
grep -q 'woocommerce-form-login' <<<"$(curl -s "http://localhost:${port}/my-account/bookings/")" && pass "anonymous My Account > Bookings shows the login form" || fail "anonymous bookings page not protected"
cookie=$(wpcli eval '$u = get_user_by("login", "maria"); $e = time() + 600; $t = WP_Session_Tokens::get_instance($u->ID)->create($e); echo LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in", $t));')
mine=$(curl -s -H "Cookie: ${cookie}" "http://localhost:${port}/my-account/bookings/")
[[ $(grep -o 'class="wptb-account__item' <<<"$mine" | wc -l) -ge 4 ]] && grep -q 'Awaiting payment' <<<"$mine" && pass "demo customer sees their bookings (incl. one awaiting payment)" || fail "demo customer's bookings page wrong"
unset cookie mine
sweeper=0
for _ in 1 2 3 4 5 6; do
	[[ "$(wpcli action-scheduler action list --hook=wptb_expire_holds --status=pending --format=count 2>/dev/null)" -ge 1 ]] && { sweeper=1; break; }
	sleep 10
done
[[ $sweeper -eq 1 ]] && pass "hold sweeper scheduled (Action Scheduler, run by the cron sidecar)" || fail "hold sweeper not scheduled"


echo "5c. supplier synchronisation (Task 3)"
[[ "$(docker compose ps supplier --format '{{.Health}}')" == "healthy" ]] && pass "mock supplier running and healthy" || fail "supplier not healthy"
agency_key=$(MSYS_NO_PATHCONV=1 docker compose exec -T supplier cat /secrets/agency/agency.key 2>/dev/null | tr -d '\r\n')
[[ -n "$agency_key" ]] && ! grep -qF "$agency_key" "$log" && pass "supplier issued our agency key; it is never printed" || fail "agency key missing or printed"
unset agency_key
[[ "$(wpcli eval 'echo TourBooking\Plugin::instance()->supplier() ? "on" : "off";')" == "on" ]] && pass "supplier configured in WordPress (constants from the shared secret volume)" || fail "supplier not configured"
[[ "$(wpcli db query "SELECT COUNT(DISTINCT post_id) FROM wp_postmeta WHERE meta_key = '_wptb_supplier_product'" --skip-column-names)" == "8" ]] && pass "8 of 10 tours mapped to supplier products" || fail "supplier product mapping wrong"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_departures WHERE supplier_departure_id IS NOT NULL" --skip-column-names)" == "17" ]] && pass "17 supplier departures imported and linked" || fail "linked departures: $(wpcli db query "SELECT COUNT(*) FROM wp_wptb_departures WHERE supplier_departure_id IS NOT NULL" --skip-column-names)"
[[ "$(wpcli db query "SELECT CONCAT(capacity, '/', supplier_capacity) FROM wp_wptb_departures WHERE supplier_departure_id LIKE 'ATL-ICE-GOLDEN-%' ORDER BY start_date LIMIT 1" --skip-column-names)" == "1/16" ]] && pass "other agencies' sales reflected (Golden Circle: 1 of 16 seats left for us)" || fail "rival consumption not reflected"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_bookings WHERE supplier_state IN ('held','confirmed')" --skip-column-names)" == "8" ]] && pass "seeded linked bookings hold or confirmed their seats at the supplier (8)" || fail "seeded bookings not converged"
grep -q 'consistent' <<<"$(wpcli tour-booking supplier-reconcile)" && pass "supplier-reconcile: bookings and supplier reservations consistent" || fail "supplier-reconcile reported problems"
[[ -n "$(wpcli cron event list --hook=wptb_supplier_tick --field=hook)" && -n "$(wpcli cron event list --hook=wptb_supplier_reconcile --field=hook)" ]] && pass "supplier worker (every minute) and hourly reconcile scheduled" || fail "supplier cron events missing"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST "http://localhost:${port}/?rest_route=/tour-booking/v1/supplier/ping")
[[ "$code" == "401" ]] && pass "unsigned supplier ping refused (401)" || fail "unsigned ping answered ${code}"
[[ "$(MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps -T -e WPTB_SUPPLIER=0 --entrypoint wp setup --path=/var/www/html eval 'echo TourBooking\Plugin::instance()->supplier() ? "on" : "off";' 2>/dev/null)" == "off" ]] && pass "SUPPLIER=0: the plugin runs without the supplier (Task 2 behaviour)" || fail "supplier still active with SUPPLIER=0"

echo "5d. booking instructions match the booking flow (home page and tour pages)"
home=$(curl -s "http://localhost:${port}/")
sup_page=$(curl -s "http://localhost:${port}/tours/iceland-golden-circle/")
loc_page=$(curl -s "http://localhost:${port}/tours/lisbon-old-town-walk/")
grep -q 'Book and pay online' <<<"$home" && grep -q 'Tours run by our partner operators are confirmed with them right after payment' <<<"$home" && ! grep -qE 'Nothing to pay now|usually within a day' <<<"$home" \
	&& pass "home page: pay online; partner-operator tours confirmed after payment" || fail "home page booking steps do not match the payment + supplier flow"
grep -q 'once your payment goes through, we confirm your seats with them' <<<"$sup_page" && ! grep -q 'confirmed the moment your payment goes through' <<<"$sup_page" \
	&& pass "supplier tour page: confirmed by the tour operator after payment, refunded if not" || fail "supplier tour page promises confirmation at payment"
grep -q 'confirmed the moment your payment goes through' <<<"$loc_page" && ! grep -q 'partner tour operator' <<<"$loc_page" \
	&& pass "agency-operated tour page: confirmed the moment payment goes through" || fail "agency-operated tour page text wrong"
# Without online payment (Task 0 request flow): re-dress the demo site, check, then restore.
wpcli option update wptb_payments 0 >/dev/null && wpcli eval-file /demo/site.php >/dev/null
home=$(curl -s "http://localhost:${port}/")
sup_page=$(curl -s "http://localhost:${port}/tours/iceland-golden-circle/")
loc_page=$(curl -s "http://localhost:${port}/tours/lisbon-old-town-walk/")
grep -q 'Request your seats' <<<"$home" && grep -q 'confirms your booking by e-mail, usually within a day' <<<"$home" && ! grep -q 'Book and pay online' <<<"$home" \
	&& pass "payments off: home page describes requests confirmed by our team" || fail "payments off: home page still describes online payment"
grep -q 'held with our partner tour operator as soon as you send the request' <<<"$sup_page" && grep -q 'No payment is taken online' <<<"$sup_page" \
	&& grep -q 'Your seats are held as soon as you send the request' <<<"$loc_page" && ! grep -q 'pay securely online' <<<"$loc_page" \
	&& pass "payments off: tour pages describe requests (supplier and agency-operated)" || fail "payments off: tour page texts wrong"
wpcli option update wptb_payments 1 >/dev/null && wpcli eval-file /demo/site.php >/dev/null
grep -q 'Book and pay online' <<<"$(curl -s "http://localhost:${port}/")" && pass "payment flow and its home page restored" || fail "could not restore the payment home page"
unset home sup_page loc_page

echo "6. provisioning is idempotent"
bash bin/up.sh >"$log" 2>&1; rc=$?
[[ $rc -eq 0 ]] && pass "second bin/up.sh exited 0" || fail "second bin/up.sh exited $rc"
[[ "$(wpcli post list --post_type=wptb_tour --format=count)" == "$tours" ]] && pass "tour count unchanged" || fail "tour count changed"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_bookings" --skip-column-names)" == "$bookings" ]] && pass "booking count unchanged" || fail "booking count changed"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wc_orders WHERE type = 'shop_order'" --skip-column-names)" == "7" ]] && pass "demo order count unchanged (7)" || fail "demo orders duplicated"
[[ "$(wpcli eval 'echo count(wc_get_products(["status" => "any", "limit" => -1, "return" => "ids"]));')" == "1" ]] && pass "still exactly one booking product" || fail "booking product duplicated"

echo "7. setup fails fast and loudly when the database is down"
docker compose stop db >/dev/null 2>&1
out=$(MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps -T -e SETUP_DB_WAIT_TRIES=3 setup 2>&1); rc=$?
[[ $rc -ne 0 ]] && pass "setup exited non-zero ($rc)" || fail "setup exited 0 with db down"
grep -q 'database not reachable after 3 attempts' <<<"$out" && pass "clear timeout message" || fail "no clear message: $(tail -2 <<<"$out")"
docker compose start db >/dev/null 2>&1

echo "8. bin/up.sh propagates a provisioning failure"
COMPOSE_PATH_SEPARATOR=: COMPOSE_FILE=docker-compose.yml:tests/smoke/setup-fails.override.yml bash bin/up.sh >"$log" 2>&1; rc=$?
[[ $rc -eq 7 ]] && pass "bin/up.sh exited with setup's code (7)" || fail "bin/up.sh exited $rc (expected 7)"
grep -q 'diagnostics' "$log" && pass "diagnostics printed" || fail "no diagnostics"
grep -q 'simulated provisioning failure' "$log" && pass "setup log included" || fail "setup log missing"
bash bin/up.sh >"$log" 2>&1 && pass "normal setup restored" || fail "could not restore normal setup"

rm -f "$log"
echo
if [[ $failures -eq 0 ]]; then echo "SMOKE OK"; else echo "SMOKE FAILED: ${failures} check(s)"; fi
exit $(( failures > 0 ))
