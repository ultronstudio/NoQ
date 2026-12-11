<?php

return [

    /*
     * Which NoQ deployment this is: local, staging, demo or production. It is
     * deliberately independent of APP_ENV (see App\Enums\Instance). Missing or
     * unknown values behave like production without search engine indexing.
     */
    'instance' => env('NOQ_INSTANCE'),

    // Reverse proxies terminating TLS in front of the app: "*" or a comma separated list.
    'trusted_proxies' => env('NOQ_TRUSTED_PROXIES'),

    // Timezone of new queues and of times not tied to any queue.
    'default_timezone' => 'Europe/Prague',

    // Minutes a called visitor has to arrive.
    'no_show' => [
        'operator_after_minutes' => 4,
        'automatic_after_minutes' => 5,
    ],

    // How long a visitor's browser keeps access to its ticket.
    'ticket_cookie_minutes' => 60 * 24,

    /*
     * Public queue actions per minute. The per-address limit is deliberately
     * generous: a whole school or waiting room may share one public IP.
     */
    'rate_limits' => [
        'join_per_visitor' => 10,
        'join_per_address' => 60,
    ],

    // Only honoured when the instance is "demo".
    'demo' => [
        // Destroying data is opt-in; being a demo instance alone is not enough.
        'reset_enabled' => (bool) env('NOQ_DEMO_RESET_ENABLED', false),
        'reset_hours' => max(1, (int) env('NOQ_DEMO_RESET_HOURS', 24)),
        // Public on purpose (shown on the demo login page), but still set per
        // deployment rather than written into the source code.
        'password' => env('NOQ_DEMO_PASSWORD'),
        'limits' => [
            'organizations' => 5,
            'users' => 60,
            'queues' => 30,
            'service_points_per_queue' => 15,
            'sessions_per_queue' => 100,
            'tickets_per_session' => 300,
        ],
    ],

];
