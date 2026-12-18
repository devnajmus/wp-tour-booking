#!/usr/bin/env bash
# Stop this project's containers. Pass -v to also delete its volumes (database, WP files).
# Scoped to the "tour-booking" compose project only.
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose --profile test down "$@"
