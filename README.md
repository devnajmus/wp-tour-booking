# Tour Booking — WordPress plugin

A custom WordPress plugin for a tour company: tours with scheduled departures, a public booking form and an admin workflow. It is built incrementally over four tasks; this README covers **Task 0 (Foundation)**, **Task 1 (Search and blocks)**, **Task 2 (WooCommerce payment and My Account bookings)** and **Task 3 (Supplier availability synchronisation)**.

- **How to run:** [RUN.md](RUN.md). In short: `./bin/up.sh`, then http://localhost:8080.
- **Plugin code:** [`code/tour-booking/`](code/tour-booking)
- **Tests:** [`tests/`](tests). PHPUnit integration (243 tests with WooCommerce, run in three configurations), an adversarial HTTP/concurrency suite (116 checks), a fresh-start smoke test (75 checks, in an isolated compose project) and a query benchmark with EXPLAIN plans ([`tests/perf/RESULTS.md`](tests/perf/RESULTS.md)).
- **Seed data:** [`fixtures/tours.json`](fixtures/tours.json) plus photos in [`fixtures/images/`](fixtures/images), loaded by `wp tour-booking seed`.

| Task | Status |
|---|---|
| 0 — Foundation: list tours, take bookings | **Done** (tag `task-0`) |
| 1 — Search by destination/date/price + Gutenberg block | **Done** (tag `task-1`) |
| 2 — WooCommerce payment + "My bookings" | **Done** (tag `task-2`) |
| 3 — Supplier availability sync (mock supplier API) | **Done** (this commit, tag `task-3`) |

---

## 1. What Task 0 delivers

**Visitors**
- Browse tours as responsive cards at `/tours/` and by destination at `/destination/<slug>/`. Each card shows a photo, destination, price from, duration, the next dates with availability (open, few seats left, sold out) and a "Selling fast" or "Sold out" badge. The `[tour_booking_tours]` shortcode shows the same cards on any page (`limit`, `destination`, `heading_level`).
- A tour page shows a photo with its credit, key facts, the description, "Good to know" and a sticky booking card.
- The booking card works in three steps: choose a date (live seats left, sold-out dates disabled), choose travellers (limited to what is left on the chosen date and the tour's per-booking maximum), then enter contact details. A price summary updates as you choose. The server re-checks everything: the browser limits are only a convenience.
- Book as a guest or while logged in. The visitor is redirected to a confirmation panel (reference, travellers, total, status) and receives an e-mail.

**Admins** (`manage_tour_bookings` capability, granted to Administrators)
- **Tours › All Tours:** tours use the normal editor (block editor). The *Tour details & departures* box holds price, duration, meeting point, max seats per booking, and departures (add, change capacity, cancel, delete).
- **Tours › Bookings:** a searchable, filterable, sortable list with Confirm/Cancel row actions and bulk actions.
- E-mails go to the customer (received / confirmed / cancelled) and the admin (new booking).

**Operations**
- `./bin/up.sh`: one command, idempotent provisioning, seeded demo data.
- `wp tour-booking seed [--reset]` and `wp tour-booking reconcile [--fix]`.

## 1a. What Task 1 delivers

**Visitors**
- A search form on the tours archive, on destination pages and wherever an editor places the *Tour search* block. Fields: destination (*Anywhere*, a country or a city; a country includes its cities), departure dates (from / to) and price per person (min / max), plus an optional *Sort by price*.
- Results stay on `/tours/` with readable URLs, for example `/tours/?tour_dest=portugal&tour_max=100`. A search can be bookmarked, shared and paged. The count line says "2 tours match your search" next to a *Clear search* link.
- **Availability is exact.** With dates, a tour is listed only if **one** of its departures is inside the window **and** scheduled **and** has a seat **and** has not started yet (site timezone). Its card shows those dates ("Dates in your search") and links to the tour with the first matching date already selected.
- Mistakes are explained, not silently ignored: an unknown destination, an invalid date or price, reversed ranges (swapped automatically) and dates in the past each show a short notice.
- Filtered result pages are `noindex, follow`, so search engines don't index every combination.

**Editors** (block editor, *Widgets* category, search "tour")
- **Tours block**: tour cards anywhere on the site.
  - *Which tours*: destination; departure dates (*any upcoming date*, *departing within the next N days* or *between two dates*); *only tours with seats available*; price range.
  - *Layout*: number of tours (1–24), columns (1–4), order (default or price), heading level for tour titles, and an optional *View all matching tours* link to the archive with the same search.
  - The editor preview is the real server output. Inline warnings explain settings that would show nothing: a deleted destination, an empty or reversed date range, dates in the past, an invalid or reversed price range.
- **Tour search block**: the same form as the archive. It can hide the date or price fields, show the sort, use a bar or stacked layout, and set its own button text.
- Both blocks are **dynamic** (rendered on the server). A sold-out tour disappears from a block without re-saving the page, and *next N days* always counts from today.
- The `[tour_booking_tours]` shortcode from Task 0 still works unchanged. The demo home page now uses both blocks: a search bar, popular tours and *Departing in the next 7 days*.

**Operations**
- `wp tour-booking reconcile [--fix]` also checks the price lookup table (§5a).
- `./bin/benchmark.sh` re-measures the search queries and rewrites `tests/perf/RESULTS.md`.

## 1b. What Task 2 delivers

**Customers**
- **Pay online through WooCommerce.** On a tour page the customer picks a date and travellers and presses *Continue to payment*. Their seats are **held for 15 minutes** and they land on the WooCommerce checkout (Checkout block). The checkout shows the tour, date, travellers, reference and "Seats held until …".
- **An account is required** for tour orders: checkout creates one (or the customer logs in), so every paid booking has an owner who can manage it.
- Placing the order extends the hold to **60 minutes** for the payment step. Payment confirms the booking **at that moment**. A declined card keeps the hold, so the customer can retry, until it expires.
- **My Account › Bookings** (`/my-account/bookings/`) lists upcoming and past/cancelled bookings. A detail page per booking (`/my-account/bookings/TB-…/`) shows reference, tour, date and time, travellers, total, meeting point, order and status:
  - **Awaiting payment:** a *Pay now* button and the hold's deadline.
  - **Confirmed, more than 48 hours before departure:** *Cancel this booking*, a confirmation step, then an **automatic full refund** to the original payment method.
  - **Inside 48 hours:** "contact us".
  - Refund problems are explained honestly ("our team has been notified").
  - **Paid, but the seats were gone** (a late payment after the hold expired and the departure sold out): the booking shows *Refund due* and says the payment was received and a full refund is coming; after the refund it shows *Refunded*. It never says "You were not charged", which is shown only for holds that expired unpaid.
- **A payment that bought no seats is explained by e-mail, once**: "We could not confirm your booking …: you will get a full refund", with the amount and a link to the booking. WooCommerce's "we're processing your order" e-mail is not sent for such an order. A second payment for a booking that already belongs to another order gets a similar "Duplicate payment … full refund" e-mail.
- The order confirmation, the order page and the e-mails list the booking references and their statuses.

**Admins**
- The WooCommerce order screen (HPOS) shows a *Tour bookings* panel: reference (linked to the booking), travellers, total, status, and refund problems in red.
- Order notes record every booking event: confirmed (paid), hold expired, moved to another order, cancelled, refund failed, paid without seats.
- **Action needed** e-mails: a refund that failed, a payment that arrived after the seats were gone, and a duplicate payment for a booking that already belongs to another order.
- Cancelling a paid booking in **Tours › Bookings** releases the seats but never moves money. The order gets a "No refund was issued automatically" note.
- `wp tour-booking reconcile [--fix]` also checks bookings against orders. `wp tour-booking expire-holds` and `wp tour-booking wc-setup` are new.

**Operations**
- `./bin/up.sh` installs and configures **WooCommerce 11.4.1** automatically:
  - store settings;
  - no onboarding or coming-soon mode;
  - HPOS on, sync off;
  - pages;
  - account options;
  - the booking product;
  - the local test gateway;
  - `wptb_payments=1`.
- A **`cron` service** in Docker Compose runs WP-Cron and Action Scheduler every 60 seconds (`DISABLE_WP_CRON`). In this Docker setup WordPress cannot reach itself over HTTP, so WP-Cron's loopback never fired.
- **Local test gateway** (dev only, §4a). Demo customers `maria` and `david` have orders in every state (RUN.md).

## 1c. What Task 3 delivers

The tour company resells most of its tours from a **tour supplier** ("Atlas Excursions", a mock built for this task) whose seats are also sold by other agencies. For those tours **the supplier owns the inventory**; our database keeps a fast local copy for browsing and search, and every sale is secured by a hold at the supplier before the customer can pay. Details in §4b.

**Customers**
- **8 of the 10 tours are sold from the supplier**; the Lisbon Old Town Walking Tour and the Trastevere Food Tour by Night stay agency-operated, exactly as in Tasks 0–2.
- **Availability follows the supplier within seconds.** When another agency sells seats, the supplier pings us, we pull the change, and the date shows fewer seats or *Sold out*, drops out of date searches and is disabled in the booking form. Polling every minute catches anything a ping missed.
- **No overbooking across agencies.** *Continue to payment* first takes a hold at the supplier. If another agency got there first (our copy was a few seconds old): "Sorry, those seats were just sold …", the availability is refreshed and nothing is held or charged.
- **Supplier down → nothing is sold, everything else works.** Browsing and search keep working from the local copy. A new booking says "We could not confirm availability with the tour operator just now, so nothing was booked", and placing an order says "your seats are still held … You have not been charged". No money is ever taken without a live supplier hold.
- **"Confirmed" means confirmed by the supplier.** After payment the booking shows *Confirming* ("Payment received – we are confirming your seats with the tour operator"). The *Booking confirmed* e-mail is sent once the supplier confirms: right away normally, or when the supplier comes back after an outage. A supplier outage never cancels or refunds a paid booking.
- **If the supplier definitively refuses a paid booking** (its seats were lost and are gone at the supplier), the booking is cancelled and **refunded automatically, once**. The customer gets one "We could not confirm your booking …" e-mail with the refund amount, and My Account explains it.

**Admins and operations**
- The tour editor shows supplier departures read-only: supplier id, "N free + M ours at supplier", status and last sync. Capacity, status and delete are refused on the server for those rows.
- *Action needed* e-mails: a booking refused by the supplier after payment (with the refund result), a paid booking the supplier has not confirmed for over two hours, and a pending booking whose supplier hold reached the supplier's maximum hold time.
- `wp tour-booking supplier-status | supplier-sync | supplier-worker | supplier-reconcile [--fix]`. Reconcile compares our bookings with the supplier's reservations, and our departures with the supplier's (§4b).
- **The mock supplier is part of `./bin/up.sh`**: a `supplier` service (plain PHP + SQLite, no build) that seeds its products, departures and other agencies' sales from `fixtures/tours.json`, issues our credentials and drives the "other agencies". `./bin/supplier.sh` reproduces the scenarios: another agency sells the last seat, the supplier goes down, confirmation fails after payment (RUN.md).
- `SUPPLIER=0 ./bin/up.sh` runs the Task 2 site without the supplier.

## 2. Architecture

```
code/tour-booking/
├── tour-booking.php            bootstrap (constants, autoloader, hooks)
├── uninstall.php               removes data only if wptb_delete_data_on_uninstall is set
├── src/
│   ├── Plugin.php              composition root: builds services once, registers hooks
│   ├── Install/                Schema (dbDelta, InnoDB, CHECK constraint, versioning), Activator (caps)
│   ├── Support/                Clock (site timezone), Transaction, Db (throwing $wpdb wrapper), Format
│   ├── Tours/                  TourPostType (CPT, taxonomy, typed meta), Departure, DepartureRepository, DepartureRules,
│   │                           SearchCriteria (validated search input), TourSearch (WP_Query clauses), TourLookup (price table)
│   ├── Bookings/               BookingService (the only place seats move), BookingRepository, BookingStatus,
│   │                           BookingRequest (validation), Reconciler, CustomerStatus (what customers are told), exceptions/results
│   ├── Admin/                  TourDetailsMetaBox, BookingsPage + BookingsListTable
│   ├── Frontend/               TourContent (tour page via the_content), TourCatalog (cards, archives, search form, shortcode),
│   │                           Blocks (Tours + Tour search), TemplateLoader (block/classic templates),
│   │                           BookingFormHandler (admin-post, PRG), Templates
│   ├── Commerce/ (Task 2)      Integration (boot, HPOS declaration), TourProduct (one hidden product), CartBridge (cart lines,
│   │                           pricing, ownership, checkout validation), OrderSync (order/payment/refund events → BookingService),
│   │                           HoldSweeper (Action Scheduler), CustomerCancellation (policy, refund once), AccountEndpoint
│   │                           (My Account › Bookings), OrderReconciler
│   ├── Supplier/ (Task 3)      Module (wiring, only when configured), SupplierClient + HttpSupplierClient + SupplierApi
│   │                           (typed calls, idempotency keys, timeouts), CircuitBreaker, AvailabilitySync (mirror: pull,
│   │                           snapshots, epoch), SupplierBookings (hold + converge: the one place that talks to the supplier
│   │                           about a booking), SupplierStore (supplier columns, CAS), SupplierWorker (WP-Cron queue),
│   │                           PingController (signed "changed" ping), SupplierReconciler
│   ├── Notifications/Mailer.php
│   └── Cli/                    Commands, Seeder, ShopSeeder (demo customers and orders)
├── blocks/                     tours/ and tour-search/: block.json + editor script (plain wp.* globals, no build step)
├── templates/                  theme-overridable: {theme}/tour-booking/<name>.php (tour-details, booking-form,
│                               tour-list, tour-archive, tour-search, classic-archive)
└── assets/                     scoped CSS + dependency-free scripts (booking form; search form date pairing; checkout summary refresh)

docker/demo/site.php            DEMO ONLY, not part of the plugin: brand, home page, menu, footer, hero button styles
docker/mu-plugins/dev-test-gateway.php   DEV ONLY, not part of the plugin: guarded loader for the local test payment gateway
                                (dev-test-gateway/gateway.php, blocks.js), §4a
docker/cron.sh                  the compose `cron` service: WP-Cron + Action Scheduler every 60 s, once setup has finished
supplier/                       Task 3 MOCK SUPPLIER, not part of the plugin: api.php (all API logic in sup_dispatch(), also
                                used in-process by PHPUnit), lib.php + init.php (SQLite schema, seed, credentials),
                                index.php (php -S router), notifier.php (signed pings), cli.php (bin/supplier.sh)
tests/perf/benchmark.php        search benchmark (separate database), writes tests/perf/RESULTS.md
```

**Search reuses the listing.** The archive, the Tours block and the search form all go through one `TourSearch` (a `SearchCriteria` applied to a `WP_Query`) and one `TourCatalog` renderer, so the same input gives the same tours everywhere. Availability SQL lives in `DepartureRepository`, next to the booking rules it shares.

**Layering:**
- **Repositories** own all SQL, always through `$wpdb->prepare`.
- **`BookingService`** owns the business rules and transactions.
- **Admin and Frontend classes** own HTTP concerns: nonces, capabilities, sanitising and escaping.
- Tasks 2 and 3 plug into `BookingService`, not into forms. It exposes `wptb_booking_before_commit` (inside the transaction) and `wptb_booking_created/confirmed/cancelled/expired` (after commit). Task 2's WooCommerce code never moves a seat itself: every order, payment and refund event becomes a `BookingService` call (§4a). Task 3 adds one seam, `Bookings\PlacementGuard`: after a booking commits locally, `BookingService` hands it to the guard (the supplier module) to secure the seats where the inventory really lives. Everything else in Task 3 reacts to committed booking state (§4b).

There are no runtime Composer dependencies; the plugin has its own PSR-4 autoloader. Composer is used only for test tooling.

## 3. Data model

| Entity | Storage | Why |
|---|---|---|
| Tour | CPT `wptb_tour` + meta `_wptb_price` (per person), `_wptb_duration_days`, `_wptb_meeting_point`, `_wptb_max_per_booking` | Tours are content: editor, revisions, REST, SEO and archives come for free. |
| Destination | Hierarchical taxonomy `wptb_destination` (Country › City) | Indexed term tables, ready for the Task 1 destination filter. |
| Departure | Table `wp_wptb_departures`: `tour_id, start_date, start_time, capacity, seats_reserved, status` | Date-range queries, an atomic seat counter, row locks. UNIQUE `(tour_id, start_date, start_time)`. CHECK `seats_reserved <= capacity`. |
| Tour price lookup (Task 1) | Table `wp_wptb_tour_lookup`: `tour_id` (PK), `price DECIMAL(10,2)`, index on `price` | Derived from `_wptb_price` for fast price filters and sorting; post meta stays the source of truth (§5a). |
| Booking | Table `wp_wptb_bookings`: `booking_ref` (UNIQUE), `idempotency_key` (UNIQUE), `request_hash`, departure/tour/user ids, customer fields, `seats`, price **snapshot** (`unit_price`, `total`, `currency`), `status`, timestamps | Transactional data with personal details, kept out of `wp_posts` (the same reasoning as WooCommerce's order tables). |

**Task 2 (schema 1.2.0)** adds booking columns, all NULL or empty for existing rows:
- `order_id`, `order_item_id`: the WooCommerce order and line.
- `expires_at` (UTC), `paid_at`.
- `cancel_reason`: customer, admin, expired, order_cancelled, refunded, removed…
- `refund_state`, `refund_id`: none / requested / done / failed / due.
- `owner_token`: the shop session that holds a cart line.

New indexes are `order_id` and `(status, expires_at)`, the latter for the sweeper. The link between booking and order lives on **our** row, so lookups never depend on WooCommerce's order storage (posts or HPOS). WooCommerce stores **one hidden, virtual product** ("Tour booking"); each cart or order line is one booking at quantity 1, priced from the booking's snapshot.

**Task 3 (schema 1.3.0)** adds nullable/defaulted columns; existing rows and unlinked tours are unaffected:
- **Departures (the mirror):** `supplier_departure_id` (UNIQUE; NULL = agency-operated), `supplier_capacity`, `supplier_available`, `supplier_held_by_us`, `supplier_status`, `supplier_version` (monotonic, from the supplier), `supplier_synced_at`.
- **Bookings (convergence state):** `supplier_state` (none / requested / held / confirmed / released / rejected), `supplier_reference` (`{booking_ref}-{generation}`) and `supplier_generation`, `supplier_hold_id`, `supplier_hold_expires_at`, `supplier_attempts`, `supplier_next_attempt_at` (index: the worker's queue), `supplier_lease_until`, `supplier_error`, `supplier_flag` (supplier_stuck / supplier_hold_cap).
- **Tour meta** `_wptb_supplier_product` maps a tour to a supplier product. **Options:** `wptb_supplier_sync` (epoch, cursor, last pull; not autoloaded) and `wptb_supplier_breaker`.

`BookingStatus` and its transitions are unchanged: the supplier columns describe what exists at the supplier, the status still describes the booking.

All tables are explicitly **InnoDB**. Schema changes go through a version option plus `dbDelta`, so later tasks can add columns such as `order_id` and `supplier_ref` cleanly.

## 4. Booking integrity guarantees

WordPress runs MySQL **without strict mode**, so an UNSIGNED column that underflows is silently clamped to 0 instead of raising an error. Every seat change is therefore guarded in its own `WHERE` clause; the code never relies on column types or exceptions to catch bad arithmetic.

**No overbooking.** Seats are taken by one guarded statement:

```sql
UPDATE departures SET seats_reserved = seats_reserved + :n
WHERE id = :id AND status = 'scheduled' AND seats_reserved + :n <= capacity
  AND TIMESTAMP(start_date, start_time) > :site_local_cutoff
```

If 0 rows are affected, the departure is sold out or closed. This statement is the source of truth, while the earlier "seats left" check only provides a friendly error message. A database CHECK constraint is a second backstop.

**Failures leave nothing behind.** The booking INSERT, the seat UPDATE and `wptb_booking_before_commit` all run in one transaction:
- Any exception or failed statement rolls everything back.
- `$wpdb` never throws, so the `Db` wrapper converts its `false` returns into exceptions.
- If PHP dies mid-request, InnoDB rolls back on its own.
- E-mails and other post-commit hooks run only after COMMIT. Their failures are logged and never undo a booking.
- Deadlocks and lock-wait timeouts are retried up to 3 times.

**No duplicate submissions.**
- Every rendered form carries a UUID v4 `idempotency_key`, which has a UNIQUE index.
- A repeat with the same key and the same payload fingerprint (departure, seats, e-mail) returns the **original** booking. No new booking is made, no seats are counted twice and no e-mail is sent again.
- The same key with a different payload is rejected (`duplicate_conflict`), and the original booking is never revealed.
- This holds under true concurrency: the losing INSERT hits the unique index, rolls back and replays the winner.
- After a submission the form redirects (Post/Redirect/Get), so a refresh does not resubmit. Disabling the button on submit is cosmetic only.

**Inventory is released exactly once.**
- Status changes follow a state machine: `pending → confirmed → cancelled`, `pending → cancelled`. `cancelled` is terminal.
- Each change is a compare-and-swap: `UPDATE … WHERE id = ? AND status IN (allowed sources)`. Only the caller that actually flips the status releases seats, in the same transaction.
- Repeated clicks, double POSTs, overlapping bulk actions or ten parallel processes therefore release seats once. A cancelled booking cannot be confirmed.
- If a seat counter would go negative, the cancellation is refused and logged instead.

**Safety net.** `wp tour-booking reconcile [--fix]` recomputes every counter from the seat-holding bookings.

**Admin inventory rules.**
- Capacity can never go below the seats already reserved.
- A departure that has any booking can't be deleted, only cancelled.
- The date and time of an existing departure can't be changed, because customers booked that slot.
- New departures must start in the future.
- A departure ID from another tour is ignored.
- Saving the same new row twice is harmless, thanks to the unique index.

## 4a. Payments: lifecycle and failure handling (Task 2)

**Lifecycle.** Two statuses join the Task 0 state machine. Every transition is still a compare-and-swap inside a transaction (§4).

```
            payment (CAS; seats already held)
  held ─────────────────────────────────────► confirmed ──► cancelled (terminal)
   │ └─ order on-hold (offline gateway) ─► pending ──┘ ▲          ▲
   │                                          └────────┼──────────┘
   ├─ hold expires / order cancelled / line removed ─► expired / cancelled
   └ late payment: expired ─► confirmed, only if the seats can be reserved again in the same transaction
```

- **`held`**: in a cart or awaiting payment. It holds seats and has an `expires_at`: 15 minutes from the tour page (`wptb_hold_minutes`), then 60 minutes once the order is placed (`wptb_checkout_hold_minutes`).
- **`expired`**: seats released. It is the only released status that is not terminal, so a payment that arrives late can still reinstate it.

**How WooCommerce is wired in** (all in `src/Commerce/`; payments are on only when WooCommerce is active **and** `wptb_payments` is set, otherwise the Task 0 request flow is unchanged):

| Step | Hook(s) | What happens |
|---|---|---|
| Tour page form | the existing `admin-post` handler (nonce, honeypot, rate limit, PRG) | `BookingService::hold()` with the form's idempotency key, then the booking is added to the cart (once) and the browser is sent to checkout. A replay returns the same hold and adds no second line. |
| Cart | `woocommerce_add_to_cart_validation`, `is_purchasable`, `woocommerce_get_cart_item_from_session`, `woocommerce_before_calculate_totals` | The product can enter a cart only through our handler. A line survives only while its booking is `held` and owned by this shop session or user. Price comes from the booking snapshot; quantity is forced to 1. |
| Checkout validation | `woocommerce_check_cart_items` (classic and Store API) | An expired, foreign or closed hold is removed with a clear notice, so nothing is charged for it. |
| Order placed | `woocommerce_checkout_create_order_line_item`, `woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed` | Line meta, then `attach_order` (CAS: unlinked, or moving from an **unpaid** earlier order only), hold extended to 60 minutes, billing name, e-mail and customer copied to the booking. A superseded earlier order is cancelled. |
| Paid | `woocommerce_order_status_{paid status}` (WooCommerce's first status hook, which runs **before** the hooks that send its customer e-mails), `woocommerce_payment_complete`, `woocommerce_order_status_changed` | `mark_paid`: held/pending → confirmed; expired → confirmed only if `reserve_seats` succeeds. Duplicates are no-ops. A payment that bought no seats is flagged before WooCommerce decides whether to send "we're processing your order", and `woocommerce_email_enabled_customer_{processing,completed,on_hold}_order` turns those e-mails off for flagged orders. |
| Failed | status → failed | The hold stays until `expires_at` and an order note says so. *Pay now* in My Account retries. |
| On hold | status → on-hold | held → pending (awaits an admin, as in Task 0). |
| Cancelled / refunded / trashed | status hooks, `woocommerce_order_refunded`, HPOS `woocommerce_before_trash_order` / `before_delete_order` | Holding bookings are cancelled once. A fully refunded line cancels its booking. Paid bookings on a trashed order are logged, not touched. |
| Expiry | Action Scheduler recurring action every 60 s, run by the compose `cron` service; plus lazy expiry when a departure looks full | `expire_due()`, one CAS per booking. If the booking's order **is** paid (a payment hook crashed), the sweeper confirms it instead of expiring it. |

**Failure matrix** (each row has a test: PHPUnit, the adversarial suite or the browser walkthrough, §7):

| Situation | Result |
|---|---|
| Double click / refresh / 20 identical concurrent submissions | One hold, one cart line (idempotency key + cart de-duplication). |
| 30 customers race for 5 seats | Exactly 5 holds; the rest are told "sold out" before they reach checkout. |
| Abandoned checkout | The hold expires within ~1 minute of its deadline; seats return. The unpaid order is cancelled when it no longer holds any seats. |
| Hold expires while the customer is on checkout | The line is removed with a notice; nothing is charged. |
| Card declined | The hold is kept until its deadline; retry from the checkout or *Pay now*. The Checkout block's summary refreshes at once to show the extended hold (`assets/checkout-refresh.js`, WooCommerce's `extensionCartUpdate()`), because the Store API's failure response carries no cart. |
| **Retry creates a new order** (Checkout block) | The booking moves to the new order and the old unpaid order is cancelled. If an asynchronous gateway still pays the old order, it is put on hold, flagged "refund this order", the admin is e-mailed and the customer is told once that this payment will be refunded (the flag is set under a per-order database lock, so parallel callbacks flag and e-mail once). Nothing is confirmed twice. |
| **Duplicate or concurrent payment callbacks** (10 parallel webhooks) | Confirmed once, one order note. For an ordinary paid order, WooCommerce's own customer e-mail depends on the gateway recognising duplicates (the test gateway does: one e-mail). |
| **Payment arrives after the hold expired**, seats still free | Seats re-reserved in the same transaction → confirmed. |
| **The hold sweeper and a payment hit the same lapsed hold at once** (5 processes against 5 webhooks) | Both work through compare-and-swap on the booking row, so one wins and seats stay consistent. If the payment confirms the booking just after the sweeper decided to cancel the "unpaid" order, the sweeper never cancels a confirmed booking. Each side re-checks after its own write, so the paid order is restored. |
| **Payment arrives after the hold expired and the departure sold out** | The booking stays expired (no overbooking). `refund_state` is set `none → due` by CAS, so exactly one order note, one admin e-mail and **one customer e-mail** ("we could not confirm your booking: full refund") even with 10 parallel webhooks and 5 processes calling `payment_complete()` directly. WooCommerce's "processing"/"completed"/"on hold" customer e-mails are suppressed for the order, including the one a duplicate callback would trigger. My Account and the order page show *Refund due*, then *Refunded* once the order line is refunded. The order goes on hold and stays there if a duplicate callback lands after the first one (an admin may still move it on, for example after rebooking the customer); Reconcile lists it. |
| Payment hook crashed after WooCommerce marked the order paid | The sweeper confirms instead of expiring; Reconcile reports `paid_unconfirmed` and `--fix` repairs it. |
| Sweeper and payment at the same instant | Both CAS on the same row; the paid booking ends confirmed with its seats counted once. |
| **Customer cancels 10 times in parallel** | One cancel wins; seats released once; `refund_state none → requested` by CAS, so **one** refund. |
| **Refund fails** at the gateway | The booking stays cancelled (seats are not re-held), `refund_state = failed`, an order note and an admin e-mail. The customer is told it will be refunded manually. A later manual refund in WooCommerce sets it to done. Nothing is ever refunded twice. |
| Admin cancels or fully refunds the order | Its bookings are cancelled; seats released once. |
| Admin cancels a paid booking in Tours › Bookings | Seats released; an order note says no refund was issued automatically. |
| Store API tampering (add the product directly, set quantity 5) | Refused / clamped: the cart total is always the booking total. |
| Another customer's booking reference | The same 404 as a non-existent one. Cancel is POST-only with a per-booking nonce. |

**HPOS.** The plugin declares compatibility with `custom_order_tables` and `cart_checkout_blocks`. It touches orders only through the WooCommerce CRUD API (`wc_get_order`, `wc_create_order`, item and order meta, `wc_get_orders`, notes, `wc_create_refund`) and HPOS lifecycle hooks. A tokenizer test fails if `src/Commerce/` calls post-meta or post-query functions. The WooCommerce test group runs twice: once with HPOS authoritative and once with posts storage. The dev site runs HPOS with sync off.

**The local test gateway** (`docker/mu-plugins/dev-test-gateway.php`) is **not part of the plugin**. It loads only when `wp_get_environment_type()` is `local` or `development` **and** the container sets `WPTB_DEV_GATEWAY=1`. Otherwise none of its code is even loaded: the guarded loader `require`s `dev-test-gateway/gateway.php` only after the check, and the smoke test verifies this. It never contacts anything and stores no card data. Like a real gateway, it handles one event per order at a time and recognises duplicate callbacks. Test cards:
- `4242 4242 4242 4242` pays at once.
- `4000 0000 0000 0002` is declined.
- `4000 0000 0000 0341` stays pending and is paid by a simulated webhook after 60 seconds, through Action Scheduler.

The card field starts empty (the success number is only a placeholder), so a typed number never ends up appended to a prefilled one.

The webhook endpoint `/?wc-api=wptb_dev_gateway` requires an HMAC signature. Refunds succeed unless the `wptb_dev_gateway_fail_refunds` option is set, which simulates a failing refund API.

## 4b. Supplier synchronisation (Task 3)

**The conceptual change.** Until Task 2 our database owned inventory. For supplier-linked departures **the supplier owns it**, and other agencies sell from the same pool. Two rules follow:
1. **The local departure is a mirror**, good for browsing and search (Task 1's search stays one local SQL query) but never trusted for a sale.
2. **A sale is secured by a supplier hold** before the customer can pay, and is confirmed at the supplier after payment.

```
 browse / search ──► local mirror (departures.capacity)  ◄── snapshots: every supplier response,
                                                              delta pull every minute, full pull hourly,
                                                              immediate pull on a signed "changed" ping
 book ──► local hold (Task 0 transaction) ──► supplier hold ──► checkout ──► place order: extend
                                                                            └► paid: confirm at supplier
 everything else (release, cancel, retries, pending extensions) ──► queued for the worker (WP-Cron, 60 s)
```

### The mirror

`capacity` keeps its Task 0 meaning, "seats this agency can sell", so `reserve_seats`, the CHECK constraint, the booking form and all of Task 1's search SQL work unchanged. A supplier snapshot `{capacity, available, held_by_you, status, version, epoch}` is applied in **one guarded UPDATE**:

```sql
SET capacity = GREATEST(seats_reserved, held_by_you + available), supplier_* = …
WHERE supplier_departure_id = ? AND supplier_version <= ?   -- older snapshots change nothing
```

- `held_by_you + available` come from the same supplier moment, so our own holds are never counted twice. When another agency sells, `available` drops, and our capacity with it.
- `GREATEST(seats_reserved, …)` keeps the CHECK valid against concurrent local bookings.
- **Duplicate, late and reordered snapshots are harmless:** they lose the version check.
- **Epoch:** the supplier's database id. If it changes (the supplier was reset), versions and the cursor are discarded and the next pull is a full one.
- A departure the supplier closes becomes `cancelled` locally. A departure is imported and linked by `(tour, date, time)`. Unlinked tours are not touched at all.

### One convergence path per booking

The committed local status defines what must exist at the supplier:

| Local status | Must exist at the supplier |
|---|---|
| `held`, `pending` | a live hold that outlives the local hold by 15 minutes (the sweeper's delay plus a late payment's grace) |
| `confirmed` | a confirmed supplier booking |
| `expired`, `cancelled` | nothing; the reference is released and closed for good |

`SupplierBookings::converge()` closes the gap one step at a time:
1. It takes a short **lease** on the booking (compare-and-swap) and re-reads it.
2. It makes the single next call: create, extend, confirm, re-hold under a new generation, release or cancel.
3. It records the result by compare-and-swap on `supplier_state`.
4. Only the winner of a swap triggers side effects (e-mails, refunds).

Every call carries a **deterministic idempotency key** (`{reference}:{action}`), so a retry after a lost response cannot create a second hold. It works from state, not events, so a crash between a commit and a call, a lost response or a missed hook is found by the next run.

**Where it runs.**
- **Inline**, only where a customer is waiting:
  - taking the hold (booking form, *Pay now*): `PlacementGuard`, after the local commit;
  - extending it when the order is placed;
  - confirming it right after payment.

  These calls use a 3 s timeout.
- **Everything else goes to the worker**: releases, cancellations, pending extensions, retries, anything raised by lazy expiry, the sweeper or reconcile. A click never waits on a batch of supplier calls.
  - The worker is a WP-Cron event every minute, run by the existing `cron` service. It has a 20-second budget, so hold expiry and Action Scheduler are never starved.
  - Retries back off: 30 s, 1 m, 2 m, 5 m, 15 m, 30 m, then hourly, with jitter and `Retry-After` honoured.
- A **circuit breaker**, shared by inline calls and the worker, opens after 3 failures in 60 s for 30 s. While it is open, new bookings fail fast and closed instead of each waiting for a timeout.

**Why the supplier call is not inside the database transaction.** Calling the supplier from `wptb_booking_before_commit` would hold the departure's row lock for the whole HTTP timeout, and it would still be a dual write if COMMIT failed afterwards. Instead the local hold commits first. On any definitive refusal or unknown outcome it is cancelled, and a release of the reference is queued. The reference is closed at the supplier, so a request that is still running cannot create a hold later.

### WooCommerce and booking events

| Moment | What happens |
|---|---|
| *Continue to payment* / *Pay now* | Local hold, then supplier hold (inline). **201** → cart. **Sold out / closed** → booking cancelled (`supplier_sold_out`, no "cancelled" e-mail), snapshot applied, "Sorry, those seats were just sold". **No answer / circuit open** → cancelled (`supplier_unavailable`), release queued, "nothing was booked, try again in a minute". A replayed submission re-runs the same idempotent call. |
| Cart and checkout validation | A line is valid only while the booking is `held`; Task 2's checks are unchanged. |
| Order placed | Supplier hold extended to the 60-minute payment window + 15 min. If the hold is gone, re-hold; if that is sold out, the line is removed ("were just sold by the tour operator"). **Supplier unreachable → the order is refused** ("your seats are still held … You have not been charged"). No money moves without a live supplier hold. |
| Paid | Task 2's `mark_paid` confirms the booking locally (seats are already ours), then converge confirms at the supplier inline. The customer sees *Confirming* until then. **One sender** for *Booking confirmed*: the supplier confirmation, fired only by the compare-and-swap winner. |
| Payment after the hold lapsed | Task 2's late-payment rule re-reserves locally if it can; converge then re-holds at the supplier under generation + 1 (the old reference stays closed) and confirms. If the supplier is sold out: the rejection path below. |
| Pending (offline gateway, or a Task 0 request with payments off) | The worker keeps the supplier hold alive (2-hour holds, renewed while less than 30 minutes are left), up to the supplier's maximum hold time (72 h). Then the booking is flagged `supplier_hold_cap` with an *Action needed* e-mail. The "request received" e-mails wait for the supplier hold, so a refusal never follows one. |
| Expired, cancelled (customer, admin, order) | Task 2's code as before; the worker then releases or cancels at the supplier. Customer self-cancellation refunds at once and never waits for the supplier. |

### Failure matrix

Each row has a test: PHPUnit with an in-process supplier, adversarial section K against the real supplier container, or the browser walkthrough (§7).

| Situation | Result |
|---|---|
| **Another agency sells the last seat** (pings on) | Ping → pull → capacity drops within seconds; the date shows *Sold out*, leaves date searches and is disabled in the form. |
| **Another agency sells while our mirror is stale** (ping lost) | Our local hold, then supplier **409** → booking cancelled without a "cancelled" e-mail, snapshot applied, "just sold" shown, nothing held or charged. |
| **30 of our customers and 5 rival-agency holds race for 8 seats** | The supplier never oversells (`BEGIN IMMEDIATE` + guarded UPDATE). Exactly as many of our bookings are kept as the supplier holds for us; the rest are told "sold out". |
| **Supplier down** | Browsing and search work. New bookings fail fast and closed with nothing left behind (the circuit breaker opens after 3 failures). Place-order is refused. Releases and retries queue up and drain on recovery; the mirror catches up on the next pull. |
| **Hold request timed out after the supplier committed it** (`commit_then_drop`) | The retry with the same idempotency key returns the stored hold: one supplier hold, booking kept. If the customer was already told "nothing was booked", the queued release closes the reference, and Reconcile finds any orphan. |
| **Paid while the supplier cannot confirm** (outage, 5xx, timeouts) | The booking stays confirmed locally, the payment is kept, the customer sees *Confirming*, and no confirmation e-mail is sent yet. Retries with backoff; if the supplier hold lapsed meanwhile, re-hold then confirm. On recovery: confirmed at the supplier and **one** confirmation e-mail. After 2 hours: `supplier_stuck` flag and an *Action needed* e-mail. **Never auto-cancelled or refunded because the supplier is temporarily failing.** |
| **Paid, then the supplier definitively refuses** (hold lost and seats gone, departure closed) | Booking cancelled (`supplier_rejected`), seats released, **automatic full refund exactly once** (Task 2's refund compare-and-swap), one customer e-mail ("We could not confirm your booking …"), one admin *Action needed* e-mail, an order note saying the refund was automatic. No generic "cancelled" e-mail. A failed refund goes to Task 2's refund-failed path. |
| **Duplicate, forged, stale or oversized pings** | Forged, stale (±300 s) or oversized → 401. Ten duplicates → coalesced into one pull (`GET_LOCK`). Pings carry no data, so they cannot corrupt anything; an older snapshot replayed afterwards changes nothing. |
| **10 parallel customer cancellations** | One refund (Task 2), one supplier cancel. |
| **A supplier hold we no longer need** (orphan) or **a booking whose supplier hold vanished** (missing) | Reconcile (hourly, and `supplier-reconcile --fix`) releases orphans older than 10 minutes, and re-holds missing ones under a new reference, or rejects them as above. |
| **Supplier reset** (new epoch) | Full resync; bookings converge against the new supplier state through Reconcile. |
| **Local departures on a supplier tour that the supplier does not know** (data from before the tour was mapped) | Reconcile reports `unlinked_departure`; `--fix` closes them for new sales. Their bookings are kept (closing never cancels bookings) and stay listed as `unlinked_bookings` until a person rebooks or cancels them. |

### Decisions (agreed before implementation)

| # | Decision | Why |
|---|---|---|
| Q1 | A definitive supplier refusal after payment → **automatic full refund** | The customer has paid for seats that don't exist; waiting for a person only delays the inevitable. Refund-once machinery already existed (Task 2). |
| Q2 | **Fail closed** when the supplier is unavailable | Selling without a supplier hold risks overbooking a pool other agencies share. Browsing keeps working from the mirror. |
| Q3 | **"Confirmed" waits for the supplier** | A confirmation e-mail must not be followed by "sorry, we couldn't confirm". The customer sees *Confirming* meanwhile. |
| Q4 | **8 of 10 tours linked** | Shows both models side by side; unlinked tours prove Tasks 0–2 behaviour is unchanged. |
| Q5 | **Poll + notify-then-pull** | Polling is self-healing; the ping makes it fast. Pings carry no payload, so duplicates, losses and reordering cannot corrupt state: the versioned pull is the only writer. |

### Trade-offs

- **Mirror + hold** vs. a live supplier call per page: fast browsing, search unchanged and a site that survives supplier outages, at the cost of a few seconds of staleness that the supplier hold makes safe.
- **Payload-free pings** vs. payload webhooks: one extra request per change, but no per-agency payloads, ordering or replay problems.
- **Local commit first, then supplier hold** vs. a call inside the transaction: no row lock held over HTTP, and the failure case (an unknown outcome) is handled by closing the reference rather than by a distributed transaction.
- **State-based convergence with a worker** vs. event handlers that call the supplier: anything missed is found later, at the cost of up to a minute's delay for background actions such as releases.
- **Fail closed**: during an outage no new supplier-tour sales, in exchange for zero overbooking risk.
- **Auto refund on definitive refusal only**: temporary failures never move money; a paid booking can wait in *Confirming* for hours during a long outage (flagged after 2 hours).

## 5. Timezone rules

- "Now" always comes from an injected `Clock` in the **WordPress site timezone** (`wp_timezone()`). That handles both a named timezone and a manual UTC offset.
- The SQL never calls `NOW()` or `CURDATE()`, because the database container runs in UTC. A test scans the plugin's string literals to enforce this.
- Departure date and time are site-local wall-clock values. A departure is **bookable** if it starts later than now plus the cutoff (`wptb_booking_cutoff_minutes` filter, default 0).
- The same rule is re-checked inside the seat UPDATE, using a site-local cutoff string computed in PHP.
- Dates are displayed with `wp_date()`. Audit timestamps are stored in UTC.
- The demo site deliberately uses `Europe/London` (configurable with `WP_TIMEZONE`), not UTC.

## 5a. Search: accuracy and performance (Task 1)

**One departure must satisfy the whole date search.**
- A date search is one `EXISTS` over the departures table. The **same row** must be inside the window, `scheduled`, have `seats_reserved < capacity` and start after the site-local cutoff. These are the rule and the PHP-computed cutoff that booking uses (§4–§5).
- So a tour with a sold-out departure inside the window and an open one outside it is **not** listed, and neither is a departure that started this morning.
- Search reads the live seat counter. Booking the last seat removes the tour from date results on the next request, and a cancellation brings it back (PHPUnit and the adversarial suite both check this).
- Destination (with child destinations), price, dates and sort combine into **one SQL query**. WordPress paginates and counts it, and a tour in two matching destinations is counted once.
- "Only tours with seats available" without dates means: at least one open, future departure.

**Price: benchmark first, then a lookup table.**
- As agreed, price filtering was measured before any table was added. `tests/perf/benchmark.php` generates N tours in a **separate database** with realistic surroundings: 3N other posts, 7 meta rows per tour plus attachment meta, and 12 departures per tour, some sold out or cancelled.
- WordPress itself builds each query (nothing runs on the dev site). The benchmark then compares a `meta_query` on `_wptb_price` with a join to an indexed lookup table, checks that both return the same tours, and records EXPLAIN plans.
- Medians over 15 runs, archive query (with total count), MariaDB 11.4 in Docker on a laptop:

| Query (median ms, `meta_query` → lookup) | 1,000 tours | 10,000 tours | 50,000 tours |
|---|---|---|---|
| A. Archive: price 50–150 | 2.8 → 1.1 | 22.0 → 2.7 | 114.6 → 12.6 |
| C. Archive: price + Portugal + next 30 days | 4.3 → 1.2 | 70.5 → 4.6 | 682.7 → 21.5 |
| D. Block: 12 cheapest tours, no filter | 6.2 → 0.38 | 61.6 → 0.42 | 316.4 → 0.44 |
| E. Archive: all filters + price sort | 4.6 → 1.2 | 67.8 → 4.6 | 637.5 → 22.3 |

  Both variants returned identical tours in every scenario. The query the plugin ships was measured separately and matches the lookup column (50,000 tours: C 21.7 ms, E 21.5 ms, D block 0.44 ms). The one slower shipped case is the archive sorted by price with **no** filter (129 ms at 50,000 tours, `meta_query` 414 ms): it counts all 47,500 matches for pagination.

- **Decision: lookup table.** With `meta_query`, MariaDB has to start from departures or postmeta, build a temporary table and filesort; the cost grows with the number of tours. The lookup table lets it start from the price index, and a "cheapest first" block reads only as many index entries as it shows. The full tables and EXPLAIN output are in [`tests/perf/RESULTS.md`](tests/perf/RESULTS.md).

**Keeping the lookup table right.** It is modelled on WooCommerce's `wc_product_meta_lookup`. Post meta remains the source of truth and the table is derived from it:
- **Sync:** the `added/updated/deleted_post_meta` hooks for `_wptb_price` on tours, plus `deleted_post`. Every WordPress write path goes through these: the editor and meta box, REST, `wp_insert_post()` `meta_input`, WP-CLI and importers.
- **One definition:** a single SQL expression computes the expected row from the meta, so sync, rebuild and drift checks cannot disagree.
- **Migration:** schema version 1.1.0 creates the table and backfills it on upgrade and on activation.
- **Failures:** a failed sync never breaks saving a tour. It is logged and sets a flag, and the next request rebuilds the table.
- **Writes that bypass WordPress** (raw SQL imports, restored backups) are caught by a daily cron rebuild. `wp tour-booking reconcile` reports missing, stale and orphan rows, and `--fix` rebuilds.
- **Price sort:** `INNER JOIN … ORDER BY price, tour_id`, which is exactly the index order. The trade-off was measured: a LEFT JOIN that keeps unpriced tours last forced a filesort of every tour (13× slower even at 1,000 tours). Tours with **no price at all** (possible only through code, because the editor requires one) are therefore left out of price-sorted lists. They still appear in the default order.

**Caching and query count.**
- `WP_Query` caches result IDs keyed on the SQL and on post changes. Seat changes don't touch posts, so availability searches set `cache_results => false` and prime post, meta and term caches in bulk instead.
- Cards load the departures of all listed tours in one query. A PHPUnit test checks that rendering 2 or 8 result cards takes the same number of queries.

**Input handling.**
- The search form uses GET with no nonce: it is read-only, and URLs must be shareable.
- `SearchCriteria` validates every parameter:
  - strict date and price formats;
  - length limits;
  - a whitelist for the sort;
  - arrays rejected.
- An unknown destination matches nothing (with a notice) instead of silently widening to all tours.
- Values reach SQL only through `$wpdb->prepare` and are never echoed raw.

## 6. Security

- **Nonces:** on the booking form, the meta box, and admin actions (bulk nonce).
- **Capability checks:** on every admin action. Admin state changes are **POST-only** and redirect after processing.
- **Input:** validated and sanitised. Oversized or malformed values are rejected, not truncated: arrays where scalars are expected, invalid e-mails or e-mail header injection, out-of-range seats, non-UUID keys.
- **Output:** escaped everywhere (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`).
- **SQL:** all queries are prepared. The admin status filter is whitelisted via the enum, and search wildcards are escaped.
- **Confirmation page:** needs a reference plus an HMAC token (`wp_hash`), so bookings can't be viewed by guessing references.
- **Booking form:**
  - A honeypot field.
  - A per-IP rate limit (`wptb_rate_limit` option, default 20 per 10 minutes). It uses `REMOTE_ADDR` only; forwarded headers are not trusted.
  - Generic error messages.
- **Direct access:** every plugin file has an `ABSPATH` guard. Uninstall keeps business data unless the site owner opts in.
- **Task 2: customer authorisation.**
  - My Account › Bookings shows a booking only if the user is logged in and `booking.user_id` is theirs. E-mail matching is never used.
  - "Not yours" and "doesn't exist" give the same 404, so references can't be probed.
  - Cancel and Pay are POST-only with a nonce bound to the action and booking id, then a 303 redirect.
  - Paying re-checks ownership; a cart line is honoured only for the session or user that owns the hold.
  - Customer data from orders is escaped on every screen (checked with injected markup in the admin list and My Account).
- **Task 3: supplier credentials and the ping.**
  - The supplier **issues** our agency key and ping secret on its first boot, into a Docker volume mounted read-only into WordPress. `wp-config` reads them into constants (`WPTB_SUPPLIER_KEY`, `WPTB_SUPPLIER_PING_SECRET`). They are never committed, stored in options, printed by scripts or written to logs (the smoke test checks the setup log). The other agencies' keys and the simulator's admin token live in a separate volume that WordPress cannot see.
  - Outbound calls go only to the base URL from a constant (no user input, so no SSRF), with `redirection=0` and short timeouts; logs record only the HTTP status and the supplier's error code.
  - The inbound ping (REST route `POST tour-booking/v1/supplier/ping`, header `X-Supplier-Signature: t=…,v1=…`) is verified in its `permission_callback`: HMAC-SHA256 of `"<t>.<body>"` compared with `hash_equals`, a ±300-second window, and a body of at most 2 KB. Anything else gets 401. A valid ping only triggers a pull from the supplier; its content is never trusted.
  - The supplier's API is reachable only inside the compose network. Its simulator endpoints need the admin token.


## 6a. Front end, themes and the demo site

**Theme compatibility (plugin).**
- **Block themes:** the plugin registers three block templates: single tour, tours archive and destination archive. They use core blocks plus the theme's own header and footer template parts. A theme template with the same slug, or an edit in the Site Editor, always wins.
- **Classic themes:** archives fall back to `templates/classic-archive.php` (`get_header`/`get_footer`) unless the theme has its own archive template. Tour pages use the theme's `single.php`, because all tour content is added through `the_content`.
- **Overrides:** every visual piece is a template a theme can override in `{theme}/tour-booking/`.
- **Styles:** all CSS is scoped under `.wptb` and reads the theme's colours, wide width and button styles through CSS custom properties, with fallbacks. Assets are versioned by file time, so edits are never stuck in a browser cache.
- **No new dependencies:** no page builder, no JS framework, no build step.
- **No N+1 queries:** a listing loads all its tours' departures in one query.
- **Checked on two themes:** with browser automation on WordPress 7.2's default theme **Ipsum**, and on **Twenty Twenty-Five**.

**Demo site (not the plugin).** `docker/demo/site.php` runs after seeding and can be turned off with `DEMO_SITE=0`. It does the following:
- Gives the site a fictional brand ("Little Compass Tours").
- Builds a home page from core blocks: a hero, popular tours (the shortcode), destinations and "How booking works". The "How booking works" steps follow the booking flow the site runs when the script runs: requests confirmed by our team (no online payment), online payment, or online payment with partner-operator (supplier) tours. Re-run the script (or `./bin/up.sh`) after switching payments or the supplier on or off.
- Adds a navigation menu (All tours, Destinations, How it works) and a footer.
- Styles the two hero buttons through the site's Additional CSS (Global Styles), scoped to `.demo-hero__actions`: same size, font and pill shape; solid white primary; dark translucent secondary with a white border; visible hover and keyboard-focus states; stacked full width under 600px. White text on the secondary keeps at least 9:1 contrast even over a pure-white photo.
- Deletes WordPress' "Hello world!" post and "Sample Page".

The home page, menu and footer markup was checked in the block editor: every block is valid. Tour photos are freely licensed Wikimedia Commons images, credited in [`fixtures/images/CREDITS.md`](fixtures/images/CREDITS.md) and under each photo.

## 7. Tests

| Suite | Command | What it proves |
|---|---|---|
| PHPUnit integration (243 tests, ~4,660 assertions; 201 without WooCommerce) | `./bin/test.sh` | Rollback on injected failures (exception before commit, DB error after INSERT); mail failure doesn't undo a booking; idempotent replay, payload conflict, unique-index race fallback; cancel/confirm compare-and-swap incl. simulated lost race; corrupted-counter refusal; site-timezone rules (Auckland, Los Angeles, manual +5:30 offset, cutoff filter, admin past-date rule); input validation (14 adversarial inputs); CSRF/nonce, honeypot, rate limit, escaping of prefilled values, forged confirmation tokens; admin capability, nonce and GET-is-safe checks, bulk duplicate IDs; meta box inventory rules; schema (InnoDB, unique keys, CHECK); seeding idempotency; reconcile; front end (one-query departure loading for listings, card availability states, escaping, shortcode filtering, seat selector limited by the chosen departure and the per-booking maximum, sold-out dates disabled, money formatting, block templates registered, fixture images: path-traversal rejected, attached once with credit). **Task 1 (70 tests):** search input validation (18 adversarial inputs, swapped ranges, past dates, Auckland timezone); one departure must satisfy the whole date search (sold out inside + open outside, cancelled, boundary days, started this morning vs tonight); a combined-filter matrix where each tour fails exactly one condition; child destinations without duplicates; inclusive numeric price bounds; price sort with stable ties; booking the last seat removes a tour from results and cancelling restores it; archive main query, pagination keeping the search, `noindex`, notices with no reflected input; constant query count for 2 vs 8 cards; lookup table sync on every write path (meta API, `wp_insert_post` `meta_input`, meta box, delete), a failed sync that heals on the next request, rebuild, drift, schema upgrade from 1.0.0; blocks registered from `block.json`, filtered output, hostile attributes clamped, *next N days* relative to today, live availability without re-saving, *View all* link, unique form IDs, block-renderer endpoint permissions and attribute validation. **Task 2 (47 tests; `bin/test.sh` runs three configurations: no WooCommerce 179 tests, WooCommerce with HPOS 212, WooCommerce with posts storage 212):** the held/expired lifecycle with the seat-holding status list derived, not hard-coded; expiry boundaries with a frozen clock; lazy expiry freeing seats for a new customer; schema upgrade 1.1.0 → 1.2.0; what the customer is told for every status and refund state (never "not charged" after a payment). With WooCommerce: cart pricing from the booking snapshot, and refusal of direct add-to-cart, Store API add-item and quantity tampering; checkout validation of expired, foreign and cancelled-departure lines; order linking and relinking, with the superseded order cancelled; every order status and payment path, including duplicate callbacks; a payment landing while the hold sweeper cancels the order (booking kept, order restored); late payment, both when seats are free and when sold out (on hold, one alert, and an admin override respected but a duplicate callback cannot leave the order processing); a payment without seats e-mails the customer once with the refund amount and never sends WooCommerce's "order received" e-mail, even on duplicate callbacks (with a control proving WooCommerce's customer e-mails are live in that test); My Account, the bookings list and the order page say *Refund due*, then *Refunded* after the admin refunds the line; a payment of a superseded order flagged for refund, with one customer e-mail; refunds (full, line, partial amount); the sweeper self-healing paid orders; customer cancellation (policy and cutoff in the site timezone, refund once, refund failure); My Account ownership, the same 404 for another customer's and a missing booking, CSRF and GET safety, escaping; HPOS compatibility declaration, and a scan rejecting post-meta or post-query access to orders; Reconcile order checks; idempotent seeding of customers and orders. **Task 3 (31 tests; 201 / 243 / 243 across the three configurations), against the real mock supplier code run in-process (`tests/phpunit/support/InProcessSupplier.php` calls `supplier/api.php` with a temporary SQLite database and injectable faults):** schema 1.3.0; import and linking, capacity = what we can sell; a supplier sell-out hides the departure with no supplier call; older and duplicate snapshots ignored; `GREATEST` never drops capacity below our own seats; a new epoch triggers a full resync; a booking is held at the supplier first, with one request e-mail; a replay sends one supplier hold; stale mirror (another agency sold the seats): refused, cancelled, nothing leaked; unreachable supplier: fails closed, released later by the worker; circuit breaker; temporary failures never cancel; releases only through the worker, never inline; pending holds kept alive up to the cap, then flagged once; admin confirmation waits for the supplier before the e-mail; Reconcile orphans, missing holds and unlinked departures (closed, bookings kept and still listed); the counter reconciler re-derives linked capacity; meta box refuses edits of supplier departures; the tour page's "How booking works" for supplier and agency-operated tours, with and without payments (a supplier tour is never promised confirmation at payment); ping signatures (valid, empty, wrong, stale, oversized); unlinked tours unchanged. With WooCommerce: placing the order extends the supplier hold; placing the order refused while the supplier is down (seats still held); paid → confirmed at the supplier, one e-mail; payment kept through a confirm outage, then confirmed on recovery; a hold that lapsed during the outage is re-held and confirmed; definitive refusal after payment → cancelled, refunded once, the right e-mails; late payment after expiry re-held under a new reference; self-cancel refunds at once and cancels at the supplier later. |
| Adversarial (116 checks) | `./bin/adversarial.sh` | Against the real running site, with separate processes and connections: 50 concurrent bookings for 5 seats → exactly 5 booked; 20 concurrent identical submissions → 1 booking, same reference; 10 concurrent cancels → released once; CSRF/GET/honeypot; stored XSS; malformed input; rate limiting; **search** with XSS, arrays, SQL fragments, absurd and oversized parameters (no errors, nothing reflected); a date search before and after 10 concurrent bookings sell a departure out, and after a cancellation; global "no drift" invariant. **Task 2 (section J, 39 checks):** 30 concurrent holds for 5 seats; 20 identical submissions in one shop session (1 booking, 1 cart line); Store API add-item and quantity tampering; 10 parallel signed payment webhooks (confirmed once, one note, one customer e-mail) and a forged one; the hold sweeper in 5 processes racing 5 payment webhooks; late payment after a sell-out (on hold, refund due, one admin e-mail checked in Mailpit), then 5 processes calling `payment_complete()` directly, bypassing the gateway's de-duplication: one customer "could not confirm … full refund" e-mail, no "order has been received" e-mail, and My Account over HTTP shows *Refund due* and never "not charged"; 10 parallel self-cancellations over HTTP (refunded once); My Account access control (another customer, anonymous, forged/missing nonce, GET); stored XSS in the admin list and My Account; Reconcile reports only the expected problem. **Task 3 (section K, 40 checks; against the real supplier container, other agencies using its public API with their own keys):** K1 30 of our customers and 5 rival-agency holds race for 8 seats in parallel: the supplier sells exactly 8, and our booked count equals both the supplier's allocation to us and our local seats; K2 a rival sells the last seat with pings off: our attempt is refused ("just sold"), the booking cancelled without e-mail and the mirror corrected; K3 supplier down: 5 bookings fail closed, the circuit opens, pages still serve, recovery works; K4 `commit_then_drop`: booked with one replayed hold; slow timeouts: fail closed, then released by the worker; K5 paid while confirm is down: confirmed locally, payment kept, *Confirming* page, no e-mail; on recovery one confirmation e-mail; K6 hold stolen after payment: `supplier_rejected`, one refund, one customer and one admin e-mail, no generic cancel e-mail; K7 forged and stale pings → 401, 10 duplicate pings → 204 and one pull, an older snapshot ignored; K8 10 parallel self-cancels: one refund, one supplier cancel; K9 an injected orphan and a missing hold: reported, fixed, re-held under a new reference; K10 invariants across all departures (supplier never oversold; our allocations = our seat-holding bookings). |
| Smoke (75 checks) | `./tests/smoke/fresh-start.sh` | Runs in its **own compose project** (`tour-booking-smoke`, own volumes and ports 8180/8125), so the development site and its bookings are untouched; the project is removed afterwards. Fresh volumes → one command → site, plugin and seed OK; re-provisioning is idempotent; setup with the database down fails fast with a clear message; `bin/up.sh` propagates a failing setup's exit code and prints diagnostics; no credentials in output; home page shows tour cards, every tour has a photo, WordPress sample content removed; hero button styles applied; schema 1.3.0, price lookup table backfilled, `reconcile` clean, daily rebuild scheduled; both blocks registered, the home page stores and renders them (including the *next 7 days* block with window dates and *View all*), the block preview endpoint refuses anonymous requests; search by destination + price, by date window (only the tour with a departure inside it), price sort, invalid input with notices, unfiltered archive unchanged and indexable. **Task 2 (18 checks):** WooCommerce 11.4.1 installed and active; store public (not in coming-soon mode); provisioning markers release the cron service; HPOS authoritative with sync off and no incompatible plugins; cart/checkout/account pages; one hidden virtual booking product; only the test gateway available, and none of it loaded without `WPTB_DEV_GATEWAY=1`; cron service running; 7 demo orders linked and consistent; tour page in payment mode; anonymous My Account shows the login form; a demo customer sees their bookings; hold sweeper scheduled; demo orders and the product not duplicated on re-provisioning. **Task 3 (11 checks):** supplier service healthy; our agency key never appears in the output; supplier synchronisation on; 8 tours mapped and 17 departures imported; other agencies' sales reflected (Golden Circle's first departure: 1 of 16 seats sellable); the 8 demo bookings on supplier tours held or confirmed at the supplier; `supplier-reconcile` consistent; worker and hourly reconcile scheduled; an unsigned ping → 401; `SUPPLIER=0` switches the supplier off. **Booking instructions (6 checks, over HTTP):** the home page's "How booking works" and the tour pages match the booking flow, both with payments (pay online; agency-operated tours confirmed at payment; supplier tours confirmed by the operator after payment, refunded if not) and with payments switched off (requests confirmed by our team), then the payment flow is restored. |
| Benchmark | `./bin/benchmark.sh` | Search query time and EXPLAIN plans at 1k/10k/50k tours, `meta_query` vs. lookup table vs. the shipped query, with an identical-results check (§5a, [`tests/perf/RESULTS.md`](tests/perf/RESULTS.md)). |

The WordPress test framework wraps every test in its own transaction, so under tests `Transaction` switches to SAVEPOINTs (filter `wptb_transaction_use_savepoints`). A nested `START TRANSACTION` would otherwise implicitly commit the test's transaction. Genuine cross-connection races are covered by the adversarial suite.

**Task 3 browser walkthrough** (Chrome, isolated smoke stack, `./bin/supplier.sh` driving the supplier):
- **A. Another agency sells the last seat.** With pings on, the tour page showed the date as sold out within seconds of `supplier.sh sell-out`. With pings off (stale mirror), booking the "available" date gave "Sorry, those seats were just sold"; nothing was held and the page then showed the corrected availability.
- **B. Supplier unavailable.** With supplier faults switched on (`supplier.sh faults …`): "We could not confirm availability with the tour operator just now, so nothing was booked"; browsing and search kept working; the worker retried the queued release with backoff and released it after `faults clear`.
- **C. Confirmation fails after payment.** Paid with the delayed test card, then `supplier.sh steal` before the webhook: the order was refunded once automatically ($138, order note "refund issued automatically"); Mailpit had one customer e-mail "We could not confirm your booking …" and one admin "Action needed: supplier refused booking …", and no "Booking confirmed"; My Account said "The tour operator could not confirm these seats … A refund was issued".
- **Found and fixed during the walkthrough:** a supplier refusal while *creating* a hold left the booking's `supplier_state` at `requested` (a stale compare-and-swap expectation). Fixed, with a PHPUnit regression assertion.
- All three reconcilers were clean afterwards.

## 8. Assumptions

- Tours run on **fixed scheduled departures**, each with a capacity and a start time; there is no open "any day" availability.
- Price is **per person**, in a single currency (`wptb_currency` option or filter, default `USD`). There are no child/adult tiers, discounts or taxes.
- Without payment (Task 0), a booking is created **`pending` and holds seats** until an admin confirms or cancels it. Pending bookings don't expire (with payments on, unpaid holds do: §4a).
- **Guests can book.** `user_id` is stored when the visitor is logged in.
- Only Administrators get `manage_tour_bookings`. Other roles can be added with the `wptb_booking_manager_roles` filter before activation.
- Target platform: WordPress 7.2 on PHP 8.3 (the Docker images). The plugin declares WordPress 6.5+ and PHP 8.1+.
- Theme: **Ipsum**, the default block theme of WordPress 7.2. The front end was also checked in Twenty Twenty-Five (see §6a).
- Seed data uses **relative dates** (day offsets from today), so the demo never runs out of upcoming departures. The brand "Little Compass Tours" and all customers in the seed data are fictional.

**Task 1**
- A date search means "a departure **starts** in this window". Multi-day tours are matched on their start date.
- Price search uses the tour's per-person price (one price per tour; per-departure pricing doesn't exist yet).
- A country includes its cities, through the destination hierarchy.
- Visitors who search are looking for something they can book, so any date filter implies "has seats". Without dates, sold-out tours stay listed (with a *Sold out* badge), as in Task 0.
- Search pages are for visitors, not search engines, hence `noindex, follow`. Unfiltered archives stay indexable.

**Task 3** (decisions Q1–Q5 in §4b)
- **The supplier is authoritative** for linked departures: capacity, status and dates come from it. Our departure editor shows them read-only.
- **The supplier API is a mock** designed for this task, with features a good real supplier API would have: per-agency keys, idempotency keys with stored responses, holds with a TTL and a maximum life (72 h), a versioned change feed, an epoch, agency-scoped availability (`held_by_you`) and signed "changed" pings. A real supplier lacking some of these would need adapters, for example polling only, or a reservation lookup instead of idempotency keys.
- **Holds at the supplier mirror our holds** and last 15 minutes longer than the local hold, so our sweeper always acts first.
- **Prices stay ours.** The supplier provides inventory only; the tour's price, currency and the payment flow are unchanged.
- A departure is linked by **(tour, date, time)** in the site timezone; the supplier runs in the same timezone in this setup.
- **One supplier.** A tour maps to at most one supplier product (`_wptb_supplier_product`).

**Task 2** (decisions agreed before implementation)
- **An account is required** for tour orders. Guest checkout stays possible for other products; Task 0 guest bookings (payments off) are unchanged and still viewable through their signed link.
- **Self-cancellation with an automatic full refund** until 48 hours before departure (`wptb_customer_cancel_cutoff_hours`); after that, "contact us". Unpaid holds can always be cancelled.
- **Holds: 15 minutes in the cart, 60 once the order is placed.** WooCommerce's own "hold stock" setting doesn't apply because the product has no stock; our holds are the inventory.
- **Admin cancellations never move money.** Refunds from the admin are WooCommerce's normal refund flow, which our hooks follow.
- **One hidden product** for all tours, rather than one product per tour. Per-tour reporting is in Tours › Bookings.
- WooCommerce is a **soft dependency**: no `Requires Plugins` header. Without it, or with `wptb_payments` off, the site is the Task 0/1 site.
- Tour lines are **not taxable** (taxes are off in the demo store). The shop currency (USD) becomes the booking currency.
- An offline gateway that leaves an order **on-hold** moves the booking to `pending`. That is "awaiting payment confirmation", and it waits for an admin as in Task 0 instead of expiring.

## 9. Exclusions and known limitations

**Task 3**
- **WooCommerce's own "order received" e-mail goes out at payment, before a supplier refusal** that happens in the same request (seen in browser scenario C). The customer then gets the plugin's accurate "We could not confirm your booking … full refund" e-mail and WooCommerce's "Refunded order" e-mail. Suppressing WooCommerce's e-mail would mean delaying it until the supplier confirms; left as is.
- **The mirror can be stale** for a few seconds when pings work, and up to about a minute when they don't. That never oversells (the supplier hold decides), but a customer can be told "just sold" for a date that looked available.
- **A paid booking can wait in *Confirming*** for as long as the supplier is down. It is flagged for a person after 2 hours; it is never auto-cancelled for a temporary failure (by design, Q2/Q3).
- **Late payment race.** As in Task 2, seats are guaranteed only while the hold is live. A payment that lands just after a lapsed supplier hold was released is re-held under a new reference if seats remain; otherwise it is refunded automatically (Q1).
- **Pending bookings** (offline gateway, or Task 0 requests with payments off) keep their supplier hold for at most the supplier's maximum hold time (72 h). After that, an admin must confirm or cancel (flag + e-mail); if the hold lapses, seats are re-held only while available.
- **Upgrading an existing site:** departures created before a tour was mapped are not known to the supplier. `supplier-reconcile --fix` closes them for new sales and keeps their bookings, listed as `unlinked_bookings` for a person to rebook on a supplier date or cancel; nothing does this automatically. On the development site this affects 5 demo bookings from Tasks 0–2 (rehearsed on a copy of its database). A fresh install has none: supplier tours get their departures from the supplier.
- **The worker runs once a minute.** Releases and cancellations at the supplier can lag by a minute (more with backoff during an outage). Those seats are ours at the supplier until then, so this is safe, but other agencies see them a little later.
- **Reconcile reads every active reservation** in one response; a very large agency would page it.
- **The mock supplier is a test double.** It uses `php -S` and SQLite, it is not hardened for production, and it is reachable only inside the compose network.
- **Not done:** an admin screen for supplier status (CLI and the tour editor only); per-departure prices from the supplier; multiple suppliers.

**Task 2**
- **No rescheduling, no change of traveller count, no partial (per-seat) cancellation.** A partial refund smaller than a booking's line is recorded on the order only; seats change only when a whole line is refunded.
- **Displayed "seats left"** can include holds that lapsed up to ~1 minute ago, until the sweeper runs. A customer who tries to book is never blocked by them: a full-looking departure first expires its own lapsed holds and retries.
- **"Pay now" while an asynchronous payment is still pending** (test card `…0341` during its 60 seconds) is offered, because WooCommerce treats a pending order as payable. A second payment of the same order is refused once it is paid. A payment of a superseded order is detected and flagged for refund (§4a).
- **Refund failures need a human.** The plugin never retries a refund automatically, which avoids double refunds. The admin is alerted and Reconcile lists it until a manual refund marks it done.
- **Paid bookings on a trashed order** are left untouched and logged, rather than guessed at.
- **Reconcile's order checks** scan every booking linked to an order. That is fine for thousands; a very large shop would want them batched.
- **Demo data ages:** the seeded "awaiting payment" and "failed" demo holds expire 60 minutes after seeding (as they should), and become expired bookings with cancelled orders. There is no "paid, already travelled" demo order, because seed dates are relative and in the future.
- **Not done:** a GDPR personal-data exporter and eraser for bookings (mentioned for Task 2 in the Task 0 notes). Translations (`.pot`) are still not shipped.
- **Real gateways** were not tested; only the local test gateway and WooCommerce's refund API. A real gateway's webhooks reach the same WooCommerce hooks.
- **WooCommerce order statuses have no compare-and-swap**: the last writer wins. Bookings are protected (every booking change is a compare-and-swap, and a paid booking is never cancelled by clean-up). For the order status, the plugin restores the known races: sweeper against payment, and duplicate callbacks after a "paid without seats" flag. A third party changing the order status at the same moment could still leave it briefly wrong; Reconcile reports any mismatch between orders and bookings.
- **Duplicate customer e-mails from WooCommerce** for an ordinary paid order, on parallel duplicate callbacks, depend on the gateway deduplicating its events. The test gateway does. The plugin confirms and e-mails about bookings once either way, and for a payment without seats it suppresses WooCommerce's order e-mails itself.
- **WooCommerce's "processing", "completed" and "on hold" customer e-mails stay off for an order flagged "paid without seats" or "duplicate payment"**, also if an admin later rebooks the customer and completes the order. The admin then tells the customer (the booking e-mails, e.g. *Booking confirmed*, still go out). WooCommerce's "Refunded order" e-mail is not suppressed: it is accurate.
- **The "paid without seats" and "duplicate payment" customer e-mails are plain text from the plugin** (like the Task 0 booking e-mails), not WooCommerce-styled templates, and are not editable under WooCommerce › Settings › Emails.
- **The checkout summary refresh after a declined card** is a small script on WooCommerce's documented `extensionCartUpdate()` API and the `wc/store/checkout` data store. It applies to the Checkout block only; the classic checkout reloads its review table itself.
- **Not checked in a browser:** the classic (shortcode) checkout and cart, which are covered by PHPUnit only; the demo uses the Checkout block.
- The theme's empty-cart page stretches WooCommerce's "Browse store" button. That is theme styling, left as is; the link itself now goes to the tours.

**Task 1**
- **Travellers filter:** left out by agreement ("has at least N seats"). The availability SQL takes it as one more condition on the same departure row when it is added.
- **No free-text search** (by tour name), no map, no facet counts ("Portugal (3)"), no live results without a page load. The form is a plain GET form that works without JavaScript.
- **Tours with no price at all** are left out of price-sorted lists (§5a). The editor always stores a price, so this affects only tours created through code.
- **Ties in a price sort** are ordered by tour ID, not by title, so the database can read the price index in order.
- **Caching:** results depend on live seat counts. Pages with a Tours block or a date search should not be full-page cached for long, as for tour pages (see below).
- **Block preview:** the editor preview is the real server output, but links in it are inert, and it refreshes after each settings change with a short delay.
- **The benchmark** runs on one laptop in Docker with MariaDB's default 128 MB buffer pool. The numbers are for comparison, not capacity planning.
- **Not checked in a browser:** the editor on a phone-sized screen, and right-to-left languages.

**Task 0**

- **Out of scope:** payments, customer self-service, search and blocks (Tasks 1–3); per-departure pricing; translations (strings are wrapped, but no `.pot` file is shipped yet); a GDPR exporter/eraser (planned with accounts in Task 2).
- **Full-page caching:** this would cache the form's nonce and idempotency key. Exclude tour pages from page caches; rendering the form client-side is a candidate for a later task.
- **Rate limiting:** it uses transients and is best effort, not atomic. The integrity guarantees don't depend on it.
- **Classic themes:** the classic-theme template path is covered by code review only. No classic theme ships with WordPress 7.2, so it was not checked in a browser.
- **WordPress 6.5–6.6:** the plugin's block templates need `register_block_template()` (6.7+). On older versions the theme's own single and archive templates are used; tour pages still work through `the_content`.
- **Without JavaScript** the booking form still works and the server validates every choice, but the travellers list is sized for the pre-selected date and the price summary does not update live.
- **Demo site styling is per theme:** the demo footer and the hero button CSS are stored as Site Editor customisations of the active theme (Ipsum). After switching theme, re-run `docker/demo/site.php` to restyle.
- **Theme features:** the theme's own extras are left as they are, for example Ipsum's floating search button on pages.
- **No booking detail screen:** the list shows phone and notes inline. This was a planned cut-line.
- **Departure UI:** the departure editor is a classic meta box inside the block editor. With the block editor, the meta box is not re-rendered after saving; reload to see newly added rows. Re-saving is harmless thanks to the unique index.
- **Cancelling a departure** does not cancel its bookings automatically. The admin is warned to review them.
- **DST edge case:** a departure in a DST-ambiguous hour uses PHP's default resolution.

## 10. External services and providers

| Service | Purpose | Notes |
|---|---|---|
| Docker Hub images: `wordpress:7.2-php8.3-apache`, `wordpress:cli-3.0.1-php8.3`, `mariadb:11.4.14`, `axllent/mailpit:v1.28`, `composer:2`, `php:8.3-cli` (Task 3 mock supplier) | Local runtime, provisioning, test runner, mail capture, mock supplier | Pinned tags. |
| Packagist (`phpunit/phpunit` 9.6, `yoast/phpunit-polyfills` 4, `wp-phpunit/wp-phpunit` 7.2.0) | Test tooling only | Installed into a Docker volume, not committed. |
| Wikimedia Commons | Demo tour photos (CC BY / CC BY-SA), downloaded once and committed | Credits in `fixtures/images/CREDITS.md`; nothing is fetched at runtime. |
| Mailpit (local container) | Captures every e-mail WordPress sends | Nothing leaves the machine. |

| WordPress.org plugin directory: **WooCommerce 11.4.1** | Shop, cart, checkout, orders, refunds, My Account (Task 2) | Downloaded by `docker/setup.sh` on first start, version pinned (`--force` if a different version is installed). Usage tracking, marketplace suggestions and onboarding are switched off. |

No third-party APIs, credentials or API keys are used. Task 1 adds no dependencies: the blocks use the WordPress scripts that ship with core. Task 2 adds WooCommerce (above). The payment gateway is a **local simulation** (§4a), so no payment provider is contacted and no account or key is needed. Task 3's tour supplier is a **local mock** (`supplier/`, §4b) running in its own container; its credentials are generated on first start and never leave the Docker volumes.

## 11. AI usage

Built with **Claude Code** (model Claude Opus 5.5) acting as the implementing agent, with the human author reviewing every step and intervening. The complete session exports, from the first prompt to the final README update, are [`transcripts/task-0-final.txt`](transcripts/task-0-final.txt), [`transcripts/task-1-final.txt`](transcripts/task-1-final.txt), [`transcripts/task-2-final.txt`](transcripts/task-2-final.txt) and [`transcripts/task-3-final.txt`](transcripts/task-3-final.txt) (see [`transcripts/README.md`](transcripts/README.md)).

### Task 0

**Process.** The architecture was proposed and agreed in a planning phase before any code was written. The human then tightened the booking workflow requirements (duplicate submissions, rollback, release-once, site timezone, service readiness). The implementation followed that plan, and each step was verified by running it. After reviewing the first working version, the human asked for a customer-facing polish round (listing, tour page, booking card, navigation, demo content), kept within Task 0 scope and verified in a browser on desktop and mobile. A final review round fixed the hero buttons.

**Human overrides and corrections**

| Human decision / correction | Effect |
|---|---|
| Chose "no commits until the end of each task" over the AI's recommendation (WIP branch, then squash) | One commit per task, tagged; no intermediate history. |
| Before coding, required handling of duplicate submissions, failed transactions, double release on repeated cancellation, site-timezone validation and reliable service readiness, all with tests | Became §4–§5 and most of the test suite. |
| Stopped a broad cleanup command (`docker rm -f` on every container of an image) and required cleanup scoped to this project and verified first | All teardown uses the compose project (`docker compose down`) or explicit, inspected IDs. |
| Rejected a setup script that printed the admin password in its READY line | Output shows URLs only; local access is documented in RUN.md. |
| Asked to verify how `docker compose wait` reports exit status, and to keep real exit codes when piping output | An experiment showed `wait` prints a sentence (not a number), returns the container's code, and reports **0 for a never-started container**. `bin/up.sh` was rewritten to check container state, start time and a READY marker from the current run, and to print diagnostics on failure. |
| Said the first version still looked like a default WordPress install, and asked for a professional experience: image-led tour cards with availability, a better tour page, a seat selector that follows the chosen departure (server validation kept), a price summary, navigation, no sample content. Demo-only customisation was to stay out of the plugin, with no page builder, search, blocks or payments, and checks on desktop and mobile | §6a. Plugin templates, scoped CSS and a small script; the brand, home page and menu in a separate demo script; 13 new PHPUnit tests and 4 new smoke checks. |
| Spotted that the secondary hero button blended into the photo, and asked for consistent buttons with accessible hover and focus states, scoped to the hero | Buttons restyled in the site's Additional CSS; contrast calculated (at least 9:1 for the secondary's text), keyboard focus checked by tabbing, layout checked at 1366, 390 and 320 px. |

**AI mistakes caught during development**
- The first `bin/up.sh` compared `docker compose wait` output to `"0"`. It would have failed every run, and under `set -e` would have exited without diagnostics. Found through the human's challenge above.
- `fail()` in `up.sh` used `$*`, which leaked the exit-code argument into the error message.
- `WP_DEBUG` was defined twice (the image's `wp-config.php` already defines it from `WORDPRESS_DEBUG`), causing warnings on every WP-CLI call.
- WP-CLI calls without `--url` triggered an `HTTP_HOST` warning in core during install.
- A test helper named `at()` collided with PHPUnit's static `TestCase::at()` (fatal error).
- The "no SQL clock functions" check produced false positives twice (on `$clock->now()`, then on a docblock). It was replaced with a tokenizer-based scan of string literals only, then shown to still catch real violations.
- Assumed the default theme was Twenty Twenty-Five. WordPress 7.2 ships **Ipsum**, which was noticed in the browser and the docs were corrected.
- The front-end polish had several layout bugs, caught by browser checks:
  - The tour layout and the archive were stuck at the narrow text width. Fixed by making them wide.
  - The archive template used a Shortcode block, which applied `wpautop` to the plugin's HTML (a stray `<br>` broke the card images). Fixed by using a bare shortcode.
  - Assets were cached across edits. Fixed by versioning them by file time.
  - Hand-written Cover markup did not match WordPress 7.2's saved format. Fixed and then checked block by block in the editor.
- The draft booking summary said the final price would be "confirmed by e-mail", contradicting the price snapshot stored with the booking. Changed to "This price is locked in with your request."
- The first demo home page used Ipsum's outline button style for the secondary hero button without checking it over the photo. The human noticed it was hard to read; contrast is now calculated rather than judged by eye.
- The demo script first saved the hero CSS through WordPress' `get_user_global_styles_post_id()`. Under WP-CLI (no user) that helper creates the styles post without its theme link, so each run made a new orphan post that the theme never read. Caught because the CSS was missing from the page. The script now finds or creates the post itself with the link; the smoke test checks there is exactly one.
- A Wikimedia photo labelled "Gullfoss" appeared to show a different waterfall, so it was replaced with the Strokkur geyser. One tour's text was rewritten to match its photo (Kinkaku-ji).
- During a manual curl check, the AI generated idempotency keys with tools that don't exist on Windows Git Bash. The server correctly rejected the empty key, and the check was redone properly.

**Trade-offs made with AI assistance** (see the plan in the transcript for the full discussion)
- **Custom tables for departures and bookings** vs. CPTs: correctness and query performance in exchange for writing the admin list table by hand.
- **A guarded atomic counter plus `reconcile`** vs. `SUM()` with `SELECT … FOR UPDATE`: lock-free and race-free; drift is detectable and repairable.
- **A classic meta box** for departures vs. a React sidebar: much faster to build; a known UX limitation in the block editor (see §9).
- **PHPUnit 9.6:** the most compatible choice for the WordPress 7.2 test library.
- **Shortcode plus block templates** for listings vs. a Gutenberg block: a block is Task 1 scope, and this keeps Task 0 free of a JS build step.
- **Demo styling outside the plugin** (demo script, Global Styles) vs. plugin CSS: the plugin stays theme-neutral, and a real site can drop the demo layer with `DEMO_SITE=0`.

### Task 1

**Process.** The AI reviewed the assignment and code and proposed an approach before writing anything. The human then decided the open questions. Implementation, tests, the benchmark and browser checks followed. The work was paused twice (interrupted session, interrupted benchmark) and resumed by the human.

**Human decisions**

| Human decision / correction | Effect |
|---|---|
| Benchmark price filtering **before** adding a lookup table; add it only if justified, and then with reliable sync and migration | A benchmark in a separate database at 1k/10k/50k tours with EXPLAIN plans (§5a). It justified the table, which ships with meta-hook sync, a 1.1.0 migration with backfill, self-healing, a daily rebuild and `reconcile`. |
| Native WordPress JavaScript APIs for the blocks, no build step | Editor scripts use the `wp.*` globals with hand-written `index.asset.php` files. |
| Include the separate *Tour search* block, reusing the existing filtering | One search template and one `SearchCriteria` for the archive, the block and the Tours block's *View all* link. |
| Leave the travellers filter out | Documented in §9; the availability SQL is ready for it. |
| Keep benchmarks, EXPLAIN output and regression tests in the verification | `tests/perf/` plus 70 PHPUnit tests and 10 adversarial checks. |
| Interrupted a long benchmark run, then asked to check whether it was still running or had finished before restarting | The container was found still running; the AI waited for it instead of starting a second run. |
| Asked for the fresh-start smoke test to run in an isolated compose project, preserving the development database and a manual booking | The smoke test now isolates itself by default (own project, volumes, network, ports; refuses the dev project name and busy ports) and gained 13 checks for the clean install, search and blocks. The dev stack was compared before and after: identical. |
| No commit or push before review | Nothing committed; one commit per task after approval (tag `task-1`). |

**AI mistakes caught during development**
- The **first price sort** used a LEFT JOIN so tours without a price stayed listed (last), with ties by title. This was added without measuring it. The benchmark of the shipped query showed it forced a filesort: 13× slower than the measured variant even at 1,000 tours. It was replaced with an index-order sort (§5a), and unpriced tours now drop out of price-sorted lists.
- The benchmark's "shipped query" rows were first measured while the plugin still used `meta_query`. Then, after the constructor changed, the benchmark crashed. Both were fixed and the benchmark was re-run.
- The search's SQL filter first read "now" from the plugin's own clock instead of the query's. Tests with a frozen clock would have been non-deterministic. Each query now carries its own site-local cutoff.
- A missing `use` import caused a fatal error on the dev site. It was found within a minute by the curl checks.
- PHPUnit found two real bugs:
  - a search from one main query could leak into the next in the same PHP process (reset per query);
  - an "undefined array key" warning when a block was rendered with incomplete attributes.
- Browser checks found three layout bugs:
  - on the archive (six fields) the date inputs overflowed into the price field (missing `border-box`, too narrow a basis);
  - the date placeholder was clipped at 320 px (the date pair now wraps);
  - in the editor sidebar the two date inputs overflowed the panel (now stacked).
- The query-count test was first flaky: WordPress loads theme roots once per process. A warm-up run fixed it, and a diff of normalised queries proved the cause.
- An adversarial "huge input" check first sent a 10 KB URL, which Apache rejects (414) before WordPress runs, so it tested nothing. It now sends a payload that reaches PHP.
- An adversarial check that could never fail (`… || true`) was removed before the first run.
- The Task 0 smoke test wiped the development project's volumes. Before running it the AI checked the database, found a booking the human had made by hand and stopped to ask; the human asked for an isolated run instead. Two checks in the AI's first draft of the extended smoke test could not work (one could never fail, one grepped multi-line HTML line by line); both were fixed before the run.
- While trying to open a shell, the AI accidentally re-ran the idempotent provisioning container. This did no harm, and it was disclosed.
- On Windows, Git Bash stripped backslashes from inline edit scripts (PHP namespaces, regexes). Edits moved to script files, and every touched file was re-checked.

**Trade-offs made with AI assistance**
- **Lookup table vs. `meta_query`:** an extra table to keep in sync, in exchange for 15–30× faster filtered searches and up to 700× faster "cheapest first" blocks at 50,000 tours (§5a).
- **Server-rendered (dynamic) blocks** vs. saved HTML: availability is always live and markup changes need no block migrations; each view costs a query (the same query as the archive).
- **`ServerSideRender` preview** vs. a client-side preview: the editor shows exactly what visitors see, with no duplicated rendering code, at the cost of a request per change.
- **GET form without JavaScript dependency** vs. instant (AJAX) results: shareable URLs, back button and pagination work, and it degrades gracefully; each search is a page load.
- **`cache_results => false`** for availability searches: correct after every booking, at the cost of the WP_Query ID cache (post data is still primed in bulk).

### Task 2

**Process.** First a planning phase with no code changes. The AI reviewed the code, verified facts that shaped the design (no WooCommerce yet, no `order_id`, WP-Cron unable to fire in Docker, the Reconciler hard-coding two statuses), and proposed an architecture with a failure matrix and test plan. The human answered four open questions and approved it. Implementation followed, then PHPUnit (three configurations), the adversarial suite and the fresh-start smoke test in the isolated project, and a browser walkthrough of checkout, payment failures, My Account and the admin order screen. Before finalising, the human asked for a fresh end-to-end browser verification; its findings were fixed with regression tests, and all suites and the browser checks were re-run on a fresh isolated stack. The session ran out of context twice and was resumed from a summary.

**Human decisions**

| Human decision / correction | Effect |
|---|---|
| Require an account at checkout | Every paid booking has an owner; My Account authorisation is a plain `user_id` check, never e-mail matching. |
| Customers may cancel paid bookings until 48 hours before departure, with an automatic full refund | `CustomerCancellation` with refund-once via compare-and-swap and an admin alert when the refund fails (§4a). |
| Holds of 15 minutes in the cart and 60 minutes after the order is placed; a failed payment keeps the hold | Two configurable durations, a 60-second sweeper and lazy expiry. |
| A local, development-only test gateway instead of a provider sandbox | `docker/mu-plugins/dev-test-gateway.php`: guarded by environment type **and** an env switch, with success, decline, delayed webhook and failing-refund modes. |
| Prioritise payment correctness, inventory consistency and customer authorisation, with late callbacks, duplicate events, expired reservations and refund failures called out | Each became rows in the failure matrix and tests: PHPUnit, the adversarial section J and browser checks. |
| Fully automated WooCommerce install; destructive tests only in an isolated environment; Task 0/1 preserved; no commit before review | `setup.sh` installs and configures WooCommerce. The smoke test and adversarial run used the `tour-booking-smoke` project. The no-WooCommerce PHPUnit run is the Task 0/1 regression gate. Nothing was committed. |

**Issues found during development and testing** (AI mistakes and real bugs, all fixed)
- **Quantity tampering charged 5×.** PHPUnit found that `WC_Cart::set_quantity()` (and so the Store API's update-item) bypasses `sold_individually`, so a booking line could be bought at quantity 5. Quantity is now forced back to 1 when totals are calculated; the adversarial suite repeats the attack over HTTP.
- **Retrying a declined payment in the Checkout block creates a new order** (found in the browser). The booking moved to the new order, but the old one stayed payable, so an asynchronous gateway could still charge it. The superseded order is now cancelled, and a payment that reaches it anyway is put on hold and flagged for refund, with a regression test.
- **A duplicate late-payment callback could leave a flagged order "processing"** (found by code review of the parallel-webhook path). If callback B loaded the order before callback A put it on hold, B's `payment_complete()` moved it back to processing; only the note and alert were deduplicated. A duplicate gateway callback now restores "on hold"; an admin's own status change is respected. Regression test added.
- **The hold sweeper could cancel a booking that had just been paid** (found by adversarial J5: 5 sweeper processes racing 5 payment webhooks for a lapsed hold). The sweeper expired the hold and checked that nothing on the order still held seats. A webhook then re-reserved the seats and confirmed the booking. The sweeper's order cancellation then reached the order-cancelled hook, which cancelled the now-paid booking, and its "cancelled" status overwrote the gateway's "processing". The result was a customer charged with no seats. Fixed in two parts:
  - our own clean-up cancellation never cancels a confirmed booking;
  - both sides re-check after their own write (the sweeper looks for confirmed bookings, the payment looks for a cancelled order), so at least one of them sees the other and restores the paid order.

  A deterministic PHPUnit test injects the payment at that exact point; three adversarial runs passed afterwards.
- **Ten parallel duplicate "paid" callbacks made WooCommerce e-mail the customer ten times** (adversarial J4). Bookings were confirmed once, but each callback ran `payment_complete()` on its own stale copy of the pending order. Real gateways deduplicate their own events. The test gateway now does too: a per-order database lock, a fresh read, and an already-paid check. The adversarial suite now checks for one e-mail.
- **The adversarial checker read stale orders.** A long-running PHP process keeps WooCommerce orders, notes and queries in its in-memory cache while other processes change them, so it reported paid orders as unpaid. It now reads stored state (`OrderSync::fresh_order()`, the same helper the fix above uses).
- **A race in the "paid without seats" alert.** The first version kept the alert flag in order meta (read, modify, write), so parallel callbacks could e-mail the admin several times. It is now a compare-and-swap on the booking's `refund_state`, `none → due`.
- **WP-Cron could never run in Docker** (no HTTP loopback to the published port). Hold expiry, WooCommerce's own unpaid-order cleanup and the Task 1 daily rebuild all depended on it. Fixed with the `cron` service and `DISABLE_WP_CRON`.
- **WP-CLI ran out of memory** (128 MB) once WooCommerce was active, even without this plugin. Raised to 256 MB in the Docker config.
- An edit made with `sed` turned `TourBooking\Commerce\Integration` into `TourBookingCommerceIntegration` (Git Bash ate the backslashes), and a missing `use` then took the dev site down with a fatal error. Found at once by the provisioning check; later edits used the Edit tool or script files. `sed` on Git Bash also mangled tabs once; caught on review of the diff.
- A wrong WooCommerce option name (`woocommerce_task_list_hidden`) made setup fail; the real one is `woocommerce_task_list_hidden_lists`.
- **A fresh install could come up in WooCommerce's "coming soon" mode** (found by the isolated smoke test, not on the dev site). A temporary trace of every write to the option showed the cause. WooCommerce's first-run routine `add_option()`s `woocommerce_coming_soon = yes` in whichever WP-CLI process first loads the admin context. When that process was the `cron` service, running during provisioning with an options cache loaded before setup wrote `no`, WordPress's `add_option()` (an `INSERT … ON DUPLICATE KEY UPDATE`) overwrote setup's value. The fix:
  - the cron service now runs no WordPress code until setup has marked provisioning complete, and checks the marker with plugins skipped;
  - setup re-asserts and verifies store visibility as its last step (exit 8 if it fails);
  - the smoke test checks the store is public.
- **The dev gateway's guard left its helper functions defined** (found by the smoke test). PHP declares a file's top-level functions at compile time, even after an early `return`. Nothing was registered without the switch, but the gateway code now lives in a separate file that the guarded loader `require`s only when allowed.
- The first `cron` service depended on `setup` succeeding, which broke the smoke test's check that `bin/up.sh` reports setup's failure code. It now depends on WordPress being healthy and idles until the plugin is active.
- Test-environment issues fixed in the PHPUnit bootstrap: WooCommerce trying to send cookies, customer sessions saved at shutdown, and WooCommerce installed too early ("called incorrectly" notices). A `@group` annotation placed above the namespace was silently ignored, so the WooCommerce tests ran in the no-WooCommerce configuration until it moved.
- Browser checks also found:
  - the tour page still said "No payment is taken online" in payment mode;
  - the checkout summary showed the placeholder product's internal description;
  - the empty cart's "Return to shop" led to an empty shop page (now the tours archive).
- A Task 0 seeder test asserted 7 skipped items on a re-seed; with WooCommerce there are 14 (the 7 orders too). The test now checks the shop seeding explicitly.

**Found by the final end-to-end browser verification** (fresh isolated stack, all fixed and re-verified in a second fresh run):
- **A customer who had been charged was told "You were not charged".** When a late payment found the departure sold out, My Account used the same text for every expired booking. Status labels and explanations now come from one place (`Bookings\CustomerStatus`) for My Account (detail and list), the order page and the e-mails: *Refund due* with "we received your payment … full refund of $59.00", then *Refunded*.
- **That customer's only e-mail was WooCommerce's "we're processing your order".** WooCommerce sends it during the status change, before `woocommerce_payment_complete`, where the plugin flagged the order. Paid statuses are now handled on WooCommerce's first status hook, `woocommerce_order_status_{status}`, which runs before the e-mail hooks, and WooCommerce's processing/completed/on-hold customer e-mails are switched off for flagged orders. The customer gets one accurate notice, sent only by the request that wins the `refund_state none → due` compare-and-swap, so duplicate callbacks cannot repeat it. The superseded-order ("duplicate payment") path got the same customer notice, and its order-meta flag is now set under a per-order database lock.
- **The Checkout block kept showing the old hold time after a declined card** (12:38 instead of 13:24). The Store API's failure response carries no cart; a small script now refreshes it through `extensionCartUpdate()`.
- Smaller: a doubled full stop in the refund-failure note, admin e-mail and log (the gateway's message already ended in one); the demo hero still said "request your seats" in payment mode; the test card field was prefilled, so typing another number appended to it.
- **While testing these fixes:**
  - WordPress's `do_action()` unwraps a lone first argument of `array( $object )` (old back-compat), so the hook received a `Booking` instead of an array and threw a `TypeError` in PHPUnit. The order number now comes first.
  - The new "no processing e-mail" assertion passed for the wrong reason at first: in the full PHPUnit run, WooCommerce's customer e-mails were never sent at all. The `WC_Emails` singleton survives between tests while the test case restores the hook table, so its e-mail hooks disappear after the first test that builds it. Found by a control assertion that an ordinary paid order *does* e-mail the customer. The tests that check WooCommerce's customer e-mails now rebuild the mailer. A mutation check (suppression switched off) made both regression tests fail with WooCommerce's "order has been received" e-mail, once per callback, and they pass with it on.

**Trade-offs made with AI assistance**
- **One hidden product with per-line prices from the booking** vs. one product per tour: nothing to keep in sync and no stock to drift, at the cost of per-tour sales reports in WooCommerce Analytics (Tours › Bookings has them).
- **Our holds are the inventory** (WooCommerce stock is not used): one source of truth for seats, with the guarantees of §4. WooCommerce's "hold stock" setting does not apply.
- **Expiry by a sweeper plus lazy expiry** vs. a scheduled action per hold: one recurring action no matter the traffic; stale holds never block a real customer; "seats left" may lag by up to a minute.
- **A late payment never overbooks.** If seats are gone, the money is flagged for refund instead of squeezing the customer in.
- **Refunds are attempted once, never retried automatically**: no risk of a double refund, at the cost of a human handling the (alerted) failures.
- **A simulated gateway** vs. a provider sandbox: no accounts, keys or network, and failure modes (decline, late webhook, failing refund) on demand. Real-gateway specifics stay untested.

### Task 3

**Process.** First a planning phase with no code changes. The AI reviewed how Tasks 0–2 hold inventory, compared sync strategies (live calls, payload webhooks, allotments, polling, poll + ping), and proposed the mirror + supplier-hold architecture with a failure matrix and a test plan. An **independent review of the plan against the code** (a separate AI agent) found 11 issues, all folded in before approval. Among them: the capacity formula mixed numbers from different moments; pending holds could outlive the supplier's TTL; the TTL margin was smaller than the sweeper's delay; a release could race a late payment; lazy expiry would have called the supplier inline; the confirmation e-mail could be sent twice; the meta box and the counter reconciler would overwrite supplier capacity; the seeding order was wrong; Docker secrets; and a supplier reset (version restart). The human answered five questions (Q1–Q5, §4b) and approved the plan.

Implementation followed, then PHPUnit (three configurations, with the real supplier code in-process), adversarial section K against the supplier container, the fresh-start smoke test, a browser walkthrough of the three scenarios, and an upgrade rehearsal on a copy of the development database. All destructive work ran in the isolated `tour-booking-smoke` project. The session ran out of context several times and was resumed from summaries.

**Human decisions**

| Human decision / correction | Effect |
|---|---|
| Q1–Q5: automatic refund on definitive refusal, fail closed, "confirmed" waits for the supplier, 8 of 10 tours linked, poll + notify-then-pull | §4b; each became failure-matrix rows and tests. |
| Treat the supplier as authoritative; prioritise overbooking prevention, payment consistency and recovery from partial failures; call out concurrency across agencies, ambiguous timeouts, expired holds, duplicate and out-of-order events; temporary failures must never cause cancellations or refunds | Mirror + hold, one state-based convergence path, deterministic idempotency keys, versioned snapshots, and the transient/definitive split in which only a definitive refusal moves money. |
| The mock supplier is part of the Docker setup, with reproducible scenarios | `supplier` service with seeded rival-agency sales, `bin/supplier.sh` (sell, sell-out, steal, faults, pings, reset), RUN.md walkthroughs. |
| Isolated tests; preserve the development data; no commit before review | Everything destructive ran in `tour-booking-smoke`. The dev site was only read, plus its database copied into the smoke stack for the upgrade rehearsal. Three empty supplier volumes created by an accidental read-only command against the dev project were verified unused and removed. Nothing was committed. |
| **After an interrupted setup, check the state before retrying** (the human rejected a blind re-run of `bin/up.sh`) | The AI inspected the smoke stack first and found the WooCommerce download had already been retried and had succeeded; it waited for that setup instead of starting a second one. |

**Issues found during development and testing** (all fixed)
- **A supplier refusal while creating a hold left `supplier_state = requested`** (found in the browser walkthrough). `create()` wrote `requested` by compare-and-swap, then later swaps still expected the state the step started from, so they failed silently. It now re-reads the booking after its own write. A PHPUnit assertion was added, and the affected smoke row was repaired by `supplier-reconcile --fix`.
- **Upgrading an existing site left old departures sellable** (found by rehearsing the upgrade on a copy of the dev database). Departures created before a tour was mapped were not known to the supplier, so they could still be sold outside its inventory. Reconcile now reports them, `--fix` closes them, and their bookings stay listed until a person handles them (PHPUnit test added).
- **A PHPUnit helper crashed in `tear_down` (`GLOB_BRACE` does not exist on musl), and the leftover test transaction was committed** into the test database by the next test's `START TRANSACTION`. The fix: a portable glob loop and `try/finally` around the supplier tear-down. The leaked rows were deleted from the smoke test database only.
- **Adversarial harness bugs, not product bugs:** K1 let rivals take every seat (now 5 rivals for 8 seats); K2 raced an in-flight ping (now waits and pulls); K3 read a cached option in a long-running process; K9 depended on K1's data.
- `bin/supplier.sh` and a smoke check broke under Git Bash path conversion (`/app/cli.php` became `C:/Program Files/Git/app/cli.php`); fixed with `MSYS_NO_PATHCONV=1`.
- A Task 2 lifecycle test pinned schema `1.2.0`; it now checks `>= 1.2.0`.
- During checkout in the browser, Chrome offered to autofill a saved e-mail and password. The AI did not use them; it registered a generated test customer on the smoke site instead (temporarily enabling generated passwords there, then restoring the option).
- A first WooCommerce download failed on a transient network error during setup of the smoke stack (see the human correction above).

**Found by the human's independent review** (fixed, with regression tests and a browser check)
- **Contradictory booking instructions.** The home page's "How booking works" still described the Task 0 request flow ("Nothing to pay now … our team confirms your booking by e-mail, usually within a day"). It was static demo copy that no one updated when Task 2 switched to online payment. The tour page told every customer their seats were "confirmed the moment your payment goes through", which is wrong for supplier tours: their confirmation waits for the tour operator (Q3).
  - The tour page now picks its text from the payment mode and whether the tour is sold from the supplier, using a new `wptb_tour_supplier_managed` filter answered by the supplier module. Supplier tours say the operator confirms right after payment, usually within a minute, with an automatic refund if it cannot.
  - The demo home page picks one of three versions when `site.php` runs: requests, online payment, or online payment with partner operators.
  - The texts for agency-operated tours and for the request flow are unchanged.
  - A review of the other customer-facing texts (e-mails, My Account, checkout notices, error messages, the order page) found them already accurate. The only other change was the test card description at checkout: "…0341 is confirmed later" now reads "is paid about a minute later", so it no longer sounds like a booking confirmation.
  - Coverage: PHPUnit for each tour-page mode (shown to fail against the previous template), and smoke checks over HTTP of the home page and both kinds of tour page, with payments on and off.

**Trade-offs made with AI assistance:** see §4b, *Trade-offs*. The main ones: a mirror plus holds instead of live calls; payload-free pings; committing locally before calling the supplier, instead of calling it inside the transaction; state-based convergence with a worker; and failing closed.

## 12. Time spent

### Task 0

About **4–5 hours** in total for Task 0, in one AI-assisted working session on 18 December 2026. The split below is approximate.

| Activity | Approx. time |
|---|---|
| Environment setup: Docker Compose, service readiness, idempotent provisioning, `bin/` scripts | 0:45 |
| Architecture planning: data model, booking integrity, timezone rules, test plan; human review and revision | 0:35 |
| Implementation: plugin core, booking workflow, admin screens, e-mails, seeding and reconcile | 1:20 |
| Testing: PHPUnit integration, adversarial concurrency suite, fresh-start smoke test, fixing what they found | 0:50 |
| UI refinements: listing, tour page, booking card, demo site, photos, browser checks on desktop and mobile, hero buttons | 1:00 |
| **Total** | **≈ 4:30** |

This is more than the plan's ~3.5-hour estimate. The time went into the stricter integrity and readiness requirements agreed before coding, and into the front-end polish round requested after the first review.

### Task 3

About **6–7 hours** of working time for Task 3 (as reported by the author), on 19 December 2026, in one AI-assisted session (interrupted several times). The split below is a rough share of that time.

| Activity | Approx. share |
|---|---|
| Architecture planning: review of how Tasks 0–2 hold inventory, sync strategy comparison, mirror + supplier-hold design, independent design review (11 issues folded in), failure matrix and test plan; human decisions Q1–Q5 | ~10% |
| Supplier integration: the mock supplier (API, SQLite inventory, idempotency, holds, change feed, signed pings, fault injection, seeded rival agencies, credentials), its Docker service and provisioning, `bin/supplier.sh` | ~20% |
| Implementation: mirror and sync, convergence and worker, circuit breaker, ping endpoint, WooCommerce, e-mail and customer-status changes, refund on refusal, reconcile, schema 1.3.0, read-only admin view | ~25% |
| Debugging: the stale compare-and-swap in hold creation, the upgrade gap (unlinked departures), the test-harness transaction leak, adversarial harness races, path conversion on Windows, and the booking-instruction inconsistencies found in review | ~10% |
| Testing: PHPUnit with the in-process supplier (three configurations), adversarial section K against the supplier container, smoke checks in the isolated project, browser walkthrough of the three scenarios, upgrade rehearsal on a copy of the development data | ~25% |
| Documentation | ~10% |
| **Total** | **≈ 6–7 hours** |

This is more than the plan's estimate of 5–6 hours, which was itself above the ~3-hour guide. The extra time went into three things:
- **Partial failures that only show up against a real, separate supplier:** ambiguous timeouts, lapsed holds after payment, duplicate and out-of-order updates, and cross-agency races. These needed the supplier as its own container, with fault injection and the adversarial section K.
- **Rehearsing the upgrade of existing data** in the isolated stack. It found that old departures stayed sellable outside the supplier's inventory, which led to the new reconcile check.
- **Fixes found by the browser walkthrough and the final review**, each with regression tests and a re-run of every suite.
### Task 2

About **4–5 hours** of working time for Task 2 (as reported by the author), on 19 December 2026, in one AI-assisted session (the session was interrupted twice). The split below is a rough share of that time.

| Activity | Approx. share |
|---|---|
| Planning: code review, verified constraints, architecture, failure matrix and test plan; human decisions | ~10% |
| WooCommerce integration: cart, checkout and order linking, payment, refund and expiry events, HPOS, automated WooCommerce install and configuration | ~25% |
| Implementation: booking lifecycle (held/expired, schema 1.2.0), My Account bookings and cancellation, customer notices, cron service, local test gateway, demo customers and orders | ~20% |
| Debugging: races and duplicate callbacks, the coming-soon provisioning race, cache and test-environment issues, and the findings of the browser verification | ~15% |
| Testing: PHPUnit in three configurations, adversarial section J, smoke checks in the isolated project, browser walkthroughs and the final end-to-end verification on desktop and 390 px | ~20% |
| Documentation | ~10% |
| **Total** | **≈ 4–5 hours** |

This is more than the ~3-hour budget in the plan, which already expected to exceed it. The extra time went into the payment failure cases (late and duplicate callbacks, expired holds, refund failures) and into the isolated end-to-end verification and its fixes.

### Task 1

About **3–5 hours** of working time for Task 1 (as reported by the author), on 18 December 2026, across three sittings (the session was interrupted twice). The split below is a rough share of that time.

| Activity | Approx. share |
|---|---|
| Review of the assignment and code; approach proposal; human decisions | ~10% |
| Benchmark harness, data generator, EXPLAIN analysis and decision | ~15% |
| Implementation: search criteria and query, price lookup table (sync, migration, self-heal, reconcile), archive and cards, two blocks, demo page | ~35% |
| Testing: 70 PHPUnit tests, adversarial search checks, smoke checks, fixing what they found | ~20% |
| Browser checks (front end at 1366/390/320 px, editor) and the layout fixes they found; final benchmark run | ~10% |
| Documentation | ~10% |
| **Total** | **≈ 3–5 hours** |
