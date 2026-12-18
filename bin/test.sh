#!/usr/bin/env bash
# Run the PHPUnit integration suite in Docker. Extra args are passed to phpunit,
# e.g.  ./bin/test.sh --filter Cancellation
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose --profile test run --rm --build phpunit vendor/bin/phpunit "$@"
