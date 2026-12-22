<?php

declare(strict_types=1);

// The host's PHP configuration takes precedence when Laravel merges package defaults.
$hostDriver = app()->bound('config') ? config('correlateops.driver') : null;
$driver = $hostDriver ?? env('CORRELATEOPS_DRIVER', 'local');
// Local collectors are managed in Settings. Remote installations have no dashboard.
$collector = static fn (string $key, mixed $default): mixed => $driver === 'remote' ? env($key, $default) : $default;
$kinds = ['log', 'slow_request', 'slow_query', 'http_failure', 'slow_http', 'slow_job', 'custom'];
if ($driver === 'local') {
    $kinds[] = 'exception';
    $kinds[] = 'failed_job';
}

$volume = [];
foreach ($kinds as $kind) {
    $prefix = 'CORRELATEOPS_'.strtoupper($kind);
    $volume[$kind] = [
        'sample_percent' => env($prefix.'_SAMPLE_PERCENT', 100),
        'per_minute' => env($prefix.'_PER_MINUTE'),
    ];
}

return [
    'enabled' => env('CORRELATEOPS_ENABLED', $driver === 'local'),
    'driver' => $driver,
    'schedule_signals' => env('CORRELATEOPS_SCHEDULE_SIGNALS', false),
    'alert_email' => env('CORRELATEOPS_ALERT_EMAIL'),
    'alert_slack_url' => env('CORRELATEOPS_ALERT_SLACK_URL'),
    'alert_discord_url' => env('CORRELATEOPS_ALERT_DISCORD_URL'),
    'alert_telegram_token' => env('CORRELATEOPS_ALERT_TELEGRAM_TOKEN'),
    'alert_telegram_chat_id' => env('CORRELATEOPS_ALERT_TELEGRAM_CHAT_ID'),
    'alert_webhook_enabled' => env('CORRELATEOPS_ALERT_WEBHOOK_ENABLED', false),
    'alert_webhook_url' => env('CORRELATEOPS_ALERT_WEBHOOK_URL'),
    'alert_webhook_secret' => env('CORRELATEOPS_ALERT_WEBHOOK_SECRET'),
    'dashboard_enabled' => env('CORRELATEOPS_DASHBOARD_ENABLED', $driver === 'local'),
    'dashboard_path' => env('CORRELATEOPS_DASHBOARD_PATH', 'correlateops'),
    'connection' => env('CORRELATEOPS_CONNECTION'),
    // Legacy key. After the first save, optionally require a database record for this scope.
    'require_settings_file' => false,
    'retention_days' => 7,
    'volume' => $volume,
    'limit_connection' => env('CORRELATEOPS_LIMIT_CONNECTION'),
    'custom_fields' => preg_split('/[\s,]+/', (string) env('CORRELATEOPS_CUSTOM_FIELDS', ''), flags: PREG_SPLIT_NO_EMPTY),
    'capture_exceptions' => $collector('CORRELATEOPS_CAPTURE_EXCEPTIONS', true),
    'capture_failed_jobs' => $collector('CORRELATEOPS_CAPTURE_FAILED_JOBS', true),
    'capture_logs' => $collector('CORRELATEOPS_CAPTURE_LOGS', false),
    'log_level' => $collector('CORRELATEOPS_LOG_LEVEL', 'warning'),
    'capture_slow_requests' => $collector('CORRELATEOPS_CAPTURE_SLOW_REQUESTS', false),
    'slow_request_ms' => $collector('CORRELATEOPS_SLOW_REQUEST_MS', 1000),
    'capture_slow_queries' => $collector('CORRELATEOPS_CAPTURE_SLOW_QUERIES', false),
    'slow_query_ms' => $collector('CORRELATEOPS_SLOW_QUERY_MS', 500),
    'capture_slow_http' => $collector('CORRELATEOPS_CAPTURE_SLOW_HTTP', false),
    'slow_http_ms' => $collector('CORRELATEOPS_SLOW_HTTP_MS', 1000),
    'capture_http_failures' => $collector('CORRELATEOPS_CAPTURE_HTTP_FAILURES', false),
    'capture_slow_jobs' => $collector('CORRELATEOPS_CAPTURE_SLOW_JOBS', false),
    'slow_job_ms' => $collector('CORRELATEOPS_SLOW_JOB_MS', 1000),
    'delivery' => env('CORRELATEOPS_DELIVERY', 'sync'),
    'queue_connection' => env('CORRELATEOPS_QUEUE_CONNECTION'),
    'queue' => env('CORRELATEOPS_QUEUE', 'correlateops'),
    'metrics_store' => env('CORRELATEOPS_METRICS_STORE'),
    'diagnostics' => env('CORRELATEOPS_DIAGNOSTICS', false),
    'endpoint' => env('CORRELATEOPS_ENDPOINT'),
    'allow_local_http' => env('CORRELATEOPS_ALLOW_LOCAL_HTTP', false),
    'token' => env('CORRELATEOPS_TOKEN'),
    'service' => env('CORRELATEOPS_SERVICE'),
    'excluded_exceptions' => preg_split('/[\s,]+/', (string) env('CORRELATEOPS_EXCLUDED_EXCEPTIONS', ''), flags: PREG_SPLIT_NO_EMPTY),
    'release' => env('CORRELATEOPS_RELEASE'),
];
