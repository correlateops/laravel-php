# Install CorrelateOps in Laravel

## Store events locally

Use this setup for one Laravel application with a trusted, application-wide database. Local capture needs no CorrelateOps account, endpoint, token, queue worker or separate server. The [dashboard](#enable-the-dashboard) has application-wide access only. Restrict access to the database and backups accordingly.

Use a writable Laravel connection with the matching PDO driver. The package tests cover fresh installations on each database below with Laravel 12 on PHP 8.2 and Laravel 13 on PHP 8.3.

| Tested database | Laravel connection driver | PHP extension |
| --- | --- | --- |
| SQLite 3.45 | `sqlite` | `pdo_sqlite` |
| PostgreSQL 16 | `pgsql` | `pdo_pgsql` |
| MySQL 8.0 | `mysql` | `pdo_mysql` |
| MariaDB 10.11 | `mariadb` | `pdo_mysql` |
| SQL Server 2022 | `sqlsrv` | `pdo_sqlsrv` and Microsoft ODBC Driver 18 |

CorrelateOps uses the application's default connection unless you choose another. Keep foreign key enforcement enabled on the monitoring connection. Use InnoDB on MySQL and MariaDB. Enable PHP cURL for remote delivery and HTTP notification channels, including in the CLI runtime.

To install from Packagist, run Composer from your Laravel application’s root directory.

```sh
composer require correlateops/laravel-php
```

### Guided installation

Start with a working Laravel installation, an application key, sessions, cache and a writable database. For interactive setup, clear cached configuration with `php artisan config:clear`. For deployment with a configuration cache, see [unattended setup](#unattended-setup). Local storage uses your default database connection. To use a separate configured connection, set `CORRELATEOPS_CONNECTION` first.

```sh
php artisan correlateops:install
```

1. Check the connection and confirm. The installer checks the published files, migration history and [installed schema](#local-database-schema), publishes missing files and runs only package migrations. It leaves host migrations and schema dumps alone.
2. Enter the first dashboard administrator’s email and confirm the hidden password. Use at least 12 characters and at most 72 bytes. Administrators are independent of application users. The installer skips this prompt for a disabled dashboard, invalid path, conflicting guard or missing routes. Resolve any warnings and rerun setup when web access is needed.
3. Optionally enable `CORRELATEOPS_SCHEDULE_SIGNALS=true` for [detection and delivery](#schedule-detection). This requires a running Laravel scheduler and can send real messages. [Schedule pruning](#retention-and-failure-behavior) separately.

Local capture and the dashboard are on by default. The installer only edits the active Laravel environment file if you choose scheduling, and only to append a missing `CORRELATEOPS_SCHEDULE_SIGNALS=true`. It preserves existing settings, including explicit `false` values. If the file is missing, linked, read-only or managed externally, configure scheduling manually. Review any existing host config overrides. Rebuild configuration and route caches if used, and restart long-lived workers.

Sign in at `/correlateops` or the displayed custom path. Run `php artisan correlateops:test` to check local storage and see the active source (package defaults or dashboard settings), collector count, retention and hourly pruning choice. This local check does not create events or start pruning. For a first event in development, run the following command.

```sh
php artisan correlateops:test --event
```

Open the printed dashboard path to inspect the exact Event ID. If the event was queued, wait for the [event worker](#queue-local-event-storage) to store it first. Enqueueing alone does not confirm storage. The event name is `correlateops.test`. Normal sampling, rate limits and alert rules apply. The option only works locally. The installer never generates a test event.

**Overview** shows a setup checklist when this service and environment have at most one retained event. It lists the active collectors, dashboard path and first retained event. Dismiss it in this browser or reopen it from **Capture health → Show setup checklist**. The first retained event may change after pruning. Keep the printed Event ID for a specific test.

### Verify your first alert

Use a disposable development app with local storage, an empty rule list and no notification destinations. The test stores real data. Other rules can match it. The [scheduler](#schedule-detection) also runs the notification sender. Leave scheduling off for a manual rehearsal.

1. Sign in at the path printed by the installer. Expand **Overview → Verify your first alert**, or choose **Capture health → Show setup checklist**. Opening the guide and the example form is read-only.
2. If using queued storage, drain earlier tests first. The rule can match an older event that reaches storage after activation. Choose **Open example rule**. Check **Custom events**, event name `correlateops.test`, one occurrence and a five-minute window. Leave all channels unchecked for dashboard-only delivery. Choose **Create rule** and then **Enable** on **First alert**.
3. Run `php artisan correlateops:test --event` and keep the new Event ID. An event stored before activation may appear in Preview. It cannot verify live detection.
4. Wait for storage, then run `php artisan correlateops:signals` once or wait for the scheduled check. Open or refresh the event link printed by the test command. Under **Related evidence**, open the linked alert. Confirm the rule name and compare the entire Event ID under **Alert evidence** with the receipt.
5. Choose a resolution reason and select **Resolve**. In **Alert rules**, disable the example or choose **Edit rule → Delete rule** and confirm. Existing alerts and evidence remain subject to [retention](#retention-and-failure-behavior).

| Last result | What to check next |
| --- | --- |
| The example is unavailable | Run `php artisan correlateops:install --plan`. Review the [monitor tables](#configure-monitor-rules) and complete installation. For missing routes, refresh the route cache and run `php artisan correlateops:doctor`. |
| The command reports a dropped event | Check custom event sampling and rate limits. A dropped test has no receipt. Run a fresh test once the limit allows it. |
| Queued with an Event ID | Inspect **Capture health → Event queue**. Run the [dedicated worker](#queue-local-event-storage) if stopped. Refresh the same event link after storage. |
| Stored with no linked alert | Check the service, environment and enabled rule. [Inspect evaluation](#investigate-a-missing-alert) and run detection after storage. If you enabled the rule later, generate a fresh event. |
| Alert found with another Event ID | Open the exact printed event link and follow its evidence. A different event or a preview match does not verify this receipt. |

### Check setup

```sh
php artisan correlateops:doctor
php artisan correlateops:doctor --no-ansi
php artisan correlateops:doctor --json
```

The terminal report starts with **PASS**, **FAIL** or **SKIP**. PASS means all required checks passed. FAIL means a required check is unavailable. SKIP means there are no required checks in this mode. Review the service and environment, then scan the required and optional tables. **Next steps** lists fixes for unavailable checks before other guidance.

Status labels use color where supported. Use `--no-ansi` for plain text or `--ansi` to force color. Below 72 columns, details appear beneath each check. Use `--json` for scripts. Add `--queue` to [check for leftover local work](#drain-the-local-queue) after switching back to synchronous capture. A normal synchronous check never opens a queue connection.

Doctor checks effective configuration and storage without writing an event, sending a notification or probing a remote endpoint. It never creates a session, writes settings or runs a migration. The JSON report includes `ok`, scope, dashboard path, connection alias, database driver and a `checks` object. Each check has a label, required flag, status, message and suggested action. It omits credentials, destinations, endpoint URLs and event content. Use non-sensitive service and environment names.

| Status | Meaning |
| --- | --- |
| `ready` | The reported condition was verified, such as a readable table or recent worker heartbeat. |
| `configured` | Configuration is present. A successful scheduled run or remote delivery has not been verified. |
| `unknown` | Verification would require a write, such as inserting an event. |
| `disabled` | This feature is off or unused in this mode. |
| `unavailable` | A prerequisite is missing or a check failed. Follow the action shown. |

The command exits with **1** when a required check is unavailable and **0** otherwise. Optional checks are advisory. The command performs no test writes. Review schedules and verify that the dashboard can insert and update rows in `correlateops_settings`. In queued mode start a worker and allow time for a heartbeat before checking readiness. For a database-backed session or cache, install the host tables separately. A remote host gets configuration checks only. The remote `correlateops:test` command can send a real request.

**Capture health → Setup checks** shows the checks in the web process. Use the command on your deployment host to verify console schedule registration. The [storage preview](#upgrade-local-storage) includes setup guidance and keeps its storage-specific exit status. Missing tables before installation are expected.

#### Repair dashboard routes

When the dashboard is enabled, **Dashboard routes** checks each page and action registered by the package. It compares the route name, URI, prefix, domain, methods, controller, parameter constraints and declared `web` and dashboard middleware. A failure identifies the first missing or conflicting package route. The JSON result is `checks.routes`. A missing optional table is a separate storage issue.

1. Check the configured dashboard path and look for a host route with the same name or path. Run `php artisan route:list --name=correlateops.dashboard` locally on the affected deployment. Also check the path with `php artisan route:list --path=correlateops`, replacing `correlateops` with your configured prefix. A host route can take over the same URL under another name. Keep host route output private.
2. Resolve conflicts. If the deployment caches configuration and you changed it, rebuild that cache first. Run `php artisan route:cache` for cached deployments or `php artisan route:clear` to remove a leftover cache on an uncached deployment.
3. Restart affected long-running processes. Run `php artisan correlateops:doctor` again and compare **Capture health → Setup checks**. Each process checks the routes it loaded. If only the web process still sees old routes, verify that it serves the same release and reload its PHP workers to pick up changed files.

An administrator who opens a bookmarked Settings form with a missing or mismatched save route gets a recovery page. When the package receives a submission, it checks both the save and return routes before writing. A stale form that fails this check leaves the saved values unchanged. Once registration is repaired, reopen Settings and review the current values before submitting again.

Doctor reads registration metadata. It cannot confirm that a host middleware group starts sessions or enforces CSRF. Before serving traffic, verify that guest requests redirect to the dashboard login and that an authenticated administrator can open the affected page.

### Unattended setup

Run `php artisan correlateops:install --force --no-interaction` for storage only. This accepts the effective cached configuration, skips account creation and leaves the environment file alone. Confirm the selected connection and path before applying. Missing web prerequisites are reported separately. A disabled dashboard needs no login. Otherwise configure the application key, persistent sessions and cache, refresh route caches as needed and create the first admin with `php artisan correlateops:admin`. Run `php artisan correlateops:doctor` before serving traffic.

Reruns preserve completed migrations and existing administrators. The installer uses a per-connection file lock under `storage/framework`. A second installer sharing this storage exits with a retry message. Run setup from one deployment process when hosts have independent storage. Keep normal migration and publishing commands out of that interval.

**If setup stops** — Review the named file, selected database and its migration history. Preserve edited copies and compare them with the package source. Use regular files and directories. A missing table with a recorded migration, duplicate records or a table without a matching record needs investigation. Back up the database and reconcile the interrupted migration before retrying. The installer never rewrites migration history to bypass a conflict. Its `--force` option only skips confirmation.

### Separate monitoring database

For the default Laravel connection, including when you explicitly select it, keep using `database/migrations`. If your application relies on a squashed schema dump, initialize the host database first. Laravel skips its initial dump after any migration is recorded. Guided setup stops if the shared database has an empty migration history and a matching Laravel schema dump is waiting.

A guided install applies pending package files in their own batch. An ordinary Laravel rollback on that connection can undo the latest batch, including CorrelateOps tables if they were installed last. Review the batch and preserve data before any rollback.

For a different connection, configure it in Laravel and set `CORRELATEOPS_CONNECTION=monitor` before clearing cached configuration. Replace `monitor` with that connection's name. Use the same guided installer. It publishes to `database/correlateops`, outside the host migration directory. Keep that directory dedicated to the package. Normal application deployments can continue to use `php artisan migrate` on the default database.

For **manual setup** of all features on a new separate database, use the following sequence. Laravel's publishing command bypasses the guided checks. Before publishing, verify that both directories are regular directories, there are no old copies under `database/migrations`, and the host does not register `database/correlateops` for automatic discovery. Before migrating, check that only package files are present and that there is no unintended schema dump for that connection. Laravel can still load a dump when using `--path`.

```sh
php artisan config:clear
php artisan vendor:publish --provider='CorrelateOps\LaravelPhp\CorrelateOpsServiceProvider'
php artisan migrate --database=monitor --path=database/correlateops
php artisan correlateops:admin
```

For a single feature, keep its publish tag and filename. Replace `database/migrations/` in the feature instructions with `database/correlateops/` and include `--database=monitor`. For example, after publishing the Events tag, run `php artisan migrate --database=monitor --path=database/correlateops/2026_12_15_000000_create_correlateops_events_table.php`.

Check `php artisan migrate:status --database=monitor --path=database/correlateops` before rollback. After backing up the data and stopping capture, workers and scheduled tasks, `php artisan migrate:rollback --database=monitor --path=database/correlateops` reverses matching files in the latest batch. **This drops those tables and their data.** A partial setup may span multiple batches. Check each batch and roll back dependent features first.

### Earlier published copies

If you installed on a separate connection with an earlier version, check the host's `database/migrations` **before the next ordinary migration**. Laravel can still discover old files there even after a package update. The guided installer stops if it finds an old copy. Manual publishing does not remove it.

1. Back up both databases and any published files. Compare the package migration names, tables and batches on both connections. Check the connection aliases used during the original installation. If the retired development file `2026_12_16_000001_use_integer_correlateops_event_keys.php` is present, review its history and archive it outside both migration directories.
2. If the files belong exclusively to the separate database and the default database never applied them, move the reviewed package files to `database/correlateops` with their original filenames. Preserve edits and compare any existing destination files before moving them. Leave host migrations in place.
3. If both databases contain package tables or migration records, determine which data each host uses before changing anything. Do not drop tables, delete migration records or overwrite files to silence a conflict.
4. Run `php artisan correlateops:install --plan` with the intended connection, review the [upgrade steps](#upgrade-local-storage) and confirm `php artisan correlateops:test` in local mode. Check that the host's pending migrations contain no copies for the separate connection.

### Local defaults

Local storage, synchronous writes and seven-day retention are the defaults. Capture starts with reportable exceptions and failed jobs. Laravel registers the dashboard routes at `/correlateops` when the package loads. Complete setup before serving traffic so storage and the independent administrator account are ready. The local service defaults to Laravel’s `app.name` (normally `APP_NAME`). Environment comes from `app.env` and release is optional. Use short, non-sensitive identifiers.

A valid service identifier such as `BillingAPI` keeps its exact spelling. For names with spaces or other unsupported characters, the package uses Laravel’s slug format. For example, `APP_NAME="North Shop"` becomes `north-shop`. Set `CORRELATEOPS_SERVICE` to override the default or distinguish apps whose names produce the same identifier. Use 1–128 characters, starting with a letter or digit and containing only ASCII letters, digits, dots, underscores, plus signs and hyphens.

**Keeping an existing service name** — Set `CORRELATEOPS_SERVICE=laravel` to retain the previous default scope. A different service name hides earlier events, rules and incidents and leaves pending notifications in the old scope. Existing records stay unchanged. Refresh cached configuration and restart long-lived processes after changing either setting.

### Install all local features on a new host

For manual installation on the **default database**, install the tables before starting workers or serving requests. Skip this section if you ran the guided installer. Use the [separate database instructions](#separate-monitoring-database) for another connection. The following migration command also runs pending host migrations. Review them first.

```sh
php artisan config:clear
php artisan vendor:publish --provider='CorrelateOps\LaravelPhp\CorrelateOpsServiceProvider'
php artisan migrate
php artisan correlateops:admin
```

Optionally set `CORRELATEOPS_SCHEDULE_SIGNALS=true` to schedule detection and notification delivery together. Rebuild cached configuration and routes, then run `php artisan correlateops:test`. Sign in at `/correlateops` with the separate dashboard admin. [Configure the scheduler](#schedule-detection) for both tasks and [schedule pruning](#retention-and-failure-behavior). Alert rules start disabled. [Webhook delivery](#send-alert-notifications) requires separate configuration.

For a partial installation, follow the feature-specific steps below. The package does not register migrations for automatic execution.

### Upgrade local storage

Read the [release notes](CHANGELOG.md) and [deployment and rollback guide](docs/upgrade.md) first. The [removal guide](docs/uninstall.md) covers pausing collection, draining jobs, closing dashboard access and retiring stored data.
Run the preview from the Laravel application using the package version you intend to deploy. Check the connection name, database and table prefix in the host configuration first. Review [earlier published copies](#earlier-published-copies) before running ordinary Laravel migrations. Compare the preview’s service, environment and connection alias with the last deployment, especially if you changed `APP_NAME`. See [keeping settings across releases](#keep-settings-across-releases).

```sh
php artisan correlateops:install --plan
```

The preview checks the current configuration, published files, migration records and installed tables. It lists missing files and pending migrations separately. It reads cached configuration if present. It never prompts, takes an installer lock, publishes files, creates a migration repository, writes events or configures notifications. `--plan` takes precedence over `--force` and `--upgrade`. A successful preview does not test write permissions or reserve the database.

- **Ready** means installed features meet the [integer-key baseline](#local-database-schema). Zero pending migrations can still mean there are missing copies to publish.
- **Missing performance index** is a warning. Review [index maintenance](#index-maintenance) separately. Applying migrations leaves existing indexes alone.
- **Incompatible or unknown** returns a failure. Check metadata visibility for tables, views, columns, indexes and constraints using the same account and schema as the deployment. Compare the named file, table or constraint with the installed version. Keep any earlier published version and its edits backed up outside migration discovery directories. Reconcile differences explicitly. An interrupted migration can leave tables without a history record. Do not mark the migration as run to bypass the check.
- **Foreign key enforcement disabled** blocks installation and upgrade because deletion and retention depend on these constraints. Check the monitoring connection settings, including `DB_FOREIGN_KEYS` for Laravel’s default SQLite configuration, and verify any existing relationships before enabling enforcement. The installer leaves connection settings unchanged.
- **Capture only** requires Events and Settings. A normal installation or upgrade completes all features, including [execution links](#request-and-job-correlation). To keep a partial installation, [install just the capture tables](#install-capture-only) and apply other feature migrations individually.

**Before applying changes**

1. Keep the previous application build, Composer lockfile, published migrations, configuration and any previous private settings directory (`storage/app/private/correlateops`). Keep that directory accessible to the installer for the [one-time import](#keep-settings-across-releases). Preserve the Laravel encryption key securely. Record the service, environment, database alias and prefix. Quiesce writes, workers and scheduled detection, pruning and delivery. Account for queued events and pending notifications.
2. Take a consistent backup of the selected database, including its migration history. Use the database engine's backup tool or SQLite's online backup facility. Include the host database when shared tables or related state could change. Restore to an isolated database, disable outbound delivery and verify sample event and incident links, row counts, disabled rules and pending work before proceeding.
3. Clear stale configuration if needed. Run the preview again against the intended database. Apply from a single deployment process.

```sh
php artisan config:clear
php artisan correlateops:install --plan
php artisan correlateops:install --upgrade
php artisan correlateops:install --plan
php artisan correlateops:test
```

The upgrade asks for confirmation, repeats the checks under the installer lock and runs only pending package migrations. It imports [earlier dashboard preferences](#keep-settings-across-releases) for this scope, skips administrator and scheduling setup and leaves the environment file unchanged. Use `--upgrade --force --no-interaction` for an approved unattended deployment. An empty database receives the full schema. Use the normal guided setup for first-time onboarding.

Confirm zero pending migrations, compare the recorded counts and public links, rebuild any configuration and route caches and restart long-lived processes. Reconcile pending work before re-enabling delivery.

**Recovery** — If a check fails before application, resolve its cause and preview again. DDL can commit before a later step fails. After a partial change, keep writers stopped and inspect the actual tables and migration history. Restore the verified backup to a separate database, restore the matching application build and settings, then validate the same links and pending work before switching back. Coordinate any shared host changes and replay only reconciled work to avoid losing newer data or resending notifications. A creation migration rollback drops retained history.

### Local database schema

The current development baseline uses auto-incrementing 64-bit primary keys on all 18 tables. SQLite uses `INTEGER PRIMARY KEY`. Checks cover numeric relationships, required columns and nullability, rule and notification defaults, public link types, uniqueness, foreign key targets and delete actions. The installer uses the configured table prefix. These checks run during setup and preview. They do not scan stored records or validate arbitrary host customizations.

| Installed feature | Required behavior |
| --- | --- |
| Events and dashboard access | Unique 32-character Event IDs for retries and links, unique dashboard administrator email |
| Monitoring settings | One row per scope, a unique 64-character scope key, a 32-character revision and a validated document of up to 4,096 bytes |
| Execution links | Nullable 34-character `correlateops_events.execution_id` and an index on execution ID, occurrence time and internal ID |
| Retention progress | One saved position per scope. The next run rechecks every hold before removal |
| Signals and evidence | Unique group keys, one evidence record per event, type and policy version, one original expiry per recorded monitor group, one detection lock per scope and at most one failure marker per event |
| Rules and alerts | Public UUIDs, distinct rule names within a scope, one active alert per rule and signal, repeatable resolution, unique occurrence counts |
| Notifications and monitors | One delivery per alert or alert and channel, zero initial attempts, one monitor per rule, numeric cursors |
| Incidents and reviews | Public UUIDs, one incident per alert, unique timeline versions, retained recovery Event IDs and one review per incident |

Service and environment are case-sensitive. `Shop` and `shop` identify different scopes. Fresh MySQL, MariaDB and SQL Server tables set these collations explicitly. SQL Server uses a filtered unique index on `(signal_id, rule_id) WHERE active IS NOT NULL`. Other engines use a unique index on `(signal_id, active, rule_id)` that allows multiple NULLs for resolved alerts.

**Legacy character keys** require a separate conversion. The installer cannot convert these databases. Keep the existing database with its previous application build while planning a tested data migration. For a new development installation, select an empty database and retain the original one for recovery. Republishing creation files does not convert an existing database.

### Index maintenance

Earlier integer-key installations may lack the following lookup indexes. The preview compares ordered leading columns and accepts equivalent full indexes under other names. Verify each warning against the engine's index definitions. A conflicting name with different columns requires a separate review. Schedule large builds for a maintenance window.

For a missing `correlateops_events_execution` index on a migrated table, use the index definition from the [execution migration](database/migrations/2026_12_17_000002_add_execution_id_to_correlateops_events_table.php) in a separate repair migration. Keep the existing column and its data. SQLite indexes only linked events.

For each missing index below, keep only the corresponding line in both the forward and reverse steps below. Put them in a dedicated migration on the monitoring connection. Import `Illuminate\Database\Schema\Blueprint` and `Illuminate\Support\Facades\Schema`. Use the [separate path and database](#separate-monitoring-database) when applicable.

```php
public function up(): void
{
    Schema::table('correlateops_events', static function (Blueprint $table): void {
        $table->index(['service', 'environment', 'occurred_at'], 'correlateops_events_scope_time');
        $table->index(['service', 'environment', 'kind', 'schema_version', 'id'], 'correlateops_events_monitor_cursor');
    });
    Schema::table('correlateops_alerts', static function (Blueprint $table): void {
        $table->index(['rule_id', 'active'], 'correlateops_alerts_rule');
    });
}

public function down(): void
{
    Schema::table('correlateops_alerts', static function (Blueprint $table): void {
        $table->dropIndex('correlateops_alerts_rule');
    });
    Schema::table('correlateops_events', static function (Blueprint $table): void {
        $table->dropIndex('correlateops_events_monitor_cursor');
        $table->dropIndex('correlateops_events_scope_time');
    });
}
```

Omit unused table blocks, especially on partial installations. Roll back only indexes created by your migration. Run `php artisan correlateops:install --plan` again to verify coverage.

### Install capture only

For a minimal local installation set `CORRELATEOPS_DASHBOARD_ENABLED=false`, refresh any cached configuration and routes, and use the following commands. The installer selects Laravel’s default connection unless you chose a [separate monitoring connection](#separate-monitoring-database).

```sh
php artisan correlateops:install --capture-only --plan
php artisan correlateops:install --capture-only
```

This installs only Events and Settings and [imports earlier preferences](#keep-settings-across-releases). It leaves any other installed features intact. An existing Events-only host needs the Settings table before resuming capture. For manual publishing the tags are `correlateops-migrations` and `correlateops-settings-migrations`. Run the installer above after manual migration if you have previous settings to import. Rolling back either table deletes its contents.

Refresh configuration and restart long-lived workers. If your application uses cached configuration, run `php artisan config:cache`. Verify storage with `php artisan correlateops:test`. In local mode this checks readability without sending or storing a test event.

In a disposable development host, run the following in Tinker to verify a real write on the default connection. Use `DB::connection('monitor')->table(...)` if using a separate connection.

```php
report(new RuntimeException('Synthetic local check'));
DB::table('correlateops_events')->latest('occurred_at')->first(['kind', 'fingerprint', 'release']);
```

Expect an exception row with a `v1:` fingerprint. Laravel's own logs may contain the message. CorrelateOps omits it from the stored event.

### Configure monitoring in the dashboard

Local monitoring on the default database needs no CorrelateOps environment variables. These optional overrides work independently.

- `CORRELATEOPS_ENABLED=false` pauses capture and leaves existing events available in the dashboard.
- `CORRELATEOPS_DASHBOARD_ENABLED=false` removes dashboard routes and leaves capture running.

Remove an override to restore its default. Refresh cached configuration and routes and restart long-lived workers after changes. Scheduled tasks have separate controls.

For scheduled email alerts also set `CORRELATEOPS_SCHEDULE_SIGNALS=true` and `CORRELATEOPS_ALERT_EMAIL`. Configure the Laravel mailer, select Email on an enabled rule and run Laravel’s scheduler. Keep a custom service or connection if you already use it to identify your events.

Local capture ignores older `CORRELATEOPS_CAPTURE_*`, `CORRELATEOPS_SLOW_*_MS`, `CORRELATEOPS_LOG_LEVEL` and `CORRELATEOPS_RETENTION_DAYS` entries. Remote collectors still use their environment settings. On a clean install, choose your local collectors in Settings. [Import existing dashboard settings](#keep-settings-across-releases) when upgrading from a file-based release.

Sign in as a dashboard administrator and open **Settings**. For example, switch on **Slow queries**, set the minimum duration to 250 ms and choose **Save changes**. Start a new request and open **Slow queries**. The report includes executions at or above 250 ms. **Capture health** shows the effective threshold. To receive alerts, create and enable a [matching rule](#manage-local-alerts) and run the [scheduler](#schedule-detection).

Use the same page for exceptions, failed jobs, outgoing HTTP failures, slow incoming requests, slow outgoing responses, slow jobs, logs, [event storage](#queue-local-event-storage) and retention. Settings lists up to three names per collector from the first 100 enabled alert rules in this scope. Switching a collector off warns about dependent rules. The rules stay enabled and retained events remain available. Sampling and volume limits still apply. The master capture switch, dashboard access, connection, sampling, notification destinations and credentials stay in Laravel. Local settings never enable remote reporting.

- The local driver uses package defaults until you save. Explicit values in the host’s PHP configuration replace the corresponding defaults, including after **Restore defaults**. A save records all eight collector switches, the query source and failure detail choices, four thresholds, log level, storage mode, retention period and pruning choice together for this connection name, service and environment. **Restore defaults** returns this scope to the package defaults and turns off hourly pruning. Saving requires a fresh form. If another admin has saved first, review the new values and resubmit.
- Saved settings take effect at the next application boot, even with cached configuration. Restart queue workers and other long-lived Laravel processes. Rebuild configuration only when changing Laravel configuration or environment variables.
- Keep a fixed service, environment and monitoring connection name for each worker. Automatic capture pauses if a job changes this scope, and resumes when the worker returns to its starting scope. Synchronous custom events use the current scope. Queued custom events also pause on a scope change. For per-tenant database switching, configure a fixed monitoring connection.

### Keep settings across releases

Dashboard preferences live in `correlateops_settings` alongside events. Laravel’s default database works without any extra configuration. If you set `CORRELATEOPS_CONNECTION`, that connection stores both settings and events. Back up the database, including this table. Keep a file-backed SQLite database on persistent storage. Web, CLI, scheduler and workers must use the same database, prefix, service, environment and connection alias. No shared settings directory is needed after import.

**Upgrading from file storage**

1. Back up the old `storage/app/private/correlateops` directory, including its lock files. Stop old writers and leave the directory available to the installation process. Follow the [upgrade checks](#upgrade-local-storage).
2. Run `php artisan correlateops:install --upgrade` once for each service, environment and connection alias. Use [capture-only setup](#install-capture-only) for partial installations. A normal Laravel migration creates the table but does not import files. The installer checks the current scope, imports a valid snapshot only if a database record is absent and leaves the original files unchanged.
3. Check **Settings** and `php artisan correlateops:doctor` against the previous choices and revision before removing the old mount. If both the old file and its lock are missing during the first upgrade, the scope can look new. If you expected saved settings, restore the files and rerun the installer **before saving or resetting**. A reset leaves a record, so repeating the upgrade cannot bring an old policy back.
4. Restart long-running processes. Retain the old files privately with the previous build for rollback. Older releases read only those files and cannot see later database edits.

**Keeping the same scope**

A new service, environment or connection alias selects different settings. To rename an application, set `CORRELATEOPS_SERVICE` to the current **Service** before changing `APP_NAME`. To move databases, pause producers, drain pending work using the old configuration and keys, check pending notifications and transfer the settings table with the rest of the data. Refresh cached configuration when changing host configuration.

**After saving**, compare the short revision in **Settings** with **Capture health → Setup checks** and `php artisan correlateops:doctor`. The scheduler and dedicated queue worker report recent revisions through the shared cache. A sample covers one process. If revisions differ, check the database, scope and cached configuration, then restart long-running web, scheduler and queue processes.

**If settings cannot be read**, new processes pause automatic and custom capture. Already accepted jobs can drain to the same destination. Pruning stops, including `--all-scopes`. Check database permissions, migrations, scope and package version. If a previous file is incomplete or its lock indicates a missing save, restore the original pair and retry the upgrade. For a damaged database record, restore a compatible database backup. Restart processes after recovery.

**Optional safeguard** — After saving, set `'require_settings_file' => true` in the host’s `config/correlateops.php` and refresh any cached configuration to pause capture and pruning when this scope has no record. The original key name is retained for compatibility. It now checks the database row. **Restore defaults** leaves a valid row.

### Queue local event storage

**Synchronous** is the default, including for previously saved settings. It needs no worker. **Queued** sends sanitized events to a dedicated Laravel queue. A worker writes them to the same local Events table. Use it when you want to move event inserts to a background process. Laravel still prepares, encrypts and enqueues each job in the caller.

1. Use the application's existing default `database` or `redis` queue connection. A new Laravel app can use `QUEUE_CONNECTION=database` with its standard `jobs` table. If the table is missing, check for a pending jobs migration first. Run `php artisan make:queue-table` only if no migration exists. Review pending migrations before running `php artisan migrate`. For Redis, verify the client and connection. Updating Laravel's default connection affects all application jobs.
2. Keep the same Laravel encryption key, service, environment, monitoring database and connection alias on producers and workers. Reserve the queue name `correlateops` exclusively for this installation. Keep the application's default queue name separate and remove any queue forwarding between them. The connection needs `retry_after` of at least 30 seconds. Use Redis `block_for` of null or 1–60 seconds. Refresh cached configuration if Laravel settings changed.
3. In **Settings → Event storage**, set **Write events** to **Queued** and save. This checks encryption and queue readability. Worker activity and write access are verified separately. Local mode needs no CorrelateOps queue environment variables. Leave the remote-only `CORRELATEOPS_DELIVERY` setting at its default.
4. Restart existing long-running application processes. In a separate terminal, start a dedicated worker. Use a process supervisor to keep it running in production.

```sh
php artisan queue:work --queue=correlateops
```

5. Run `php artisan correlateops:test` to check storage and worker activity. In development, run `php artisan correlateops:test --event`. A queued result confirms enqueueing. Verify recent activity under **Capture health → Event queue** and open the printed Event ID after processing. Test events can match alert rules.

**Operations and failure handling**

- Run [Laravel’s scheduler](#schedule-detection) separately for Signals, alert evaluation, notifications and scheduled pruning. Only stored events are available to these processes. The Jobs page monitors application jobs independently of the event storage mode.
- Pending jobs include reserved and delayed work across the whole reserved queue. One job can contain a batch. Workers record polls and successful stores independently at most once per 30 seconds per worker. A heartbeat older than three minutes is stale. An idle worker started after the return to synchronous capture reports activity when it handles a package job. Last recorded storage can include a successful replay. Times are best effort for seven days. The counts for failed jobs, retries and enqueue failures use the application's day. One rejected batch counts as one enqueue failure. They can reset when the cache is cleared. All observations except depth need a shared persistent Laravel cache. A new queue or storage reference starts a fresh observation history.
- A database queue checks depth and enqueues jobs on a separate connection to protect application insert IDs. A database-backed cache also uses a separate connection for worker heartbeats. Allow one extra connection per distinct source database connection during a request or worker poll. CorrelateOps reuses it within that scope and disconnects it when Laravel clears the scope. For high throughput, consider an existing Redis queue. Set appropriate database and Redis timeouts. Enqueueing can fail when a connection is busy, during a host transaction or during a queue outage. Capture skips the event without changing the destination. A stopped worker leaves jobs waiting. Producers decline new jobs at a soft limit of 10,000 pending jobs. Concurrent producers can briefly exceed it.
- After updating the package, restart long-running workers so they load the new code. If PostgreSQL runs out of ordinary connections, check for idle sessions accumulating on a worker even when the queue is empty. Restart the affected worker gracefully and check that its connection count stays stable across several 30-second heartbeats. Verify recent activity with `php artisan correlateops:test`.
- Workers retry storage after 5, 30 and 120 seconds, with a ten-second timeout per attempt. Retries reuse the original event IDs, occurrence times and release. A committed batch can be replayed safely. Check Laravel's failed jobs and verify the destination before retrying a failure. Changed storage destinations and disabled capture fail pending jobs. A failed enqueue has no job to retry.
- A settings read failure pauses new capture. Already queued jobs can still drain with the original storage, keys and capture switch enabled. Setting `CORRELATEOPS_ENABLED=false` also stops accepted jobs from being stored.
- Keep old encryption keys available until the queue drains. Review application payload hooks and restrict access to queue and failed-job storage. Apply the host's queue retention policy separately from event pruning.
### Drain the local queue

Before changing the storage database, application key, Redis prefix, queue connection or deployment topology, keep the old workers, keys and destinations available.

1. Run `php artisan correlateops:doctor --queue` in the producer and worker environments while they still use the original configuration. Compare the short **Queue** and **Storage** references. They represent configured targets, including the service and environment for storage. They cannot verify keys, DNS, a shared filesystem or the contents of encrypted jobs. Check the actual host settings separately. Do not copy secrets into reports.
2. Switch **Settings → Event storage** to **Synchronous** and restart long-lived producers. Keep capture enabled. Old workers can still store accepted jobs. Disabling capture would fail them.
3. Select **Inspect event queue** in Settings or Capture health, or repeat `php artisan correlateops:doctor --queue --json`. In synchronous mode the explicit check requires a readable, empty queue. Check `checks.drain.status` for `ready`. A stale heartbeat with no work left does not require restarting a worker. While queued mode is selected, the command instead checks normal readiness, including worker activity.
4. Confirm the pending count stays at zero after all producers have switched. Check failed jobs in Laravel and review rejections even if the queue is empty. A worker exiting with `--stop-when-empty` can leave delayed work behind. Keep workers running until all jobs are accounted for. Then stop the dedicated workers gracefully and make the configuration change. To resume, check the references and restart producers and workers together.

**Isolate installations.** The reserved name is always `correlateops`. Applications using the same jobs table or Redis queue prefix can reserve each other's work. Use separate jobs tables, database connections or Redis databases/prefixes for different installations. Isolate their cache namespaces too. Different application keys can prevent decryption. A worker that decrypts a job for a different storage destination fails it without writing the events. Neither check prevents the wrong worker from reserving a shared job.

### Retention and failure behavior

To check a proposed retention period, type the number of days in **Settings** and select **Preview pruning**. The read-only estimate uses the same evidence protections and 5,000-event removal limit as the next run. [Incomplete scans](#catching-up-safely) give a lower bound. Previewing never advances the scan. Changes to live data can affect the final count. Select **Save changes** separately. From Artisan, `php artisan correlateops:prune --dry-run` checks the saved period. Include `--all-scopes` only to preview connection-wide expiration.

To enforce retention, enable **Prune expired events hourly** under **Settings** and confirm the warning. This is off by default. It requires a running [Laravel scheduler](#schedule-detection) and works independently of alert delivery. The command checks the saved policy again before pruning. Turning it off prevents future package runs. Check **Capture health** for the last scheduled result. After 65 minutes without another result, the package marks it overdue. The status uses Laravel's cache.

For a custom cadence, schedule pruning in the host, for example in `routes/console.php`. The package skips its own run when the host already schedules the prune command. The switch does not disable custom schedules. Use one scheduler instance or shared cache locks to prevent concurrent runs.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('correlateops:prune')->hourly();
```

Pruning uses the retention saved under **Settings** for the current service, environment and connection. Schedule it separately for each scope. Saving changes never deletes data. If a saved database record is unreadable or damaged, pruning stops. A new scope uses seven days unless the host sets `retention_days` in PHP or [requires saved settings](#keep-settings-across-releases).

**Shared databases** — Earlier releases pruned every service on the connection. For that behavior, explicitly run `php artisan correlateops:prune --all-scopes`. It first requires a readable current policy, then applies the Laravel default everywhere, ignoring individual dashboard periods. Only use this option when all scopes should expire together.

Pruning permanently deletes up to 5,000 eligible events in transactions of at most 500 events. Choose 1 to 3,650 days in **Settings**. The cutoff uses the UTC occurrence time. Without a scheduled or manual run, data remains indefinitely. Disabling capture leaves stored data and scheduled pruning in place. Remove the schedule before switching away from local storage.

**Why older events remain**

- Exception groups keep their full 15-minute window. A monitor records its original fixed UTC window when matching events, even before the threshold is met. An alert containing queries at 10:05 and 10:55 in a 60-minute window keeps both through a 10:30 cutoff. Once the cutoff reaches 11:00, both can expire if the alert is resolved and no other hold applies. Editing or deleting the rule leaves this window unchanged.
- Active alerts, [incidents and recovery evidence](#incident-retention-and-rollback) can hold a group longer. A shared event can also keep other events in a related group. A run can remove expired members of a large group over several transactions. It keeps the sample and linked history until the remaining evidence can be released. If an old sample has no matching evidence link, inspect its references before attempting repair.
- A delayed batch can arrive after part of a group has expired. If the Signal still exists, its cumulative count and time range include the earlier events. Previously recorded alerts and incidents keep their original evidence cutoff. The dashboard shows how many events are still available and paginates those rows.
- Older groups without a recorded window end keep their links while any member is within retention. Their original end cannot always be reconstructed. Before resuming scheduled pruning, stop older processes, [upgrade local storage](#upgrade-local-storage) and restart all schedulers and workers with the new package.

### Catching up safely

**Capture health** separates eligible events from protected evidence. A scan checks up to 6,000 expired candidates in pages of 500. It stops early at the 5,000-removal limit or after two consecutive pages blocked by direct or shared holds. If a late event changes a Signal’s sample while an older alert still references the previous sample, a scan can check up to 500 related sample IDs together. This additional check also applies to storage rules. The database can read additional rows to find candidates and check their groups. Every removal still counts toward the 5,000-event limit.

**Scan incomplete** means there could be eligible events elsewhere. **At least** marks a lower bound. Settings, Capture health and `--dry-run` read the next position without changing it. Run a real prune to advance through protected history, even if the previous run removed nothing. Each sweep has a fixed upper ID so new arrivals cannot keep extending it. The next sweep revisits earlier holds. If a batch fills before deferred samples can be checked, the next run keeps the same upper ID so new traffic cannot displace them. Changing the retention period starts a new search. The `--all-scopes` position is independent.

A storage rule checks up to 500 expired events per evaluation, excluding health events. It remembers its own position. Finding one eligible event proves a backlog. A partial check, including the last part of a resumed search, cannot prove recovery. An open alert can remain open while more than 500 events are protected. A complete check with no eligible events permits automatic recovery if enabled. Two consecutive hourly prunes at the removal limit trigger a separate warning while eligible work remains. This indicator uses the shared cache and expires after 65 minutes without another result.

New full installations include scan storage. For an existing installation, [upgrade local storage](#upgrade-local-storage) before relying on pruning to get past large protected groups. Without the new table a run can recheck the same held prefix. A [capture-only installation](#install-capture-only) needs no scan table for pruning.

For a **partial installation** that includes Signals, apply this addition to the monitoring database. On a [separate connection](#separate-monitoring-database), use its migration path and database flag.

```sh
php artisan vendor:publish --tag=correlateops-retention-migrations
php artisan migrate --path=database/migrations/2026_12_18_000000_create_correlateops_retention_scans_table.php
```

Hourly runs can remove at most 120,000 events per day. Storing two events per second adds 172,800 per day. Preview with `php artisan correlateops:prune --dry-run`, run `php artisan correlateops:prune` once and preview again. Repeat in separate runs while monitoring database load. For sustained higher volume, increase the frequency of one host schedule or reduce capture with [sampling and limits](docs/reporting.md#sampling-and-per-minute-limits). Avoid overlapping runs.

Local collectors read the scoped settings once at boot from the database writer. Synchronous local capture performs one insert per event or batch. Slow query capture on MySQL, MariaDB and SQL Server uses a separate writer so the monitoring insert preserves the application’s last insert ID. A busy host transaction, missing table or storage failure can drop the report. It never falls back to HTTP. File-backed SQLite uses a separate handle with a 50 ms busy timeout. This limits lock waiting, not total I/O latency. Synchronous capture has no automatic retries. Replaying a prepared occurrence keeps its ID, while calling the reporting API again creates a new occurrence. Use [sampling and limits](docs/reporting.md#sampling-and-per-minute-limits) to control high volume.

### Switching from remote reporting

Remote reporting requires `CORRELATEOPS_DRIVER=remote`, even when credentials are present. Drain pending remote deliveries before switching if they should be sent. Jobs processed after switching to local mode exit without sending or importing their contents. Remove obsolete endpoint and token settings, select `sync`, refresh configuration and restart all workers. The existing remote event format and grouping rules remain unchanged.

## Enable the dashboard

The dashboard has its own admin accounts and a dedicated Laravel session guard named `correlateops`. Every dashboard admin can see **all** monitoring data for the configured service and application environment. This dashboard has no tenant isolation. Only give access to trusted application-wide operators.

**Upgrading from Gate-based access** — The package no longer checks `viewCorrelateOps`. Existing app logins do not grant dashboard access. On the [current local schema](#local-database-schema), publish the separate admin migration and create an admin for each operator.

The dashboard uses `/correlateops` by default. If the host already uses this path, set `CORRELATEOPS_DASHBOARD_PATH=internal/ops` or choose another unused path. Remove any `CORRELATEOPS_DASHBOARD_ENABLED=false` override when adding the dashboard to a storage-only installation.

For manual setup after installing the Events and Settings tables, run these commands from the Laravel application. Skip them if you used the guided installer. For a separate database, [change both the connection and the migration path](#separate-monitoring-database).

```sh
php artisan config:clear
php artisan route:clear
php artisan vendor:publish --tag=correlateops-dashboard-migrations
php artisan migrate --path=database/migrations/2026_12_15_000001_create_correlateops_dashboard_admins_table.php
php artisan correlateops:admin
```

Enter the admin email and confirm the hidden password. Use at least 12 characters and at most 72 bytes. The command stores a normalized email and a Laravel password hash in `correlateops_dashboard_admins`. Duplicate emails are rejected. The package neither creates nor queries app user accounts. Rolling back this migration deletes dashboard admins.

If your deployment caches configuration and routes, run `php artisan config:cache` then `php artisan route:cache`. Restart long-lived processes. Visit `/correlateops` to reach `/correlateops/login`. A successful sign-in returns you to the dashboard section you requested, including supported filters, detail links and page numbers. For example, a link to page two of a rule’s resolved alerts keeps both filters. Opening Alerts without a status shows **All**. The sign-out button ends dashboard access and preserves the app login. Both guards use Laravel's underlying session, so clearing the entire session in the host also signs out the dashboard.

To reset a forgotten password or replace a compromised one, use the same hidden password and confirmation prompts. The account keeps its ID, incident ownership and review history. Passwords never belong on the command line.

```sh
php artisan correlateops:admin operator@example.com --rotate-password
```

Existing dashboard sessions for this account must sign in again on their next request. Sessions created before this check was installed also require a fresh sign-in. An application login remains valid and cannot authorize dashboard requests.

To withdraw access, run the following command and confirm. Revocation takes effect on the next dashboard request. Another admin can take over affected incidents. Revoking the last admin displays a warning and leaves the CLI available to create a replacement.

```sh
php artisan correlateops:admin operator@example.com --revoke
```

All dashboard admins who share the same admin table have equal access to the configured scope on each host. Separate the admin stores when applications require distinct access. Restrict command-line access to trusted operators.

**Settings → Recent changes** shows successful account, rule and settings changes and detected edit conflicts. It lists up to 20 entries from the last seven days in the current service, environment and storage configuration. It records an action, time, outcome, dashboard admin ID or CLI, and an affected account ID or rule UUID where applicable. A CLI action appears in the scope where it ran, even when the account applies to other hosts. Use a shared Laravel cache with locks for multi-host visibility. Eviction, unsupported stores, lock contention, clock differences and cache outages can leave gaps. Use a separate audit trail for compliance.

The package uses Laravel's `web` middleware, CSRF protection and rate limiter. Configure working sessions and a persistent cache. Reserve the guard and provider name `correlateops` for the package. Host listeners for Laravel authentication events should check the guard before assuming the user is an app user. The sign-in page and its stylesheet are public. Dashboard data and scripts require a dashboard session. No host frontend build is required.

- **404** can indicate stale routes, a disabled dashboard, remote delivery mode or an invalid path. Use letters, digits, hyphens and underscores separated by single slashes, up to 120 characters, for example `internal/ops`.
- **419** can indicate an expired session. Reload the sign-in page and check the session configuration.
- **429** follows five failed sign-ins from one IP within a minute. Wait for the retry interval.
- **503** indicates a configuration or storage problem. Check the guard name, connection, migrations and cache.

### Reading the dashboard

The overview, grouped exceptions and event list use the current [local service](#store-events-locally) and `app.env`. Changing either setting hides records from the previous scope. The release in the header is the configured release. Each exception group shows the latest recorded release in the selected window.

**Overview** shows the three most recently updated active Incidents and the three most recent Signals, with totals and links to the full lists. The selected period applies to Signals, charts and recent exceptions. Active Incidents and unresolved Alerts stay visible regardless of age. Select an open or acknowledged count to filter Alerts. A summary appears only when its feature is installed.

**Notifications** counts retained deliveries across the legacy webhook and the monitor channels. Select the heading to see all delivery states in Capture health. The dashboard never sends notifications.

**Signal detection** shows eligible exceptions waiting for detection, up to 100. A larger backlog appears as `100+`. The last success includes normal manual and scheduled runs, even if they had nothing to process. Partial runs and repair attempts leave this time unchanged. [Skipped exceptions](#recover-from-partial-detection) appear separately. Each successful run saves its completion time for seven days in the default Laravel cache, scoped by database, service, environment and policy. This time can be unavailable after a cache clear or when the scheduler and web app do not share persistent cache storage. A failed run leaves the previous time in place. Select the heading for guidance on a growing backlog.

The dashboard uses the Laravel application's `config('app.timezone')`. Lists show elapsed time, such as “2 seconds ago” or “3 days ago”. Hover, focus with Tab or tap a time to see the exact local date, time and UTC offset. Escape dismisses the tooltip. Relative labels update locally while the page is open. Refresh to fetch new data. With JavaScript disabled, exact times remain visible. Evidence rows and response timelines always show exact times. Storage, retention and detection windows stay in UTC.

Select an exception in Overview, Exceptions or Events to open its occurrence history. The group uses the stored exception fingerprint, so the same failure can span releases. The history shows first and last occurrence times within the selected sample, the number of known releases and 20 occurrences per page, newest first. Expand an occurrence to inspect its event ID and any saved application source file and stack frames. The page omits exception messages, arguments and raw payloads.

Choose the last hour, 24 hours or seven days. On Overview and Slow queries, open **View interval counts** for a keyboard-accessible table of counts with host-local times and UTC offsets. Each row includes the start and excludes the end. Counts use whole seconds. A very short sample can span fewer seconds than chart intervals. When more than 1,000 events match, the Overview chart starts at the oldest included event. The dashboard labels capped samples.

| Page | What the selected period includes |
| --- | --- |
| **Overview** | The latest 1,000 events across all collectors feed the charts and **Recent exceptions**. Response summaries are independent. |
| **Exceptions** | The latest 1,000 exception occurrences, grouped by fingerprint. Even a single exception stays visible after a burst of unrelated activity. |
| **Occurrence history** | The latest 1,000 occurrences of the selected fingerprint. A busy group can show more occurrences here than on the Exceptions page. |
| **Events** | The latest 1,000 events matching the selected event type, or all types when no filter is selected. |

If **Recent exceptions** is empty after heavy traffic, select **View groups** to check Exceptions for the same period. A group drops out of that list once 1,000 newer exceptions from other groups fill the sample. Use [Find event](#inspect-events-and-evidence) if you know the Event ID. A group with no retained occurrences in the selected window returns a 404 with a time range selector. Counts reflect stored events and may be affected by sampling, dropped writes and pruning. Refresh manually to see new activity.

Capture health shows configured thresholds, the minimum log level, the last scheduled detection and delivery runs and whether the Events table is readable. Compare the oldest and latest scoped Events with the retention setting. Older evidence may remain after pruning. The Notifications panel checks channel configuration locally and links to up to five failed deliveries for investigation. It does not contact the receiver. An accepted email means the Laravel mailer accepted it. Check the mail service for inbox delivery. You can turn off capture with `CORRELATEOPS_ENABLED=false` and still review retained events. Set `CORRELATEOPS_DASHBOARD_ENABLED=false` and refresh caches to remove the dashboard without affecting capture.

### Inspect Events and evidence

Open **Events**, choose an Event type and select **Apply filter**. Filtering happens before the 1,000-event limit. Paste an exact Event ID into **Find event** or follow an ID from Events, a collector report, exception history, Signal, Alert or Incident evidence. Use the 32 lowercase hexadecimal characters only. The detail page uses the current service and environment. It can show a retained event outside the list's time range. Missing and expired records return 404.

For logs, look for the level and an application source location where available. For custom events, the dashboard displays the validated event name. Keep names free of sensitive data. It omits arbitrary field values, log messages and log context. Other event details include only selected collector fields.

When a driver or method filter finds no matches in a capped sample, older retained events may still match. Use **Find event** for a known ID. The back link restores the filters and page of the report or evidence you opened. For example, open a `QUERY` request, follow a slow query on its timeline, then choose **← Slow HTTP requests** to return to the same route group. The link survives refresh, timeline paging and sign-in. Separate tabs keep their own return links.

Report pages show current results. New arrivals or pruning can move rows. Direct lookups return to **Events**. You also get an **Events** link if the source is missing, the original event has expired or it no longer matches the investigation.

**Related evidence** follows stored links. An exception can point to its repeated exception Signal. Any event can link to matching Alerts. An Incident appears with its Alert only if the event counted at declaration. Recovery records link to the Incidents that used the event to verify recovery. The page shows the ten newest links in each list. Use **Older alerts and incidents** or **Older recoveries** to continue independently, and **Newest** to return to the start of either list. These are separate from the exception history link, which uses the fingerprint and the last seven days. Events close together in time do not establish a causal relationship.

### Investigate a failure

Open **Events** and select an **Event ID** beside an exception or failed job. **Exception** names the exception class. **Job** identifies a failed job by class. **Stack trace** shows up to ten saved calls in order, even for older events. The trace omits arguments. If no calls passed the privacy checks, the page says so. To compare occurrences, follow **Exception history** or select the exception name in the list.

For more detail on future events, open **Settings → Failures**, check **Record failure details** under **Exceptions** and choose **Save changes**. Leave the relevant exception or failed job collector enabled. Restart long-running processes, including queue workers. The option is off by default and requires no migration or environment variable. [Upgrade all processes](docs/upgrade.md#failure-detail-compatibility) before enabling it.

- **Reporting command** identifies the Artisan command handling a reported exception, such as `orders:sync`. A parent command can report an error from a nested call. A command can also report an exception and finish successfully.
- **Scheduled command** identifies the Artisan task when Laravel reports a scheduler failure and its command name can be recognized. Shell commands and callback names are omitted. An exit code by itself creates no event.
- **Source** gives the application file and, when available, the line where the exception originated. If it originated outside the application, **Application call** can show the first eligible call from `app/`. A trace entry marked **called at** gives the caller’s location.

Command names and application paths can reveal internal details. Review the [data inventory](docs/data-inventory.md) before enabling this option. Command arguments, process output and exception messages stay out of these events. Enabling the option cannot add missing details to older events. Turning it off leaves saved details subject to normal retention.

### Request and job correlation

Open an Event ID and follow **Request timeline** or **Job attempt timeline** under **Execution**. Each row represents one retained observation. For example, a slow request can show an earlier slow query, a failed outgoing call and a custom event. Open a row for its details and related evidence. **Selected** marks the current event when it is on this page. The back link restores the original Events filters.

- **Request** covers one Laravel HTTP kernel invocation. **Job attempt** covers one job execution. Nested jobs and retries have their own timelines. Returning from a synchronous job resumes the caller's timeline. There is no link across separate requests, from dispatch to a background worker or between attempts.
- The list uses capture time in the application timezone, with the storage order breaking ties. Use **Later events** for the next ten and **First events** to restart. Refresh to include late deliveries. The timeline spans retained types and dates in the current service and environment regardless of the list filter.
- Only enabled, captured and stored events are available. Sampling, queue delays, delivery limits and pruning can leave gaps. An execution link adds no retention hold. Events captured before the upgrade and ordinary CLI work, including `correlateops:test --event`, have no timeline.

**Setup** — A new full installation includes this feature. For an existing full installation follow [Upgrade local storage](#upgrade-local-storage). Restart long-running processes after applying the migration. You can continue capturing events on the older schema while planning the upgrade. There is no backfill or new environment variable.

For a **partial installation** with the Events table already installed, review and apply only this addition on the monitoring database. On a [separate connection](#separate-monitoring-database), use its migration path and database flag.

```sh
php artisan vendor:publish --tag=correlateops-execution-migrations
php artisan migrate --path=database/migrations/2026_12_17_000002_add_execution_id_to_correlateops_events_table.php
```

### Investigate slow HTTP requests

Open **Slow HTTP requests** or follow **Slow requests** from Overview. [Enable incoming request timing](docs/reporting.md#slow-incoming-http-requests) for new records. Rebuild cached routes after upgrading. No migration is needed. Retained events remain available when capture is off.

The dashboard groups the latest 1,000 slow requests for this service, environment and time range by method and route template. This includes `QUERY`. Unknown methods appear as `OTHER`. An unavailable or unsafe template appears as **Unknown route** for that method. No fallback to a request URL is used.

Filter by method and compare count, average, nearest-rank 95th percentile and maximum duration. **Most frequent** puts the busiest groups first. **Slowest** ranks groups by their longest request. Select a group for the individual response statuses, durations, releases, local times and Event IDs. A group can leave the sample as traffic arrives or retention removes older events. These figures describe captured slow requests only and cannot measure overall latency or error rate.

To monitor this traffic, [create a rule from the report](#create-a-rule-from-a-report). Open a group first to restrict the rule to one method and route template.

### Investigate outgoing HTTP

Open **Outgoing HTTP** for [Failures](docs/reporting.md#failed-outgoing-http-requests) and [Slow responses](docs/reporting.md#slow-outgoing-http-responses). Each report uses a separate sample of up to 1,000 events for the selected range, service and environment. Filter by method, then select a result to inspect releases, times and Event IDs. Connection failures are separate from HTTP statuses. Only the slow response report includes durations.

A group can span different destinations. Retries count separately and the two reports may overlap. Do not add them together or infer a failure rate. Neither report stores a destination or response body. Refresh cached routes after upgrading.

To [create a rule from the report](#create-a-rule-from-a-report), choose the tab and method. Open a group first to match an exact result such as `QUERY 503` or `QUERY Connection failure`. The rule covers all destinations.

### Investigate jobs

Open **Jobs** to see [failed jobs](docs/reporting.md#failed-queue-jobs) grouped by class. Select a class for exception types, releases, Event IDs and times. The label `unknown` combines jobs whose class could not be established safely.

Enable [job timing](docs/reporting.md#slow-queue-jobs) for **Slow attempts**. Compare mean, 95th percentile and maximum execution time. Select a class for individual outcomes and durations. A released attempt and its retry count separately. A slow failure can appear in both reports. The reports have independent limits of 1,000 records in the chosen period. Neither includes job arguments, serialized commands or exception messages.

To [create a rule from the report](#create-a-rule-from-a-report), choose the tab and optionally open a known job class. The rule starts with every exception type for failed jobs or every outcome for slow attempts. Narrow it in the editor if needed.

### Investigate slow queries

Open **Slow queries** in the dashboard or select **Slow queries** in the Overview event breakdown. The page uses existing local Events. If the application caches routes, refresh them with `php artisan route:cache` after updating the package. No additional migration is required.

[Enable the query collector](docs/reporting.md#slow-database-queries) to capture new executions. Changing the threshold affects future capture. Turning capture off leaves retained executions available.

To see where slow queries start, choose **Settings → Performance → Slow queries**, enable the collector and check **Record query sources**. Choose **Save changes**. Restart long-running processes. This local option defaults to off, requires no environment variable and applies only to new queries. An explicit boolean `true` for `correlateops.capture_query_sources` in host PHP configuration changes the default. Older saved snapshots keep the option off. Enable it after [upgrading all processes](docs/upgrade.md#query-source-compatibility). Filenames can reveal internal details.

- Choose a time range and a database driver. The page reads the latest 1,000 slow executions for the current service and environment within that range. The driver list counts the selected source across all drivers.
- **Frequent sources** shows up to five locations that ran more than once, ranked by execution count and then total time. Choose a location to filter the chart, statistics and rows. You can also expand a single query and choose **Filter by** or follow the source link from an Event ID. **Clear source** keeps the driver, range and ordering.
- Review execution count, average, 95th percentile and longest duration. The 95th percentile is the smallest observed duration at or above the 95% rank. The chart counts executions in 24 equal intervals. When the sample is capped, the chart starts at its oldest included execution.
- Choose **Slowest** to investigate outliers or **Newest** to investigate recent activity. Duration bars are scaled to the longest execution in the filtered sample. Expand a row to see its Event ID, exact local time and release.

A label such as `Orders.php:42` points to the first eligible application file in a limited stack inspection. If two locations have the same filename and line, a short suffix distinguishes them in the sample. Look for that line under `app/` in the recorded release. Code can move between releases and a single location can issue different statements. Older executions, deep calls and queries from outside the application directory can have timings without a source.

To [create a rule from this report](#create-a-rule-from-a-report), choose the driver to monitor. A rule counts matches across all query sources, even when the report shows only one.

These statistics describe captured slow executions only. Sampling and volume limits can affect the counts. The collector stores no SQL, bindings, connection names or statement fingerprints. A driver can include many different statements.

## Detect recurring exceptions

Guided installation includes these tables. For a manual installation, [set up local storage](#store-events-locally) first, then publish and run the Signals and detection migrations. Include [retention progress](#catching-up-safely) when pruning protected history. Use the same database as `correlateops_events`. For a separate database, [change both the connection and the migration path](#separate-monitoring-database).

```sh
php artisan vendor:publish --tag=correlateops-signal-migrations
php artisan migrate --path=database/migrations/2026_12_15_000002_create_correlateops_signals_tables.php
php artisan vendor:publish --tag=correlateops-detection-migrations
php artisan migrate --path=database/migrations/2026_12_17_000001_create_correlateops_detection_failures_table.php
```

### Schedule detection

To schedule detection and delivery together, set this in the local application’s environment after migrating. **If the setting is already enabled, the next scheduler run can send real notifications**, including those for retained events. Review enabled rules and destinations first.

```dotenv
CORRELATEOPS_SCHEDULE_SIGNALS=true
```

Rebuild cached configuration with `php artisan config:cache` if used and restart long-lived processes. Run `php artisan schedule:list` to check registration. The package registers `correlateops:signals` followed by `correlateops:notify` every minute with separate five-minute overlap locks. A working Laravel cache is required for locks. Use one scheduler per deployment. Run `php artisan schedule:run` once a minute through the host's cron or use `php artisan schedule:work` during development. If the scheduler already runs, no additional cron entry is needed.

Open **Capture health → Package schedule** to check each task. Only the package callbacks record completion. A manual command or a custom host schedule does not update this display. The scheduler and dashboard need to share a persistent Laravel cache. After three minutes without completion a run is overdue. After seven days, or after a cache clear, the previous result is unavailable. Use `php artisan correlateops:notify --status` for a read-only breakdown by channel.

This option defaults to false and only applies to the local driver. Each run processes up to 100 unprocessed exceptions, oldest first, and evaluates enabled Alert Rules for new or changed Signals. A missed run leaves retained events for the next run. For manual exception catch-up, run `php artisan correlateops:signals` until it reports zero. The same schedule also runs [monitor rules](#configure-monitor-rules) with separate batch limits. A zero exception count does not measure monitor backlog. If the host regularly captures more than 100 exceptions per minute, choose a faster host schedule.

To manage the cadence yourself, leave the setting off and define your schedule in `routes/console.php`. For example, the following matches the package cadence.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('correlateops:signals')->everyMinute()->withoutOverlapping(5);
Schedule::command('correlateops:notify')->everyMinute()->withoutOverlapping(5);
```

Use one method. If both are enabled, the package skips its run when the host registers the same Artisan command. Both commands can process stored data with capture turned off. For detection alone, schedule only `correlateops:signals` and leave the package schedule off. Only the sender contacts notification destinations. Neither command needs a queue worker. Detection never runs during capture or dashboard reads.

### Recover from partial detection

A partial run exits with status 1. The scheduler records a failed command. Healthy rules and accepted events can still make progress. Check **Alert rules** and **Capture health → Signal detection** before retrying.

- **Monitor settings unavailable** means the installed code cannot evaluate that rule safely. Its progress stays in place. Other rules still run. Check the package version and `php artisan correlateops:install --plan`. Restore a compatible version or a verified backup of the affected definition and state. A rule created by newer code can require a newer package. The dashboard can still open its alert history or disable it. Disabling and then enabling starts a new evaluation period. To keep the current position, repair the active rule in place under maintenance with detection stopped.
- **Awaiting repair** lists rejected exceptions separately from waiting work. The dashboard shows an example Event ID and the reason, such as a malformed fingerprint. The detector stores only the numeric event link, reason code and last attempt time. It never counts a rejected exception as evidence. Ordinary runs skip it. The failure marker expires with the event. Without the detection migration these markers are unavailable and the same records can return on every run.
- **Opening webhook failed** means the detector saved the repeated exception Alert and its evidence. Check **Capture health → Notifications** and run `php artisan correlateops:notify --status`. [Repair the webhook](#repair-a-missed-webhook) for future openings. Repeating detection or retrying invalid events cannot send the missed message.
- **Detection failed** can indicate a storage or migration problem. Verify `php artisan correlateops:doctor` and `php artisan correlateops:install --plan`. A missing notification outbox or failed write rolls back the affected batch. Repair storage and rerun detection. Detection does not contact recipients.

To recover an exception, pause old detector processes, back up affected data and restore the correct event fields from a trusted source. Do not invent a fingerprint or timestamp. Run the following in the same service and environment.

```sh
php artisan correlateops:signals --retry-invalid
```

This checks up to 100 previously rejected candidates, least recently attempted first. The repair command leaves normal monitor evaluation and new exception intake to regular runs. Successful repairs can open or update alerts and queue notifications for the separate sender. Review delivery settings first. Repeating the command cannot count the same contribution twice. It leaves unrepaired records available for later attempts. Never schedule a loop that repeatedly retries unresolved errors.

### How a Signal is counted

The first policy, `repeated-application-errors` version 1, groups stored schema 1 `application.error` exceptions by the configured service, application environment and existing `v1` fingerprint. Different releases can contribute to one group. Failed jobs, logs and other event kinds are excluded.

- UTC windows start at minutes 00, 15, 30 and 45. An occurrence at 12:15:00 belongs to the window starting at 12:15.
- Three distinct stored events create one **Medium** Signal. The tenth raises that Signal to **High**. For example, three checkout failures at 12:01, 12:04 and 12:08 with the same fingerprint count together.
- Stored occurrence time determines the window. Later processing can add evidence to an earlier retained window. Counts reflect captured events and can be reduced by sampling or dropped writes.
- The detector records each event once per policy version in `correlateops_signal_evidence`, including contributions below the threshold. Only qualifying groups appear in `correlateops_signals`. The two writes commit together. Rerunning after a failure or an overlapping run does not double-count events.

Open **Signals** at `/correlateops/signals` under the configured dashboard path. On upgrade, refresh cached routes with `php artisan route:cache` and restart long-lived processes. The list filters by last occurrence. Select an exception to see the window, severity, first and last occurrence and each linked event. The separate exception history link includes other windows. Signals are read-only. You can optionally [manage local Alerts](#manage-local-alerts) for new and updated Signals.

### Retention and rollback

With this migration installed, `correlateops:prune` keeps exception events until their entire 15-minute window passes the retention cutoff. This can add up to 15 minutes to the configured retention period. Pruning expired evidence removes its Signal and associated event links. The original event payload stays in the events table until pruning. To remove detection, turn off its schedule and refresh cached configuration. Roll back dependent features and the detection migration before rolling back Signals. Removing detection metadata clears failure markers and scope locks. Previously skipped exceptions can be selected again. Removing Signals drops its tables and links and leaves the original Events intact. Roll back local storage last if you also want to remove Events.

## Manage local Alerts

First [enable the dashboard](#enable-the-dashboard) and [install Signals](#detect-recurring-exceptions). Publish the optional Alerts migration and run it on the same connection. For a separate database, [change both the connection and the migration path](#separate-monitoring-database).

```sh
php artisan vendor:publish --tag=correlateops-alert-migrations
php artisan migrate --path=database/migrations/2026_12_15_000003_create_correlateops_alerts_tables.php
```

If routes are cached, run `php artisan route:cache`. Restart long-lived processes. Every dashboard admin can manage rules and respond to Alerts for the configured service and application environment.

1. Open **Alert rules** at `/correlateops/alert-rules` or under your custom dashboard path. Enter a unique name of up to 80 characters without sensitive information. For this workflow choose **Repeated exception Signals** if the monitor selector is available. To alert on specific queries, requests, jobs and other activity, [configure monitor rules](#configure-monitor-rules).
2. Choose **Medium or High** (at least three matching exceptions in one window) or **High only** (at least ten). Choose the resulting Alert severity of Medium, High or Critical.
3. Select **Create rule**, then **Enable**. Rules start disabled. The existing `php artisan correlateops:signals` command evaluates each enabled rule when it creates or updates a Signal. Saving a rule does not scan unchanged Signals. Disabling a rule stops future matches and leaves existing Alerts available.
4. Open **Alerts** to see **All** retained alerts by default, including resolved ones. Choose **Unresolved** to see open and acknowledged alerts. Select an alert to inspect the events counted through its last match. **Recent rule matches** shows up to 20 matches with the rule version, threshold, severity and event count. **View current Signal** can include later events.
5. Choose **Acknowledge** to record that someone is responding. Choose a resolution reason and select **Resolve** to close an open or acknowledged Alert. The package records the dashboard admin ID and UTC time for each response. If another admin or the detector changed the record, refresh and review it before submitting again.

On **Alert rules**, **Alert history** shows the unresolved count across all versions and opens every retained Alert for that rule. The filter uses the public rule ID, so earlier names remain visible after a rename. Switch between **Unresolved**, **Open**, **Acknowledged**, **Resolved** or **All**. Opening evidence and returning to the list keeps the selected rule, status and page. **Clear rule filter** shows the same status across rules. A disabled rule still has a history.

To pause detection, select **Disable**. To remove a rule permanently, open **Edit rule → Delete rule** and choose **Confirm deletion**. Select **Cancel deletion** to keep it. Deleting stops future checks and frees the name. An existing alert stays open until a responder resolves it manually. Its evidence, incident links and queued notifications remain in place. Acknowledge or resolve the alert to stop pending deliveries.

Unused rules are removed immediately. Where retained alerts reference a rule, CorrelateOps removes its monitor settings and keeps a disabled reference for history links. Alert records retain the original name. Pruning removes unused references in batches of up to 500. A replacement rule gets a new identity and history.

Each matching repeated exception rule opens one Alert per Signal. A later match updates the count and severity while preserving acknowledgement. A new match after resolution opens a separate Alert. A different 15-minute window produces a separate Signal. The detector saves Signal changes, matches and Alerts in one transaction. A failed batch can be retried. Outbound notifications are optional. Alerts do not automatically create incidents.

### Alert retention and rollback

**Open and acknowledged Alerts can keep evidence indefinitely.** Pruning retains the entire linked Signal and its events until all its Alerts are resolved. As [retention holds](#retention-and-failure-behavior) expire, pruning removes events in batches and retires the Signal, resolved Alerts and match history with the last evidence. Rules remain available.

Before rolling back Alerts, pause detection and pruning. If installed, roll back reviews before Incidents, then roll back monitor rules and notifications before Alerts. Rollback permanently deletes rules, Alerts and match history. Signals, evidence counts and Events remain. Normal pruning resumes without Alert protection.

## Configure monitor rules

Guided installation includes these tables. For a manual installation, install [Alerts](#manage-local-alerts) first. Publish and run the following migrations on the same connection. For a separate database, [change both the connection and the migration path](#separate-monitoring-database). The first adds monitors and their delivery queue. The second records the original window end for [retention](#retention-and-failure-behavior). Existing repeated exception rules continue to work without either table.

```sh
php artisan vendor:publish --tag=correlateops-monitor-migrations
php artisan migrate --path=database/migrations/2026_12_16_000001_create_correlateops_monitor_rules_tables.php
php artisan vendor:publish --tag=correlateops-window-migrations
php artisan migrate --path=database/migrations/2026_12_17_000000_create_correlateops_evidence_windows_table.php
```

Open **Alert rules** and name a rule. Pick one monitor, apply optional filters and choose how many matches in a window should open an Alert. Each rule counts all events matching all its filters in the current service and environment. Use separate rules for different destinations, thresholds or routes. Use safe names and descriptions.

| Monitor | Example |
| --- | --- |
| Slow queries | 3 PostgreSQL queries longer than 500 ms in 10 minutes |
| Slow HTTP requests | 2 `QUERY` requests to `orders/{order}` longer than 1,500 ms in 5 minutes |
| Slow outgoing HTTP or outgoing HTTP failures | 5 slow POSTs, or a separate rule for 5xx responses or connection failures |
| Exceptions | One exact exception class, route template or fingerprint |
| Slow jobs or failed jobs | A job class, optionally with a duration and outcome for slow jobs or exception class for failures |
| Logs or custom events | An exact log level or custom name, optionally filtered by stored severity |
| Missing custom event | No `backup.done` event within the configured interval after enabling or the latest activity |
| Capture failures or storage health | Disabled capture, settings outages, recorded losses, failed writes, invalid retention or events eligible for pruning |

1. Check **Capture health** and enable the required collectors in [Settings](#configure-monitoring-in-the-dashboard). The form and enabled rules flag disabled collectors, duration gaps and log filters that cannot match. For example, with capture set to 500 ms a rule for queries longer than 250 ms cannot see executions between those thresholds. **Edit capture settings** opens the relevant switch or threshold. Reload the rule form after updating capture in another tab. Only stored events can match. **Longer than** is strictly greater than the value entered. Blanks accept any value. Use the exact Laravel route template. For example, `demo/orders/{order}` matches every order ID on that route. Omit query strings and wildcards such as `demo/orders/*`. When preview or save fails validation, the form stays open with the errors beside the affected fields. Correct the highlighted values and try again. The status filter accepts a code, a class such as `5xx`, or `connection` for outgoing failures.
2. Select **Preview matches** to check the latest 1,000 retained events of that kind in 1 hour, 24 hours or 7 days. Preview shows up to three examples and counts qualifying windows before cooldown. Health rules show past observations or heartbeat activity. Preview makes no changes.
3. Choose severity and optional channels. Leave all channels unchecked for dashboard only. Select **Create rule**, then **Enable**. Enabling a monitor or [restarting its evaluation](#edit-a-monitor-safely) records the highest visible storage ID. Only higher IDs qualify for that rule version. A job captured before activation can count if the worker stores it afterward. The original occurrence time still determines its window. An earlier insert with an ID at or below the activation boundary remains excluded even if it commits later. Existing Alerts and their evidence remain available.
4. [Schedule detection](#schedule-detection) or run `php artisan correlateops:signals`. Each run visits up to 20 monitors in least recently checked order. Event and heartbeat rules read at most 250 candidates per rule, including rechecks. [Storage rules](#catching-up-safely) use their own retention scan limits. Repeat to drain a backlog. Exception processing is reported separately. Monitor checks and new matches count per rule, so one event can contribute to several rules. Matches include recovered late events and generated health alerts. Openings, updates and cooldown suppressions are counted per window.
5. Investigate from **Alerts**. Each rule version uses fixed UTC windows of 1–1,440 minutes aligned to the Unix epoch. Counts reset at window boundaries. An open or acknowledged Alert updates with further matches in its window. Cooldown suppresses new openings across windows until the next eligible match. A nonzero auto-resolve interval closes quiet Alerts once the interval has passed since both opening and the last matching event. For **Storage health**, **Capture failures** and **Missing custom event**, choose **On first healthy check** to close the alert as soon as detection confirms recovery. The **Window** setting still governs detection. Choose **Off** to resolve manually. Without JavaScript, enter zero for off or any positive whole number up to 10,080 for the first healthy check. Existing positive values are preserved on an unchanged save. Zero disables cooldown.

### Create a rule from a report

Choose a report with results. For a narrower rule, select a method or driver, or open a group before choosing **Create rule from this report** above the results table.

| Report | From the list | From a group |
| --- | --- | --- |
| Slow HTTP requests | Selected method across all routes | Method and exact route template, such as `QUERY orders/{order}` |
| Slow queries | Selected database driver | All sources for the selected driver, even on a source detail |
| Outgoing HTTP → Failures | Selected method across all failures | Method and exact status code or `connection` |
| Outgoing HTTP → Slow responses | Selected method across all slow responses | Method and exact status code |
| Jobs → Failed jobs | All job classes | One class across all exception types |
| Jobs → Slow attempts | All job classes | One class across all outcomes, including releases and retries |

1. Select **Create rule from this report**. Without a method or driver filter, a list covers all captured events on that tab.
2. Check the conditions and initial counts in **New rule**. For example, a rule started from `QUERY 503` on **Failures** counts every captured outgoing `QUERY` response with that status. On **Slow responses** it counts only captured slow responses with that method and status.
3. Give the rule a name. The report period sets **Look back** for the preview. The rule starts with one occurrence in a ten-minute window. Adjust **Occurrences**, **Window** and any other conditions, then select **Preview matches**. A qualifying window meets the occurrence threshold. The preview checks at most the newest 1,000 retained events of that kind in this period, before cooldown.
4. Leave channels unchecked for dashboard-only alerts or choose a [configured destination](#send-alert-notifications). Select **Create rule**, review the disabled rule, then **Enable**. Only newly stored events count after activation. A queued event captured earlier can count if the worker stores it after you enable the rule. [Run the scheduler](#schedule-detection) for automatic checks.

The report's capture threshold, sorting, source label and SQL are never copied into the rule. A source filter can make the report count smaller than the preview. If a route template or job class is unknown, the group has no shortcut. Use the list to monitor a broader scope. Refresh and rule-list pagination keep the original suggestion. Group links use a retained event. If a link says **Report unavailable**, reopen the report to choose a current result.

### Check a missing heartbeat

**Missing custom event** uses the time the event occurred. A delayed write can still count if the heartbeat is recent enough. The detector ignores invalid calendar dates and times later than its current UTC second, including on recovery. Fractions within the current second count. Keep the producer, worker and scheduler clocks in sync.

The detector discards a saved last activity that is malformed or ahead of its clock. The deadline runs from activation or the latest verified activity, whichever is later. An overdue rule can open an Alert even if a future heartbeat is stored. The normal scan revisits up to 100 older candidates per pass. Once the clock catches up, a retained heartbeat can qualify on a later pass if it is still within the interval.

**Check incomplete · Heartbeat status unknown** can appear during a backlog or after a clock rollback. Let scheduled detection catch up and check the clocks. A damaged activation time also prevents a decision. If the stored start time is invalid, review pending work and open Alerts before [disabling and re-enabling the rule](#edit-a-monitor-safely) to start a new evaluation. An existing Alert stays open until a recent heartbeat confirms recovery on its rule version with auto-resolve enabled or an operator resolves it.

### Edit a monitor safely

Open **Alert rules → Edit rule**. Saving unchanged settings shows **No changes to save**. The rule keeps its version, waiting events, running counts, last evaluation and cooldown. No entry is added to **Recent changes**. The form still checks the saved version and selected channels. If another administrator has changed the rule, reload it before editing again.

Before changing an enabled monitor, check **events waiting** and **Alert history**. The count shows up to 250+ candidates before filters. It can change while the editor is open. Zero cannot rule out a late commit with an earlier ID. Let [detection](#schedule-detection) catch up first if those events matter.

Select **Restart evaluation if I save changes** and then **Save changes**. Even a rename or a description, channel or threshold change starts a new version and clears cooldown. Event monitors skip events at or below the new starting ID. Capture and storage monitors check current health. Switching to or from an event monitor also requires confirmation. Leave the checkbox clear to prevent a restart. Validation errors and missing confirmation appear in the form. A stale version opens a conflict page. Reload the current rule before reapplying your edits.

**Disable** stops checks and automatic resolution. You can edit a disabled monitor before enabling it again. Re-enabling starts a fresh evaluation. Open and acknowledged alerts from earlier evaluations retain their evidence and need manual resolution. After a successful save, enable or disable, the dashboard returns to the rule on its current page.

### Investigate a missing alert

1. Check **Capture health → Signal detection**. The latest run and last successful run need a shared cache. A recent run can leave work for other rules or for the next batch. A skipped exception or unavailable monitor needs [repair](#recover-from-partial-detection). Check the worker too if you use queued storage.
2. Open **Alert rules**. The waiting count covers new stored events of that kind before filters and stops at 250+. The age is the earliest occurrence among the first 251 candidates by ID. The package cannot count requests that never reached storage. Compare the last check with the last batch. Idle checks preserve the previous decision.
3. Compare new and rechecked events, matches, windows and the busiest window. Window totals include earlier contributions. A threshold of five misses if three queries land in one window and two in the next. Five in a single window can open an alert. The displayed times include the host timezone’s UTC offset at each boundary. An existing alert can update without another notification. Cooldown can suppress a new alert.
4. Follow **Alert history** for attempts, cancellation and delivery results. **View current rule and evaluation** returns to the current rule, which may have changed since opening. **Capture health → Notifications** identifies paused work and the oldest due delivery.

Forward progress uses the rule’s service, environment and event kind. A separate backward pass revisits up to 100 older IDs of that kind per check, working down to activation before restarting. Previously linked events cannot contribute twice to the same rule version. A delayed commit can take a full pass to appear. The waiting count excludes this background work. Keep writes short and retain data long enough for both passes. A row deleted before discovery cannot be recovered.

The scheduler and monitoring database must be operational for health checks. [Local loss alerts](docs/reporting.md#local-loss-alerts) require a separate metrics cache. Use the same monitoring connection name for producers, workers and detection. If a counter disappears, **Check incomplete** can keep a known loss open. Check the cache and verify capture before resolving the alert. A complete database or scheduler outage needs independent supervision.

Before rolling back these migrations, pause pruning, detection and notification schedules, disable monitor rules and preserve any history you need. Roll back the window table first. This discards stored window ends, leaving the older group protection described above. Rolling back the monitor migration removes monitor settings and per-channel delivery history. Existing Alerts retain their evidence. Restore the monitor settings from a backup or create replacement rules with new names after reinstalling.

### Choose notification channels

Configure destinations only in the host environment or secret store. Each channel has one destination per host configuration. The rule editor shows which environment variables to set or check under each unavailable channel. It never displays their values. For email, set `CORRELATEOPS_ALERT_EMAIL` to one recipient even if Laravel’s `MAIL_*` settings already work. If an earlier published configuration overrides these keys, merge the new entries from `config/correlateops.php`. Refresh cached configuration and restart long-lived processes.

| Channel | Host settings |
| --- | --- |
| Email | `CORRELATEOPS_ALERT_EMAIL` for one recipient. Configure Laravel's default mailer, sender and a transport timeout shorter than 60 seconds. |
| Slack | `CORRELATEOPS_ALERT_SLACK_URL` for a [Slack incoming webhook](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/) on `hooks.slack.com` |
| Discord | `CORRELATEOPS_ALERT_DISCORD_URL` for a [Discord webhook](https://docs.discord.com/developers/resources/webhook) on `discord.com` |
| Telegram | `CORRELATEOPS_ALERT_TELEGRAM_TOKEN` and `CORRELATEOPS_ALERT_TELEGRAM_CHAT_ID` for [sendMessage](https://core.telegram.org/bots/api#sendmessage) |
| Signed webhook | Use the [signed webhook settings](#send-alert-notifications) below. Install the original outbox for repeated exception Signals as enabling the webhook also applies to them. |

Enable the [package schedule](#schedule-detection) or schedule delivery yourself. Check `php artisan correlateops:notify --status` without sending. The rule form, Capture health and status output flag a log or array mailer, a missing default sender and an unset or unsuitable SMTP timeout. They inspect configuration only. Configure a positive timeout well below the 60-second lease and check total delivery time for custom or failover transports. No probe reaches the mail service. Email acceptance confirms handoff to Laravel’s mailer. Check the provider for inbox delivery.

The sender shares its ten-message limit across queues. Each monitor channel has independent attempts. If a selected destination is unavailable at opening, that channel fails immediately. Removing a destination later pauses existing messages until it returns or they expire after 24 hours. Only the original destination can receive pending work. A different destination at dispatch fails the message permanently. Refresh cached configuration and restart long-lived processes together to avoid mismatches. Paused, expired and changed counts are subsets of the stored totals. Acknowledging or resolving cancels due deliveries before sending. In-flight delivery can finish, and a crash after acceptance can cause duplicates. The dashboard shows each outcome. Host-wide mail redirection settings also apply. Chat and email notifications include the monitor category. External messages include service, environment, severity, count and the public Alert identifier. Rule text and captured payloads stay local.

Email includes a responsive HTML version and plain text. The opening time uses the host timezone and UTC offset. Set Laravel’s `APP_URL` to the site root that responders can reach, including any deployment subdirectory. With the dashboard enabled, **View alert** opens the protected alert page and preserves the destination through sign-in. The link is omitted for unsupported URLs, including URLs containing credentials, query strings or fragments.

**Sender configuration** means a delivery attempt failed after the channel was verified. Check that the PHP process running `correlateops:notify` has the cURL extension enabled. This delivery is final. Check the sender before the next Alert opens.

**Delivery paused** means the original destination is currently unavailable. Restore the original settings before expiry. **Destination changed** means a configured destination differs from the original. If the message is still pending, restore the original settings before the next attempt. Once the sender marks it failed, the decision is final. For email, compare `CORRELATEOPS_ALERT_EMAIL` in the processes opening and delivering Alerts. For signed webhooks, compare `CORRELATEOPS_ALERT_WEBHOOK_URL`. Refresh cached configuration and restart a long-running `schedule:work` if it inherited older settings.

## Send Alert notifications

The optional signed webhook sends an HTTPS request when a repeated exception Alert opens or a monitor rule explicitly selects it. It works with a self-hosted receiver. It is disabled by default and independent of remote event reporting. Existing Alerts, later matches, acknowledgements and resolutions do not queue messages.

### Set up delivery

1. [Install Alerts](#manage-local-alerts) and publish the outbox migration. Run it on the monitoring connection before enabling notifications. For a separate database, [change both the connection and the migration path](#separate-monitoring-database).

```sh
php artisan vendor:publish --tag=correlateops-notification-migrations
php artisan migrate --path=database/migrations/2026_12_15_000004_create_correlateops_outbox_table.php
```

2. Set `CORRELATEOPS_ALERT_WEBHOOK_SECRET` in your secret store and share it with the receiver. Use a new random value of 32 to 512 bytes, for example the output of `openssl rand -hex 32`. Configure a dedicated HTTPS URL with a hostname, optional port and simple path. Leave credentials, query strings and fragments out of the URL.

```dotenv
CORRELATEOPS_ALERT_WEBHOOK_URL=https://monitor.example.org/hooks/alerts
CORRELATEOPS_ALERT_WEBHOOK_ENABLED=true
```

3. Rebuild cached configuration with `php artisan config:cache` if used and restart long-lived processes. Run `php artisan correlateops:notify --status` to validate settings and inspect counts for this service and environment. This check makes no HTTP requests.
4. Check the [scheduler](#schedule-detection). The package schedule includes both commands. If you manage your own schedule, include the sender after detection.

The detector stores the opening severity and occurrence count with the Alert in one transaction. The sender runs separately and needs no queue worker. Turning off event capture alone does not stop scheduled processing of stored data.

### Repair a missed webhook

| Condition at a repeated exception Alert opening | Result | Operator action |
| --- | --- | --- |
| Webhook disabled | The Alert opens without a delivery record. | Enable delivery for future openings if needed. |
| Enabled with a valid URL and signing secret | A pending delivery is bound to the URL. | Run the sender on schedule. |
| Enabled with invalid settings | The Alert, evidence and a failed delivery are saved together. No destination is stored and no attempt is made. | Repair settings for new Alerts. Review the missed Alert in the dashboard. |
| Required outbox missing or a write fails | The affected transaction rolls back. | Repair the installation or storage, then rerun `php artisan correlateops:signals`. |

For a configuration failure, `correlateops:signals` exits with status 1 and reports the number of failed opening webhooks in that batch. The previous successful detection time stays in place. Other groups and independent monitors can still progress. A later run with no new failures can succeed even while the settings need repair. Check the stored delivery outcomes in **Capture health**.

Run `php artisan correlateops:doctor` and `php artisan correlateops:notify --status` to identify the affected setting without sending anything. Fix the URL or signing secret, rebuild cached configuration if used and restart long-running schedulers and workers. Run both checks again. Failed openings stay in history until pruning. Fixing the configuration cannot replay them. A previously verified, paused message can resume only for its original URL before expiry.

### Receiver contract

The receiver gets a JSON POST with the following fields. The Alert ID identifies the dashboard record at `/correlateops/alerts/{alert_id}` under the default path. No rule names, raw evidence, exception text or admin details are sent.

```json
{
  "type": "alert.opened",
  "alert_id": "01912345-1234-7123-8123-123456789012",
  "service": "checkout",
  "environment": "production",
  "severity": "critical",
  "occurrences": 10,
  "opened_at": "2026-12-15T12:15:00.000000Z"
}
```

Verify `X-CorrelateOps-Signature` using the shared secret, the exact `X-CorrelateOps-Timestamp` header in Unix seconds and the original request body. For example, a Laravel receiver can check the signature before handling the message.

```php
$timestamp = (string) $request->header('X-CorrelateOps-Timestamp');
abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300, 401);
$expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);
abort_unless(hash_equals($expected, (string) $request->header('X-CorrelateOps-Signature')), 401);
```

Deduplicate by the signed `alert_id` for at least 24 hours. It also appears in `Idempotency-Key`. Return a small 2xx response after accepting the message, including for a duplicate. A worker can lose its response after the receiver accepts the request. Retries reuse the body and ID and sign each attempt with the current timestamp.

### Retries, monitoring and rollback

- Each run processes at most ten due rows. A request has a 500 ms connection timeout and a two-second overall timeout. The sender reserves an attempt for 60 seconds so another run can recover interrupted work.
- Selected connection failures and HTTP 408, 429, 500, 502, 503 and 504 can retry. The minimum delays are 5, 30 and 120 seconds with up to 20% jitter. HTTP 429 and 503 can extend the delay with `Retry-After`. The next scheduled run after the delay makes the attempt. There are at most four attempts within 24 hours. Redirects are never followed.
- Open an Alert to see its notification state and attempt count. Accepted means the receiver returned 2xx. The command exits unsuccessfully for new terminal failures. Check `--status` for stored totals. When an Alert has already been acknowledged or resolved, the next due attempt is cancelled. A request already in flight can still finish.
- For the original repeated exception queue, setting `CORRELATEOPS_ALERT_WEBHOOK_ENABLED=false` and refreshing configuration stops new messages and pauses delivery. Pending work still expires. Changing the URL causes queued work for the previous URL to fail without sending it to the new destination. Coordinate secret rotation with the receiver. Only the URL hash is stored for destination matching.
- Pruning an Alert also removes its notification record. To uninstall, disable the channel, refresh configuration, remove the sender schedule and let running commands finish. Roll back the notification migration before Alerts. This permanently deletes pending work and notification history while preserving Alerts.

## Manage local Incidents

[Enable the dashboard](#enable-the-dashboard) and [install Alerts](#manage-local-alerts) first. Publish the optional migration and run it on the monitoring connection. For a separate database, [change both the connection and the migration path](#separate-monitoring-database).

```sh
php artisan vendor:publish --tag=correlateops-incident-migrations
php artisan migrate --path=database/migrations/2026_12_15_000005_create_correlateops_incidents_tables.php
```

If routes are cached, run `php artisan route:cache`. Restart long-lived processes. This adds the **Incidents** section at `/correlateops/incidents` under the default dashboard path. No new schedule, queue worker or notification destination is required.

### Declare and investigate

1. Select an Alert with status **Open** or **Acknowledged** and choose **Declare incident**. Enter a title of up to 120 characters, summarize the impact and select the Incident severity. Each Alert can be the source of one Incident. The source Alert keeps its own severity, acknowledgement and resolution.
2. Select **Assign to me** to take ownership. An Incident starts unassigned. Its owner can release it with a reason. Another dashboard admin can take over, including after the previous account is revoked. All dashboard admins can respond for the configured service and application environment. Ownership records responsibility without changing access.
3. **Acknowledge incident** is available once during declaration or investigation. **Start investigation** moves the response forward independently of acknowledgement. Use **Add note** to record findings. The timeline shows the dashboard admin and local time with the UTC offset for each change. Refresh before resubmitting if another responder changed the record.
4. Open **Evidence** to see the events counted when the Incident was declared. Later matches appear on the linked Alert. Use **Start mitigation** to record the intervention and **Start monitoring** to explain what changed.
5. From monitoring, enter a resolution summary, a recovery assessment and one supporting Event ID. Select a recent Event or paste its 32-character ID from **Events**. The package checks that the Event is retained in the same service and environment and has a valid timestamp through the current UTC second. It checks again when you submit. If the time is invalid or ahead of the dashboard, choose another Event or wait for the clock to catch up. The form keeps your draft. The responder decides whether the Event supports recovery. Choose **Resolve incident**, then review the source Alert separately.

**Time unavailable** means the dashboard cannot confirm a recorded time. The Event ID and original evidence links remain available while the record is retained. You can still follow the link or continue through the execution timeline. An invalid timestamp cannot verify recovery. Existing resolutions and assessments stay unchanged.

During declaration or investigation, **Cancel incident** ends the response with a reason. Cancelled Incidents are read-only. A resolved Incident can only be [reviewed and closed](#review-and-close-incidents) when the optional review migration is installed. Their source Alerts remain linked. If the source Alert is still open, it can still generate a pending notification. Acknowledge or resolve the Alert itself to stop delivery of a pending opening notification.

Keep secrets, personal data and raw request or exception details out of Incident text. Summaries, notes, reasons and assessments are limited to 500 characters each. They are stored locally and visible to all dashboard admins. The dashboard displays current admin email addresses and labels revoked accounts as former admins. Incident text is excluded from Alert webhooks.

When an incident action fails validation, the dashboard focuses the field and explains what to correct beside it. Only screened entries for that action appear again in the response. For example, an invalid recovery Event ID leaves the resolution summary and assessment available to edit. A rejected credential paste is cleared. If the error concerns the whole action, follow the summary instead. Rules and incidents warn before leaving unsaved edits when the browser supports it. Drafts are not stored in local or session storage. If another operator changed the record, review the latest version before submitting again.

The dashboard rejects recognizable credentials in operator text and removes unsafe fields from drafts. It can miss personal data, unfamiliar keys and secrets without labels. It masks recognizable credentials in previous narrative fields with `[removed]` on display. The original records remain stored. Follow the [data inventory and exposure guidance](docs/data-inventory.md) if a secret entered monitoring data.

### Incident retention and rollback

Pruning protects the source Signal and its events throughout the investigation, even after the Alert is resolved. After resolution or cancellation, it protects the evidence for at least the configured retention period measured from that action. The same minimum applies to the selected recovery Event and its Signal, if any. An active Incident can hold evidence indefinitely.

After this period the Incident and its timeline are removed when the source Alert is pruned. Other open Alerts on the same Signal can delay removal. A recovery Event can expire separately after its retention period. Its ID, kind, timestamp and release stay on the Incident until the Incident is removed.

To uninstall, pause pruning and dashboard changes, then roll back the Incidents migration before Alerts. Rollback permanently deletes `correlateops_incidents` and `correlateops_incident_timeline` and removes their evidence protection. It leaves Alerts, Signals, Events, dashboard accounts and notification records intact.

## Review and close Incidents

Install [local Incidents](#manage-local-incidents) first. Publish the optional review migration in the Laravel application. Use the same monitoring database. For a separate database, [change both the connection and the migration path](#separate-monitoring-database).

```sh
php artisan vendor:publish --tag=correlateops-review-migrations
php artisan migrate --path=database/migrations/2026_12_16_000000_create_correlateops_incident_reviews_table.php
```

If routes are cached, run `php artisan route:cache`. Restart long-lived processes. Existing resolved Incidents with a saved resolution and recovery reference are eligible. Without the migration, the existing workflow ends at resolution.

1. Open **Incidents → Resolved**, select an Incident and choose **Review**. Check the recovery assessment, timeline and evidence.
2. Describe the root cause and lessons learned. If the cause remains uncertain, say what you know and what you could not verify.
3. Choose **No further work required** and explain why, or **Handed off to a dashboard admin** and describe the remaining actions. For a handoff, enter an active dashboard admin’s email and a tracking reference of up to 120 characters. The reference is plain text. Arrange the handoff yourself. The package does not contact the owner, create tasks or access a tracker.
4. Explain why no known work blocks closure. If a blocker remains, leave the Incident resolved. Choose **Close incident** once the review is complete. Any signed-in dashboard admin can close the Incident and becomes the accountable reviewer. The original Incident owner stays unchanged.

Each narrative field allows up to 500 characters. Keep credentials, raw evidence and private details out of the text. All dashboard admins for the service and environment can read the review. The dashboard stores admin IDs, displays their current email addresses and labels revoked accounts as former admins. No review data is sent to webhooks.

**Closed** Incidents are read-only. The review, status and timeline entry are saved together. A stale or duplicate submission cannot replace a saved review. The source Alert and original resolution stay unchanged. Closing restarts the minimum evidence retention period from the closure time. Waiting for review does not delay normal pruning of resolved Incidents. Pruning an Incident also removes its review.

### Find incident follow-ups

Open **Incidents → Follow-ups** to see retained work handed off in closure reviews for the current service and environment. The list shows up to 20 entries per page, newest closure first. It includes the incident title, work summary, recipient, tracking reference and closure time. Focus or hover over the relative time for the exact time in the application timezone.

Select the incident title to open its read-only **Review**. Switch to **Timeline** or **Evidence** to investigate. **← Follow-ups** returns to the same list page. The recipient can differ from the incident owner. A revoked recipient appears as **Former admin**.

Use the reference to check progress with your team. The list records the handoff at closure and has no completion status. Reviews that require no further work remain under **Closed**. The tab uses the existing optional review migration and disappears if it is absent. Normal incident retention applies.

### Roll back incident reviews

To roll back, pause pruning and dashboard changes and roll back the review migration before the Incidents migration. Rollback permanently deletes reviews and closure timeline entries, restores affected Incidents to **Resolved** and restores their original resolution timestamps for retention.

## Connect to a remote Event Source

Follow this guide to register, connect a service and verify its first events. Start in a development environment with disposable data. If you already have a working Event Source and its token, skip to [installing the SDK](#4-install-the-sdk).

## 1. Register and join your organization

CorrelateOps currently uses invitations. If you have no invitation, ask the organization administrator to open **Members → Invite member**, enter your email and select **Send invitation**. For a first organization, ask the platform operator to arrange owner access.

1. Open the complete link in the invitation email. Check the organization and email address.
2. For a new account, enter a display name, create a password of at least 12 characters, confirm it and select **Register and join**.
3. For an existing account, sign in with the invited email and select **Accept invitation**. If the wrong account is open, sign out and reopen the invitation.
4. Select the intended organization in the workspace. Returning members can sign in directly at `/login`.

Ask your administrator for access to the project, application and environment, permission to issue Event Sources, and permission to read events. If your role cannot create these resources, the administrator can prepare them for you.

## 2. Choose where events belong

Reuse existing resources wherever possible. The **application** here is a CorrelateOps record representing your existing Laravel service. Your Laravel code stays in your project.

| Where to go | Action | Example values |
| --- | --- | --- |
| **Projects** | Select **Create project** | Name `Store`, slug `store` |
| Open **Store** | Select **Create application** | Name `Checkout API`, slug `checkout-api`, criticality `medium` |
| Open **Checkout API** | Select **Create environment** | Name `Local`, slug `local`, type `development` |

Keep production separate. The credential you issue next determines which organization, project, application and environment receive the events.

## 3. Issue a credential

1. Open **Event sources → Create event source**.
2. Choose the project, application and environment from step 2. Select **Continue**.
3. Give this installation a recognizable name such as `Checkout laptop` and select **Issue event source**.
4. Save the **Bearer token** in your secret store immediately. It appears once. Confirm that you saved it and select **Done**.
5. Open that source from **Event sources**. Keep the **Laravel PHP SDK** section open for its configuration and connection check.

Use the token beginning with `esc_` exactly as issued, without a `Bearer ` prefix. Keep it out of source control, browser code, screenshots and support requests. If you lose it, arrange a replacement source and revoke the obsolete credential.

## 4. Install the SDK

From the directory containing your Laravel application's `artisan` and `composer.json`, check the PHP runtime that will run your application.

```sh
php -v
php --ri curl
php artisan --version
composer --version
```

You need PHP 8.2+ for Laravel 12 or PHP 8.3+ for Laravel 13, the PHP cURL extension, Composer and Laravel's standard exception handler. Check the web and worker runtimes as well. If PHP reports that cURL is missing, enable it for that PHP installation before continuing.

Use the same Composer package for local and remote reporting. Install it from Packagist and check Laravel package discovery.

```sh
composer require correlateops/laravel-php
composer show correlateops/laravel-php
php artisan list | grep correlateops
```

Laravel discovers the provider automatically. Look for `correlateops:test` and `correlateops:stats`. If package discovery is disabled, register `CorrelateOps\LaravelPhp\CorrelateOpsServiceProvider::class` in `bootstrap/providers.php`.

## 5. Configure the Laravel application

Copy the settings from the source details page into your **Laravel application's** local `.env` or deployment secret store. Replace the token placeholder and use a stable service identifier. Keep only one entry per setting.

```dotenv
CORRELATEOPS_DRIVER=remote
CORRELATEOPS_ENABLED=true
CORRELATEOPS_ENDPOINT=https://ops.example.com/api/v1/organizations/<organization-uuid>/events
CORRELATEOPS_TOKEN=<one-time-event-source-token>
CORRELATEOPS_SERVICE=checkout-api
CORRELATEOPS_DELIVERY=sync
```

Use the organization UUID shown in the copied endpoint. Keep the final `/events` even for batches. The SDK appends `/batch` when needed. Optionally add `CORRELATEOPS_RELEASE=1.0.0` to identify a deployment.

### Local HTTP without a certificate

If CorrelateOps is running at `http://localhost:8080` on the same machine as PHP, replace the endpoint above and add the opt-in flag.

```dotenv
CORRELATEOPS_ENDPOINT=http://127.0.0.1:8080/api/v1/organizations/<organization-uuid>/events
CORRELATEOPS_ALLOW_LOCAL_HTTP=true
```

Only `localhost`, `127.0.0.1` and `[::1]` allow HTTP with this flag. HTTP sends the token and event data in clear text. Use a disposable development credential. For deployment, use HTTPS and remove the flag. The SDK never downgrades HTTPS automatically.

**Docker users** should check connectivity from the PHP container. Its localhost normally points to the container itself. On Linux, a disposable CLI container with host networking can reach the host's published port 8080. Otherwise use a trusted HTTPS endpoint accessible from the container. Docker service names, LAN addresses and `host.docker.internal` require HTTPS.

## 6. Verify the connection

```sh
php artisan config:clear
php artisan correlateops:test
```

For deployments using cached configuration, rebuild with `php artisan config:cache` and restart long-lived workers after changes.

The command sends a real test event synchronously. Success means the platform returned HTTP 202. On the source details page select **Check connection** and look for **New SDK test received** or an updated **Last SDK test received** timestamp. Open **Events** and check the same environment. The diagnostic has type `custom.operational_event` and marker `sdk_test=laravelphp`.

## 7. Check automatic reporting

Reportable exceptions and terminal failed jobs are enabled with the SDK. Ordinary log writes require opt-in. To test info messages and more severe levels, add these settings and clear or rebuild cached configuration.

```dotenv
CORRELATEOPS_CAPTURE_LOGS=true
CORRELATEOPS_LOG_LEVEL=info
```

In a local development copy only, add this temporary route to `routes/web.php`. Use a private local server and remove the route after the check.

```php
if (app()->environment('local')) {
    \Illuminate\Support\Facades\Route::get('/ops-check', function () {
        logger()->info('Local log check');
        report(new \RuntimeException('Local exception check'));

        return 'Check the Events page';
    });
}
```

Visit `/ops-check` once **on your Laravel site**. In CorrelateOps, open **Events** and filter by the development environment. Expect an informational `custom.operational_event` with `sdk_kind=log` and an `application.error`. Open each row to inspect the service and source. An omitted severity appears as **Not provided**. Raw messages, exception arguments and arbitrary log context stay local.

Use a web request for this check. Development tools such as Collision can wrap the console exception handler. Set the log threshold back to `warning` or turn off log capture after testing.

## 8. Choose delivery and additional collectors

Synchronous mode sends during the calling request or job. Each report can add up to the SDK's 750 ms HTTP timeout. For background delivery, use the [encrypted queue instructions](docs/reporting.md#optional-encrypted-database-queue) to provision a separate database connection, jobs table and reserved queue. Start the dedicated worker and verify with the temporary route. The connection test always sends directly.

For a controlled queue check, pause the dedicated worker in development, trigger the route once and check that jobs accumulate. Resume the worker and confirm that the queue drains and events appear. Keep the encryption key and destination consistent between the web and worker processes.

| Optional feature | Configuration or example |
| --- | --- |
| Named business events | [Allow specific fields and inject the client](docs/reporting.md#custom-application-events) |
| Submit multiple events together | [Send an explicit batch](docs/reporting.md#explicit-batches) |
| Request and query timing | [Slow requests](docs/reporting.md#slow-incoming-http-requests) and [slow queries](docs/reporting.md#slow-database-queries) |
| External calls and workers | [Failed HTTP calls](docs/reporting.md#failed-outgoing-http-requests) and [slow jobs](docs/reporting.md#slow-queue-jobs) |
| High traffic | [Sampling and shared limits](docs/reporting.md#sampling-and-per-minute-limits) |
| Delivery health | [Configure a metrics store and run the stats command](docs/reporting.md#optional-delivery-monitoring) |

## 9. Troubleshoot or disconnect

| Symptom | What to check |
| --- | --- |
| Artisan commands are missing | Check the installed package and provider discovery. Run `composer dump-autoload` and `php artisan package:discover`. |
| Endpoint rejected | Copy the complete URL again, remove any trailing slash and check the local HTTP setting. Rebuild cached configuration. |
| Connection or TLS failure | Confirm the address, port and certificate trust from the PHP runtime. The SDK does not follow redirects. |
| Credential rejected | Verify that the token belongs to this organization and its source is active. Check for extra whitespace and outdated worker settings. |
| Test succeeded but the list looks empty | Check the selected organization, filters and event read permission. Check the source receipt timestamp. |
| Test succeeds but automatic events are missing | Check capture flags, log level, exclusions, sampling and the queue worker. A successful test does not exercise the worker. |
| Ready to disconnect | Set `CORRELATEOPS_ENABLED=false`, refresh configuration and restart workers. Revoke the source credential. Remove the token from your secrets and run `composer remove correlateops/laravel-php` if uninstalling. |

For a planned migration, drain queued reports before disabling the SDK. If a token was exposed, revoke it immediately.
