<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trip scheduling
    |--------------------------------------------------------------------------
    |
    | Days of the week on which trips are generated (Carbon: 0 = Sunday ...
    | 6 = Saturday). The default is Sunday to Thursday.
    |
    */

    'operating_days' => array_map('intval', explode(',', env('TRANSPORT_OPERATING_DAYS', '0,1,2,3,4'))),

    'shifts' => ['morning', 'afternoon'],

    // When true, a trip can only start after its pre-trip checklist has passed.
    'require_checklist' => (bool) env('TRANSPORT_REQUIRE_CHECKLIST', true),

    // Password of newly seeded demo accounts. Required in production; "password" elsewhere.
    'demo_password' => env('DEMO_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Delay alerts
    |--------------------------------------------------------------------------
    |
    | An alert is raised only when a stop is MORE THAN alert_minutes late (SRS F10);
    | major_minutes and critical_minutes set the severity (at or above).
    |
    */

    'delay' => [
        'alert_minutes' => (int) env('TRANSPORT_DELAY_ALERT_MINUTES', 15),
        'major_minutes' => 20,
        'critical_minutes' => 30,

        // Average speed (km/h) below which the bus is considered stuck in traffic.
        'slow_speed_kmh' => 12,

        // No GPS update for this many minutes counts as a tracking gap.
        'gps_gap_minutes' => 5,

        // A stop late on this many of the last 10 trips is a recurring problem.
        'recurring_count' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Live tracking
    |--------------------------------------------------------------------------
    |
    | The driver's phone sends its location every `ping_seconds`; guardian and
    | dispatcher maps poll for updates every `refresh_seconds`.
    |
    */

    'tracking' => [
        'ping_seconds' => (int) env('TRACKING_PING_SECONDS', 10),
        'refresh_seconds' => (int) env('TRACKING_REFRESH_SECONDS', 10),

        // A location older than this is shown as "last seen" rather than live.
        'stale_after_seconds' => 60,

        // GPS pings are kept this many days, then deleted by tracking:prune-pings.
        'retention_days' => (int) env('TRACKING_RETENTION_DAYS', 30),

        // Number of recent pings drawn as the bus's trail on the map.
        'trail_length' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Road routing
    |--------------------------------------------------------------------------
    |
    | The route drawn on the maps follows real roads, fetched leg by leg from
    | an OSRM server and cached. The public demo server is fine for a project;
    | point TRANSPORT_ROUTING_URL at your own OSRM for production use.
    |
    */

    'routing' => [
        'enabled' => (bool) env('TRANSPORT_ROUTING_ENABLED', true),
        'url' => env('TRANSPORT_ROUTING_URL', 'https://router.project-osrm.org/route/v1/driving'),
        'timeout' => (int) env('TRANSPORT_ROUTING_TIMEOUT', 5),

        // Only needed where PHP has no CA bundle (typical on Windows): path to a cacert.pem.
        'ca_bundle' => env('TRANSPORT_ROUTING_CA_BUNDLE'),

        // Main-road routing (prefers primary/secondary roads over alleys), from OpenStreetMap data.
        'main_roads' => [
            'overpass' => [
                'https://overpass-api.de/api/interpreter',
                'https://overpass.kumi.systems/api/interpreter',
            ],
            'timeout' => 150,
            // Degrees of main-road data downloaded around the leg, so a detour via a main road is possible.
            'padding' => 0.01,

            // Degrees around each stop where every street type is downloaded (about 1 km).
            'near_stop' => 0.009,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Verified handover
    |--------------------------------------------------------------------------
    |
    | Length of the guardian's daily handover PIN. The SRS does not set one.
    | The three-wrong-PINs lock is an SRS rule and is not configurable.
    |
    */

    'handover' => [
        'pin_digits' => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Notices
    |--------------------------------------------------------------------------
    |
    | Guardians of students with these statuses are sent a route's notices and
    | can read them. A suspended child gets nothing until the dues are paid.
    |
    */

    'notices' => [
        'student_statuses' => ['active'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Billing
    |--------------------------------------------------------------------------
    */

    'billing' => [
        // Invoices are due on this day of the billing month.
        'due_day' => (int) env('BILLING_DUE_DAY', 10),

        // An invoice for a month whose due day has already passed (billing last month late) is due this many days from today.
        'catch_up_days' => (int) env('BILLING_CATCH_UP_DAYS', 7),

        // The deadline: service is suspended once an invoice is this many days past its due date.
        'suspend_after_days' => (int) env('BILLING_SUSPEND_AFTER_DAYS', 7),

        'payment_methods' => ['cash', 'bkash', 'nagad', 'bank', 'card'],

        // Online payments by guardians. The sandbox gateway moves no real money and is
        // refused in production; a real bKash / Nagad / card gateway implements
        // App\Services\Gateways\PaymentGateway and is selected here.
        'gateway' => [
            'driver' => env('PAYMENT_GATEWAY', 'sandbox'),
            'attempt_minutes' => 10,
            'max_tries' => 3,             // wrong code / PIN tries in total for one payment (a new code does not reset them)
            'max_resends' => 3,           // new codes per payment
            'max_attempts_per_hour' => 6, // payments one guardian can start for one invoice in an hour
        ],

        // How people say each method, for messages.
        'method_labels' => ['bkash' => 'bKash', 'nagad' => 'Nagad', 'bank' => 'bank', 'card' => 'card'],

        // Reminders go out when an unpaid invoice is this many days late (negative = before the
        // due date). A final warning for the day before suspension is always added.
        'reminder_days' => [-3, 0, 3],
    ],

    // Text messages through TextBee. SMS_DRIVER=log (default) only writes them to the log.
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'), // log | textbee
        'country_code' => env('SMS_COUNTRY_CODE', '880'),
        'max_length' => 300,

        // For demos: send every text to this one number instead of the guardians' own.
        'redirect_to' => env('SMS_REDIRECT_TO'),

        // Notification types that are also texted to the guardian's phone (the rest stay in-app).
        'types' => [
            'payment_reminder', 'service_suspended', 'service_restored', 'invoice',
            'payment_received', 'bus_delay', 'unattended_drop', 'notice',
        ],

        'textbee' => [
            'base_url' => env('TEXTBEE_BASE_URL', 'https://api.textbee.dev/api/v1'),
            'api_key' => env('TEXTBEE_API_KEY'),
            'device_id' => env('TEXTBEE_DEVICE_ID'),
            'timeout' => 5,
            // Windows PHP often has no certificate list: point this at one (same setting as routing).
            'ca_bundle' => env('TEXTBEE_CA_BUNDLE', env('TRANSPORT_ROUTING_CA_BUNDLE')),
        ],
    ],

];
