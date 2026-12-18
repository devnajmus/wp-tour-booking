# RUN — Tour Booking

## Prerequisites

- Docker Desktop (or Docker Engine) with Compose v2.20+ (`docker compose wait` is required). Tested with Docker 29.10, Compose v5.8.
- A POSIX shell for the `bin/*.sh` helpers: Git Bash on Windows, any shell on macOS/Linux.
- Internet access on the **first** start only, to pull images (about 1 GB) and the PHPUnit dev dependencies.
- Free ports: `8080` (WordPress) and `8025` (Mailpit). You can override them: `WP_PORT=8090 MAILPIT_UI_PORT=8026 ./bin/up.sh`.

No `.env` file is needed. PHP, MySQL and WP-CLI on the host are **not** needed.

## Start (one command)

```bash
./bin/up.sh
```

This starts MariaDB, WordPress 7.2 (PHP 8.3) and Mailpit. A one-shot `setup` container then installs WordPress, activates the plugin and seeds the demo data. The script exits `0` only when provisioning really succeeded, and otherwise prints diagnostics and exits non-zero. It is safe to run repeatedly: setup is idempotent.

After seeding, `docker/demo/site.php` dresses the demo site: brand, home page, menu and footer. This is not part of the plugin. On a fresh start (no volumes yet), `DEMO_SITE=0 ./bin/up.sh` gives the plugin on a plain WordPress install instead.

| What | URL |
|---|---|
| Site | http://localhost:8080/ |
| Tours archive | http://localhost:8080/tours/ |
| Example search (Portugal, up to $100) | http://localhost:8080/tours/?tour_dest=portugal&tour_max=100 |
| Admin | http://localhost:8080/wp-admin/ |
| Bookings admin | http://localhost:8080/wp-admin/edit.php?post_type=wptb_tour&page=wptb-bookings |
| Mailpit (all e-mails sent by WordPress) | http://localhost:8025/ |

### Local demo access

- WordPress admin: user **`admin`**, password **`admin`**.
- These are throw-away credentials for this local Docker environment only, created by `docker-compose.yml`. Never reuse them anywhere else.
- Scripts deliberately do not print them.

## Try it

1. Start at the home page, or **All tours** / **Destinations** in the menu. Tour cards show photo, price, next dates and availability.
2. Open a tour, for example http://localhost:8080/tours/porto-wine-cellars/. The first departure shows **Only 1 seat left**, so Travellers offers only 1. Pick the next date and Travellers goes up to the tour's maximum (6); the price summary follows.
3. Book a departure. You are redirected to a confirmation with a `TB-XXXXXXXXX` reference, and two e-mails appear in Mailpit (customer and admin).
4. Click submit twice, or refresh the confirmation page. No second booking is created.
5. In **Tours › Bookings**, confirm or cancel the booking. Cancelling frees its seats. Cancelling again does nothing.
6. Edit a tour (**Tours › All Tours**) to change its price, details and departures in the *Tour details & departures* box.

**Search and blocks (Task 1)**

7. Use the search bar on the home page or at **All tours**. For example: *Portugal*, up to *100* → Lisbon Old Town and Porto Wine Cellars. Add dates to see only tours with an open departure in that window. Each card then lists the matching dates, and its link opens the tour with the first one selected.
8. Try a mistake: a price of `abc` or an end date before the start date. A notice explains what was ignored or swapped.
9. In the admin, edit the **Home** page (Pages). It contains a *Tour search* block and two *Tours* blocks. Select one and change its settings in the sidebar: destination, departure dates (*Departing within the next…* a number of days), price range, number of tours, columns, order. The preview updates from the server. Add a new block anywhere by searching for "tour" in the inserter.
10. Book the last seat of a departure that a date search lists. Run the same search again: the tour has gone. Cancel the booking in **Tours › Bookings** and it is back.

## Tests

```bash
./bin/test.sh                      # PHPUnit integration suite (165 tests), separate test database
./bin/test.sh --filter Timezone    # extra args go to phpunit
./bin/adversarial.sh               # real HTTP + real concurrency against the running site (37 checks)
./tests/smoke/fresh-start.sh       # fresh install in an ISOLATED project (port 8180), 40 checks, then removed
./bin/benchmark.sh                 # search query benchmark (1k/10k/50k tours, takes several minutes) → tests/perf/RESULTS.md
./bin/benchmark.sh --sizes=1000 --runs=3   # quick run
```

- `bin/test.sh` and `bin/adversarial.sh` build a small test image (WP-CLI image + Composer) on first use. They install dev dependencies into a Docker volume.
- `bin/adversarial.sh` needs `./bin/up.sh` first. It creates its own throw-away tour and deletes it afterwards.
- The smoke test builds a separate compose project (`tour-booking-smoke`) with its own volumes, network and ports (8180, Mailpit 8125). The development site, its database and any bookings you made are never touched. It refuses to run under the dev project name or on a port that is already in use. `--keep` leaves the smoke site running for inspection; `SMOKE_PROJECT`, `SMOKE_WP_PORT` and `SMOKE_MAILPIT_PORT` override the defaults.
- `bin/benchmark.sh` generates its data in the separate `wordpress_test` database (tables prefixed `wpbench_`) and drops them afterwards (`--keep` leaves them for inspection). It never writes to the dev site's tables.

## Useful commands

```bash
# WP-CLI against the dev site
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html <command>

# Re-seed (idempotent) or reset all plugin data and re-seed
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html tour-booking seed --file=/fixtures/tours.json
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html tour-booking seed --file=/fixtures/tours.json --reset --yes

# Check seat counters against bookings, and the search price table against tour prices (add --fix to correct drift)
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html tour-booking reconcile

# Logs / stop / wipe (this project only)
docker compose logs -f wordpress
./bin/down.sh            # stop
./bin/down.sh -v         # stop and delete this project's volumes
```

On Windows Git Bash, prefix commands that pass container paths with `MSYS_NO_PATHCONV=1`, so Git Bash doesn't rewrite `/var/www/html`.

## Troubleshooting

| Symptom | Fix |
|---|---|
| `bin/up.sh` prints `[up] ERROR` + diagnostics | Read the last log lines it prints; fix; re-run (idempotent). |
| `port is already allocated` | `WP_PORT=8090 ./bin/up.sh` |
| Image pull timeout on first start | Re-run `./bin/up.sh`. Pulls resume. |
| `$'\r': command not found` in a container | The checkout has CRLF line endings. `.gitattributes` forces LF; re-clone or run `git add --renormalize .`. |
