# CorrelateOps for Laravel release notes

## v0.1.2 — 2026-12-24

### Documentation

- Improved the README with clearer installation and onboarding instructions.
- Added a dashboard screenshot using sample monitoring data.
- Added a practical walkthrough for investigating slow HTTP requests and database queries.
- Added PHP, Laravel compatibility and Packagist version badges.
- Added a link to CorrelateOps for Laravel Go.

### Upgrade notes

No database migrations, configuration changes or application code changes are required.

## v0.1.1 — 2026-12-22

- Dashboard preferences now live alongside events in the host database. [Upgrade with the old private settings available](INSTALL.md#keep-settings-across-releases) once for each service, environment and connection. The installer leaves existing files intact. After import, new releases can use a fresh storage directory.
- Local capture requires the Settings table. [Partial installations](INSTALL.md#install-capture-only) can use `php artisan correlateops:install --capture-only` to install or upgrade just Events and Settings. Remote reporting is unchanged.

## v0.1.0 — 2026-12-19

The first release of CorrelateOps for Laravel brings monitoring and incident management into your Laravel application. Local monitoring uses your own database and needs no external account or service.

- Investigate exceptions, slow requests, database queries, outgoing HTTP calls and queue jobs in the [dashboard](INSTALL.md#reading-the-dashboard). Dashboard administrators sign in independently of application users.
- Follow a [request or job timeline](INSTALL.md#request-and-job-correlation) to connect events, inspect evidence and see where a failure occurred.
- [Configure rules](INSTALL.md#configure-monitor-rules) for the conditions you want to detect, choose notification channels and [manage incidents](INSTALL.md#declare-and-investigate) through resolution and follow-up.

Supports Laravel 12 on PHP 8.2+ and Laravel 13 on PHP 8.3+. See the [installation guide](README.md#installation) and [CorrelateOps Community License 1.0](LICENSE).

### Upgrading from a development build

For an existing installation, read the [upgrade procedure](docs/upgrade.md) before changing the package. New installations can skip these steps.

- A full installation now has twelve migrations and seventeen tables. From the eight-migration baseline, apply the additions for evidence expiry and detection locks, detection failure markers, [request and job correlation](INSTALL.md#request-and-job-correlation) and [retention progress](INSTALL.md#catching-up-safely). Review execution index build time on large tables. Hosts with all eleven previous migrations need only the new scan table. Existing links and history stay in place.
- Retention now resumes beyond protected groups. Previews distinguish incomplete scans from empty backlogs. Storage alerts stay open on inconclusive checks. Overview reads live delivery totals and Capture health retains the per-channel explanation.
- Keep the private settings directory and lock files across deploys. Complete unversioned snapshots remain readable. The next explicit save uses a versioned format. Back up the old policy before saving if a rollback is possible. Invalid snapshots pause new capture and pruning.
- Sign in again after deployment. Dashboard sessions now verify the current password. Administrators can [rotate credentials](INSTALL.md#enable-the-dashboard) without replacing the account. Review previously entered sensitive text against the [data inventory](docs/data-inventory.md).
- Rebuild configuration and route caches and restart long-lived processes. Review [notification destinations](INSTALL.md#send-alert-notifications) and pending work before resuming the scheduler. Use `correlateops:doctor --queue` during a drain.

### Monitoring and operational details

- [Create a rule from a report](INSTALL.md#create-a-rule-from-a-report) now covers slow requests, slow queries, outgoing HTTP failures and slow responses, failed jobs and slow attempts. The editor previews the chosen scope and period. Notification channels start unchecked and activation stays separate. No migration or configuration changes are required.

- [Event details](INSTALL.md#inspect-events-and-evidence) keep the originating report or evidence, filters and page through timeline navigation, refresh and sign-in. A stale or unrelated link returns to Events. Incident forms identify the invalid field and keep screened entries for the failed action. Health rules now offer **Off** or **On first healthy check**. Existing rules need no edits, migration or configuration changes.

- [Local loss alerts](docs/reporting.md#local-loss-alerts) isolate capture and storage counters by monitoring connection. A queued write that exhausts its retries triggers only the storage rule. Clearing the cache cannot confirm recovery. `correlateops:stats` keeps aggregate totals. Restart long-lived workers and run detection before resuming traffic so the new counters start from a known baseline.
- [Doctor and Capture health](INSTALL.md#repair-dashboard-routes) now check every dashboard page and action. An incomplete route cache can fail a deployment check that previously passed. The report names the first affected package route and explains how to refresh the cache. Incomplete Settings routes block stale forms before any changes are saved. No new configuration or migration is needed.
- [Verify a first alert](INSTALL.md#verify-your-first-alert) from the setup checklist. A dashboard-only example opens in the existing form. Administrators explicitly create and enable it, then use a fresh test Event ID to check alert evidence. No new configuration, migrations or automatic delivery.
- An invalid enabled [signed webhook](INSTALL.md#repair-a-missed-webhook) now leaves repeated exception Alerts and their evidence available. Detection reports a partial run and records each missed opening as failed. Repair applies to future openings only. Pending messages still require the original destination. No migration or configuration change is needed.
- [Missing-event rules](INSTALL.md#check-a-missing-heartbeat) and [incident recovery](INSTALL.md#declare-and-investigate) ignore invalid dates and times ahead of the current UTC second. Linked evidence remains readable with **Time unavailable**. No migration or configuration change is needed.
- [Exceptions](INSTALL.md#reading-the-dashboard) groups the latest 1,000 exception occurrences in the selected period. A burst of queries, requests or logs can no longer hide a group on this page. Overview still uses the latest 1,000 events across all collectors. No migration or configuration change is needed.
- [Editing a monitor](INSTALL.md#edit-a-monitor-safely) preserves pending events, counts and cooldown when the settings are unchanged. The dashboard asks before restarting an enabled monitor and returns to the rule after saving or toggling it. Earlier alerts keep their evidence and need manual resolution. No migration or configuration change is required.
- [Failure details](INSTALL.md#investigate-a-failure) show the exception, job class and recorded stack trace from the Event ID. Local admins can enable command names and file locations for future events. Upgrade every reader first and [turn off the option before rollback](docs/upgrade.md#failure-detail-compatibility). No migration, new environment variable or fingerprint change is involved.
- [Incidents → Follow-ups](INSTALL.md#find-incident-follow-ups) lists work handed off at closure and links back to each review. It uses existing review storage. No new configuration is needed.
- [Slow queries](INSTALL.md#investigate-slow-queries) can show the application filename and line, group recurring locations and link them to individual events. Local administrators opt in after upgrading all readers. [Turn this option off before rollback](docs/upgrade.md#query-source-compatibility). SQL, bindings and directory names stay out of query events.
- The local driver, dashboard and capture stay enabled by default. Local settings still start with exceptions and failed jobs, synchronous storage and seven days of retention. Automatic pruning, signal scheduling, optional collectors, mail and remote delivery require configuration. No new environment variable is required.
- Concurrent password rehashes respect CLI password changes. A paused producer can still drain previously accepted jobs while capture remains enabled. Evidence pages reflect the number of retained rows, with cumulative signal counts preserved on late arrivals.
- The storage preview and pruner share evidence protection. Monitor evaluation revisits late commits in bounded batches. Invalid stored rules are isolated. Review partial detector results and use [targeted recovery](INSTALL.md#recover-from-partial-detection) after fixing the cause.
- New local events can share a request or job attempt timeline. Older events stay unlinked. Encrypted local storage keeps the producer's execution ID when both ends run this version. Host job payloads, notifications and remote event formats are unchanged.
- Investigation keeps list filters through sign-in, offers exact Event ID lookup and paginates evidence. Charts have interval tables. Settings shows recent management actions on a best-effort basis.
- Rule guidance and overview links now use shared collector definitions. Batched evidence linking reduces statements while retaining original counts. Publication checks tolerate LF and CRLF copies of an otherwise identical migration.
- Host applications resolve dependencies using their own lockfile. The Composer name, namespace, discovery provider, stored kind names and queue class names remain unchanged.

For installation see [the quick start](README.md). For offboarding see [disablement and removal](docs/uninstall.md).
