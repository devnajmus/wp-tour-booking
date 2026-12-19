#!/usr/bin/env bash
# Run the PHPUnit integration suite in Docker.
#
#   ./bin/test.sh                     all three configurations (below)
#   ./bin/test.sh --filter Cancel     extra args are passed to phpunit in every configuration
#   WPTB_TEST_WC_MODES=hpos ./bin/test.sh   only some configurations
#
# Configurations:
#   none   without WooCommerce (Task 0/1 behaviour; the woocommerce group is excluded)
#   hpos   WooCommerce with High-Performance Order Storage (the default for new stores)
#   posts  WooCommerce with legacy posts order storage
# WooCommerce is the pinned copy installed by ./bin/up.sh into the shared WordPress volume.
set -uo pipefail
cd "$(dirname "$0")/.."

modes="${WPTB_TEST_WC_MODES:-none hpos posts}"
docker compose --profile test build --quiet phpunit || exit 1

rc=0
summary=()
for mode in $modes; do
	echo
	echo "=== PHPUnit: WooCommerce ${mode} ==="
	extra=()
	[[ "$mode" == "none" ]] && extra=(--exclude-group woocommerce)
	wc_env="$mode"
	[[ "$mode" == "none" ]] && wc_env=""
	if docker compose --profile test run --rm -e WPTB_TEST_WC="${wc_env}" phpunit vendor/bin/phpunit "${extra[@]}" "$@"; then
		summary+=("${mode}: OK")
	else
		summary+=("${mode}: FAILED")
		rc=1
	fi
done

echo
printf '%s\n' "${summary[@]}"
exit $rc
