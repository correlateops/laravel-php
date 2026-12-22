<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use CorrelateOps\LaravelPhp\Dashboard\AdminPrompt;
use CorrelateOps\LaravelPhp\Dashboard\DashboardAccess;
use CorrelateOps\LaravelPhp\DeliveryQueue;
use CorrelateOps\LaravelPhp\EventDelivery;
use CorrelateOps\LaravelPhp\LocalEventStore;
use CorrelateOps\LaravelPhp\MonitoringSettings;
use CorrelateOps\LaravelPhp\SettingsProblem;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\LockTimeoutException;
use Illuminate\Filesystem\LockableFile;
use Throwable;

/** @internal */
final class Install extends Command
{
    protected $signature = 'correlateops:install
        {--plan : Check storage and list pending changes without writing}
        {--upgrade : Apply storage changes only, skipping dashboard and scheduling setup}
        {--capture-only : Install only the Events and Settings tables and import earlier settings}
        {--force : Apply package migrations without asking for confirmation}';

    protected $description = 'Install local monitoring tables and set up dashboard access';

    public function handle(LocalEventStore $store, EventDelivery $delivery, InstallStorage $storage, InstallEnvironment $environment): int
    {
        $preview = $this->option('plan');
        $upgrade = $this->option('upgrade') || $this->option('capture-only');
        $interactive = $this->input->isInteractive();
        if (! $preview && $this->laravel->configurationIsCached() && ($interactive || ! $this->option('force'))) {
            $this->error('Run php artisan config:clear for interactive setup or use --force --no-interaction for storage only.');

            return self::FAILURE;
        }
        if (! $preview && ! $upgrade && $interactive && DashboardAccess::path($this->laravel['config']) !== null
            && $this->laravel->make(DeliveryQueue::class)->encryptionError() !== null) {
            $this->error('Configure APP_KEY for secure dashboard sessions before installation.');

            return self::FAILURE;
        }
        if ($error = $store->configurationError()) {
            $this->error($error);

            return self::FAILURE;
        }

        $connection = config('correlateops.connection');
        if ($connection !== null && (! is_string($connection) || ! preg_match('/\A[\w-]+\z/', $connection))) {
            $this->error('Check CORRELATEOPS_CONNECTION before installing.');

            return self::FAILURE;
        }
        $this->info($preview ? 'CorrelateOps storage plan (read-only)' : 'CorrelateOps local installation');
        $this->line($connection ? 'Database connection: '.$connection : 'Using the default Laravel database connection.');
        if (! $preview && ! $this->option('force') && ! $this->confirm('Publish and run only the CorrelateOps migrations?')) {
            $this->warn('Installation cancelled. For unattended storage setup use --force --no-interaction.');

            return self::FAILURE;
        }

        // A new host may not have database cache tables yet. Closing the handle also releases the lock on failure.
        $lock = null;
        try {
            if (! $preview) {
                $key = hash('sha256', $connection ?? config('database.default'));
                $path = $this->laravel->storagePath("framework/correlateops-install-{$key}.lock");
                if (is_link($path)) {
                    throw new InstallProblem('Check the installer lock in storage/framework. Symbolic links are not supported.');
                }
                $lock = new LockableFile($path, 'c');
                $lock->getExclusiveLock();
            }

            return $delivery->withoutReporting(function () use ($store, $storage, $connection, $environment, $preview, $upgrade, $interactive): int {
                if ($preview) {
                    $this->output->writeln($this->laravel->make(Diagnostics::class)->scope()->scopeLines());
                    $this->line('A new service, environment or connection alias selects different settings and can hide history.');
                    $this->line('Before renaming APP_NAME, pin the current service with CORRELATEOPS_SERVICE. Drain pending work before moving.');
                }
                $plan = $storage->run($this->laravel['migrator'], $connection, $preview, $this->option('capture-only'));
                foreach ($plan->warnings as $warning) {
                    $this->warn($warning);
                }
                if ($preview) {
                    $this->showPlan($plan);

                    return self::SUCCESS;
                }
                if (! $store->available()) {
                    $this->error('Check the local events migration and database connection.');

                    return self::FAILURE;
                }
                if ($this->laravel->make(MonitoringSettings::class)->importLegacy()) {
                    $this->info('Imported the current monitoring settings into the database. The legacy file was left intact.');
                }
                $count = count($plan->pending);
                $this->info('Local storage ready. Applied '.$count.' '.($count === 1 ? 'migration.' : 'migrations.'));
                if ($upgrade) {
                    return self::SUCCESS;
                }
                if (! $this->configureDashboard($interactive)) {
                    return self::FAILURE;
                }

                $this->configureMonitoring($environment, $interactive);

                return self::SUCCESS;
            });
        } catch (LockTimeoutException) {
            $this->error('Another CorrelateOps installer is already running on this connection. Retry after it finishes.');

            return self::FAILURE;
        } catch (InstallProblem|SettingsProblem $problem) {
            $this->error($problem->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Setup could not finish. Check the database, file permissions and published migrations before retrying.');

            return self::FAILURE;
        } finally {
            $lock?->close();
        }
    }

    private function showPlan(StoragePlan $plan): void
    {
        $count = count($plan->pending);
        $this->info("Integer-key baseline. {$count} pending ".($count === 1 ? 'migration.' : 'migrations.'));
        $directory = PackageMigration::directory($this->laravel);
        foreach ($plan->publish as $migration) {
            $this->line("Publish database/{$directory}/".basename($migration->target));
        }
        if ($plan->createRepository) {
            $this->line('Create the Laravel migration repository.');
        }
        foreach ($plan->pending as $migration) {
            $this->line('Apply '.basename($migration->source));
        }
        $this->line('Installation imports this scope’s previous private settings only if no database record exists.');
        // The abbreviated plan omits optional features that may be enabled in the host.
        $this->output->writeln($this->laravel->make(Diagnostics::class)->inspect($this->option('capture-only') ? null : $plan)->lines(withScope: false));
    }

    private function configureDashboard(bool $interactive): bool
    {
        $report = $this->laravel->make(Diagnostics::class)->dashboard();
        foreach ($report->checks as $id => $check) {
            if ($id !== 'admin' && $check['status'] === 'unavailable') {
                $this->warn($check['message'].' '.$check['action']);
            }
        }
        if ($report->checks['dashboard']['status'] === 'disabled') {
            $this->line('Dashboard access is disabled by configuration.');

            return true;
        }
        if ($report->dashboard === null || $report->checks['guard']['status'] !== 'ready' || $report->checks['routes']['status'] !== 'ready') {
            return true;
        }
        if ($report->checks['admin']['status'] === 'ready') {
            $this->info('Dashboard administrator already exists.');
        } elseif (! $interactive) {
            $this->line('Create an administrator with php artisan correlateops:admin.');
        } elseif (AdminPrompt::create($this) !== self::SUCCESS) {
            $this->warn('Rerun correlateops:install to finish setup.');

            return false;
        }
        $this->line('Dashboard: '.$report->dashboard);
        if (config('correlateops.enabled') === true) {
            $this->line('For a first alert in development, open '.$report->dashboard.'?setup=1#setup and enable the example rule before recording a test event.');
        }

        return true;
    }

    private function configureMonitoring(InstallEnvironment $environment, bool $interactive): void
    {
        $scheduled = config('correlateops.schedule_signals') === true;
        if (! $scheduled && $interactive) {
            $path = $this->laravel->environmentFilePath();
            if ($reason = $environment->scheduleBlocker($path)) {
                $this->line($reason);
            } elseif ($this->confirm('Schedule detection and delivery every minute? This can send real notifications.')) {
                $scheduled = (bool) $environment->enable($path, ['CORRELATEOPS_SCHEDULE_SIGNALS']);
                if ($scheduled) {
                    $this->info('Added CORRELATEOPS_SCHEDULE_SIGNALS=true. Existing settings were preserved.');
                } else {
                    $this->warn('The environment changed or could not be locked. Scheduling was left unchanged.');
                }
            }
        }
        if ($this->laravel->routesAreCached()) {
            $this->warn('Refresh cached routes with php artisan route:cache.');
        }
        if ($scheduled) {
            $this->line('Check php artisan schedule:list and run the Laravel scheduler.');
        } else {
            $this->line('Optional scheduled detection and delivery require CORRELATEOPS_SCHEDULE_SIGNALS=true.');
        }
        if (config('correlateops.enabled') !== true) {
            $this->line('Capture is disabled by configuration.');

            return;
        }
        $this->line('Check setup with php artisan correlateops:doctor.');
        $this->line('Optional first event: php artisan correlateops:test --event. This can match alert rules.');
    }
}
