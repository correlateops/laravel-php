<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use CorrelateOps\LaravelPhp\Dashboard\DashboardAccess;
use Illuminate\Console\Command;
use Throwable;

final class TestConnection extends Command
{
    protected $signature = 'correlateops:test {--event : Store a local custom event that can match alert rules}';

    protected $description = 'Check local storage or send a test event to the remote Event Source';

    public function handle(EventClient $client, DeliveryQueue $queue, VolumeControl $volume): int
    {
        if ($this->laravel['config']->get('correlateops.enabled') !== true) {
            $this->error('Set CORRELATEOPS_ENABLED=true before sending a test event.');

            return self::FAILURE;
        }
        $settings = $this->laravel->make(MonitoringSettings::class);
        $config = $settings->effective();
        $driver = $config->get('correlateops.driver', 'local');
        $local = $driver === 'local';
        if ($error = $volume->configurationError()) {
            $this->error($error);

            return self::FAILURE;
        }
        if (! CustomEventClient::validAllowlist($config->get('correlateops.custom_fields', []))) {
            $this->error('Set CORRELATEOPS_CUSTOM_FIELDS to at most 64 lowercase field names of up to 48 characters each. Use snake_case and remove reserved or sensitive fields.');

            return self::FAILURE;
        }
        if ($error = MonitoringSettings::collectorError($config)) {
            $this->error($error);

            return self::FAILURE;
        }
        if ($local) {
            $store = $this->laravel->make(LocalEventStore::class);
            $delivery = $this->laravel->make(EventDelivery::class);
            if (($error = $store->configurationError()) !== null || ! $delivery->withoutReporting($store->available(...))) {
                $this->error($error ?? 'Local storage unavailable. Check the connection and run the CorrelateOps migration.');

                return self::FAILURE;
            }
            try {
                $state = $settings->read();
            } catch (Throwable) {
                $state = null;
            }
            if (! isset($state['values']['retention_days'])) {
                $this->error('Check private monitoring settings and retention before continuing.');

                return self::FAILURE;
            }
            $this->info('Local CorrelateOps storage is readable.');
            $values = $state['values'];
            $source = $state['saved'] ? 'dashboard settings' : 'package defaults';
            $keys = array_keys(MonitoringSettings::COLLECTORS);
            $active = count(array_filter($keys, static fn ($key) => $values['capture_'.$key]));
            $days = $values['retention_days'];
            $this->line(sprintf('Using %s. %d of %d collectors enabled, %d %s retention, hourly pruning %s.',
                $source, $active, count($keys), $days, $days === 1 ? 'day' : 'days', $values['schedule_pruning'] ? 'on' : 'off'));

            if ($values['event_processing'] === 'queue') {
                $activity = $this->laravel->make(QueueActivity::class);
                $queueState = $delivery->withoutReporting($activity->read(...));
                if ($queueState['error'] !== null) {
                    $this->error($queueState['error']);

                    return self::FAILURE;
                }
                $this->line(sprintf('Event storage queued. %d pending on correlateops. Worker activity %s.', $queueState['pending'], $queueState['worker']));
                if ($queueState['worker'] !== 'recent') {
                    $this->warn('Check the shared cache and run php artisan queue:work --queue=correlateops');
                }
                if ($queueState['pending'] >= LocalEventQueue::MAX_JOBS) {
                    $this->error('Queue capacity reached. Drain the queue before sending more events.');

                    return self::FAILURE;
                }
            } else {
                $this->line('Event storage synchronous.');
            }
            if ($this->option('event')) {
                $receipt = new LocalEventReceipt;
                $result = $this->laravel->make(CustomEventClient::class)->reportTestEvent($receipt);
                if (! in_array($result, [CustomEventResult::Accepted, CustomEventResult::Queued], true) || $receipt->eventId === null) {
                    $this->error($result === CustomEventResult::Dropped
                        ? 'Test event dropped. Check custom event sampling and rate limits.'
                        : ($delivery->queuesLocally()
                            ? 'Could not queue the test event. Check Capture health and queue write access.'
                            : 'Could not store the test event. Check write access and capture settings.'));

                    return self::FAILURE;
                }
                $queued = $result === CustomEventResult::Queued;
                $this->info($queued ? 'Queued correlateops.test. It will appear after the worker stores it.' : 'Stored correlateops.test.');
                $this->line('Event ID '.$receipt->eventId);
                $path = DashboardAccess::path($config);
                if ($path !== null && $this->laravel->bound('router')) {
                    $route = $this->laravel['router']->getRoutes()->getByName('correlateops.dashboard.events');
                    if ($route?->uri() === $path.'/events') {
                        $this->line('/'.$path.'/events?event='.$receipt->eventId);
                        if ($this->laravel['router']->has('correlateops.dashboard.alerts')) {
                            $next = $config->get('correlateops.schedule_signals') === true
                                ? 'wait for scheduled detection or run php artisan correlateops:signals'
                                : 'run php artisan correlateops:signals';
                            $this->line('Testing an enabled rule? '.($queued ? 'After storage, '.$next : ucfirst($next)).'.');
                            $this->line('Open the event above. Under Related evidence, check the alert rule and match this Event ID.');
                        }
                    }
                }
            }

            return self::SUCCESS;
        }
        if ($this->option('event')) {
            $this->error('The --event option requires the local driver.');

            return self::FAILURE;
        }
        if ($driver !== 'remote') {
            $this->error('Set CORRELATEOPS_DRIVER to local or remote.');

            return self::FAILURE;
        }
        if ($error = $queue->configurationError()) {
            $this->error($error);

            return self::FAILURE;
        }
        $error = $client->send([
            'event_type' => 'custom.operational_event',
            'attributes' => ['sdk_test' => 'laravelphp'],
            'payload' => ['message' => 'Laravel SDK connectivity test'],
        ]);
        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }
        $this->info('CorrelateOps accepted the test event.');

        return self::SUCCESS;
    }
}
