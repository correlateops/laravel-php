# Disable or remove CorrelateOps

Each step changes a different part of a local installation. Stop at the level you need. Preserve the package, settings and database until pending work has been accounted for.

## Pause monitoring

1. **Control delivery and pruning first.** Turn off scheduled pruning in dashboard Settings and disable `CORRELATEOPS_SCHEDULE_SIGNALS`. Pause any host-defined invocations of `correlateops:signals`, `correlateops:notify` and `correlateops:prune`. Review the outbox and arrange how to handle pending notifications. Disabling capture alone leaves scheduled tasks independent.
2. **Drain accepted work.** For queued storage, switch Settings to Synchronous while capture is enabled. Restart long-lived producers. Keep the original application key, connections, scope and workers until [the drain checks](../INSTALL.md#drain-the-local-queue) show no pending work. Review failures and delayed jobs. For remote delivery follow the [encrypted queue guide](reporting.md#optional-encrypted-database-queue) and preserve the original destination. Never clear a shared queue to remove monitoring jobs.
3. **Stop new capture.** Set `CORRELATEOPS_ENABLED=false`. You can leave the dashboard available for investigation. Administrators retain their management permissions. Disable the package worker once the queue has drained.
4. **Withdraw dashboard access** by setting `CORRELATEOPS_DASHBOARD_ENABLED=false`. Rebuild or clear configuration and route caches after each deployment change. Restart long-lived web, queue and scheduler processes. Check `php artisan route:list`, `php artisan schedule:list` and the old dashboard URL. Changing application users does not revoke independent dashboard accounts.

Both local switches default to true when omitted. Preserve the explicit false values while the package remains installed. Apply any overrides in the host PHP configuration if it takes precedence over environment values.

## Remove integration files

- Back up the application build, database including `correlateops_settings`, migration ledger, any legacy settings files and encryption keys. Rehearse a restore in isolation. Record unresolved incidents, pending messages and retained evidence according to the host's data policy.
- Remove calls to package APIs, command scheduling, worker definitions and host code importing the package. Review published migrations and schema dumps. Preserve migration history and keep required migrations available for new deployments. Removing a migration file can leave production and fresh installations with different schemas.
- In a reviewed application change, clear stale caches and run `composer remove correlateops/laravel-php`. If you added a Composer repository specifically for this package, remove that entry. Remove host configuration overrides and credentials after their last consumer is gone. Rebuild the application's caches and reload processes. Verify normal requests, jobs, login and scheduling.
- Keep stored data private as long as it exists. Composer removal leaves database contents, previous private files, historical cache entries, failed jobs and backups under host control. Let shared cache entries expire or remove only keys verified to belong to this installation.

## Optional data removal

Treat deletion as a separate, explicitly authorized operation. Confirm every service and environment using the tables and the exact database, schema and prefix. Review retention requirements and backup restoration first. A table can contain history for multiple services, including protected alerts and incidents. Do not use global resets, a shared cache flush or a generic rollback as cleanup.

If removal is approved, prepare a host-specific migration with the database owner. Drop only inventoried package objects in reverse dependency order, preserving host tables, migration records and shared queue infrastructure. Test the migration and a fresh host build against copies. Remove only the reviewed private scope files and dedicated queue artifacts. Reconcile cached copies, logs and backups under the same retention policy.
