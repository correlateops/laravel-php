# Upgrade an existing Laravel application

Check the [release notes](../CHANGELOG.md) for supported starting versions and persistent formats before changing the package. Keep the application's Composer lockfile with the deployment artifact and retain the previous artifact for rollback. The package name is `correlateops/laravel-php`, the namespace is `CorrelateOps\LaravelPhp` and Laravel discovers the service provider.

## Check the starting state

The upgrade rehearsal starts with eight creation migrations, integer keys, the original private settings and the same Laravel major. The storage suite also checks a seven-migration SQLite layout. See [the schema baseline](../INSTALL.md#local-database-schema) for required keys and constraints. A compatible layout can have missing performance indexes. Review those separately. A database with string primary keys, unknown history, edited migration contents, conflicting copies or incomplete DDL needs a migration plan specific to that database. Stop before applying changes.

| Feature | Host requirement |
| --- | --- |
| Local capture | A supported Laravel connection shared across producers and workers, with read access to settings and write access for dashboard changes |
| Dashboard | Application key, persistent sessions and cache, an independent administrator and a protected route |
| Detection, notifications and scheduled pruning | A running Laravel scheduler or equivalent command runner and a working shared lock store when multiple instances run |
| Alert email | An explicit recipient, sender and working delivery mailer. Other channels need their own configured destinations |
| Queued local storage | An isolated database jobs table or Redis queue, stable encryption keys, matching destination and dedicated worker |
| Optional remote driver | An explicitly configured destination and credential. Its encrypted queue has separate [requirements](reporting.md#optional-encrypted-database-queue) |

1. Inventory service, environment, database connection, table prefix, dashboard path and settings revision. Pin the old service name before renaming the application. Record a known Event ID, an alert link, active counts, monitor cursors, queue depth and pending deliveries.
2. Pause package schedules and upstream producers for the maintenance window. [Drain queued work](../INSTALL.md#drain-the-local-queue) under the original configuration before changing destinations, keys or queue names. Preserve pending and failed work. Keep live notification senders paused throughout the rehearsal.
3. Retain the previous code, published files, configuration, keys and any earlier private settings including lock files. Make the old directory available to the installation process during the [one-time import](../INSTALL.md#keep-settings-across-releases). Take a consistent backup of the selected database and migration ledger. Verify restoration on an isolated copy with private cache, jobs, files and simulated transports. Include host tables when they share the database.
4. Build and validate the candidate with the host's resolved dependencies and deploy to one offline instance. Keep the same framework major during this rehearsal. Run the following in the host directory before ordinary host migrations can pick up published package files.

```sh
php artisan config:clear
php artisan route:clear
php artisan correlateops:install --plan
```

## Apply the selected topology

The full installer chooses the connection from the effective configuration. Check the printed connection and database driver against the host. Review pending files and the migration history before continuing. Use one deployment process.

| Topology | Confirm the migration location | Inspect the ledger |
| --- | --- | --- |
| Default connection | `database/migrations` | `php artisan migrate:status --path=database/migrations` |
| Separate connection named monitor | `CORRELATEOPS_CONNECTION=monitor` and `database/correlateops` | `php artisan migrate:status --database=monitor --path=database/correlateops` |

For **either full local installation** use the following commands. For a reviewed unattended upgrade append `--force --no-interaction` to the upgrade command. It does not create an administrator or change scheduling preferences.

```sh
php artisan correlateops:install --upgrade
php artisan correlateops:install --plan
php artisan correlateops:test
```

Expect five pending migrations from the eight-migration baseline, six from the seven-migration SQLite fixture, three from ten migrations, two after execution links or just one after retention scans. Expect zero after application. The additions cover evidence windows, detection progress and failures, execution links, retention scans and `correlateops_settings`. Run the installer for each scope that has earlier private settings, even if the table already exists. Plan for index creation and possible write locks on large tables. Existing history is retained. The installer leaves existing files intact and accepts a consistent LF or CRLF conversion. A retry should leave the same IDs and migration records.

**Partial installation.** The full installer completes all features. To stay partial, use only the relevant [Signals](../INSTALL.md#detect-recurring-exceptions) and [monitor](../INSTALL.md#configure-monitor-rules) publish tags and file-specific migration commands. For a separate connection substitute `database/correlateops/` and add `--database=monitor`. Review [earlier published copies](../INSTALL.md#earlier-published-copies) before moving anything. Existing Events-only hosts need Settings too. Run [the capture-only upgrade](../INSTALL.md#install-capture-only) with the old files available to import preferences without adding other features. To add [request and job timelines](../INSTALL.md#request-and-job-correlation) independently, apply the `correlateops-execution-migrations` tag and its file after the Events migration. If you have Signals, use [the retention migration](../INSTALL.md#catching-up-safely) to let pruning advance beyond protected pages. Without it, a large held prefix may prevent cleanup. Dropping that table loses the saved positions and the next sweep starts from the beginning.

**Remote-only installation.** Skip the local installer. Keep the existing driver, credential, destination and worker configuration. Check with `php artisan correlateops:doctor`. The remote connection test can send an event, so keep it out of an isolated upgrade rehearsal.

**Mixed versions** — Unlinked events stay readable. A previous producer or storage worker can leave new events without links. A new writer can retry an older table without the missing column. Upgrade storage before resuming producers to avoid missing-column diagnostics in database logs. The package does not infer a past request from timestamps or rewrite old events. Keep the column during application rollback. Removing it also removes the links, and redeploying cannot recreate them.

## Verify and resume

Rebuild only the caches the application uses. Restart the affected workers, scheduler and long-lived web processes through their process manager. Run the following checks after the new code is active.

```sh
php artisan config:cache
php artisan route:cache
php artisan schedule:list
php artisan correlateops:doctor --json
```

Compare the database settings revision, capture choices and time zone on each host. Sign in again, find the known event by ID and follow its alert and incident links. Compare pending work and history. Check `correlateops:doctor --queue` when queues are used. With synthetic data and fake transports on the restored copy, verify a repeated detector run creates no duplicate alert or notification. Resume production in stages. Stop if connection use, failed writes or queue age rises, scope changes, evidence disappears or delivery targets change unexpectedly.

## Signed webhook recovery

Run `php artisan correlateops:notify --status` before restarting detection. It checks settings and local delivery history without sending. [Repair an invalid webhook](../INSTALL.md#repair-a-missed-webhook) before resuming if every opening must reach the receiver. Restart all long-running detectors together. An older detector can still roll back a batch on invalid settings.

With this change, detection saves the repeated exception Alert, its evidence and a failed delivery together when enabled settings are invalid. Exit status 1 reports a partial run. Check the Alert in the dashboard. No destination was verified, so fixing the settings, running detection again or reverting the code cannot replay that delivery. Existing pending deliveries stay bound to the original destination. A storage failure still rolls back the affected transaction. The outbox schema is unchanged.

## Query source compatibility

[Record query sources](../INSTALL.md#investigate-slow-queries) is optional and local. The feature adds no migration or environment variable. Earlier settings load with it off. Existing events keep their original data.

Deploy the new reader to every web process, queue worker and scheduled process before opting in. Older readers reject the additional settings field and can pause capture or pruning. After saving, restart long-running processes and check the revision in **Capture health**. To return to the preceding build, uncheck **Record query sources** with the new dashboard, save and restart the producers. The off setting omits the extra field. Drain queued work and check the other compatibility limits below before rolling back. Stored source labels remain subject to normal retention.

If an older process starts while query sources are on, `php artisan correlateops:doctor` can report both Capture and Settings as unavailable. Keep that process stopped. Use the newer application to turn off the setting. Preserve the private settings file. Saving creates a new revision, even if the choices match an earlier policy. After restarting, compare each producer with the revision **after** the save. Verify capture with a synthetic event in an isolated copy before resuming production.

## Failure detail compatibility

[Record failure details](../INSTALL.md#investigate-a-failure) is a separate local option. Existing settings load with it off. Historical traces use the frames already stored. This change adds no migration, environment variable or backfill.

Deploy the new reader to all web processes, workers and scheduled processes before enabling it. An older reader can reject the extra settings field and pause capture or pruning. After saving, restart long-running processes and check the revision in **Capture health**. Before rolling back, turn off **Record failure details** with the newer dashboard, save, restart producers and drain queued work. Saving with it off omits the additional field. Older dashboards ignore the extra event details.

## Recovery limits

- File-based releases read the original JSON and ignore all subsequent database edits. Keep that private backup for rollback and verify the intended capture and retention choices before restarting old processes. Never allow old and new processes to edit settings concurrently.
- Before any incompatible write, an application-only rollback is a candidate if the old build has been rehearsed with the current schema, published migrations, settings, keys and jobs. Restore the matching cache configuration and restart affected processes. Leave additive tables in place and prevent older code from running scheduled pruning or detection against an unverified layout.
- The job rehearsal covers a local batch and simulated remote reports on specific builds with unchanged keys, destination and settings. The query source rehearsal separately checks a compatible policy after opt-out. Neither establishes that an older worker can read jobs containing newer fields. Drain those jobs with the newer code. Restore a compatible policy before starting older readers and reconcile choices made since the backup.
- If an upgrade stops mid-migration, keep producers and consumers paused. Compare tables, constraints and migration records with the backup. Resolve the specific conflict and rerun the preview. For incompatible writes, recover the compatible application and data together on a verified copy, reconcile later events and already delivered messages, and only then restore service. Avoid whole-batch rollbacks on a shared connection. Never reset a database to upgrade.
