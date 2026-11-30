# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

PowerCabs Corporate — a plain PHP (no framework, no Composer, no build step) web portal where a company logs in and books/manages taxi rides for its employees. It is one of several apps against a shared Supabase project; the dispatcher app (`pw_dispatcher`) and the driver app (`pw_app_driver`) read and write the same `rides` table. Comments referencing `pw_dispatcher/order.php` mean logic was copied from that app and must be kept in sync manually.

## Commands

There is no build, test, or lint tooling. PHP 8.3 is at `C:/MAMP/bin/php/php8.3.1/php.exe`.

```bash
# Serve locally (from repo root)
"C:/MAMP/bin/php/php8.3.1/php.exe" -S localhost:8000

# Syntax-check a file after editing
"C:/MAMP/bin/php/php8.3.1/php.exe" -l php/save_ride.php
```

Third-party libs are vendored, not installed: `assets/stripe-php/` (require `init.php`) and `php/PHPMailer/src/` (require the three files manually). Front-end libs (Bootstrap 5, Bootstrap Icons, jQuery, DataTables 1.13, supabase-js v2, html2canvas, jsPDF) are loaded from CDNs in each page's `<head>`/footer — there is no bundler.

## Architecture

### Request shape

Every user-facing page is a top-level `.php` file that: `session_start()` → `require auth/supabase.php` → redirect to `login.php` if `$_SESSION['user']` is missing → fetch rows from Supabase server-side → set `$pageTitle` → `require 'modules/navbar.php'` → render Bootstrap HTML with inline `<style>`/`<script>`. Pages are large and self-contained; their JavaScript lives inline except for the shared files in [js/](js/).

AJAX/form endpoints live in [php/](php/) and follow a fixed contract: `session_start()`, `require ../auth/supabase.php`, check `$_SESSION['user']['cid']`, then either echo JSON (`{success, message, ...}`) or set `$_SESSION['success']`/`$_SESSION['error']` and redirect back (those flash keys are consumed and rendered by [modules/toast.php](modules/toast.php)).

### Data access

All data goes through `SupabaseClient` in [auth/supabase.php](auth/supabase.php) — a thin cURL wrapper over the PostgREST REST API with `select/insert/update/delete` and `eq.`-only filters (`deleteWithOperators` handles other operators). It uses the **service-role key**, so there is no RLS protection: **every query must filter by `cid` from the session**, and update/delete endpoints must first `select` the row with `['id' => ..., 'cid' => $cid]` to confirm ownership. Credentials are hardcoded in [auth/config.php](auth/config.php) (Supabase URL + keys, SMTP). [php/connection.php](php/connection.php) is a leftover MySQL connection and is not used by anything.

### The `rides` table is shared and schema-tolerant

Corporate bookings are rows in the shared `rides` table, distinguished by `source`:

- `source = 'corporate'`: regular booking, created by [php/save_ride.php](php/save_ride.php).
- `source = 'corporate meet_and_greet'`: airport booking, created by [php/save_meetgreet.php](php/save_meetgreet.php).
- `source = 'Powercabs Dispatch'`: a **guest-only** booking from either page. It has no passenger account (`user_id` null), so it uses the same shape as pw_dispatcher's "new passenger" orders, which the driver app and Dispatcher already handle. It stays corporate through `cid` plus `booking_label`/`label`/`ride_label` and `meta.corporate_kind` (`corporate` or `corporate meet_and_greet`). Employee and Employee + Guest bookings keep the two corporate sources.

Any read of `rides` must filter by `cid` and classify rows with `corporate_ride_kind()` / `corporate_is_meet_greet_ride()` in [auth/supabase.php](auth/supabase.php). **Never compare `source` directly**: that leaks driver/dispatcher rides into the corporate UI, or drops guest rides from it. The party travelling is written to `rides.meta` by `corporate_ride_meta()`: `seats`, `customer_name`/`customer_phone` (the Dispatcher's keys), `passenger_type`, `employee_count`, `guest_count`, `party_label` ("1 passenger + 2 guests") and `guest_name`/`guest_phone`. The table has no `guest_*` or `passenger_type` columns, so those optional fields are always dropped by the insert loop, and `meta` is where they survive. On the M&G page the Passengers field is the total head-count: guests = total minus the employee. Canonical column mapping used everywhere: `pickup_addr`, `dest_addr`, `fare_eur`, `distance_km`, `duration_min`, `ride_type`, `payment_method`.

**Pickup time contract** (see the comment block above `corporate_pickup_time_to_utc()` in [auth/supabase.php](auth/supabase.php)): `scheduled_at` / `enroute_at` are `timestamptz` holding **true UTC instants**, the same convention as the passenger app, driver app and `pw_dispatcher/api/create_order.php`. Form input is an Irish wall-clock time (`Europe/Dublin`), converted server-side; Book Now is stamped with the server clock, never the browser's. Scheduled rides write `scheduled_at` + `is_scheduled=true`; `enroute_at` is still written with the same instant for legacy Dispatcher readers, but the driver app and Dispatcher's assign page overwrite it, so reads go through `corporate_ride_pickup_instant()` / `corporate_ride_pickup_local()` (`scheduled_at` → `enroute_at` → `created_at`), which also convert back to Irish time for display. **Statuses are written lowercase in the platform vocabulary**: Book Now = `searching` (Dispatcher's Unassigned tab, driver app trip list and push broadcast match it exactly), Schedule / M&G = `scheduled` (Dispatcher Pre-orders, driver app scheduled screen, `notify-scheduled-reminders`). `normalizeCorporateRide()` title-cases them for display ("Searching", "Scheduled"); legacy rows may still say `Pending`. Dispatcher follow-ups: [reports/ride-scheduling-audit/DISPATCHER-HANDOVER.md](reports/ride-scheduling-audit/DISPATCHER-HANDOVER.md). [home.php](home.php), [rideHistory.php](rideHistory.php) and [php/rides_snapshot.php](php/rides_snapshot.php) all load rides through `corporate_fetch_rides()` / `corporate_normalize_ride()`.

Because the shared schema drifts, write endpoints use an **adaptive insert/update loop**: required canonical columns are always sent; "optional" columns (`employee`, `guest_name`, `notes`, `terminal`, `cancel_reason`, …) are dropped one at a time when PostgREST reports `Could not find the 'x' column` / `column "x" of relation`, then the request is retried (up to ~12 attempts). Preserve this pattern when adding fields, and add new fields to the *optional* array unless the column is guaranteed to exist. Reads are similarly tolerant — see the `CID`/`cid`/`company_id` fallbacks in `corporate_row_filters_try()` and the `ride_types` icon/label column probing in [bookRide.php](bookRide.php) and [meetGreet.php](meetGreet.php).

Other tables: `corporate` (accounts; `pass` is a `password_hash`), `corporate_employees` (id is `<CompanyNameNoSpaces><4 digits>`), `employee_ride_summary`, `ride_types`, `password_resets`.

### Live ride updates

[js/realtime-rides.js](js/realtime-rides.js) drives the dashboard and history tables. It subscribes to Supabase Realtime `postgres_changes` on `rides`, filtered to `cid=eq.<cid>` (anon key + `cid` injected via `window.RIDES_REALTIME_CONFIG`). It ignores updates that change no status, driver, cab or checkpoint, so the driver's GPS pings don't cause reloads. A poll acts as a safety net: every 15 s while a ride is active, otherwise every 60 s, plus an immediate refresh when the tab becomes visible. `BroadcastChannel`/`localStorage` events let a booking in one tab refresh the others.

**Ride details button + modal**: [home.php](home.php) and [rideHistory.php](rideHistory.php). Each row has a "Ride details" button (`corporate_ride_details_button_html()` for first paint, `window.pcRideDetailsButtonHtml()` for live updates; the two must match). It opens the modal in [modules/ride-details-modal.php](modules/ride-details-modal.php), which reads a ride store seeded from the page's `$rides`. `realtime-rides.js` refreshes that store through `window.pcRideDetailsUpdate()` after every snapshot, so an open modal updates live.
- Built by `corporate_ride_timeline()` from `rides.checkpoints` (`accepted` → `arrived` → `started` → `completed` / `cancelled`, each `{at, lat, lng}` with `at` in true UTC), shown in Irish time and in the order the steps happened.
- It never uses `enroute_at` / `completed_at`. The driver app writes those from the phone's clock without a time zone, so they are off by the phone's UTC offset.
- A stage that the status implies but that has no checkpoint shows as "time not recorded".
- The timeline is rendered only by `timelineHtml()` in the modal module.

**Milestone toasts**: driver assigned (with the driver's name from `corporate_attach_driver_names()` in the snapshot), driver arrived, and ride completed. They stay up 10–12 s via `showToast(msg, type, {delay})`. Every trigger funnels into a single-flight, debounced, 4 s-throttled fetch of [php/rides_snapshot.php](php/rides_snapshot.php), which re-renders `#rides-body` and re-initialises the DataTable via `window.initRidesDataTable()` ([js/script.js](js/script.js)). Pages can inject extra table cells by defining `window.rideRowExtraCells(ride)`. The "assigned" milestone also raises a persistent notification via `window.showPersistentNotification` (localStorage-backed, scoped by `window.PC_USER_CID`, defined in [modules/toast.php](modules/toast.php)). Milestones already seen are tracked per tab in `sessionStorage`, so opening a page doesn't replay old toasts.

`home.php` and `rideHistory.php` also fire [php/cleanup_rides.php](php/cleanup_rides.php) on load, which auto-cancels this company's pending/scheduled rides whose `enroute_at` is in the past.

### Fare calculation

Fares come from the live `pricing_config` table with the same resolution and math as `pw_dispatcher/lib/fare_calculator.php`. [auth/fare_calculator.php](auth/fare_calculator.php) is the PHP port and [js/fare_calculator.js](js/fare_calculator.js) its browser twin. **Keep all three in sync manually.**

- **Resolving the row:** the ride type is matched case-insensitively, falling back to `all`. Day or night comes from the day row's own `day_start_hour`/`day_end_hour`, evaluated at the **current Irish hour (booking time)**. Scheduled rides are priced the same way, matching the Dispatcher and the passenger app.
- **Metered fare:** `(base_fare + booking_fee + km*per_km_rate + min*per_min_rate) * type_multiplier * surge`, then any live discount, then the `minimum_fare` clamp.
- **Corporate add-ons:** +10% for Meet & Greet, then the revenue-model `revenue_fixed_fee`. See `corporate_fare_quote()`.
- **Fallback:** the old hardcoded formula is used only when no `pricing_config` row applies.
- **Server is the authority:** [php/save_ride.php](php/save_ride.php) and [php/save_meetgreet.php](php/save_meetgreet.php) recompute the fare and write that to `rides.fare_eur`, plus `meta.fare_min`/`fare_max`/badge labels for the driver app. The browser value is only compared against it. If it differs by more than €0.02, the save is refused with `code: 'fare_changed'` and the fresh pricing map, and the page re-quotes. `save_ride.php` also checks the credit balance server-side.
- **What the page receives:** the map trimmed to `CORPORATE_PRICING_FIELDS`, as `window.PC_PRICING`.

Distance and duration still come from the browser's Google Maps Directions API call (the Maps key is inline in the page `<script src>`), and the server trusts them.

### Pages and their endpoints

| Page | Purpose | Endpoints |
|---|---|---|
| [login.php](login.php) | login (AJAX) | `auth/login.php`, `auth/session.php`, `auth/logout.php` |
| [forgot-password.php](forgot-password.php) | 4-step OTP reset | `php/send-otp.php`, `verify-otp.php`, `resend-otp.php`, `reset-password.php` |
| [home.php](home.php) | dashboard stats + recent rides | `php/rides_snapshot.php`, `php/cleanup_rides.php` |
| [bookRide.php](bookRide.php) | Maps-based booking form | `php/save_ride.php` |
| [meetGreet.php](meetGreet.php) | airport meet & greet booking | `php/save_meetgreet.php` |
| [rideHistory.php](rideHistory.php) | full history + status/cancel | `php/edit_ride.php` |
| [employee.php](employee.php) | employee CRUD (modals in [modals/](modals/)) | `php/addemployee.php`, `editemployee.php`, `deleteemployee.php` |
| [invoice.php](invoice.php) | pick employee + date range, build PDF | `php/invoice_rides.php` |
| [profile.php](profile.php) | company profile & password | `php/update_profile.php`, `php/change_password.php` |

Dead code, do not extend: [php/login.php](php/login.php) (superseded by `auth/login.php`), [php/submit_ride.php](php/submit_ride.php) (superseded by `save_ride.php`), [php/connection.php](php/connection.php), [php/create_payment.php](php/create_payment.php) (hardcoded €0.60 Stripe intent, not wired to any page).

Invoices are generated entirely in the browser: `invoice_rides.php` returns only **completed** rides for one employee, tagged `ride_kind` = `corporate_ride` or `meet_and_greet`; [invoice.php](invoice.php) renders an off-screen A4 template — Meet & Greet rides go in their own table while totals stay combined — then rasterises it with html2canvas and emits a PDF with jsPDF.

### Conventions

- Sidebar highlighting and the floating "Book Ride" button key off `$pageTitle` matching the `match` strings in [modules/sidebar.php](modules/sidebar.php) and the exclusion list in [modules/fab-bookride.php](modules/fab-bookride.php) — set `$pageTitle` before requiring the navbar.
- Brand orange is `#f37a20`; type scale lives in the `--fs-*` CSS variables in [global.css](global.css). Per-page styling is a shadcn-ish neutral palette in inline `<style>` blocks.
- New bookings should call `notifyDashboardAndRideHistoryUpdated()` (or post to the `powercab-corporate-rides` BroadcastChannel) so other tabs refresh.
- **Performance rules:**
  - Never `select=*` on `rides` for a list. The shared table carries large GPS columns (`route_track`, `checkpoints`), so use `CORPORATE_RIDE_LIST_COLUMNS` or an explicit list.
  - Endpoints that only read `$_SESSION` call `session_write_close()` right after `session_start()`, so parallel AJAX calls don't queue on the session file lock.
  - `SupabaseClient` reuses one cURL handle per request, keeping the TLS connection open; don't go back to `curl_init()` per call.
- Server-side failures on read paths are deliberately swallowed so a page still renders with empty data; write paths log via `error_log('[endpoint] ...')` and return a short user-facing message (see `mapSupabaseErrorToUserMessage()` in [php/save_ride.php](php/save_ride.php) for the Postgres-code → message mapping).
