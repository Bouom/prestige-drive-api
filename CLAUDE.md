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
| Prélever des chauffeurs | `/admin/payments/drivers/to-debit` | settlement account balance < 0 | `POST /admin/driver-ledger/{uuid}` (`driver_debit`) |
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

### VTC Module (car + driver)

Second service line, specified in `../vtc_spec.md`. Isolated from the driver-only module so LCP behaviour never changes:

- Own tables (`vtc_categories`, `vtc_pricing_rules`, `vtc_brand_supplements`, `vtc_quotes`), own routes file `routes/api_vtc.php` (required at the end of `api.php`), own pricing `VtcPricingService`.
- `LCP_VTC_ENABLED` (`lcp.vtc.enabled`) gates public/client routes through the `vtc.enabled` middleware (404 when off). `GET /api/vtc/status` and `/api/admin/vtc/*` are never gated, so admin can set prices before opening.
- Pricing: `(base_fee + km × rate + extra minutes × rate_min) × multiplier`, floored at the minimum fare, + brand supplement, − round-trip 20 %, − best single discount, + VAT 20 %. A null `vtc_pricing_rules` column follows the platform value (`rate_per_km` null ⇒ active `Prix`); fallbacks live only in `VtcPricingRule::effective*()`. Commission still goes through `PricingService::commissionFor()`.
- `promo_codes.service_scope` (`lcp|vtc|all`, default `lcp`): `PromoCode::isApplicableTo()` takes a `$service` argument defaulting to `lcp`, so existing callers ignore VTC codes.
- Seeded by `VtcSeeder` (6 categories with accepted multipliers; brand supplements Mercedes-Benz/BMW/Audi/Tesla created inactive at 0 €).
- **Bookings** (`vtc_rides`, `VtcBookingService`): `POST /vtc/rides` books a quote with a selected category; price re-derived and must match the selection. A guest quote is attached to the client first (`syncSelectionFor`); if a personal discount changes the price the API answers **409 `price_updated`** and the client resubmits. Cash ⇒ `awaiting_driver` at once; card ⇒ `pending_payment` until `POST /vtc/rides/{uuid}/checkout` + `GET /vtc/payments/verify` (Payment rows with `payable_type = VtcRide`). Full postal address required at booking (stored on the user). Status changes go through `VtcRide::transitionTo()` (writes `vtc_ride_status_history`).
- **Cancellation**: unpaid card booking ⇒ client self-service; confirmed ⇒ client requests, admin executes (`/admin/vtc/rides/{uuid}/cancel`). Refunds stay manual.
- **Providers** (`vtc_provider_profiles`, `VtcProviderService`, `VtcComplianceService`): `independent` (driver profile), `company` (société + `vtc_company_associates`), `company_driver` (enrolled by its société). Separate from `driver_profiles.is_verified` / `companies.is_verified`. Routes `/api/vtc/provider/*` are gated by `vtc.onboarding` (`LCP_VTC_PROVIDER_ONBOARDING`, on by default) so the fleet can onboard before launch.
- **Documents**: types seeded by `VtcDocumentTypeSeeder`; owners are polymorphic — statut docs on the provider profile, driver docs on the `driver_profile` (LCP `driving_license` / `id_card` / `vtc_card` reused), associate docs on the associate, vehicle docs + 5 photos on `vtc_vehicle_profiles`. A checklist item's status is that of the **latest** upload of its type (`missing|pending|approved|rejected|expired`). `MAX_AGE_MONTHS` (KBIS, justificatifs: 3 months) is enforced on `issued_at` at upload. Activation of a provider or vehicle refuses while any required item is not `approved` — no role overrides it (decision Q5).
- **Marketplace** (`VtcMarketplaceService`, `/api/vtc/driver/*`): scheduled rides only, in categories the driver is allowed **and** his selected vehicle is placed in, requested brand / capacity respected, pickup within `LCP_VTC_MARKETPLACE_REACH_KM` (130) of a préfecture of his zone (`App\Support\FrenchDepartments`; a société driver uses his société's zone). Rides more than `LCP_VTC_UNLOCK_DAYS_BEFORE` (10) days ahead are listed but locked. Claim = row lock, first wins. No client identity before assignment (`VtcMarketplaceRideResource`). Inside 24 h, contacts are sent at claim.
- **Spacing rule** (`VtcSchedulingService`): next pickup ≥ max(2 h, travel time) after the previous drop-off, unless within `LCP_VTC_SAME_PLACE_METERS` of it; the agenda covers **both** `vtc_rides` and LCP `rides`. Admin assign bypasses it and the 10-day lock. LCP side: `DriverMatchingService::findOverlappingRide()` also returns an overlapping `VtcRide`, and LCP `claim` refuses a slot taken on VTC (`findOverlappingVtcRide`).
- **Execution**: en route → arrived → start (5 photos `main/front/rear/left/right` + condition comment, collection `vtc_ride_start`) → complete (same, `vtc_ride_end`). GPS hand-off (Waze / Google Maps / Plans / Mappy) and trip sharing are frontend links — no in-app tracking.
- **Immediate rides** (`VtcDispatchService`, `vtc_dispatch_offers`): once firm (cash booked / card paid) the ride is offered to the nearest online driver with a position fresher than `location_ttl_seconds`, a selected vehicle passing the marketplace checks, and no other live offer — one offer at a time, `offer_seconds` (30) to answer, rings of `radii_km` (5,10,20), `max_attempts` (5). Then `dispatch_status = published` (`published_to_marketplace_at`): visible on the marketplace + admin alert. Web only: drivers poll `GET /vtc/driver/offers` every 5 s and ping `PATCH /vtc/driver/location`; every poll and `vtc:dispatch-tick` (every 15 s) call `tick()` to expire overdue offers. Withdrawal of an immediate ride restarts dispatch; cancel/admin assign `stop()` it.
- **Cancellation & no-show** (`VtcCancellationPolicy`): immediate rides are client self-service — free before acceptance and for `free_minutes_after_accept` (2), then `late_fee`; scheduled rides keep request → admin, with `late_fee` inside 24 h. No-show after `no_show_wait_minutes_*` (10 / 15) from `arrived_at` = minimum fare TTC. Fees are stored in `vtc_rides.cancellation_fee`; charging them is accounting's (phase 7).
- **Mise à disposition** (`VtcMadService`, `vtc_mad_requests` + stops): request without account → admin quotes a TTC price → client accepts (card → usual checkout, cash → firm) → `vtc_rides.ride_type = mad`. MAD rides show on the marketplace **locked**; drivers ask by reference (`vtc_mad_driver_requests`), admin assigns.
- **Money** (`VtcAccountingService`): completion writes `payout_due` (+ `cash_collected` for cash) to the shared `driver_ledger_entries` with `service_line = vtc` and `vtc_ride_id` (idempotent per type); late-cancellation / no-show fees create a `vtc_client_charges` row and give the driver the fee minus commission; accepted claims (`vtc_driver_claims`) → `driver_refund` + optional client charge. Client charges are taken off-session from the saved card **only on an admin click**. `DriverLedgerService::summaryFor($driver, 'lcp'|'vtc')` splits the account.
- **Payout batches** (`PayoutBatchService`, `/admin/payout-batches`, `payouts:generate-batch` weekly, drafts when the last batch is ≥ 14 days old): net balance per settlement account (driver, or société for company_employed drivers) split LCP / VTC; draft → validated (accounting) → paid, which writes `payout_paid` (or a clearing `adjustment` for netted negative parts) per driver and service.
- **Forfaits** (`vtc_zones`, `vtc_flat_rates`, `VtcFlatRateService`, `/admin/vtc/flat-rates|zones|price-adjustments`): a direct trip (no étape) whose pickup and drop-off fall in two zones of an active forfait is priced at the forfait TTC (category price or base × multiplier; ×2 on a return, no −20 %), then supplement and best discount, no minimum. Postal codes come from `LocationService::postalCodeAt()` (only queried when a postal-code zone is involved). `vtc_price_adjustments` add a signed % by day/time to forfait and/or meter prices. Price output carries `pricing_mode` (`flat_rate|meter`), `flat_rate`, `time_adjustment`.
- **Étapes**: `stops` json on `vtc_quotes` / `vtc_rides`; `VtcQuoteController::billableTrip()` sums `routeDistance` over each leg. `VtcQuote::pricingTrip()` is the single trip shape used at simulation, selection and booking.
- **`vtc:process-rides`** (every 5 min): releases unpaid card bookings after `LCP_VTC_PENDING_PAYMENT_TTL`, sends T-24 h contact details (`details_sent_at`), T-12 h reminders or a no-driver admin alert. Each step stamps its column — idempotent. `VtcRideResource` hides contacts until `details_sent_at`.

### Login Portals

One login page per account type (front-end: `/connexion` client, `/chauffeur/connexion`, `/societe/connexion`, `/admin-login`; the admin one is linked from nowhere). The page sends `portal` (`client|driver|company|admin`) to `POST /auth/login`. `AuthController::accountBelongsToPortal()` decides: `admin` ⇒ `isAdmin()`, `driver` ⇒ `isDriver()`, `company` ⇒ `isCompany()`, `client` ⇒ any non-admin (a chauffeur or société can also book as a client). A mismatch answers **exactly like a wrong password** (401 `Identifiants non valides.`) and counts as a failed attempt, so the portal never reveals what an email is. The admin portal allows 3 attempts instead of 5, and writes `admin_portal_login` / `admin_portal_refused` to the audit log. `LCP_STRICT_PORTALS=false` (default) keeps the old behaviour when `portal` is absent; `true` treats a missing portal as the client portal, which refuses admins. Note the custom Google grant (`SocialGrant`) does not go through portals.

### Stripe Webhook

`POST /api/stripe/webhook` (`StripeWebhookController`, public, outside the VTC flag). The signature is verified with `STRIPE_WEBHOOK_SECRET` (503 while unset, 400 on a bad or stale signature). On `checkout.session.completed` / `async_payment_succeeded` with `payment_status = paid` it applies **VTC** payments through `VtcBookingService::settleCapturedPayment()`, the single place shared with the browser return (`/vtc/payments/verify`) and `settlePaidCheckouts()` (the `vtc:process-rides` safety net), so whichever arrives first wins and none can double-count. Other events and LCP sessions are acknowledged (200) and ignored; a processing error answers 500 so Stripe retries. Payment on an already-cancelled VTC ride raises the `vtc_payment_on_cancelled_ride` admin alert.

### Staff Roles (whole platform)

Six roles in `users.metadata.employee_role`, defined in `App\Support\AdminRoles` (vtc_spec.md §8.2): `admin` (A), `director` (B), `developer` (C), `accounting` (D), `network_manager` (E), `employee` (F). An admin without a role is A, so legacy admins keep everything; a legacy `employee` keeps its `allowed_menus` (narrowing F's areas).

- **Areas, enforced server-side**: `staff.area` middleware on the whole `/api/admin/*` group (area read from the path via `AdminRoles::areaForPath()`) and as `staff.area:rides` on the admin ride actions outside that prefix. Unknown paths are open to A, B and C only. `GET /api/admin/me` returns role, areas and staff rights — the admin menu is built from it.
- **Staff accounts**: `UserPolicy` applies the role matrix (`AdminRoles::canManage`) whenever a staff member acts on another staff account; `storeEmployee` / `updateEmployee` check the role being given. An A / B / D account created by a Développeur is created inactive with `metadata.pending_admin_activation` and only an Administrator can activate it.

### Client Activity

`TrackActivity` (appended to the api middleware group) records logins, sign-ups, simulations, bookings, mise-à-disposition requests and contact messages in `activity_events` after a 2xx, without touching those controllers. Page visits come from the browser (`POST /api/activity/page-view`) **only after cookie consent**, with a random visitor id also sent as `X-Visitor-Id` so pre-login visits attach to the account at login. Admin: `/api/admin/activity` (feed) and `/api/admin/activity/users/{uuid}` (compte d'activité). `activity:prune` keeps `LCP_ACTIVITY_RETENTION_MONTHS` (13).

### Document Compliance (LCP + VTC)

`DocumentComplianceService`, run daily by `documents:check-expiry` (06:00) and from `/admin/compliance`:

- Warns owners `LCP_DOCUMENT_EXPIRY_WARNING_DAYS` (60) before expiry (latest version of each document only; stamped in `expiry_notification_sent_at`), marks expired documents.
- **Blocks only in `enforce` mode** (`LCP_DOCUMENTS_ENFORCEMENT=report|enforce`; `LCP_DOCUMENTS_ENFORCE_FROM=YYYY-MM-DD` flips to enforce by itself — that is the 30-day grace period). Société docs block the company, driver docs the driver, vehicle docs the vehicle; VTC providers / vehicles become `status = blocked`. Only an **expired** required document blocks; a missing one is reported only.
- `blocked_at` / `block_reason` / `block_source` (`auto|admin`) on `driver_profiles`, `companies`, `vehicles` (+ `block_source` on VTC profiles). Automatic blocks lift by themselves once a valid document is back (LCP: present and in date; VTC: everything approved) — also immediately on LCP upload and on VTC document approval. Admin blocks are never lifted automatically.
- LCP effect: `DriverProfile::isBlocked()` (himself or his employing société) and `scopeOperational()` are checked in `RideController::claim`, `assignDriver` and `DriverMatchingService`. In `enforce` mode `DriverVerificationController::approve` / `CompanyVerificationController::approve` refuse a missing or expired required document.

### Scheduler (cron)

`routes/console.php` holds the schedule; production needs the cron entry in `deploy/cron/lcp-scheduler` (`* * * * * php artisan schedule:run`), and the queue worker in `deploy/supervisor/lcp-queue.conf`. Locally `composer dev` runs `schedule:work`. `lcp:scheduler-heartbeat` runs every minute and `GET /api/admin/system/scheduler` reports it stale after `LCP_SCHEDULER_STALE_MINUTES` — that is how to tell the cron is missing. The heartbeat uses the cache, so the cache store must be shared between processes (`database`, `redis`; not `array`).

### Key Conventions

- Response messages are in **French** for user-facing endpoints (login, register, etc.)
- All models with public exposure use **UUID** fields for external identification
- The `Media` model is **polymorphic** (`mediable_type`/`mediable_id`) — used for avatars, documents, vehicle images
- Policies are registered manually in `AppServiceProvider::boot()` via `Gate::policy()`
