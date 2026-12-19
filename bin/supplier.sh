#!/usr/bin/env bash
# Controls for the mock supplier ("Atlas Excursions") - demo scenarios and tests.
# Runs supplier/cli.php inside the supplier container. Other agencies' sales go through the
# supplier's PUBLIC agency API with those agencies' own keys, exactly like real competitors.
#
#   ./bin/supplier.sh status [product]                    availability and who holds what
#   ./bin/supplier.sh sell <departure> <seats> [agency]   another agency books seats
#   ./bin/supplier.sh hold <departure> <seats> [agency]   another agency only holds seats
#   ./bin/supplier.sh sell-out <departure> [agency]       another agency buys every free seat
#   ./bin/supplier.sh steal <booking ref>                 our hold for that booking lapses at
#                                                         the supplier and another agency
#                                                         buys the freed seats
#   ./bin/supplier.sh faults <down|error|slow|commit_then_drop|clear> [scope] [count] [ms]
#                                                         scope: all | holds | holds.create |
#                                                         holds.confirm | departures.list ...
#   ./bin/supplier.sh pings <on|off>                      "availability changed" pings to us
#   ./bin/supplier.sh expire <agency reference|hold id>   force a hold past its expiry
#   ./bin/supplier.sh capacity <departure> <n>            change a departure's capacity
#   ./bin/supplier.sh close <departure>                   supplier cancels a departure
#   ./bin/supplier.sh reset                               wipe and re-seed (new epoch)
#
# Departure ids look like ATL-ICE-GOLDEN-20261220-0830 (see `status`).
# Environment: COMPOSE_PROJECT_NAME selects the stack (e.g. tour-booking-smoke).
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ $# -eq 0 ]]; then
	sed -n '2,23p' "$0" | sed 's/^# \{0,1\}//'
	exit 0
fi
export MSYS_NO_PATHCONV=1  # Git Bash on Windows: keep /app/cli.php as is
exec docker compose exec -T supplier setpriv --reuid=33 --regid=33 --clear-groups php /app/cli.php "$@"
