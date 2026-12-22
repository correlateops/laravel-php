# CorrelateOps data inventory

Review this list before enabling collectors or sharing access. The [installation guide](../INSTALL.md) explains the local defaults. [Remote delivery](reporting.md) is optional. Application identifiers, class names, file names, route definitions and custom values can reveal internal information. Choose stable, non-personal labels.

## Captured events

The package assigns a random 32-character hexadecimal `external_event_id` (local `event_id`), schema version `1`, UTC `occurred_at`, event type, service and optional release. Attributes and payload together are limited to 64 KiB of encoded JSON. Local storage adds an internal integer key, environment and kind, and indexes or projects selected attributes such as fingerprint. Severity is present only where supplied. Local delivery retains the same event ID on retries.

**Local execution metadata** — A nullable `execution_id` joins captured observations within one HTTP request (`r_`) or Laravel job attempt (`j_`). Each suffix is 128 random bits encoded as 32 lowercase hexadecimal characters. These links can reveal which operations happened together. They use no request or session identifiers, incoming headers or job contents. They appear in the encrypted local storage command and the Events table only. The dashboard resolves the timeline by public Event ID and checks the service and environment. Remote events, notification bodies and host application jobs receive no execution ID. Each event expires under its own retention rules.

| Kind | Payload fields | Additional attributes and grouping |
| --- | --- | --- |
| Exception | `exception_class`, optional application-relative `origin` and up to ten safe `Class::method` entries in `frames` from the first 40 frames | Optional route template and `error_fingerprint` with prefix `v1`. The digest uses the class, origin, first eligible frame and template. |
| Failed job | Same exception fields | `job_class` replaces the route. Fingerprint prefix `job-v1`. |
| Slow query | `duration_ms`, `driver` from mysql, mariadb, pgsql, sqlite, sqlsrv or other. Optional local `source` and `source_id` | `sdk_kind=slow_query`. Source groups identify application locations. No grouping by SQL text. |
| Slow request | `duration_ms`, actual HTTP `method`, `status_code` | `sdk_kind=slow_request` and optional route template. |
| Outgoing failure | `method` and either `failure=connection` or a 4xx or 5xx `status_code` | `sdk_kind=http_failure`. |
| Slow outgoing response | `method`, `status_code`, `duration_ms` | `sdk_kind=slow_http`. A slow error response can generate both events. |
| Slow job | `duration_ms`, `outcome` of succeeded, failed or released | `sdk_kind=slow_job`, `job_class`. Duration excludes queue wait. |
| Log | `level` and optional application-relative `origin` and `line` | `sdk_kind=log`, severity and a `log-v1` fingerprint of the payload at error level or higher. |
| Custom event | `name` and up to 16 explicitly allowed scalar fields | `sdk_kind=custom` and severity. No extra fields allowed by default. |

Exceptions, failed jobs and error-level or higher logs use `application.error`. Other rows use `custom.operational_event`. HTTP methods include `QUERY`. Unknown methods become `OTHER`. Detector-generated local `monitor_health` evidence stores an issue code with scope, time, severity, type, version and ID.

**Failure details** are off by default. [Enabling them locally](../INSTALL.md#investigate-a-failure) adds optional fields to newly captured occurrences. File and command names may disclose internal structure. These fields follow the event through local queue storage and retention. They do not affect fingerprints or remote payloads.

- Exceptions and failed jobs can include `line` for the application origin, `application_call` for the first eligible application location when the origin is unavailable and `frame_sources` keyed by the saved frame index. Locations use application-relative `app/…php:line` paths. The collector examines up to 40 frames and stops after ten saved calls.
- Console exceptions can include `artisan_command` of up to 100 ASCII characters. A name starts with a letter and can include digits, underscores, hyphens and colon-separated segments. `scheduled=true` marks a recognized Artisan task from a scheduler failure. The collector omits arguments, options, task descriptions and output.

**Query sources** are off by default. When enabled in the local dashboard, a query can include a PHP basename and positive line number up to 2,147,483,647. Eligible files have a path under `app/` with up to 200 ASCII letters, digits, underscores or directory separators before `.php`. The collector strips directories from the label. The grouping key is a SHA-256 digest of the normalized application-relative filename and line. It appears in filter URLs and can be guessed from known code. Treat filenames and grouping keys as internal information. Both follow normal event storage, queue and retention policies. Disabling capture leaves previously stored data in place.

Built-in collectors omit exception messages and arguments, absolute paths, job payloads, SQL and bindings, log messages and context, headers, cookies, request and response bodies, actual route parameters, query strings and outgoing addresses. Review hard-coded route segments and source names. A template with a literal identifier still exposes that identifier.

Custom event names use at most 80 lowercase ASCII letters, digits and separators. The host can allow up to 64 keys, each at most 48 characters. Values must be booleans, integers, finite floats or strings of up to 256 bytes. Nested values, nulls, control characters and recognizable credentials are rejected. An allowed key does not make its value safe. Never pass arbitrary application input to this API.

## Other storage and delivery

- `correlateops_settings` stores a scope hash, revision, update time and local capture, queue and retention preferences. Credentials, keys and delivery destinations stay in host configuration. A previous private settings file is left intact on import. Protect any copies with the backups. Laravel stores admin email addresses and password hashes in the package admin table. A dashboard session identifies the account and includes a keyed check for password changes. Secure the application key, cache and session store.
- Rules contain names, descriptions, conditions, timing and selected channel names. Signal, alert and incident history includes references, snapshots, decisions, ownership, review fields and operator text. Admins can read one another’s work. [Incident follow-ups](../INSTALL.md#find-incident-follow-ups) shows the recorded summary, recipient, reference and closure time within the same scope. The reference stays plain text. The list adds no separate record or external delivery. [Recent changes](../INSTALL.md#enable-the-dashboard) is a short cache of actions, UTC times, actor IDs or CLI, outcomes and references. Validation errors and previews are excluded. Entries expire from view after seven days and are filtered again on the next write. Physical deletion of expired keys depends on the cache.
- Queue jobs carry prepared event data in encrypted commands. Laravel can retain job metadata, failed payloads and exception traces separately. Package jobs clear Laravel log context during dispatch. Review custom job hooks, failed job retention, backups and access to encryption keys. Host logs and traces follow host policies.
- The notification outbox records the Alert reference, opening severity and count, delivery state, attempts, timing and outcome. A verified destination is stored as a fingerprint. When [settings are invalid at opening](../INSTALL.md#repair-a-missed-webhook), the failed row has an empty destination and zero attempts.
- Remote reporting transmits the prepared event to the configured endpoint. A signed alert webhook carries the opening type, alert UUID, service, environment, severity, occurrence count and UTC opening time. Chat includes the category, scope, severity, count and alert UUID. Email adds a host-local opening time and an optional dashboard link anchored to the configured application URL. Neither email body includes raw evidence, rule descriptions or incident narratives. Providers handle addressing and may retain messages.
- [Retention progress](../INSTALL.md#catching-up-safely) stores a hash of the scope, the period in days and two internal event ID bounds. The row can persist until that scope finishes its sweep. A storage rule records its own bounds and period in the monitor evaluation. Neither record includes event bodies or notification destinations.
- Pruning events leaves protected evidence and response history. Review access and retention separately for the database, private files, caches, sessions, workers, mail, remote destinations and backup copies.

## If sensitive information was entered

Stop further disclosure and revoke or rotate the affected secret at its source. Restrict access to affected stores and copies. Identify the affected event IDs, scope and period without pasting the value into tickets. Check old rule and incident records, queued and failed work, logs, backups and any recipients. Follow the host’s incident and retention procedures for controlled removal and recovery. Masking a dashboard field leaves the underlying record intact. Screening detects some pasted headers, assignments, private keys and credential-bearing URLs. It cannot recognize every secret or personal identifier.
