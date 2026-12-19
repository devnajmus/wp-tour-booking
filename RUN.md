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

This starts MariaDB, WordPress 7.2 (PHP 8.3), Mailpit and a small `cron` service (runs WP-Cron and WooCommerce's Action Scheduler every 60 seconds, once provisioning has finished). A one-shot `setup` container then installs WordPress, installs and configures **WooCommerce 11.4.1** (downloaded from wordpress.org on the first start), activates the plugin and seeds the demo data, including demo customers and orders. The script exits `0` only when provisioning really succeeded, and otherwise prints diagnostics and exits non-zero. It is safe to run repeatedly: setup is idempotent.

After seeding, `docker/demo/site.php` dresses the demo site: brand, home page, menu and footer. This is not part of the plugin. On a fresh start (no volumes yet), `DEMO_SITE=0 ./bin/up.sh` gives the plugin on a plain WordPress install instead.

| What | URL |
|---|---|
| Site | http://localhost:8080/ |
| Tours archive | http://localhost:8080/tours/ |
| Example search (Portugal, up to $100) | http://localhost:8080/tours/?tour_dest=portugal&tour_max=100 |
| Admin | http://localhost:8080/wp-admin/ |
| Bookings admin | http://localhost:8080/wp-admin/edit.php?post_type=wptb_tour&page=wptb-bookings |
| WooCommerce orders (HPOS) | http://localhost:8080/wp-admin/admin.php?page=wc-orders |
| My Account › Bookings (customers) | http://localhost:8080/my-account/bookings/ |
| Mailpit (all e-mails sent by WordPress) | http://localhost:8025/ |

### Local demo access

- WordPress admin: user **`admin`**, password **`admin`**.
- Demo customers (Task 2), both with password **`demo-customer`**:
  - **`maria`** has four orders: Uffizi paid, 12 days out (can self-cancel); Colosseum paid, tomorrow (inside the 48-hour cut-off); a Kyoto bike tour awaiting payment; a Douro tour cancelled and refunded.
  - **`david`** has three: Iceland paid, Porto with a declined payment, Lisbon with an expired hold.
  - The two unpaid holds expire 60 minutes after seeding, like real ones.
- These are throw-away credentials for this local Docker environment only, created by `docker-compose.yml` and `fixtures/tours.json`. Never reuse them anywhere else.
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

**Payment and My Account (Task 2)**

Test cards for the local test gateway (*Test card (development only)*). Other numbers are refused with "Use one of the test card numbers shown". No real payment service is involved.

| Card | Result |
|---|---|
| `4242 4242 4242 4242` | Paid immediately → booking confirmed |
| `4000 0000 0000 0002` | Declined → the hold is kept so you can retry |
| `4000 0000 0000 0341` | Pending → a simulated gateway webhook pays it about 60 seconds later (run by the `cron` service) |

11. Open a tour, pick a date and travellers, press **Continue to payment**. Checkout shows the booking with "Seats held until …" (15 minutes).
12. Fill in the details. Checkout creates an account for you; tour orders require one. Pay with `…0002` first: the card is declined and you stay on checkout, and the summary's "Seats held until" moves to 60 minutes from now (placing the order extended the hold). Pay again with `…4242`: the order confirmation lists the booking as **Confirmed**. The order's notes (admin) show the declined attempt, the booking moving to the new order and the confirmation.
13. **My Account › Bookings** lists upcoming and past bookings. Open one: reference, date, travellers, total, meeting point, order.
14. Log in as `maria`. *Cancel this booking* on the Uffizi tour (12 days out): confirm, and a full refund is issued at once (WooCommerce order → Refunded; seats return). The Colosseum tour (tomorrow) offers no cancel button, because it is within 48 hours.
15. The Kyoto booking is awaiting payment: **Pay now** takes you to the order's payment page.
16. Try the delayed card `…0341`: the confirmation says *Awaiting payment*; refresh My Account after about a minute and the booking is confirmed.
17. Paid after the seats were gone: pay a booking on a nearly full date with `…0341`, then, before the webhook arrives, expire the hold (command below) and let another booking take the last seats. When the payment lands, the booking stays expired, the order goes on hold and the admin gets an **Action needed** e-mail. The customer gets one e-mail, "We could not confirm your booking …: you will get a full refund", and no "order has been received". My Account shows *Refund due*; after you refund the order in WooCommerce it shows *Refunded*.
18. Hold expiry: book a tour and leave the checkout open for 15 minutes (or run the command below to expire holds now). Reload checkout: the line is removed with a notice, and the seats are free again.
19. Simulate a failing refund: turn on the switch below, then cancel a paid booking. The booking is cancelled, the customer sees "we will refund you manually", the order has a note, Mailpit has an **Action needed** e-mail, and `reconcile` lists it. Turn the switch off again, then refund the order in WooCommerce to clear it.

```bash
# Refunds fail in the test gateway until deleted again
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html option update wptb_dev_gateway_fail_refunds 1
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html option delete wptb_dev_gateway_fail_refunds
# Expire every hold whose time is up, now (the cron service does this every minute)
docker compose run --rm --no-deps --entrypoint wp setup --path=/var/www/html tour-booking expire-holds
```

To switch the paid flow off (back to the Task 0 "request a booking" form): `wp option update wptb_payments 0`. The local test gateway loads only on this Docker setup (`WP_ENVIRONMENT_TYPE=local` **and** `WPTB_DEV_GATEWAY=1`); it is a must-use plugin under `docker/mu-plugins/`, not part of the tour-booking plugin.

## Tests

```bash
./bin/test.sh                      # PHPUnit: without WooCommerce (179 tests), then WooCommerce + HPOS and + posts storage (212 each); separate test database
./bin/test.sh --filter Timezone    # extra args go to phpunit
./bin/adversarial.sh               # real HTTP + real concurrency against the running site (76 checks)
./tests/smoke/fresh-start.sh       # fresh install in an ISOLATED project (port 8180), 58 checks, then removed
./bin/benchmark.sh                 # search query benchmark (1k/10k/50k tours, takes several minutes) → tests/perf/RESULTS.md
./bin/benchmark.sh --sizes=1000 --runs=3   # quick run
```

- `bin/test.sh` and `bin/adversarial.sh` build a small test image (WP-CLI image + Composer) on first use. They install dev dependencies into a Docker volume.
- `bin/adversarial.sh` needs a running site. It creates its own throw-away tour, customers and orders and deletes them afterwards, but it does send real e-mails to Mailpit and briefly switches the payment flow. To keep the dev site out of it, run it against the smoke project: `./tests/smoke/fresh-start.sh --keep`, then `COMPOSE_PROJECT_NAME=tour-booking-smoke WP_PORT=8180 MAILPIT_UI_PORT=8125 ./bin/adversarial.sh` (Task 2 results were produced this way).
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
| Holds never expire / the delayed test card is never confirmed | The `cron` service waits until setup has finished successfully. Check `docker compose logs cron`, and re-run `./bin/up.sh` if the last setup failed. |
| The shop shows a "coming soon" page | Setup turns WooCommerce's coming-soon mode off and verifies it (exit 8 otherwise). Re-run `./bin/up.sh`. |
