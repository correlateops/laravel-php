# Reporting and monitoring reference

See the [quick start](../README.md) to install the package. Local monitoring uses [dashboard settings](../INSTALL.md#configure-monitoring-in-the-dashboard). Environment variables for remote collectors apply only in remote mode.

## Monitoring modes

### Local storage

For a partial installation, follow the [manual setup](../INSTALL.md#store-events-locally). The package stores sanitized occurrences in `correlateops_events` and [dashboard preferences](../INSTALL.md#keep-settings-across-releases) in `correlateops_settings` on the default or explicitly selected Laravel connection. The database compatibility suite covers SQLite, PostgreSQL 16, MySQL 8.0, MariaDB 10.11 and SQL Server 2022 on Laravel 12 and 13. Capture writes synchronously by default. To [queue local writes](../INSTALL.md#queue-local-event-storage), select **Settings → Event storage → Queued** and run `php artisan queue:work --queue=correlateops` on your Laravel database or Redis queue. Check pending jobs, worker activity and failures in **Capture health**. The [local schema](../INSTALL.md#local-database-schema) uses 64-bit integer keys throughout. Earlier character-key installations require a separate data migration or a fresh database. The local service defaults to Laravel’s `APP_NAME`. Set `CORRELATEOPS_SERVICE=laravel` to keep the previous default scope when upgrading.

With the [execution migration](../INSTALL.md#request-and-job-correlation), enabled collectors and custom events share a timeline during one active Laravel HTTP kernel invocation or queue attempt. The writer uses one insert with no metadata lookup. On a database that reports the execution column missing, it retries the batch without links and remembers the older layout for that connection until Laravel clears the scope. A database server can log the initial missing-column error on an older schema. Apply the migration before resuming producers to avoid it. The queue retains the producer’s ID through storage retries. If adding IDs would exceed the 512 KiB batch limit, the entire otherwise valid batch is retained without links. Capture outside these lifecycles, including commands and custom kernels without Laravel’s request start time, can be unlinked.

### Embedded dashboard

[Use the dashboard](../INSTALL.md#enable-the-dashboard) to review local activity, grouped exceptions, occurrence history across releases, recent events and capture settings at `/correlateops`. Run `php artisan correlateops:admin` to create additional logins. The dedicated Laravel guard uses separate admin accounts. Only grant access to trusted application-wide operators. The package includes its own Blade views, CSS and JavaScript. No frontend build is required. Times use the host application timezone. Hover, focus or tap a relative time to see the exact date, time and offset.

In [Events](../INSTALL.md#inspect-events-and-evidence), filter by collector and open an Event ID to check safe details, Signal membership, Alert evidence and recovery references.

[Record failure details](../INSTALL.md#investigate-a-failure) adds optional application locations and Artisan context to new local exceptions and application locations to failed jobs. Settings default to off for these extra fields. Collection happens before local queue delivery. The reporting command can be the parent that catches a nested error. The scheduler can identify a failing Artisan task when Laravel reports the same exception object. A nonzero return alone creates no report. These details leave grouping, event counts and remote reports unchanged.

The [Overview](../INSTALL.md#reading-the-dashboard) links to active Incidents, unresolved Alerts and recent Signals. It shows notification counts, the detection backlog and the time of the last successful run when available in Laravel's cache.

### Local Signals

The installer includes [Signals](../INSTALL.md#detect-recurring-exceptions). Set `CORRELATEOPS_SCHEDULE_SIGNALS=true` to run detection followed by notification delivery every minute through the host Laravel scheduler. This can send messages to configured destinations. Check **Capture health** for recent runs and **Alert rules** for pending events and the last decision. You can also run `php artisan correlateops:signals` manually. Three distinct occurrences of the same exception in a fixed 15-minute UTC window produce a Medium Signal. Ten raise it to High. Open **Signals** in the dashboard to inspect the exact events that counted. Detection is optional and runs separately from event capture.

### Local Alerts

The installer includes [Alerts](../INSTALL.md#manage-local-alerts). Dashboard admins can create rules, acknowledge Alerts and record a resolution. Rules start disabled. Once enabled, they apply to new and updated Signals during `php artisan correlateops:signals`. Unresolved Alerts keep their supporting events past the normal retention cutoff. Notification delivery is off by default.

[Configure monitor rules](../INSTALL.md#configure-monitor-rules) for slow queries, HTTP requests including QUERY, outgoing calls, jobs, exceptions, logs, custom activity, missed heartbeats and monitoring health. Preview recent matches before enabling a rule. [Editing a monitor](../INSTALL.md#edit-a-monitor-safely) preserves progress on an unchanged save. Check waiting events before confirming a restart. Open its **Alert history** to follow past and current matches across edits. Choose dashboard-only delivery or select email, Slack, Discord, Telegram or a signed webhook per rule.

### Alert notifications

[Configure a signed webhook](../INSTALL.md#send-alert-notifications) to notify a receiver you control when an Alert opens. The optional outbox keeps pending work in your monitoring database. The [package schedule](../INSTALL.md#schedule-detection) includes delivery and retries. For manual delivery, run `php artisan correlateops:notify`. Use `php artisan correlateops:notify --status` to check configuration and counts without sending anything.

### Local Incidents

[Set up incident management](../INSTALL.md#manage-local-incidents) to declare an Incident from an unresolved Alert. Dashboard admins can take ownership, record investigation notes, check the evidence available at declaration and document recovery. Incidents have their own timeline and resolution. No webhook or queue worker is required.

### Incident reviews

[Enable closure reviews](../INSTALL.md#review-and-close-incidents) to record the root cause, lessons learned and follow-up decisions after recovery. The dashboard records the reviewer and closes the Incident in one transaction. Follow-ups stay local and require no external task tracker.

### Remote reporting

Create an Event Source in the target application environment. Store the bearer credential in your secret store. Configure the host application with the full HTTPS ingestion URL and a stable service name. Release is optional.

```dotenv
CORRELATEOPS_DRIVER=remote
CORRELATEOPS_ENABLED=true
CORRELATEOPS_ENDPOINT=https://ops.example.org/api/v1/organizations/<organization-uuid>/events
CORRELATEOPS_TOKEN=<event-source-credential>
CORRELATEOPS_SERVICE=checkout
CORRELATEOPS_RELEASE=1.0.0
```

For local testing only, set `CORRELATEOPS_ALLOW_LOCAL_HTTP=true` to allow HTTP on `localhost`, `127.0.0.1` or `[::1]`. See [local HTTP setup](../INSTALL.md#local-http-without-a-certificate).

Refresh cached configuration and restart long-lived workers after changes. Run `php artisan correlateops:test` to send one real custom operational event. Exit 0 confirms HTTP 202. Open the Event Source details before running the command, then select **Check connection** to see a new test receipt. This requires event read access. The command marks its event with `attributes.sdk_test=laravelphp`. On failure check the command guidance, TLS, endpoint and credential. Automatic reporting is off by default. Set `CORRELATEOPS_ENABLED=false` to disable it.

## Reporting behavior

Exception capture uses Laravel’s public `reportable` callback, including on forwarding console handlers such as Collision. Upgrading can surface previously missed console exceptions. The configured exclusions and duplicate suppression still apply.

Laravel controls which exceptions are reportable. With remote reporting enabled, the default is one synchronous request per distinct exception object, with a 250 ms connection timeout and a 750 ms overall timeout. Delivery failures are dropped. There are no redirects, retries or queue requirements. Normal exception logging continues. If Laravel resolves encryption middleware again while terminating a request that already reported a missing application key, the SDK suppresses the repeated missing-key report and the resulting headers-already-sent shutdown error. A new request reports independently.

Review the data policy before enabling reporting. Reports include exception class, up to ten class and method names, application-relative source file when available, route template, service and optional release. Use non-sensitive identifiers. Messages, arguments, full paths, headers, request inputs and user details are excluded. Grouping uses class, application origin, first eligible frame and route template. Distinct errors at the same location may group together.

## Custom application events

With the SDK enabled, inject `CustomEventClient` into a Laravel service or job. You can report an event by name alone. To include fields, first list their names in the host configuration, rebuild the configuration cache and restart workers.

```dotenv
CORRELATEOPS_CUSTOM_FIELDS=region,items,cached
```

```php
use CorrelateOps\LaravelPhp\CustomEventClient;
use CorrelateOps\LaravelPhp\CustomEventResult;
use CorrelateOps\LaravelPhp\EventSeverity;

final class CheckoutTelemetry
{
    public function __construct(private readonly CustomEventClient $events) {}

    public function completed(int $items, bool $cached): CustomEventResult
    {
        return $this->events->report('checkout.completed', EventSeverity::Low, [
            'region' => 'east',
            'items' => $items,
            'cached' => $cached,
        ]);
    }
}
```

Each call returns a `CustomEventResult`. Keep your business operation independent of this result.

| Result | Meaning |
| --- | --- |
| `Accepted` | Local storage accepted the write or remote ingestion returned HTTP 202. |
| `Queued` | The encrypted queue accepted the job. A worker still needs to deliver it. |
| `Invalid` | The SDK rejected the entire call before delivery. Check the name, severity and fields. |
| `Dropped` | Sampling or the per-minute limit excluded this call. |
| `Unavailable` | Reporting is disabled, suppressed, misconfigured or delivery could not be confirmed. Check `correlateops:test` and worker health. |

Sync delivery runs in the caller. For remote reporting, use the [encrypted queue](#optional-encrypted-database-queue) for background delivery. Each call creates a new occurrence, so repeating an uncertain call can produce duplicates.

The SDK sends `custom.operational_event` with `attributes.sdk_kind=custom`. The payload contains `name` and the supplied fields. Use stable event names and explicitly selected, non-sensitive values. Never forward request data, credentials, personal details or free-form messages. The SDK cannot identify every secret in an allowed value.

- Names start with a lowercase ASCII letter and contain up to 80 lowercase letters or digits separated by optional single dots, hyphens or underscores.
- Severity defaults to `EventSeverity::Informational`. The matching strings are `critical`, `high`, `medium`, `low`, `informational` and `unknown`.
- Configure up to 64 lowercase ASCII snake_case keys of up to 48 characters each, starting with a letter. No fields are allowed by default. Keep `name`, envelope fields, service, release, ownership, timestamps, credentials, `sdk_*` and `*_id` out of the list. An invalid list disables custom reporting. Run `php artisan correlateops:test` to check configuration.
- Supply at most 16 allowed fields per event. Use booleans, integers, finite floats or UTF-8 strings of at most 256 bytes without control characters. Nested data and nulls invalidate the call.

## Explicit batches

Use `reportBatch` on the same injected client to submit an ordered list of 1–100 custom events. Each item takes the same name, optional severity and optional allowlisted fields as `report`.

```php
$result = $events->reportBatch([
    ['name' => 'checkout.started', 'fields' => ['region' => 'east']],
    ['name' => 'checkout.completed', 'severity' => 'low', 'fields' => ['items' => 3]],
]);
```

A malformed item invalidates the whole call. Payload and attributes together must fit within 64 KiB per event. The SDK caps the complete encoded request at 512 KiB. Reduce the number or size of items if it exceeds the limit. The SDK never splits a batch or buffers unrelated calls.

For remote reporting, keep the configured endpoint ending in `/events`. The client appends `/batch` for batches, assigns each item a separate external ID and creates one idempotency key for the ordered request. Sync mode makes one request. Queue mode writes one encrypted job. Deploy compatible workers before sending batches and drain them before downgrading. A worker retries the original bytes with the original key, destination binding and ten-minute deadline. HTTP 202 covers the whole batch. A new call generates fresh IDs.

## Sampling and per-minute limits

Collectors keep 100% of eligible events by default with no per-minute cap. Set either option independently for each collector. Use a whole percentage from 0 to 100 and an optional limit of 1 to 1,000,000 events per minute. For example, to keep roughly a quarter of eligible log writes and cap custom events at 120 per minute, configure the host as follows.

```dotenv
CORRELATEOPS_LOG_SAMPLE_PERCENT=25
CORRELATEOPS_CUSTOM_PER_MINUTE=120
CORRELATEOPS_LIMIT_CONNECTION=telemetry_limits
```

Use the prefixes `CORRELATEOPS_LOG`, `CORRELATEOPS_SLOW_REQUEST`, `CORRELATEOPS_SLOW_QUERY`, `CORRELATEOPS_HTTP_FAILURE`, `CORRELATEOPS_SLOW_HTTP`, `CORRELATEOPS_SLOW_JOB` and `CORRELATEOPS_CUSTOM` with `_SAMPLE_PERCENT` or `_PER_MINUTE`. For local storage, `CORRELATEOPS_EXCEPTION` and `CORRELATEOPS_FAILED_JOB` also accept these suffixes. Remote exceptions, remote failed jobs and diagnostics remain independent of sampling and limits. Log sampling applies to all eligible levels including error.

Sampling alone needs no Redis connection. For per-minute limits, configure a dedicated Laravel Redis connection under `redis` in the host's `config/database.php`. For example, with PhpRedis and a host-managed Redis URL, add this entry.

```php
'telemetry_limits' => [
    'url' => env('TELEMETRY_REDIS_URL'),
    'timeout' => 0.1,
    'read_timeout' => 0.1,
    'max_retries' => 0,
],
```

Use a dedicated Redis database or key prefix per application environment. All producers sharing it share one budget per collector. Allow Redis Lua execution with GET, INCRBY and EXPIRE. Each admitted event consumes one slot. The first reservation starts a 60-second window. A batch receives one sampling decision and reserves its full count atomically. If fewer slots remain, the SDK drops the whole batch without consuming them. A batch larger than the cap will always be dropped.

Admission runs in the producer before encoding and delivery. Keep Redis timeouts short even with queued delivery. Encoding and delivery failures consume reserved slots. Retries reuse the original admission. If Redis is unavailable, the limited collector skips delivery. Other collectors continue independently.

Rebuild cached configuration and restart long-lived processes after changes. Run `php artisan correlateops:test` to validate settings and check local storage or send a remote diagnostic. Check Redis separately using a controlled limited event. To roll back, remove the per-minute and sample settings, refresh cached configuration and restart workers.

## Automatic Laravel logs

Open **Settings → Application logs**, enable **Logs** and choose a minimum level. The default is Warning. Save and restart long-running workers.

For the remote driver only, use these environment settings.

```dotenv
CORRELATEOPS_CAPTURE_LOGS=true
CORRELATEOPS_LOG_LEVEL=warning
CORRELATEOPS_CAPTURE_EXCEPTIONS=true
CORRELATEOPS_CAPTURE_FAILED_JOBS=true
```

Rebuild cached configuration and restart long-lived workers. The threshold is inclusive. Choose `info` to include informational messages or `debug` for all eight levels. Laravel must dispatch `MessageLogged` for the write. Host channel filters still apply. An invalid threshold disables log capture and `php artisan correlateops:test` reports the setting to correct.

| Laravel level | Platform severity | Event type |
| --- | --- | --- |
| emergency, alert, critical | critical | application.error |
| error | high | application.error |
| warning | medium | custom.operational_event |
| notice | low | custom.operational_event |
| info, debug | informational | custom.operational_event |

Each matching write creates a separate event marked `attributes.sdk_kind=log`. The payload contains the level and, when available, a file under `app/` and line number. Message text, context values and arguments stay local. Error fingerprints group by level and available source location. Writes with no recognized location can group by level alone. Error-level logs and above can contribute to platform error signals.

The SDK skips log records with a top-level Throwable in context, including Laravel's normal exception log. Use `report($exception)` to submit the exception. Exclusions and the two exception switches still apply. Turning off one hook leaves the other active if Laravel emits both events.

Logs follow the same sync or encrypted queue setting as exceptions. Remote sync mode can add up to one HTTP timeout per captured write. Configure a dedicated worker before enabling high-volume levels. To stop collecting logs locally, turn off **Logs** in **Settings**. For remote delivery, set `CORRELATEOPS_CAPTURE_LOGS=false`, rebuild the configuration cache and restart workers.

## Slow incoming HTTP requests

In **Settings → Performance**, enable **Slow requests**. The default minimum is 1,000 ms. Save and restart long-running workers.

For the remote driver only, use these environment settings.

```dotenv
CORRELATEOPS_CAPTURE_SLOW_REQUESTS=true
CORRELATEOPS_SLOW_REQUEST_MS=1000
```

The threshold defaults to 1000 milliseconds and must be a positive whole number. An invalid threshold disables this collector and `php artisan correlateops:test` explains how to correct it. Rebuild cached configuration and restart long-lived processes after changes.

In local mode, open [Slow HTTP requests](../INSTALL.md#investigate-slow-http-requests) to compare route templates by method and investigate individual responses.

Timing starts when Laravel's HTTP kernel begins handling the request and ends at `RequestHandled`, when the response is ready. It excludes streaming, network transfer and termination callbacks. Requests without a kernel start time are skipped. A slow error response can generate both a duration event and a separate exception report.

Each `custom.operational_event` carries `attributes.sdk_kind=slow_request`, a safe route template when available, and `duration_ms`, `method` and `status_code` in the payload. Both slow request and outgoing HTTP failure reports preserve `QUERY`. Unknown HTTP methods become `OTHER`. Request paths, parameter values, query strings, headers and bodies stay local. Keep static route names free of sensitive data.

Local delivery follows **Settings → Event storage**. Remote delivery follows `CORRELATEOPS_DELIVERY`. Sync delivery happens before Laravel returns the response and can add latency. Use the encrypted queue to move ingestion HTTP calls to a worker.

## Slow database queries

In **Settings → Performance**, enable **Slow queries**. The default minimum is 500 ms. Save and restart long-running workers.

For the remote driver only, use these environment settings.

```dotenv
CORRELATEOPS_CAPTURE_SLOW_QUERIES=true
CORRELATEOPS_SLOW_QUERY_MS=500
```

The threshold defaults to 500 ms. Use a positive whole number. An invalid threshold disables query reporting and `php artisan correlateops:test` explains how to correct it. Rebuild cached configuration and restart long-lived processes after changes.

Each qualifying Laravel `QueryExecuted` event creates one `custom.operational_event` with `attributes.sdk_kind=slow_query`. The default payload contains only `duration_ms` and `driver`. Supported labels are `mysql`, `mariadb`, `pgsql`, `sqlite` and `sqlsrv`. Other drivers appear as `other`. The collector excludes SQL, bindings, database names and connection names. Direct PDO calls outside Laravel's event system are invisible to this collector.

Local administrators can opt into **Record query sources** under **Slow queries**. After the duration, recursion, scope and volume checks, the producer inspects up to 32 frames without arguments. For the first eligible PHP file under `app/`, it adds a basename and line in `source` and a grouping key in `source_id`. If inspection is unavailable or there is no suitable frame, the event keeps its usual timing. Queued storage preserves the producer’s source. Remote reports never include this enrichment. See [field limits and privacy](data-inventory.md) and [rollback guidance](upgrade.md#query-source-compatibility).

In local mode, open [Slow queries](../INSTALL.md#investigate-slow-queries) to compare execution counts and duration statistics by driver or source. Sort by duration or time and expand a row to inspect the release, timestamp and Event ID. The dashboard reads previously captured events even when the collector is off.

The SDK skips simulated queries and its own delivery work. Remote reporting also skips the dedicated SDK queue database connection, including its read and write variants. Keep that connection dedicated to telemetry. Each slow execution can incur a separate HTTP call in sync mode. Use encrypted queue delivery when request latency matters.

## Failed outgoing HTTP requests

In **Settings → Failures**, enable **HTTP failures**. Save and restart long-running workers.

For the remote driver only, use these environment settings.

```dotenv
CORRELATEOPS_CAPTURE_HTTP_FAILURES=true
```

The collector listens to Laravel HTTP client events. Each 4xx or 5xx response and each connection failure, including timeouts, creates one `custom.operational_event` with `attributes.sdk_kind=http_failure`. A 503 followed by a 429 and a successful retry produces two reports. The SDK leaves host retries and exception handling unchanged. An unhandled exception can also generate a separate exception report.

The payload contains the method and either `status_code` or `failure=connection`. Unrecognized methods become `OTHER`. Destination, URL, headers, bodies and exception details stay out of these reports. The SDK skips the v1 single and batch ingestion paths at the configured scheme, host and port. Direct Guzzle or cURL calls outside Laravel's HTTP client do not emit these Laravel events.

Sync mode sends a report before control returns to the caller, including between retries. Use the encrypted queue to keep ingestion HTTP traffic off the application request path.

## Slow outgoing HTTP responses

In **Settings → Performance**, enable **Slow outgoing HTTP** separately from HTTP failures. Save and restart long-running workers.

For the remote driver only, use these environment settings.

```dotenv
CORRELATEOPS_CAPTURE_SLOW_HTTP=true
CORRELATEOPS_SLOW_HTTP_MS=1000
```

The threshold defaults to 1,000 ms and must be a positive whole number. Each eligible response emits a `slow_http` operational event containing only method, response status and transfer duration in whole milliseconds. Timing uses the transfer statistics supplied by the underlying Guzzle handler. It excludes retry delays and can describe only the last transfer after redirects. A missing duration or a failed connection without a response produces no timing. No extra HTTP middleware is installed.

With both collectors enabled, a slow 4xx or 5xx can generate two independent reports, each subject to its own volume controls and delivery costs. In local mode, open [Outgoing HTTP](../INSTALL.md#investigate-outgoing-http) to compare attempts.

## Slow queue jobs

Open [Jobs](../INSTALL.md#investigate-jobs) in the local dashboard to inspect terminal failures and slow attempts by job class.

In **Settings → Performance**, enable **Slow jobs**. Save and restart long-running workers.

For the remote driver only, use these environment settings.

```dotenv
CORRELATEOPS_CAPTURE_SLOW_JOBS=true
CORRELATEOPS_SLOW_JOB_MS=1000
```

The default threshold is 1000 milliseconds. Use a positive whole number. An invalid threshold disables job timing and `php artisan correlateops:test` explains how to correct it.

The SDK starts a monotonic timer when Laravel begins processing a job. Each attempt that reaches the threshold produces one timing event when Laravel signals completion, failure or release. Queue wait time is excluded. A retry starts its own timer. A worker killed before Laravel signals completion cannot report the duration.

Each `custom.operational_event` has `attributes.sdk_kind=slow_job` and `attributes.job_class` with the loaded class name or `unknown`. The payload contains `duration_ms` and an `outcome` of `succeeded`, `failed` or `released`. The SDK skips delivery jobs and omits job IDs, display names, connection and queue names, arguments and serialized commands. A slow terminal failure can also produce a separate [failed job report](#failed-queue-jobs).

Remote sync delivery adds an HTTP call to the process running the job. Use encrypted queue delivery to send reports in the background. Monitor volume with `php artisan correlateops:stats`. To stop timing jobs locally, turn off **Slow jobs** in **Settings**. For remote delivery, set `CORRELATEOPS_CAPTURE_SLOW_JOBS=false`, refresh cached configuration and restart workers.

## Excluding exceptions

To skip selected HTTP and failed-job reports, set a comma-separated list of fully qualified PHP class or interface names. For example, in the host application's environment file use single quotes to preserve namespace separators.

```dotenv
CORRELATEOPS_EXCLUDED_EXCEPTIONS='App\Exceptions\ExpectedCancellation,DomainException'
```

You can also set `excluded_exceptions` to an array of class names in the host's `config/correlateops.php`. An empty list adds no exclusions. Each entry matches the reported exception itself, including subclasses and interface implementations. Unknown names match nothing. The SDK does not inspect previous exceptions or match messages.

Rebuild cached configuration with `php artisan config:cache` and restart long-running workers. Exclusions affect only automatic SDK delivery. Laravel logging, job failure callbacks and `php artisan correlateops:test` remain available.

## Optional encrypted database queue

This section covers remote delivery. For [local queued storage](../INSTALL.md#queue-local-event-storage), leave `CORRELATEOPS_DELIVERY` at its default and choose **Queued** in Settings.

To move automatic and custom event delivery off the request path, provision a separate Laravel database connection named `telemetry` with a jobs table and short connection and lock timeouts. Reserve it for the SDK so writes stay outside application transactions. Add this entry under `connections` in the host's `config/queue.php` and keep your default queue unchanged.

```php
'ops' => [
    'driver' => 'database',
    'connection' => 'telemetry',
    'table' => 'jobs',
    'queue' => 'correlateops',
    'retry_after' => 60,
    'after_commit' => false,
],
```

Set these values on both the application and its dedicated worker.

```dotenv
CORRELATEOPS_DELIVERY=queue
CORRELATEOPS_QUEUE_CONNECTION=ops
CORRELATEOPS_QUEUE=correlateops
```

Rebuild cached configuration, restart long-lived processes and supervise a dedicated worker.

```sh
php artisan queue:work ops --queue=correlateops --tries=4 --timeout=5
```

Keep the same Laravel encryption keys available to producers and workers until the queue drains. Review custom context and payload hooks for sensitive data outside the encrypted command. Restrict failed-job access and retention. Never share the reserved queue with host jobs or automatically replay failed deliveries.

`correlateops:test` checks settings and sends directly to the configured endpoint. Verify the table and worker separately with a controlled exception in staging. Monitor queue age and worker health. An unavailable queue can lose reports without an HTTP fallback. Each queued report expires ten minutes after capture, including time spent waiting for a worker. Workers discard reports when disabled, switched to sync or pointed to another endpoint or public credential ID. To drain outstanding work, switch producers to `sync` first and leave workers on the original queue configuration until empty.

### Queued retries

The worker makes one request per reservation, with up to four attempts in total. Temporary connection failures, interrupted responses and HTTP 408, 429, 500, 502, 503 or 504 can trigger another attempt. The worker releases the job for 5, 30 or 120 seconds plus up to 20% random jitter. On 429 or 503, a longer `Retry-After` in seconds or GMT HTTP date takes precedence. A retry that would reach the deadline is dropped.

Each attempt reuses the captured body and idempotency key. HTTP 202 completes delivery. Certificate failures, redirects, authorization failures, conflicts and other permanent errors end delivery. Synchronous reporting and `correlateops:test` make one request each.

## Optional delivery monitoring

In local mode, `stored` counts successful inserts and `storage_unavailable` counts failed writes, including attempts skipped during transactions. A batch counts as one delivery.

To count outcomes, set `CORRELATEOPS_METRICS_STORE` to a dedicated, non-default Laravel cache store. Use a separate Redis store with short timeouts for shared counters. A file store with its own writable path works for a single-host pilot. File increments can lose updates under concurrency. Leave the setting unset to avoid cache access.

```dotenv
CORRELATEOPS_METRICS_STORE=ops_metrics
CORRELATEOPS_DIAGNOSTICS=true
```

Refresh the configuration cache and restart workers. Run `php artisan correlateops:stats` with the same store as your producers and workers. Totals combine every producer that shares the Redis database and key prefix or the same file cache directory. They group deliveries by outcome across services, environments and monitoring connections. Counts are best effort and reset on cache eviction. They cover automatic collectors and custom event delivery. Input rejected before admission and the plain connectivity check are excluded. The optional local test event follows normal custom event controls.

- `queued`, `retry_scheduled` and `accepted` count successful queue writes, delayed releases and HTTP 202 acknowledgments. A batch counts once per delivery step. One occurrence can contribute to several counters.
- `sampled_out`, `rate_limited`, `limit_unavailable` and `invalid_event` count individual events skipped by sampling, budget exhaustion, a Redis failure or an encoded size violation. Intentional drops do not produce diagnostic warnings.
- `expired` includes delays that would reach the deadline. `exhausted` means the attempt limit was reached.
- Check configuration and deployments for `invalid_configuration` and `destination_changed`. Check credentials and ingestion validation for `rejected`.
- Check queue availability for `enqueue_unavailable`, encryption keys and failed jobs for `worker_failure`, and connectivity or TLS for `transport_failure`.

Diagnostics default to off. When enabled with a metrics store, terminal failures write only a fixed outcome name to the PHP error log, at most once per outcome per minute while the rate-limit key is present. The SDK avoids the Laravel exception channel. Monitor worker heartbeat, queue depth and oldest pending age independently. Investigate pending reports before they reach ten minutes.

### Local loss alerts

[Capture and storage rules](../INSTALL.md#configure-monitor-rules) use separate private counters for each service, environment and monitoring connection name. Keep the name consistent across web processes, workers and detection. Leaving it unset uses Laravel’s default connection. Naming that same connection explicitly preserves the counter. Two aliases for the same database have separate counters. Hosts with identical names and scopes should use separate cache namespaces if they monitor different installations.

Storage tracks `storage_unavailable`. Capture tracks other terminal losses such as `invalid_configuration` and `invalid_event`. Sampling, intentional rate limits and scheduled retries do not count as losses. Without a metrics store, the rules still check disabled capture, unavailable settings and overdue retention.

When a queued write exhausts all four attempts, only the storage rule sees a loss. The same failure adds one `storage_unavailable` and one `worker_failure` to the aggregate totals. Worker health still shows the failed job. Other worker failures, such as a changed destination, count toward capture.

Enabling a rule records its current count. An empty counter starts at zero. If the cache is unavailable at activation, the first usable reading establishes the baseline. Each observed increase starts a new monitoring window. With automatic recovery enabled, the next healthy check after a quiet window can resolve the alert.

A cache outage or invalid reading preserves the previous count. A missing key resets the baseline to zero. Neither proves recovery from a known loss. **Check incomplete** can persist until a new loss is observed and the window passes. Verify the cache and event delivery independently before resolving an alert manually. A lower positive count starts a fresh quiet window for an open loss alert. After you resolve an alert, the counter must increase to trigger another loss alert. A reset that returns to the same count between checks is undetectable.

When upgrading, update web processes, workers and detection together. Restart long-lived processes and run detection before resuming traffic. Older workers still contribute to aggregate totals, but their shared private counts cannot be assigned to a connection. New detectors ignore those keys. The first check against an empty key resets the baseline. Losses during a mixed deployment can go undetected. No cache flush or migration is required.

## Failed queue jobs

With the SDK enabled, Laravel’s `JobFailed` event sends an `application.error` with `attributes.job_class` and a `job-v1:` fingerprint. Restart long-running workers after installation or configuration changes. The class comes from the loaded job class, with `unknown` for names the SDK cannot safely identify. Reports omit route context, display names, connection and queue names, job identifiers, arguments and serialized job data.

The failure listener skips exceptions implementing `ShouldntReport`. It operates independently of exception-handler callbacks. Both hooks share one duplicate check per exception object. The first hook determines the context. A retry can still generate an ordinary exception report when Laravel reports a separate exception before terminal failure. The SDK never releases, deletes or retries your application jobs.
