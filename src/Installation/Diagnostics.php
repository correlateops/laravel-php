<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use CorrelateOps\LaravelPhp\CustomEventClient;
use CorrelateOps\LaravelPhp\Dashboard\DashboardAccess;
use CorrelateOps\LaravelPhp\DeliveryQueue;
use CorrelateOps\LaravelPhp\EventClient;
use CorrelateOps\LaravelPhp\EventDelivery;
use CorrelateOps\LaravelPhp\EventPayload;
use CorrelateOps\LaravelPhp\LocalEventStore;
use CorrelateOps\LaravelPhp\MonitoringSettings;
use CorrelateOps\LaravelPhp\Notifications\WebhookDestination;
use CorrelateOps\LaravelPhp\QueueActivity;
use CorrelateOps\LaravelPhp\ScheduleActivity;
use CorrelateOps\LaravelPhp\SettingsProblem;
use CorrelateOps\LaravelPhp\VolumeControl;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/** @internal Shared by doctor, the installer preview and the authenticated Capture health page. */
final readonly class Diagnostics
{
    public function __construct(
        private Application $app,
        private LocalEventStore $store,
        private MonitoringSettings $settings,
        private DashboardChecks $web,
        private EventDelivery $delivery,
    ) {}

    /** @param array<string,mixed>|null $health Reuse activity already read by Capture health. */
    public function inspect(?StoragePlan $plan = null, ?array $health = null, bool $inspectQueue = false): DiagnosticReport
    {
        return $this->delivery->withoutReporting(function () use ($plan, $health, $inspectQueue): DiagnosticReport {
            $report = $this->scope();
            try {
                $this->check($report, $plan, $health, $inspectQueue);
            } catch (Throwable) {
                $report->add('inspection', 'Inspection', 'unavailable', 'Could not finish the checks.', 'Check host configuration and storage permissions.');
            }

            return $report;
        });
    }

    public function dashboard(): DiagnosticReport
    {
        $report = $this->scope();
        $this->web->inspect($report);

        return $report;
    }

    public function scope(): DiagnosticReport
    {
        $config = $this->app['config'];
        $driver = $config->get('correlateops.driver');
        $local = $driver === 'local';
        $alias = $local ? ($config->get('correlateops.connection') ?? $config->get('database.default')) : null;
        $alias = is_string($alias) && preg_match('/\A[\w-]{1,128}\z/', $alias) ? $alias : null;
        try {
            $engine = $alias !== null ? $this->app['db']->connection($alias)->getDriverName() : null;
        } catch (Throwable) {
            $engine = null;
        }
        $path = DashboardAccess::path($config);

        return new DiagnosticReport(
            in_array($driver, ['local', 'remote'], true) ? $driver : null,
            $this->identifier($local ? $this->store->service() : $config->get('correlateops.service')),
            $this->identifier($config->get('app.env', 'production')),
            $alias,
            in_array($engine, ['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv'], true) ? $engine : null,
            $path !== null ? '/'.$path : null,
        );
    }

    private function identifier(mixed $value): ?string
    {
        return EventPayload::validIdentifier($value) && ! preg_match('/esc_[\w-]{36}\./i', $value) ? $value : null;
    }

    private function check(DiagnosticReport $report, ?StoragePlan $plan, ?array $health, bool $inspectQueue): void
    {
        $config = $this->app['config'];
        if (! $report->driver) {
            $report->add('driver', 'Driver', 'unavailable', 'Unsupported driver.', 'Set CORRELATEOPS_DRIVER to local or remote.');

            return;
        }
        $enabled = $config->get('correlateops.enabled') === true;
        $report->add('capture', 'Capture', $enabled ? 'ready' : 'disabled', $enabled ? 'Enabled.' : 'Capture is paused.',
            $enabled ? '' : 'Set CORRELATEOPS_ENABLED=true to resume.', $enabled);
        if ($enabled && ($this->app->make(VolumeControl::class)->configurationError()
            || ! CustomEventClient::validAllowlist($config->get('correlateops.custom_fields', [])))) {
            $report->add('filters', 'Capture limits', 'unavailable', 'Invalid sampling, rate limits or custom fields.', 'Review capture configuration.');
        }
        if ($enabled && ($error = MonitoringSettings::collectorError($this->settings->effective()))) {
            $report->add('collectors', 'Collectors', 'unavailable', 'Invalid capture settings.', $error);
        }
        if ($report->driver === 'remote') {
            if ($inspectQueue) {
                $report->add('queue', 'Event queue', 'unavailable', 'Queue inspection needs the local driver.');
            }
            if ($enabled) {
                $error = $this->app->make(EventClient::class)->configurationError() ?? $this->app->make(DeliveryQueue::class)->configurationError();
                $report->add('remote', 'Remote delivery', $error ? 'unavailable' : 'configured', 'No request sent.', $error ?? '');
            }

            return;
        }

        $valid = $report->connection !== null && $report->service !== null && $report->environment !== null && ! $this->store->configurationError();
        if (! $valid) {
            $report->add('scope', 'Local configuration', 'unavailable', 'Invalid local scope or delivery mode.', 'Check the service, environment, database alias and local driver.');
        }
        $readable = $valid && $this->store->available();
        $report->add('storage', 'Storage reads', $readable ? 'ready' : 'unavailable',
            $readable ? 'Events table is readable.' : 'Cannot read events.', $readable ? '' : 'Check the database and run php artisan correlateops:install --plan.');
        $report->add('writes', 'Storage writes', 'unknown', 'No test write performed.',
            'In development run php artisan correlateops:test --event. This can match rules.', false);

        if ($valid) {
            $this->schema($report, $plan);
        }
        if ($config->get('correlateops.alert_webhook_enabled') === true) {
            $invalid = WebhookDestination::invalidVariables($config);
            $report->add('webhook', 'Alert webhook', $invalid ? 'unavailable' : 'configured',
                $invalid ? 'Invalid settings. With the outbox installed, local alerts are saved and webhooks fail at new openings.' : 'No request sent.',
                $invalid ? 'Check '.implode(' and ', $invalid).'. Refresh cached configuration, restart long-running processes and run php artisan correlateops:notify --status.' : '');
        }
        $this->web->inspect($report);
        try {
            $state = $this->settings->read();
            $values = $state['values'];
        } catch (Throwable $problem) {
            if ($enabled) {
                $report->add('capture', 'Capture', 'unavailable', 'Capture paused for new processes.', 'Restart long-running processes after recovery.');
            }
            $message = $problem instanceof SettingsProblem ? $problem->getMessage() : 'Private settings cannot be read.';
            $report->add('settings', 'Settings', 'unavailable', $message, 'Pruning is paused. Check the shared storage, permissions and package version.');
            if ($inspectQueue) {
                $this->queue($report, $health, false);
            }

            return;
        }
        try {
            $writable = $this->settings->writable();
        } catch (Throwable) {
            $writable = false;
        }
        $source = $state['saved'] ? 'Dashboard settings' : 'Package defaults';
        $revision = $state['revision'];
        $report->add('settings', 'Settings', 'ready', $source.' · revision '.$revision.'.');
        if ($state['updated'] === null && $this->settings->hasOtherScopes()) {
            $report->add('other_settings', 'Settings scope', 'unavailable', 'Only other scopes have saved settings.',
                'Check the service, environment and connection alias before using defaults. Pin the original service with CORRELATEOPS_SERVICE.', false);
        }
        if ($enabled && $this->delivery->capturePaused()) {
            $report->add('capture', 'Capture', 'unavailable', 'Capture paused at startup.', 'Restart this process to reload the restored settings.');
        }
        $this->compare($report, 'process', $health === null ? 'CLI' : 'Web', $revision, $this->delivery->settingsRevision());
        $report->add('settings_write', 'Settings changes', $writable ? 'ready' : 'unavailable',
            $writable ? 'Directory permissions allow writes.' : 'Cannot confirm write access.', $writable ? '' : 'Check private directory and lock permissions for the web process.', false);
        if (! $values['retention_days']) {
            $report->add('retention', 'Retention', 'unavailable', 'Invalid retention period.', 'Choose 1–3,650 days in Settings.');
        }
        $queued = $enabled && $values['event_processing'] === 'queue';
        if ($queued || $inspectQueue) {
            $queue = $this->queue($report, $health, $queued);
            if ($queued) {
                $this->compare($report, 'worker', 'Worker', $revision, $queue['revision']);
            }
        } else {
            $report->add('worker', 'Queue worker', 'disabled', $enabled ? 'Synchronous event storage.' : 'Capture is paused.', required: false);
        }
        $this->schedule($report, $values['schedule_pruning'], $health['schedule'] ?? null, $revision);
    }

    private function compare(DiagnosticReport $report, string $id, string $label, string $current, ?string $loaded): void
    {
        if ($loaded === null) {
            return;
        }
        $same = $loaded === $current;
        $report->add($id.'_revision', $label.' settings', $same ? 'ready' : 'unavailable',
            $same ? "Loaded revision {$loaded}." : "Loaded a different revision ({$loaded}).",
            $same ? '' : 'Check shared storage and cached configuration. Restart long-running processes.', false);
    }

    private function schema(DiagnosticReport $report, ?StoragePlan $plan): void
    {
        try {
            $plan ??= $this->app->make(InstallStorage::class)->run($this->app['migrator'], $report->connection, true);
            $missing = [];
            foreach ($plan->pending as $migration) {
                array_push($missing, ...$migration->tables);
                if (($migration->columns['events'] ?? null) === 'execution_id' && ! in_array('events', $missing, true)) {
                    $report->add('execution', 'Execution links', 'unavailable', 'Request and job correlation is pending.',
                        'Review php artisan correlateops:install --plan', false);
                }
            }
            $required = ['events'];
            if ($report->dashboard) {
                $required[] = 'dashboard_admins';
            }
            if ($this->app['config']->get('correlateops.schedule_signals') === true) {
                array_push($required, 'signals', 'signal_evidence');
            }
            if ($this->app['config']->get('correlateops.alert_webhook_enabled') === true) {
                if (in_array('outbox', $missing, true)) {
                    $report->add('schema', 'Schema', 'unavailable', 'Missing notification outbox. Repeated exception alert openings will roll back.',
                        'Review php artisan correlateops:install --plan. Install missing tables and rerun php artisan correlateops:signals.');

                    return;
                }
                $required[] = 'alerts';
            }
            if (! array_intersect($required, $missing)) {
                $report->add('schema', 'Schema', 'ready', 'Installed features match the integer-key baseline.');
                if ($plan->warnings) {
                    $report->add('indexes', 'Lookup indexes', 'unavailable', 'Some lookups lack an index.', 'Review php artisan correlateops:install --plan.', false);
                }

                return;
            }
        } catch (Throwable) {
            // Do not surface database exceptions, SQL or host paths.
        }
        $report->add('schema', 'Schema', 'unavailable', 'Required tables missing or compatibility unverified.', 'Review php artisan correlateops:install --plan.');
    }

    private function queue(DiagnosticReport $report, ?array $health, bool $queued): array
    {
        $queue = $health['eventQueue'] ?? $this->app->make(QueueActivity::class)->read(inspect: true);
        QueueChecks::describe($report, $queue, $queued);

        return $queue;
    }

    private function schedule(DiagnosticReport $report, bool $pruning, ?array $activity, string $revision): void
    {
        $config = $this->app['config'];
        $scheduled = $config->get('correlateops.schedule_signals') === true;
        $commands = [];
        if (($scheduled || $pruning) && $activity === null) {
            foreach ($this->app->make(Schedule::class)->events() as $event) {
                if (preg_match('/(?:^|\s)correlateops:(signals|notify|prune)(?:\s|$)/', $event->command ?? '', $match)
                    && ! str_contains($event->command, '--dry-run')) {
                    $commands[$match[1]] = true;
                }
            }
        }
        $console = $activity === null;
        $activity ??= $this->app->make(ScheduleActivity::class)->read($pruning, inspect: true);
        $latest = null;
        foreach ($activity as $record) {
            if ($record['last'] > ($latest['last'] ?? 0)) {
                $latest = $record;
            }
        }
        $this->compare($report, 'scheduler', 'Scheduler', $revision, $latest['revision'] ?? null);
        if (($scheduled || $pruning) && $this->web->cacheStatus($config->get('cache.default'), true) === 'unavailable') {
            $report->add('locks', 'Scheduler locks', 'unavailable', 'Persistent cache or locks unavailable.', 'Check the default cache and the lock table or directory.');
        }
        foreach (['signals' => 'Signal detection', 'notify' => 'Notification delivery', 'prune' => 'Pruning'] as $name => $label) {
            if (! ($name === 'prune' ? $pruning : $scheduled)) {
                $report->add($name, $label, 'disabled', 'Package schedule is off.',
                    $name === 'prune' ? 'Run pruning to enforce retention.' : '', false);

                continue;
            }
            $status = $activity[$name]['status'];
            if ($console && ! isset($commands[$name])) {
                $report->add($name, $label, 'unavailable', 'Task is missing.', 'Check php artisan schedule:list.');
            } elseif ($status === 'ok') {
                $report->add($name, $label, 'ready', 'Recent scheduled run succeeded.');
            } elseif ($status === 'unavailable') {
                $report->add($name, $label, 'unavailable', 'Cannot read scheduled activity.', 'Check the shared cache and monitoring connection.');
            } elseif (in_array($status, ['failed', 'stale'], true)) {
                $report->add($name, $label, 'unavailable', $status === 'failed' ? 'Last run failed.' : 'Last run is overdue.', 'Check the Laravel scheduler and command logs.');
            } else {
                $report->add($name, $label, 'configured', 'No successful run confirmed.', 'Check the scheduler and shared cache.');
            }
        }
    }
}
