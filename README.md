# Tour Booking — WordPress plugin

A custom WordPress plugin for a tour company: tours with scheduled departures, a public booking form and an admin workflow. It is built incrementally over four tasks; this README covers **Task 0 (Foundation)**.

- **How to run:** [RUN.md](RUN.md). In short: `./bin/up.sh`, then http://localhost:8080.
- **Plugin code:** [`code/tour-booking/`](code/tour-booking)
- **Tests:** [`tests/`](tests). PHPUnit integration (95 tests), an adversarial HTTP/concurrency suite (27 checks) and a fresh-start smoke test (25 checks).
- **Seed data:** [`fixtures/tours.json`](fixtures/tours.json) plus photos in [`fixtures/images/`](fixtures/images), loaded by `wp tour-booking seed`.

| Task | Status |
|---|---|
| 0 — Foundation: list tours, take bookings | **Done** (this commit, tag `task-0`) |
| 1 — Search by destination/date/price + Gutenberg block | Not started |
| 2 — WooCommerce payment + "My bookings" | Not started |
| 3 — Supplier availability sync (mock supplier API) | Not started |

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

## 2. Architecture

```
code/tour-booking/
├── tour-booking.php            bootstrap (constants, autoloader, hooks)
├── uninstall.php               removes data only if wptb_delete_data_on_uninstall is set
├── src/
│   ├── Plugin.php              composition root: builds services once, registers hooks
│   ├── Install/                Schema (dbDelta, InnoDB, CHECK constraint, versioning), Activator (caps)
│   ├── Support/                Clock (site timezone), Transaction, Db (throwing $wpdb wrapper), Format
│   ├── Tours/                  TourPostType (CPT, taxonomy, typed meta), Departure, DepartureRepository, DepartureRules
│   ├── Bookings/               BookingService (the only place seats move), BookingRepository, BookingStatus,
│   │                           BookingRequest (validation), Reconciler, exceptions/results
│   ├── Admin/                  TourDetailsMetaBox, BookingsPage + BookingsListTable
│   ├── Frontend/               TourContent (tour page via the_content), TourCatalog (cards, archives, shortcode),
│   │                           TemplateLoader (block/classic templates), BookingFormHandler (admin-post, PRG), Templates
│   ├── Notifications/Mailer.php
│   └── Cli/                    Commands, Seeder
├── templates/                  theme-overridable: {theme}/tour-booking/<name>.php (tour-details, booking-form,
│                               tour-list, tour-archive, classic-archive)
└── assets/                     scoped CSS + a dependency-free form script (seat limits, price summary)

docker/demo/site.php            DEMO ONLY, not part of the plugin: brand, home page, menu, footer, hero button styles
```

**Layering:**
- **Repositories** own all SQL, always through `$wpdb->prepare`.
- **`BookingService`** owns the business rules and transactions.
- **Admin and Frontend classes** own HTTP concerns: nonces, capabilities, sanitising and escaping.
- Tasks 2 and 3 plug into `BookingService`, not into forms. It exposes `wptb_booking_before_commit` (inside the transaction) and `wptb_booking_created/confirmed/cancelled` (after commit).

There are no runtime Composer dependencies; the plugin has its own PSR-4 autoloader. Composer is used only for test tooling.

## 3. Data model

| Entity | Storage | Why |
|---|---|---|
| Tour | CPT `wptb_tour` + meta `_wptb_price` (per person), `_wptb_duration_days`, `_wptb_meeting_point`, `_wptb_max_per_booking` | Tours are content: editor, revisions, REST, SEO and archives come for free. |
| Destination | Hierarchical taxonomy `wptb_destination` (Country › City) | Indexed term tables, ready for the Task 1 destination filter. |
| Departure | Table `wp_wptb_departures`: `tour_id, start_date, start_time, capacity, seats_reserved, status` | Date-range queries, an atomic seat counter, row locks. UNIQUE `(tour_id, start_date, start_time)`. CHECK `seats_reserved <= capacity`. |
| Booking | Table `wp_wptb_bookings`: `booking_ref` (UNIQUE), `idempotency_key` (UNIQUE), `request_hash`, departure/tour/user ids, customer fields, `seats`, price **snapshot** (`unit_price`, `total`, `currency`), `status`, timestamps | Transactional data with personal details, kept out of `wp_posts` (the same reasoning as WooCommerce's order tables). |

Both tables are explicitly **InnoDB**. Schema changes go through a version option plus `dbDelta`, so later tasks can add columns such as `order_id` and `supplier_ref` cleanly.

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

## 5. Timezone rules

- "Now" always comes from an injected `Clock` in the **WordPress site timezone** (`wp_timezone()`). That handles both a named timezone and a manual UTC offset.
- The SQL never calls `NOW()` or `CURDATE()`, because the database container runs in UTC. A test scans the plugin's string literals to enforce this.
- Departure date and time are site-local wall-clock values. A departure is **bookable** if it starts later than now plus the cutoff (`wptb_booking_cutoff_minutes` filter, default 0).
- The same rule is re-checked inside the seat UPDATE, using a site-local cutoff string computed in PHP.
- Dates are displayed with `wp_date()`. Audit timestamps are stored in UTC.
- The demo site deliberately uses `Europe/London` (configurable with `WP_TIMEZONE`), not UTC.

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
- Builds a home page from core blocks: a hero, popular tours (the shortcode), destinations and "How booking works".
- Adds a navigation menu (All tours, Destinations, How it works) and a footer.
- Styles the two hero buttons through the site's Additional CSS (Global Styles), scoped to `.demo-hero__actions`: same size, font and pill shape; solid white primary; dark translucent secondary with a white border; visible hover and keyboard-focus states; stacked full width under 600px. White text on the secondary keeps at least 9:1 contrast even over a pure-white photo.
- Deletes WordPress' "Hello world!" post and "Sample Page".

The home page, menu and footer markup was checked in the block editor: every block is valid. Tour photos are freely licensed Wikimedia Commons images, credited in [`fixtures/images/CREDITS.md`](fixtures/images/CREDITS.md) and under each photo.

## 7. Tests

| Suite | Command | What it proves |
|---|---|---|
| PHPUnit integration (95 tests, ~1,690 assertions) | `./bin/test.sh` | Rollback on injected failures (exception before commit, DB error after INSERT); mail failure doesn't undo a booking; idempotent replay, payload conflict, unique-index race fallback; cancel/confirm compare-and-swap incl. simulated lost race; corrupted-counter refusal; site-timezone rules (Auckland, Los Angeles, manual +5:30 offset, cutoff filter, admin past-date rule); input validation (14 adversarial inputs); CSRF/nonce, honeypot, rate limit, escaping of prefilled values, forged confirmation tokens; admin capability, nonce and GET-is-safe checks, bulk duplicate IDs; meta box inventory rules; schema (InnoDB, unique keys, CHECK); seeding idempotency; reconcile; front end (one-query departure loading for listings, card availability states, escaping, shortcode filtering, seat selector limited by the chosen departure and the per-booking maximum, sold-out dates disabled, money formatting, block templates registered, fixture images: path-traversal rejected, attached once with credit). |
| Adversarial (27 checks) | `./bin/adversarial.sh` | Against the real running site, with separate processes and connections: 50 concurrent bookings for 5 seats → exactly 5 booked; 20 concurrent identical submissions → 1 booking, same reference; 10 concurrent cancels → released once; CSRF/GET/honeypot; stored XSS; malformed input; rate limiting; global "no drift" invariant. |
| Smoke (25 checks) | `./tests/smoke/fresh-start.sh --yes` | Fresh volumes → one command → site, plugin and seed OK; re-provisioning is idempotent; setup with the database down fails fast with a clear message; `bin/up.sh` propagates a failing setup's exit code and prints diagnostics; no credentials in output; home page shows tour cards, every tour has a photo, WordPress sample content removed; hero button styles applied. |

The WordPress test framework wraps every test in its own transaction, so under tests `Transaction` switches to SAVEPOINTs (filter `wptb_transaction_use_savepoints`). A nested `START TRANSACTION` would otherwise implicitly commit the test's transaction. Genuine cross-connection races are covered by the adversarial suite.

## 8. Assumptions

- Tours run on **fixed scheduled departures**, each with a capacity and a start time; there is no open "any day" availability.
- Price is **per person**, in a single currency (`wptb_currency` option or filter, default `USD`). There are no child/adult tiers, discounts or taxes.
- Without payment (Task 0), a booking is created **`pending` and holds seats** until an admin confirms or cancels it. Pending holds don't expire yet; expiry arrives with payment in Task 2.
- **Guests can book.** `user_id` is stored when the visitor is logged in.
- Only Administrators get `manage_tour_bookings`. Other roles can be added with the `wptb_booking_manager_roles` filter before activation.
- Target platform: WordPress 7.2 on PHP 8.3 (the Docker images). The plugin declares WordPress 6.5+ and PHP 8.1+.
- Theme: **Ipsum**, the default block theme of WordPress 7.2. The front end was also checked in Twenty Twenty-Five (see §6a).
- Seed data uses **relative dates** (day offsets from today), so the demo never runs out of upcoming departures. The brand "Little Compass Tours" and all customers in the seed data are fictional.

## 9. Exclusions and known limitations (Task 0)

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
| Docker Hub images: `wordpress:7.2-php8.3-apache`, `wordpress:cli-3.0.1-php8.3`, `mariadb:11.4.14`, `axllent/mailpit:v1.28`, `composer:2` | Local runtime, provisioning, test runner, mail capture | Pinned tags. |
| Packagist (`phpunit/phpunit` 9.6, `yoast/phpunit-polyfills` 4, `wp-phpunit/wp-phpunit` 7.2.0) | Test tooling only | Installed into a Docker volume, not committed. |
| Wikimedia Commons | Demo tour photos (CC BY / CC BY-SA), downloaded once and committed | Credits in `fixtures/images/CREDITS.md`; nothing is fetched at runtime. |
| Mailpit (local container) | Captures every e-mail WordPress sends | Nothing leaves the machine. |

No third-party APIs, credentials or API keys are used in Task 0.

## 11. AI usage

Built with **Claude Code** (model Claude Opus 5.5) acting as the implementing agent, with the human author reviewing every step and intervening. The complete session export, from the first prompt to the final README update, is [`transcripts/task-0-final.txt`](transcripts/task-0-final.txt) (see [`transcripts/README.md`](transcripts/README.md)).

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

## 12. Time spent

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
