# CorrelateOps for Laravel

[![Latest release on Packagist](https://img.shields.io/packagist/v/correlateops/laravel-php?label=Packagist&color=087E76)](https://packagist.org/packages/correlateops/laravel-php)
![PHP 8.2 or newer](https://img.shields.io/badge/PHP-8.2%2B-48558C)
![Laravel 12 and 13](https://img.shields.io/badge/Laravel-12%20%7C%2013-BB3732)

**Self-hosted monitoring and incident management for Laravel.** Follow a slow checkout from the HTTP request to its database queries, group recurring exceptions and track the fix in one dashboard. CorrelateOps runs inside your application and stores events in your database.

[Install](#installation) · [Try your first alert](#verify-your-first-alert) · [Explore the dashboard](INSTALL.md#reading-the-dashboard) · [Laravel Go package](https://github.com/correlateops/laravel-go)

![Demo overview showing two active incidents, recent payment and stock errors, and a 24-hour chart of 669 events.](docs/images/overview.png)

## Installation

Use Laravel 12 with PHP 8.2+ or Laravel 13 with PHP 8.3+. Start with an application key, persistent sessions and cache, and a writable [database](INSTALL.md#store-events-locally). Run these commands from the Laravel application directory.

```sh
composer require correlateops/laravel-php
php artisan correlateops:install
php artisan correlateops:doctor
```

Confirm the migrations and create a dashboard administrator. This account is independent of your application users. **Local monitoring needs no CorrelateOps account, server or environment variables.**

Sign in at `/correlateops` or the displayed path. Check the service (from `APP_NAME`) and environment in **Overview**. Capture starts with reportable exceptions and failed jobs. Open **Settings** to choose other collectors, thresholds and retention. Use **Capture health** to revisit setup or investigate a failed check.

## Investigate a slow checkout

1. **Find the route.** Enable **Slow requests** and **Slow queries** in Settings. Use [Slow HTTP requests](INSTALL.md#investigate-slow-http-requests) to compare response times by method and route.
2. **Follow one request.** Open a captured request’s Event ID and choose [Request timeline](INSTALL.md#request-and-job-correlation). Compare its queries, outgoing calls and other captured events. Use **Job attempt timeline** for work in a queue.
3. **Catch a repeat.** [Create a rule from the report](INSTALL.md#create-a-rule-from-a-report). Set a threshold and time window. Start with a dashboard alert, then add [email, webhooks or chat](INSTALL.md#send-alert-notifications) if needed.
4. **Coordinate the response.** [Declare an incident](INSTALL.md#manage-local-incidents), assign an owner and review the evidence before closing it.

To find recurring database work, enable **Record query sources** under **Slow queries**. [Frequent sources](INSTALL.md#investigate-slow-queries) compares executions by application filename and line. Capture omits SQL, bindings and directories.

## Confirm your first event

In development, run `php artisan correlateops:test --event`. This creates a real `correlateops.test` event and can match alert rules. Open the printed dashboard link to inspect that exact Event ID. If you enabled [queued storage](INSTALL.md#queue-local-event-storage), wait for the dedicated worker to store it. For a read-only check, use [the doctor command](INSTALL.md#check-setup).

Open **Events** and select an exception or failed job’s **Event ID** to see its stack trace. For future Artisan command names and file locations, enable [Record failure details](INSTALL.md#investigate-a-failure) in Settings.

## Verify your first alert

Use a disposable local installation with no notification destinations or other rules. This exercise stores a real event. Other rules can match it, and scheduled detection also runs the sender.

1. Open **Overview → Verify your first alert**. If the checklist is hidden, choose **Capture health → Show setup checklist**.
2. If using queued storage, drain earlier tests first. Select **Open example rule**. It matches one `correlateops.test` event in five minutes. Leave every notification channel unchecked, select **Create rule**, then **Enable**.
3. Run `php artisan correlateops:test --event` **after enabling**. Save the new Event ID. If queued, wait for the worker to store it.
4. Run `php artisan correlateops:signals` once or wait for scheduled detection. Open the printed event link, then follow **Related evidence** to **First alert**. Compare the ID under **Alert evidence** with the receipt.
5. Resolve the alert, then disable or delete the example rule.

If the event or alert is missing, [check the last completed step](INSTALL.md#verify-your-first-alert).

## Before production

- Review [database support and separate connections](INSTALL.md#store-events-locally). Back up existing installations and [preview upgrades](INSTALL.md#upgrade-local-storage) before applying them.
- Protect [dashboard access](INSTALL.md#enable-the-dashboard) and [back up dashboard settings](INSTALL.md#keep-settings-across-releases) with the application database or the monitoring connection you selected. Rebuild any configuration and route caches. Restart long-running processes after changes.
- Run `php artisan correlateops:doctor --json` on the deployed configuration. Check any required failures and review optional actions.
- [Run the scheduler](INSTALL.md#schedule-detection) for automatic detection and delivery. Review [alert rules](INSTALL.md#configure-monitor-rules) and [notification destinations](INSTALL.md#send-alert-notifications) before enabling real messages. If a rule stays quiet, [trace the stored events, filter results, windows and delivery attempts](INSTALL.md#investigate-a-missing-alert).
- **The default seven-day retention policy requires pruning to run.** [Preview pruning](INSTALL.md#retention-and-failure-behavior) and enable it in Settings or schedule the command yourself.

## Guides

- [Release notes](CHANGELOG.md), [upgrades and rollback](docs/upgrade.md) and [disablement and removal](docs/uninstall.md)
- [Installation, unattended setup and troubleshooting](INSTALL.md#guided-installation)
- [Dashboard, event investigation and incident response](INSTALL.md#reading-the-dashboard)
- [Create an alert rule from a request, query, outgoing HTTP or job report](INSTALL.md#create-a-rule-from-a-report)
- [Collectors, custom events, sampling and remote reporting](docs/reporting.md)
- [Report a vulnerability privately](SECURITY.md) or [share feedback](CONTRIBUTING.md)

## License

The [CorrelateOps Community License 1.0](LICENSE) allows free use in personal and commercial applications, including paid client work. It restricts standalone resale, redistribution and offering CorrelateOps itself as a hosted monitoring service. See the license for full terms.
