#!/usr/bin/env bash
# Search query benchmark (price via post meta vs. a lookup table) + EXPLAIN of the
# shipped search query. Requires ./bin/up.sh first (reads the site's destinations).
# Generates data in the separate wordpress_test database (wpbench_ tables), never in
# the site database. Writes tests/perf/RESULTS.md.
#   ./bin/benchmark.sh                         sizes 1000,10000,50000
#   ./bin/benchmark.sh --sizes=1000 --runs=5   quick run
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose --profile test run --rm --build phpunit php tests/perf/benchmark.php "$@"
