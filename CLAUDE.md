# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

REST API backend for "Louer un Chauffeur Prestige" (LCP), a French VTC (chauffeur) booking platform. Built on **Laravel 12** with **Laravel Passport** for OAuth2 authentication. Supports three user types: **client**, **driver** (chauffeur), and **company** (société), plus **admin**.

All API responses use a JSON envelope: `{ "success": bool, "data": ..., "message": "..." }` via `BaseController::sendResponse()` / `sendError()`.

## Development Commands

```bash
# Full dev environment (server + queue + logs + vite)
composer dev

# Or individually:
php artisan serve
php artisan queue:listen --tries=1

# Database
php artisan migrate
php artisan db:seed              # Seeds reference data (user types, trip types, document types, license types, permissions)
php artisan migrate:fresh --seed # Reset and reseed

# Passport setup (required after fresh install)
php artisan passport:install

# Tests
php artisan test
./vendor/bin/phpunit --testsuite=Unit
./vendor/bin/phpunit --testsuite=Feature
./vendor/bin/phpunit tests/Feature/SomeTest.php

# Linting
./vendor/bin/pint              # Laravel Pint (PSR-12 code style)

# API docs (Scramble)
# Available at /docs/api when server is running
```

## Architecture

### Authentication & Authorization

- **Laravel Passport** OAuth2 via `auth:api` guard. Supports password grant and a custom social grant (`SocialGrant`) for Google OAuth.
- Token expiry: 15 minutes access, 6 months refresh (configured in `AppServiceProvider`).
- Email verification is custom: 6-digit codes stored in `email_verification_codes` table, not Laravel's built-in verification.
- Admin access is checked via `User::isAdmin()` which delegates to `UserType::is_admin`. The `AdminMiddleware` gates all `/api/admin/*` routes.
- Authorization policies exist for: `Ride`, `User`, `Company`, `DriverProfile`, `Payment`, `Review`, `Vehicle`.

### Route Structure (`routes/api.php`)

All routes are under `/api/`. Two main groups:
- **Public**: auth (register/login), content pages, vehicle brands/models, ride quotes
- **Authenticated** (`auth:api` + `verified`): rides, users, drivers, companies, payments, reviews, vehicles, notifications
- **Admin** (`auth:api` + `admin` middleware): driver/company verification, pricing rules, user management, statistics, audit logs, settings

Models use **UUID** for public-facing route keys (`getRouteKeyName() => 'uuid'`).

### Controller Pattern

All API controllers extend `App\Http\Controllers\Api\BaseController`, which provides:
- `sendResponse($data, $message)` — 200 JSON success
- `sendError($error, $errorMessages, $code)` — Error JSON response

Admin controllers live in `App\Http\Controllers\Api\Admin\`.

### Key Services (`app/Services/`)

| Service | Purpose |
|---|---|
| `PricingService` | Calculates ride pricing from `PricingRule` records. Handles VAT (20%), commission, long-distance surcharges, round trips. Creates `PricingSnapshot` for audit. `commissionFor()` is the single place the LCP/driver split is computed. |
| `LocationService` | Geocoding (Google Maps or OpenStreetMap/Nominatim), routing (OSRM), Haversine distance. Has `isInFrance()` bounds check. |
| `DriverMatchingService` | Finds nearby available drivers using Haversine SQL query, scores them (rating, proximity, acceptance rate), auto-assigns. |
| `FileStorageService` | File uploads to `public` disk, creates `Media` (polymorphic) and `Document` records. Handles avatars, documents, vehicle images. |
| `NotificationService` | Sends email (via Laravel Mail) + in-app notifications for all platform events (rides, payments, verification, etc.). Mail is **queued**, never sent inline. |
| `DriverLedgerService` | Running account between LCP and each driver (`driver_ledger_entries`). Owns the sign convention and idempotent ride-bound entries. |

All services are registered as singletons in `AppServiceProvider`.

### Custom Middleware (`app/Http/Middleware/`)

- `ForceJsonResponse` — Forces `Accept: application/json` on all API requests
- `EnsureEmailIsVerified` — Custom `verified` middleware returning JSON 403
- `AdminMiddleware` — Checks `isAdmin()`, returns JSON 403
- `ThrottleApiRequests` — Custom rate limiter with `X-RateLimit-*` headers

### Database Schema

38 domain migrations (`2024_01_01_000001` through `000038`) plus Passport OAuth tables. Lookup/reference tables are seeded via `DatabaseSeeder` (all seeders use `updateOrCreate` so they're idempotent):
- `UserTypeSeeder` — client, driver, company, admin
- `TripTypeSeeder` — 7 French trip types (aller simple, aller-retour, aéroport, gare, etc.)
- `DocumentTypeSeeder` — 12 types across driver/vehicle/company categories
- `LicenseTypeSeeder` — French license categories (B, B+E, C, D, D1)
- `PermissionSeeder` — 33 permissions across 9 groups

### Business Configuration

`config/lcp.php` contains all business rules: commission rates, cancellation fees, pricing defaults, driver matching parameters, payment settings, document limits, feature flags. Most values are overridable via `.env`.

### API Documentation

Uses **Scramble** (`dedoc/scramble`) for auto-generated OpenAPI docs. Controllers use PHPDoc `@tags`, `@authenticated`, `@unauthenticated` annotations. Bearer auth security scheme is configured in `AppServiceProvider`.

### External Integrations

- **Stripe** — Payment processing (configured in `config/services.php`)
- **Google OAuth** — Social login via custom Passport grant
- **Google Maps / OpenStreetMap** — Geocoding and routing (configurable via `USE_OPENSTREETMAP` env)
- **Laravel Mail** — Email notifications (Blade templates in `resources/views/emails/`)

### Mail & Notification Queueing

Every mailable extends `App\Mail\QueuedMail` and every notification extends `App\Notifications\QueuedNotification`; both implement `ShouldQueue`, so `Mail::to(...)->send(...)` and `$user->notify(...)` only enqueue a job — requests never block on SMTP.

- A worker is required for delivery: `php artisan queue:work` (`composer dev` starts one locally).
- Failures retry 3 times with a 60s / 300s backoff, then land in `failed_jobs`.
- Mailables carrying secrets (`VerificationCodeMail`, `PasswordResetCodeMail`, `PasswordResetMail`, `DriverCreatedByCompanyMail`) also implement `ShouldBeEncrypted` so codes, tokens and temporary passwords are not stored in cleartext in the `jobs` table.
- `after_commit` is `true` on all queue connections — jobs enqueued inside a transaction (payment confirmation, company-creates-driver) are only released after commit.

### Dashboard Spaces

One person can hold several capacities at once — a chauffeur is also a client, and an admin may be either. Listings are therefore scoped by **the space being browsed**, not by the caller's `user_type`.

Callers pass `?as=client|driver|company`; `BaseController::resolveSpace()` resolves it and checks the capacity is genuinely held (`as=driver` without a driver profile is a 422). Omitting `as` keeps the historical inference, so untouched callers still work. Applied by `RideController::index` and `ViolationController::index`.

The frontend derives the space from the route (`src/lib/dashboardSpace.ts`): driver pages carry a doubled dash (`pv--en-attente` vs `pv-en-attente`), plus four driver-only paths listed explicitly. Sidebar spaces follow capacities — a société gets neither a client nor a chauffeur space.

### The Two Companies On A Ride

`rides.company_id` and `rides.driver_company_id` answer different questions and must not be conflated:

| Column | Meaning | Set by |
|---|---|---|
| `company_id` | the société that **booked and pays** | `store()`, when the booker is a company user |
| `driver_company_id` | the company **employing the driver** | `assignDriver()` |

`assignDriver` used to overwrite `company_id` with the driver's employer, which meant a société's own booking left its list the moment an independent driver was assigned. A société's space now matches on **either** column.

Admin filter: `?company_uuid=…&company_role=booker|employer|any` on `/rides`.

### Distance Is Server-Measured

Distance drives the price, so it is never taken from the request. `RideController::billableRoute()` measures every journey from the submitted **coordinates** via `LocationService::routeDistance()` (OSRM, cached a day on coordinates rounded to ~11 m, Haversine fallback if routing is unreachable — so pricing never falls back to a client-supplied figure).

Applies to `quote()`, `updateQuote()`, and the no-quote path of `store()`. `estimated_distance_km` / `estimated_duration_min` are still accepted in the request bodies for backward compatibility but are **ignored**.

**A round trip bills both legs**: `billableRoute()` doubles the one-way distance. This matches `PricingService`'s own thresholds — the `>= 1400 km` round-trip surcharge is `2 × 700`, the one-way threshold.

### Booking Prices Are Server-Derived

`POST /rides` accepts **no price fields**. `base_price`, `total_price`, `final_price` and `discount_amount` are ignored if sent — `StoreRideRequest` no longer validates them, and `RideController::resolveBookingPrice()` is the only thing that sets money on a ride.

- **With `quote_id`**: the stored `RideQuote` is the authority. Ownership, expiry (24 h) and single-use are checked, then its trip parameters are fed back through `PricingService::calculate()`. If the result no longer matches `estimated_price`, the booking is refused with "veuillez générer un nouveau devis" rather than charging a different amount than was displayed. Route, distance and round-trip flag are copied **from the quote**, so a ride can never describe a different journey from the one that was priced.
- **Without `quote_id`**: recomputed from the request's trip parameters. Still server-calculated.

Promo-code usage is incremented only when the server's own calculation actually applied that code. The deposit range for `payment_type: advance` is validated against the derived total, in the controller — the form request has no total to check against.

`createSnapshot()` returns null when no `PricingRule` matched: `pricing_snapshots.pricing_rule_id` is a non-nullable FK and no seeder creates rules, so an audit row must never fail a booking.

### Commission Split

LCP takes **one third** of the price the client pays; the driver keeps two thirds. The base is the **final price, not the pre-VAT subtotal** — a 491 € fare leaves ~163,65 € to LCP.

`PricingService::commissionFor()` is the only place this is computed. `platform_fee` is written at booking, refreshed at cash collection, and finalised at completion, because the cash flow and the admin tiles read it before a ride is ever completed. The driver's share is derived by subtraction, so the two halves always sum to the fare exactly.

`config/lcp.php` → `commission_rate` (33.33), overridable per rule by `pricing_rules.platform_commission_rate`.

The return fee and `platform_fee` are **never exposed to clients or drivers** — `RideResource` gates both on the admin viewer. A driver does see his own `driver_earnings`.

### Driver Ledger

`driver_ledger_entries` is the running account between LCP and each driver. `amount` is signed **from the driver's point of view**:

- **positive** — LCP owes the driver (`payout_due`, `driver_refund`, `driver_debit`)
- **negative** — the driver owes LCP (`commission_due`, `cash_collected`, `cheque_collected`, `payout_paid`)

Balance = sum of confirmed entries. A ride the client paid in cash produces a positive `payout_due` (his 2/3) plus a negative `cash_collected` (the full fare he pocketed), leaving him negative by LCP's commission — exactly what has to be recovered from him.

Always write through `DriverLedgerService`; callers pass a positive magnitude and the service applies the sign. Ride-bound entries are idempotent via a `unique(ride_id, type)` index, so replaying `complete()` or `mark-driver-paid` cannot double a balance. Only `MANUAL_TYPES` can be created or deleted by an admin — automatic entries are corrected with an `adjustment` so the trail stays intact.

`driver_profiles.pending_payout` / `total_earnings` are still maintained by `RideController` for the existing screens, but the ledger is the source of truth.

### Payment Channel (cash / cheque)

`rides.payment_channel` (`card|cash|cheque`) says **how** the fare is settled; `payment_type` (`none|advance|full`) says **how much** is settled up front. The two are independent.

With `cash` or `cheque` the money never reaches LCP's Stripe account:

1. Client picks the channel at booking or via `POST /rides/{uuid}/payment-channel`.
2. LCP is notified, and the driver receives `RideDirectPaymentMail` — at channel selection if he is already assigned, otherwise with his assignment.
3. Driver declares the collection with `POST /rides/{uuid}/collect`, which stamps `driver_collected_at` / `driver_collected_amount` and writes a negative `cash_collected` / `cheque_collected` ledger entry.
4. Netted against the ride's positive `payout_due`, he is left owing LCP its commission.

`assignDriver` skips the "must be fully paid" guard for these rides — a cash fare is only settled at the end.

### Admin Payments Dashboard

`Admin\PaymentDashboardController` backs the six "Paiements" tiles. It **calculates and lists only** — LCP moves the money by hand (virement, prélèvement, or a refund keyed into Stripe), then records it:

**Who LCP settles with.** Ledger entries stay attached to the driver who earned or collected the money, but a **company_employed** driver is never paid or debited personally: his earnings go to the **company account** and LCP recovers its share from the company. `settlementAccounts()` rolls balances up accordingly.

The rule is `DriverProfile::settlesWithCompany()` and keys off **`employment_type`, not `company_id`** — an `independent` driver may be affiliated to a company and still settle personally. A `company_employed` driver with no company on file falls back to personal settlement, so a balance always has an account behind it.

Every company amount carries a **per-driver breakdown** (`drivers[]`: name, balance, ride count), because neither LCP nor the company can reconcile a lump sum, and a dispute is always about one driver's ride. The breakdown always sums to the company's net, including when one driver's card ride offsets another's cash ride.

Each account also reports `has_payment_method`. Company-created drivers are auto-verified and so never pass the card check in `DriverVerificationController::approve` — rather than blocking dispatch, the tiles flag when no card is on file and a prélèvement will have to be handled manually.

| Tile | Endpoint | Source | Recorded via |
|---|---|---|---|
| Payer les chauffeurs | `/admin/payments/drivers/to-pay` | settlement account balance > 0 | `POST /admin/driver-ledger/{uuid}` (`payout_paid`) or `POST /rides/{uuid}/mark-driver-paid` |
| Rembourser les chauffeurs | `/admin/payments/drivers/to-refund` | pending `driver_refund` entries | `PATCH /admin/driver-ledger/{uuid}/entries/{id}/confirm` |
| Prélèvement des chauffeurs | `/admin/payments/drivers/to-debit` | settlement account balance < 0 | `POST /admin/driver-ledger/{uuid}` (`driver_debit`) |
| Payé par le client aux chauffeurs | `/admin/payments/drivers/collected` | `cash_collected` / `cheque_collected` entries | already recorded at collection |
| Prélever le client | `/admin/payments/clients/to-charge` | card rides with `amount_paid < final_price` | Stripe, then `POST /payments/confirm` |
| Rembourser le client | `/admin/payments/clients/to-refund` | succeeded payments on cancelled rides with a refundable balance | `POST /refunds` (calls the Stripe API and records the result) |

A ledger entry can be booked with `status: pending` — it does not count towards the balance until confirmed, which is what makes the driver-refund tile a work queue.

Cancelled rides are `cancelled_by_customer` / `_by_driver` / `_by_admin` / `no_show` — there is **no bare `cancelled` status**. `PaymentDashboardController::CANCELLED_STATUSES` is the list.

### Violations (PV)

A PV uploaded by a client goes to the **admin only** — never straight to the driver. The admin checks the ticket's timestamp against the ride to confirm an LCP driver had the vehicle at that moment, then decides who carries it.

- `POST /violations` (client) → `review_status: submitted`, notifies the admin. The driver is told nothing.
- `POST /admin/violations/{uuid}/verify` → sets `responsible_party`, stamps `verified_at` / `forwarded_at`, sends `ViolationForwardedMail`.
- `POST /admin/violations/{uuid}/reject` → for PVs that don't concern LCP.
- `Violation::scopeVisibleToDriver()` gates the driver's list on `review_status = forwarded`; `ViolationPolicy::view` enforces the same per record.
- `Violation::fallsWithinRide()` is the verification evidence — whether `violation_date` falls between the ride's `started_at` and `completed_at`. Exposed to admins only, and null when the ride was never started. **This is why starting and completing rides matters.**

### Discounts

Three sources, and they are **not cumulative** — `PricingService` takes the single largest:

1. Promo code (`promo_codes`; a non-null `user_id` makes it personal to one client)
2. `users.discount_percentage` — that client's standing discount, editable via `PUT /admin/users/{uuid}`
3. `app_settings.global_discount_percentage` — applies to every client (`DiscountSettingSeeder`)

The winning entry appears in `pricing.discounts` with a `source` of `promo_code`, `client_discount`, or `global_discount`.

### Saving a Card

The app never handles card details — there is no client-side Stripe SDK. A card is saved through a **Stripe Checkout session in `setup` mode**, the same redirect pattern as paying for a ride:

1. `POST /payment-methods/setup-session` → `{ session_id, checkout_url }`, redirect the client there
2. Stripe returns to `success_url?setup_session_id=…`
3. `POST /payment-methods/confirm-setup` exchanges the session for a stored `payment_methods` row

`confirmSetupSession()` checks the session's `metadata.user_id` against the caller, so one client's session can never attach a card to another's account, and returns the existing row if called twice.

`StripeCustomerService::customerIdFor()` creates the Stripe customer on first use and heals a stale `users.stripe_customer_id` (customer deleted at Stripe, database restored across environments). Nothing created customers before, so `stripe_customer_id` was always null and `PaymentMethodController::store()` was attaching cards to `customer => null`.

### Banking Requirements

LCP pays drivers by virement and recovers its commission by prélèvement, so:

- Every driver needs an IBAN and a card on file. `DriverVerificationController::approve` refuses without both. Drivers created by a company supply banking details too (`StoreCompanyDriverRequest`).
- Every client needs a card on file before booking — `RideController::store` returns 422 without one, whatever the payment channel, since Stripe covers supplementary charges and unpaid balances against it.

### In-app Notifications

The `notifications` table follows Laravel's layout (`char(36)` primary key, single `data` JSON column). `NotificationService::createNotification()` is the **only** writer: it generates the primary key and stores `title` / `message` / `action_url` inside `data` next to the event payload. `NotificationResource` unpacks them back into top-level response fields.

Notification classes in `app/Notifications/` are therefore *not* used for the in-app record — only `ReviewReceivedNotification` remains wired up, on the `mail` channel alone, because it is the one event with no dedicated Mailable.

### Key Conventions

- Response messages are in **French** for user-facing endpoints (login, register, etc.)
- All models with public exposure use **UUID** fields for external identification
- The `Media` model is **polymorphic** (`mediable_type`/`mediable_id`) — used for avatars, documents, vehicle images
- Policies are registered manually in `AppServiceProvider::boot()` via `Gate::policy()`
