<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LCP VTC Business Configuration
    |--------------------------------------------------------------------------
    |
    | This file contains the business-specific configuration for the LCP VTC
    | platform. Adjust these values according to your business requirements.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Company Information
    |--------------------------------------------------------------------------
    */

    'company' => [
        'name' => env('LCP_COMPANY_NAME', 'LCP : Louer un Chauffeur Prestige'),
        'email' => env('LCP_COMPANY_EMAIL', 'contact@louerunchauffeurprestige.com'),
        'phone' => env('LCP_COMPANY_PHONE', '+33 7 60 17 26 22'),
        'address' => env('LCP_COMPANY_ADDRESS', 'Paris, France'),

        // Booking phone lines shown to clients (top bar, VTC emails). Comma-separated in env.
        'phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('LCP_COMPANY_PHONES', '+33 7 60 17 26 22,+33 9 81 37 61 54'))))),
        'siret' => env('LCP_COMPANY_SIRET'),
        'vat_number' => env('LCP_COMPANY_VAT'),
        'logo_url' => env('LCP_LOGO_URL', 'https://louerunchauffeurprestige.com/public/img/logo.jpg'),
    ],

    'contact_email' => env('LCP_CONTACT_EMAIL', 'cat1014_transp@yahoo.fr'),

    /*
    |--------------------------------------------------------------------------
    | Ride Configuration
    |--------------------------------------------------------------------------
    */

    'ride' => [
        // LCP's share of the fare, as a percentage.
        //
        // The business rule is one third for LCP, two thirds for the driver,
        // applied to the price the CLIENT PAYS (not the pre-VAT subtotal):
        // a 491 € fare leaves 163,66 € to LCP.
        //
        // Expressed as a percentage because pricing_rules.platform_commission_rate
        // overrides it per rule and the admin pricing screen edits a percentage.
        'commission_rate' => (float) env('LCP_COMMISSION_RATE', 33.33),

        // Cancellation fee (in EUR)
        'cancellation_fee' => (float) env('LCP_CANCELLATION_FEE', 5.00),

        // Maximum ride distance (in kilometers)
        'max_distance_km' => (int) env('LCP_MAX_DISTANCE_KM', 500),

        // Driver search radius (in kilometers)
        'driver_search_radius_km' => (int) env('LCP_DRIVER_SEARCH_RADIUS_KM', 10),

        // Base price per kilometer
        'base_price_per_km' => (float) env('LCP_BASE_PRICE_PER_KM', 2.50),

        // Minimum fare
        'minimum_fare' => (float) env('LCP_MINIMUM_FARE', 10.00),

        // Long distance threshold (km)
        'long_distance_threshold' => (int) env('LCP_LONG_DISTANCE_THRESHOLD', 100),

        // Long distance surcharge (percentage)
        'long_distance_surcharge' => (float) env('LCP_LONG_DISTANCE_SURCHARGE', 0),

        // Average speed for duration calculation (km/h)
        'average_speed_kmh' => (int) env('LCP_AVERAGE_SPEED_KMH', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Driver Configuration
    |--------------------------------------------------------------------------
    */

    'driver' => [
        // Minimum rating required to remain active
        'min_rating' => (float) env('LCP_MIN_DRIVER_RATING', 4.0),

        // Auto-assign drivers to rides
        'auto_assign' => env('LCP_AUTO_ASSIGN_DRIVERS', true),

        // Time (in seconds) driver has to accept a ride
        'acceptance_timeout' => (int) env('LCP_DRIVER_ACCEPTANCE_TIMEOUT', 300),

        // Minimum acceptance rate (percentage)
        'min_acceptance_rate' => (float) env('LCP_MIN_ACCEPTANCE_RATE', 80.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment Configuration
    |--------------------------------------------------------------------------
    */

    'payment' => [
        // Default currency
        'currency' => env('LCP_CURRENCY', 'EUR'),

        // Tax rate (VAT percentage)
        'tax_rate' => (float) env('LCP_TAX_RATE', 20.0),

        // Payment gateway (stripe, paypal, etc.)
        'gateway' => env('LCP_PAYMENT_GATEWAY', 'stripe'),

        // Allow cash payments
        'allow_cash' => env('LCP_ALLOW_CASH_PAYMENTS', false),

        // Driver payout frequency (days)
        'payout_frequency_days' => (int) env('LCP_PAYOUT_FREQUENCY_DAYS', 7),

        // Bounds for client-chosen advance/deposit payments (percentage of ride total)
        'advance_min_percent' => (float) env('LCP_ADVANCE_MIN_PERCENT', 10.0),
        'advance_max_percent' => (float) env('LCP_ADVANCE_MAX_PERCENT', 90.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Document Management
    |--------------------------------------------------------------------------
    */

    'documents' => [
        // Maximum file size (in MB)
        'max_size_mb' => (int) env('LCP_MAX_DOCUMENT_SIZE_MB', 5),

        // Allowed file types
        'allowed_types' => explode(',', env('LCP_ALLOWED_DOCUMENT_TYPES', 'pdf,jpg,jpeg,png')),

        // Days before expiry to send warning (spec: 2 months)
        'expiry_warning_days' => (int) env('LCP_DOCUMENT_EXPIRY_WARNING_DAYS', 60),

        // Automatic blocking on expired documents, LCP and VTC (decision Q5).
        //   report  — documents:check-expiry only warns and lists the
        //             non-compliant accounts (admin "Conformité" page).
        //   enforce — it also blocks drivers, sociétés and vehicles.
        // `enforce_from` switches to enforce on that date by itself, which is
        // how the 30-day grace period for existing accounts is run.
        'enforcement' => env('LCP_DOCUMENTS_ENFORCEMENT', 'report'),
        'enforce_from' => env('LCP_DOCUMENTS_ENFORCE_FROM'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notification Settings
    |--------------------------------------------------------------------------
    */

    'notifications' => [
        'email' => env('LCP_EMAIL_NOTIFICATIONS', true),
        'sms' => env('LCP_SMS_NOTIFICATIONS', false),
        'push' => env('LCP_PUSH_NOTIFICATIONS', false),

        // Email address that receives admin event notifications (simulations, bookings,
        // payments, cancellation requests, etc). Falls back to the first admin user if empty.
        'admin_email' => env('LCP_ADMIN_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Location Services
    |--------------------------------------------------------------------------
    */

    'location' => [
        // Use OpenStreetMap (free) or Google Maps (paid)
        'use_openstreetmap' => env('USE_OPENSTREETMAP', true),

        // Geocoding service provider
        'geocoding_provider' => env('USE_OPENSTREETMAP', true) ? 'nominatim' : 'google',

        // Routing service provider
        'routing_provider' => env('USE_OPENSTREETMAP', true) ? 'osrm' : 'google',
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    */

    'rate_limits' => [
        'public' => (int) env('RATE_LIMIT_PUBLIC', 60),
        'authenticated' => (int) env('RATE_LIMIT_AUTHENTICATED', 120),
        'admin' => (int) env('RATE_LIMIT_ADMIN', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    */

    'features' => [
        'real_time_tracking' => env('FEATURE_REALTIME_TRACKING', false),
        'scheduled_rides' => env('FEATURE_SCHEDULED_RIDES', true),
        'multi_stop_rides' => env('FEATURE_MULTI_STOP', true),
        'company_accounts' => env('FEATURE_COMPANY_ACCOUNTS', true),
        'referral_system' => env('FEATURE_REFERRALS', false),
        'loyalty_program' => env('FEATURE_LOYALTY', false),

        // Require a card on file before a client can book, and before a
        // driver can be approved.
        //
        // OFF by default: the frontend has no card-management screen yet
        // (payments go through a Stripe Checkout redirect, and the
        // usePaymentMethods hooks have no UI), so enabling this with the
        // current UI would make booking and driver onboarding impossible.
        // Turn on once the card flow exists.
        'require_card_on_file' => env('FEATURE_REQUIRE_CARD_ON_FILE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | VTC Module (car + driver)
    |--------------------------------------------------------------------------
    |
    | Second service line, isolated from the driver-only LCP module: its own
    | tables (vtc_*), routes (/api/vtc/*, /api/admin/vtc/*) and pricing. See
    | vtc_spec.md at the monorepo root. Off by default — every VTC route
    | answers 404 until the flag is on.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Login portals
    |--------------------------------------------------------------------------
    | Each account type has its own login page and tells the API which portal
    | it is (`portal`). While false, a login with no `portal` keeps the old
    | behaviour (any account). Once the front-end sends it everywhere, switch
    | to true: a missing portal then counts as the client portal, which
    | refuses admins.
    */
    'strict_portals' => (bool) env('LCP_STRICT_PORTALS', false),

    'vtc' => [
        'enabled' => (bool) env('LCP_VTC_ENABLED', false),

        // Drivers and sociétés may enrol and send documents before the
        // service opens to clients, so the fleet is ready on launch day.
        'provider_onboarding_open' => (bool) env('LCP_VTC_PROVIDER_ONBOARDING', true),

        // A ride starting within this many hours is "immédiate" (auto-dispatch);
        // anything later is "plus tard" (marketplace).
        'immediate_max_hours' => (int) env('LCP_VTC_IMMEDIATE_MAX_HOURS', 3),

        // Round-trip discount, applied to both "same day" and "other day" returns.
        'round_trip_discount_percent' => (float) env('LCP_VTC_ROUND_TRIP_DISCOUNT', 20.0),

        // Fallbacks when a category's pricing rule leaves a value null.
        // rate_per_km has no fallback here on purpose: null means "follow the
        // active LCP Prix rate" (Prix::getActiveRate()).
        'included_minutes' => (int) env('LCP_VTC_INCLUDED_MINUTES', 60),
        'rate_per_extra_minute' => (float) env('LCP_VTC_RATE_PER_EXTRA_MINUTE', 0.03),

        // Étapes allowed between pickup and drop-off.
        'max_stops' => (int) env('LCP_VTC_MAX_STOPS', 5),

        // VTC simulation lifetime.
        'quote_ttl_hours' => (int) env('LCP_VTC_QUOTE_TTL_HOURS', 24),

        // The spec wants a card on file for every VTC booking, cash included
        // (supplements, unpaid fares, damage). Kept behind a flag, like the
        // LCP one, until the card-saving screen is live for clients.
        'require_card_on_file' => (bool) env('LCP_VTC_REQUIRE_CARD_ON_FILE', false),

        // Notification cadence (decision Q7).
        'details_hours_before' => (int) env('LCP_VTC_DETAILS_HOURS_BEFORE', 24),
        'reminder_hours_before' => (int) env('LCP_VTC_REMINDER_HOURS_BEFORE', 12),

        // An unpaid card booking is released after this many minutes.
        'pending_payment_ttl_minutes' => (int) env('LCP_VTC_PENDING_PAYMENT_TTL', 60),

        // Mise à disposition requests can also be sent by e-mail (spec §4.6).
        'mad_email' => env('LCP_VTC_MAD_EMAIL', env('LCP_CONTACT_EMAIL', 'contact@louerunchauffeurprestige.com')),
        'mad_quote_valid_days' => (int) env('LCP_VTC_MAD_QUOTE_VALID_DAYS', 7),

        // Marketplace (vtc_spec.md §5.7).
        // Reach around the driver's zone, measured from each département's
        // préfecture: 100 km beyond the zone + ~30 km for the département itself
        // (a Paris driver reaches Orléans, Beauvais, Évreux).
        'marketplace_reach_km' => (int) env('LCP_VTC_MARKETPLACE_REACH_KM', 130),
        // Rides further ahead than this are visible but locked for drivers.
        'unlock_days_before' => (int) env('LCP_VTC_UNLOCK_DAYS_BEFORE', 10),
        // Minimum time between the end of one ride and the next pickup,
        // unless the next pickup is where the previous ride ended.
        'min_gap_minutes' => (int) env('LCP_VTC_MIN_GAP_MINUTES', 120),
        'same_place_meters' => (int) env('LCP_VTC_SAME_PLACE_METERS', 300),

        // Immediate rides — auto-dispatch to the nearest driver (decision Q12).
        'dispatch' => [
            'offer_seconds' => (int) env('LCP_VTC_OFFER_SECONDS', 30),
            'max_attempts' => (int) env('LCP_VTC_DISPATCH_MAX_ATTEMPTS', 5),
            // Search radius per attempt (km); the last value is reused.
            'radii_km' => array_map('intval', explode(',', (string) env('LCP_VTC_DISPATCH_RADII_KM', '5,10,20'))),
            // A position older than this means the driver's tab is closed.
            'location_ttl_seconds' => (int) env('LCP_VTC_LOCATION_TTL_SECONDS', 120),
        ],

        // Cancellation & no-show (vtc_spec.md §6.4).
        'cancellation' => [
            'free_minutes_after_accept' => (int) env('LCP_VTC_FREE_CANCEL_MINUTES', 2),
            'late_fee' => (float) env('LCP_VTC_LATE_CANCELLATION_FEE', env('LCP_CANCELLATION_FEE', 5.00)),
            'scheduled_free_hours_before' => (int) env('LCP_VTC_SCHEDULED_FREE_CANCEL_HOURS', 24),
            'no_show_wait_minutes_immediate' => (int) env('LCP_VTC_NO_SHOW_WAIT_IMMEDIATE', 10),
            'no_show_wait_minutes_scheduled' => (int) env('LCP_VTC_NO_SHOW_WAIT_SCHEDULED', 15),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler
    |--------------------------------------------------------------------------
    |
    | The scheduler needs a cron entry calling `php artisan schedule:run`
    | every minute (see deploy/cron/). Each run stamps a heartbeat in the
    | cache; the admin "scheduler status" endpoint reports it stale after
    | this many minutes, which means the cron is not running.
    |
    */

    'activity' => [
        // Client / visitor activity retention (CNIL: 13 months for audience data).
        'retention_months' => (int) env('LCP_ACTIVITY_RETENTION_MONTHS', 13),
    ],

    'scheduler' => [
        'heartbeat_stale_after_minutes' => (int) env('LCP_SCHEDULER_STALE_MINUTES', 5),
    ],

];
