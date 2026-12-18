#!/usr/bin/env bash
# Run the adversarial suite (real HTTP + real concurrency) against the running dev site.
# Requires ./bin/up.sh first. Creates its own throw-away tours and removes them afterwards.
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose --profile test run --rm --build phpunit php tests/adversarial/run.php "$@"
