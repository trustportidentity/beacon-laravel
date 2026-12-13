<?php

return [
    'ingest_url' => env('BEACON_INGEST_URL', 'http://localhost:8443'),
    'api_key' => env('BEACON_API_KEY', ''),
    'service_name' => env('BEACON_SERVICE_NAME', env('APP_NAME', 'laravel-service')),
    'environment' => env('BEACON_ENVIRONMENT', env('APP_ENV', 'production')),
    'batch_size' => (int) env('BEACON_BATCH_SIZE', 50),
    'sanitize_pii' => (bool) env('BEACON_SANITIZE_PII', false),

    // Fraction of requests actually traced and sent to Beacon, from 0.0 (none) to 1.0
    // (all, the default). Lower it in high-traffic services to control ingest volume and
    // stay within your plan's monthly quota - e.g. 0.1 traces ~10% of requests. Exceptions
    // are always sent regardless of this setting.
    'sample_rate' => (float) env('BEACON_SAMPLE_RATE', 1.0),

    // Responses with this status or higher are always sent, whatever sample_rate says. 500 keeps every
    // server error; set 400 to also keep every client error (401, 404, 422...) on public APIs.
    'always_send_from_status' => (int) env('BEACON_ALWAYS_SEND_FROM_STATUS', 500),

    // Register the request-tracing middleware globally on its own (needs BEACON_API_KEY). Turn off if
    // you register TrustPortIdentity\Beacon\BeaconMiddleware yourself.
    'auto_middleware' => (bool) env('BEACON_AUTO_MIDDLEWARE', true),
    'auto_middleware_console' => false,

    // Report every exception Laravel's handler reports (web, queue, artisan) and PHP fatal errors
    // (memory exhausted, max execution time). Exceptions the app ignores (404, validation) stay ignored.
    'capture_exceptions' => (bool) env('BEACON_CAPTURE_EXCEPTIONS', true),
    'capture_fatals' => (bool) env('BEACON_CAPTURE_FATALS', true),

    // Requests matching these patterns (Request::is) are not traced: health checks and similar noise.
    'ignore_paths' => array_filter(explode(',', (string) env('BEACON_IGNORE_PATHS', 'up,health,api/health'))),

    // TrustPort Beacon AI Defender active firewall & bot arrest
    'defender' => [
        'enabled' => (bool) env('BEACON_DEFENDER_ENABLED', true),
        'simulated' => (bool) env('BEACON_DEFENDER_SIMULATED', false),
        'sync_interval' => (int) env('BEACON_DEFENDER_SYNC_INTERVAL', 15),
        'block_status_code' => (int) env('BEACON_DEFENDER_BLOCK_STATUS', 403),
        'recon_threshold' => (int) env('BEACON_DEFENDER_RECON_THRESHOLD', 20),
        'recon_window_seconds' => (int) env('BEACON_DEFENDER_RECON_WINDOW', 300),
        'local_ban_seconds' => (int) env('BEACON_DEFENDER_LOCAL_BAN_SECONDS', 900),
    ],

    // Nightwatch-grade automatic event watchers
    'watchers' => [
        'queries' => (bool) env('BEACON_WATCH_QUERIES', true),
        'slow_query_threshold_ms' => (float) env('BEACON_SLOW_QUERY_MS', 100.0),
        'detect_n_plus_one' => (bool) env('BEACON_DETECT_N_PLUS_ONE', true),
        'detect_duplicates' => (bool) env('BEACON_DETECT_DUPLICATES', true),
        'jobs' => (bool) env('BEACON_WATCH_JOBS', true),
        'cache' => (bool) env('BEACON_WATCH_CACHE', true),
        'logs' => (bool) env('BEACON_WATCH_LOGS', true),
    ],
];
