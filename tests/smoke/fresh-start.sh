#!/usr/bin/env bash
# Fresh-environment readiness check.
#
#   ./tests/smoke/fresh-start.sh --yes
#
# DESTRUCTIVE for this project only: deletes the "tour-booking" compose project's
# containers and volumes (demo database + WordPress files), then rebuilds everything.
# Other Docker projects are never touched.
set -uo pipefail
cd "$(dirname "$0")/../.."

if [[ "${1:-}" != "--yes" ]]; then
	echo "This wipes the tour-booking project's Docker volumes. Re-run with --yes to continue." >&2
	exit 2
fi

failures=0
pass() { echo "  PASS $*"; }
fail() { echo "  FAIL $*"; failures=$((failures + 1)); }
wpcli() { MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps -T --entrypoint wp setup --path=/var/www/html "$@" 2>/dev/null; }
port="${WP_PORT:-8080}"

echo "1. clean slate (this project only)"
docker compose --profile test down -v --remove-orphans >/dev/null 2>&1
[[ -z "$(docker compose ps -a -q)" ]] && pass "no project containers left" || fail "project containers remain"

echo "2. one-command start"
log=$(mktemp)
bash bin/up.sh >"$log" 2>&1; rc=$?
[[ $rc -eq 0 ]] && pass "bin/up.sh exited 0" || { fail "bin/up.sh exited $rc"; tail -30 "$log"; }
grep -q '^\[setup\] READY' "$log" && pass "READY reported" || fail "no READY line"
grep -qiE 'password|admin / ' "$log" && fail "credentials printed in output" || pass "no credentials in output"

echo "3. site works"
for path in / /tours/ /tours/lisbon-old-town-walk/ /wp-login.php; do
	code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:${port}${path}")
	[[ "$code" == "200" ]] && pass "GET ${path} -> 200" || fail "GET ${path} -> ${code}"
done
wpcli plugin is-active tour-booking && pass "plugin active" || fail "plugin not active"
tours=$(wpcli post list --post_type=wptb_tour --format=count)
bookings=$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_bookings" --skip-column-names)
[[ "$tours" == "10" ]] && pass "10 tours seeded" || fail "tours seeded: ${tours}"
[[ "$bookings" == "7" ]] && pass "7 bookings seeded" || fail "bookings seeded: ${bookings}"
wpcli tour-booking reconcile | grep -q 'consistent' && pass "seat counters consistent" || fail "seat counter drift"
home=$(curl -s "http://localhost:${port}/")
[[ $(grep -o 'class="wptb-tour-card ' <<<"$home" | wc -l) -eq 6 ]] && pass "home page lists 6 tour cards" || fail "home page tour cards missing"
grep -qF "demo-hero__actions .wp-block-button__link:focus-visible" <<<"$home" && [[ $(wpcli post list --post_type=wp_global_styles --format=count) == 1 ]] && pass "hero button styles applied (one Global Styles post)" || fail "hero button styles missing"
[[ "$(wpcli eval 'echo count(array_filter(get_posts(["post_type"=>"wptb_tour","numberposts"=>-1,"fields"=>"ids"]),"has_post_thumbnail"));')" == "10" ]] && pass "every tour has a photo" || fail "tour photos missing"
[[ "$(wpcli post list --post_type=post,page --name=hello-world --format=count)$(wpcli post list --post_type=page --name=sample-page --format=count)" == "00" ]] && pass "WordPress sample content removed" || fail "sample content still present"

echo "4. provisioning is idempotent"
bash bin/up.sh >"$log" 2>&1; rc=$?
[[ $rc -eq 0 ]] && pass "second bin/up.sh exited 0" || fail "second bin/up.sh exited $rc"
[[ "$(wpcli post list --post_type=wptb_tour --format=count)" == "$tours" ]] && pass "tour count unchanged" || fail "tour count changed"
[[ "$(wpcli db query "SELECT COUNT(*) FROM wp_wptb_bookings" --skip-column-names)" == "$bookings" ]] && pass "booking count unchanged" || fail "booking count changed"

echo "5. setup fails fast and loudly when the database is down"
docker compose stop db >/dev/null 2>&1
out=$(SETUP_DB_WAIT_TRIES=3 MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps -T -e SETUP_DB_WAIT_TRIES=3 setup 2>&1); rc=$?
[[ $rc -ne 0 ]] && pass "setup exited non-zero ($rc)" || fail "setup exited 0 with db down"
grep -q 'database not reachable after 3 attempts' <<<"$out" && pass "clear timeout message" || fail "no clear message: $(tail -2 <<<"$out")"
docker compose start db >/dev/null 2>&1

echo "6. bin/up.sh propagates a provisioning failure"
COMPOSE_PATH_SEPARATOR=: COMPOSE_FILE=docker-compose.yml:tests/smoke/setup-fails.override.yml bash bin/up.sh >"$log" 2>&1; rc=$?
[[ $rc -eq 7 ]] && pass "bin/up.sh exited with setup's code (7)" || fail "bin/up.sh exited $rc (expected 7)"
grep -q 'diagnostics' "$log" && pass "diagnostics printed" || fail "no diagnostics"
grep -q 'simulated provisioning failure' "$log" && pass "setup log included" || fail "setup log missing"
bash bin/up.sh >"$log" 2>&1 && pass "normal setup restored" || fail "could not restore normal setup"

rm -f "$log"
echo
if [[ $failures -eq 0 ]]; then echo "SMOKE OK"; else echo "SMOKE FAILED: ${failures} check(s)"; fi
exit $(( failures > 0 ))
