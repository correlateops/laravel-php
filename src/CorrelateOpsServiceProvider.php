<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use CorrelateOps\LaravelPhp\Dashboard\DashboardAccess;
use CorrelateOps\LaravelPhp\Dashboard\ManageAdmin;
use CorrelateOps\LaravelPhp\Installation\Doctor;
use CorrelateOps\LaravelPhp\Installation\Install;
use CorrelateOps\LaravelPhp\Installation\PackageMigration;
use CorrelateOps\LaravelPhp\Notifications\SendNotifications;
use CorrelateOps\LaravelPhp\Notifications\WebhookClient;
use CorrelateOps\LaravelPhp\Signals\DetectSignals;
use GuzzleHttp\Client;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class CorrelateOpsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/correlateops.php', 'correlateops');
        $this->app->singleton(EventClient::class, fn () => new EventClient(new Client, $this->app['config']->get('correlateops')));
        $this->app->singleton(EventDelivery::class);
        $this->app->singleton(QueueActivity::class);
        $this->app->scoped(MonitoringConnections::class);
        $this->app->bind(WebhookClient::class, static fn () => new WebhookClient(new Client));
    }

    public function boot(): void
    {
        if ($this->app['config']->get('correlateops.driver') === 'local') {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'correlateops');
        }
        if (DashboardAccess::path($this->app['config']) !== null) {
            DashboardAccess::registerGuard($this->app['config']);
            $this->loadRoutesFrom(__DIR__.'/../routes/dashboard.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([TestConnection::class, Doctor::class, DeliveryStatistics::class]);
            if ($this->app['config']->get('correlateops.driver') === 'local') {
                $this->commands([Install::class, PruneEvents::class, ManageAdmin::class, DetectSignals::class, SendNotifications::class]);
                $schedule = new MonitoringSchedule($this->app, $this->app['config']->get('correlateops.schedule_signals') === true);
                $this->callAfterResolving(Schedule::class, $schedule->register(...));
                foreach (PackageMigration::all($this->app) as $tag => $migration) {
                    $this->publishes([$migration->source => $migration->target], $tag);
                }
            }
        }
        if ($this->app['config']->get('correlateops.enabled') !== true) {
            return;
        }

        (new CollectorHooks($this->app))->register($this->callAfterResolving(...));
    }
}
