<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Broadcaster
    |--------------------------------------------------------------------------
    |
    | Live ticket updates use Laravel Reverb, a WebSocket server this app runs
    | itself (`php artisan reverb:start`). No hosted service or account is
    | needed. "log" writes events to the log instead; "null" turns them off.
    |
    | Supported here: "reverb", "log", "null"
    |
    */

    'default' => env('BROADCAST_CONNECTION', 'null'),

    /*
    |--------------------------------------------------------------------------
    | Broadcast Connections
    |--------------------------------------------------------------------------
    */

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),

            // Where this app sends events. In Docker that is the "reverb" service.
            'options' => [
                'host' => env('REVERB_HOST'),
                'port' => env('REVERB_PORT', 443),
                'scheme' => env('REVERB_SCHEME', 'https'),
                'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
            ],

            'client_options' => [
                // Guzzle client options: https://docs.guzzlephp.org/en/stable/request-options.html
                'timeout' => 5,
                'connect_timeout' => 2,
            ],

            // Where browsers connect. Defaults to the values above; set these when
            // browsers reach Reverb at another address (Docker, a TLS proxy).
            // Read at runtime, so one asset build works in every environment.
            'client' => [
                'host' => env('REVERB_CLIENT_HOST', env('REVERB_HOST', 'localhost')),
                'port' => (int) env('REVERB_CLIENT_PORT', env('REVERB_PORT', 443)),
                'scheme' => env('REVERB_CLIENT_SCHEME', env('REVERB_SCHEME', 'https')),
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
