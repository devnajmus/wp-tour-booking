#!/usr/bin/env bash
# One command to start the whole environment and wait until it is provisioned.
# Exit code: 0 only when the setup container really ran in this invocation, exited
# with 0 and printed its READY line. Any failure prints diagnostics and exits non-zero.
#
# Verified behaviour of `docker compose wait` (Compose v5.8):
#   - its own exit status IS the container's exit code; stdout is a sentence
#     ('container "<id>" exited with status code N'), not a bare number;
#   - waiting on a container that was created but never started reports 0
#     (false success) - so we also check State.StartedAt and the READY marker;
#   - `docker compose up -d` itself fails when a dependency is unhealthy, before
#     the setup container ever starts.
set -uo pipefail   # no -e: every failure is handled explicitly so diagnostics are printed
cd "$(dirname "$0")/.."

diagnose() {
	echo >&2
	echo "[up] ---- diagnostics ----" >&2
	docker compose ps -a >&2 || true
	for svc in db supplier wordpress setup; do
		echo "[up] ---- last log lines: ${svc} ----" >&2
		docker compose logs --no-color --tail=40 "$svc" >&2 2>&1 || true
	done
	echo "[up] Fix the problem above, then re-run ./bin/up.sh (setup is idempotent)." >&2
}

fail() {
	echo "[up] ERROR: $1" >&2
	diagnose
	exit "${2:-1}"
}

echo "[up] starting services..."
if ! docker compose up -d --quiet-pull; then
	fail "docker compose up failed (a service or health check did not come up)"
fi

cid=$(docker compose ps -a -q setup)
[[ -n "$cid" ]] || fail "setup container was not created"

echo "[up] waiting for provisioning (setup container) to finish..."
docker compose wait setup >/dev/null
wait_rc=$?

# Do not trust `wait` alone: confirm from the container state itself.
state=$(docker inspect --format '{{.State.Status}}|{{.State.ExitCode}}|{{.State.StartedAt}}' "$cid") \
	|| fail "could not inspect setup container ${cid}"
IFS='|' read -r status exit_code started_at <<<"$state"

if [[ "$started_at" == 0001-01-01* ]]; then
	fail "setup container never started (state: ${status})"
fi
if [[ "$status" != "exited" ]]; then
	fail "setup container is not finished (state: ${status})"
fi
if [[ "$exit_code" != "0" || "$wait_rc" -ne 0 ]]; then
	fail "provisioning failed: setup exited with code ${exit_code} (compose wait returned ${wait_rc})" "$(( exit_code > 0 ? exit_code : 1 ))"
fi

# Only accept the READY line from THIS run (logs of earlier runs are kept).
ready=$(docker logs --since "$started_at" "$cid" 2>&1 | grep -E '^\[setup\] READY' | tail -1)
[[ -n "$ready" ]] || fail "setup exited 0 but did not report READY"

echo "$ready"
echo "[up] local demo access: see RUN.md"
