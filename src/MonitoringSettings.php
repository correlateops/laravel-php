<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Monolog\Level;
use Throwable;

/** @internal Only non-secret, local capture preferences belong here. */
final readonly class MonitoringSettings
{
    private const OPTIONAL_DETAILS = ['capture_query_sources' => false, 'capture_failure_details' => false];

    public const COLLECTORS = [
        'exceptions' => EventCatalog::LABELS['exception'], 'failed_jobs' => EventCatalog::LABELS['failed_job'],
        'http_failures' => EventCatalog::LABELS['http_failure'], 'slow_requests' => EventCatalog::LABELS['slow_request'],
        'slow_queries' => EventCatalog::LABELS['slow_query'], 'slow_http' => EventCatalog::LABELS['slow_http'],
        'slow_jobs' => EventCatalog::LABELS['slow_job'], 'logs' => EventCatalog::LABELS['log'],
    ];

    public const DURATIONS = [
        'slow_requests' => EventCatalog::TYPES['slow_request']['duration'], 'slow_queries' => EventCatalog::TYPES['slow_query']['duration'],
        'slow_http' => EventCatalog::TYPES['slow_http']['duration'], 'slow_jobs' => EventCatalog::TYPES['slow_job']['duration'],
    ];

    public function __construct(private Application $app, private LocalEventStore $store) {}

    public static function collectorError(Config $config): ?string
    {
        $local = $config->get('correlateops.driver', 'local') === 'local';
        foreach (self::DURATIONS as $collector => $key) {
            if ($config->get('correlateops.capture_'.$collector) === true
                && DurationThreshold::milliseconds($config->get('correlateops.'.$key)) === null) {
                $label = self::COLLECTORS[$collector];

                return $local
                    ? "Choose a positive minimum duration for {$label} in Settings."
                    : 'Set CORRELATEOPS_'.strtoupper($key).' to a positive whole number of milliseconds.';
            }
        }
        if ($config->get('correlateops.capture_logs') === true
            && LogCapture::level($config->get('correlateops.log_level', 'warning')) === null) {
            return $local ? 'Choose a minimum log level in Settings.' : 'Set CORRELATEOPS_LOG_LEVEL to debug, info, notice, warning, error, critical, alert or emergency.';
        }

        return null;
    }

    /** Never bake dashboard values into Laravel's configuration cache. */
    public function effective(): Config
    {
        return $this->inspect()->config;
    }

    /** @return array{Config, ?string} Configuration and revision from the same read. */
    public function forCapture(): array
    {
        $snapshot = $this->inspect();

        return [$snapshot->config, $snapshot->revision()];
    }

    public function inspect(): SettingsSnapshot
    {
        $config = $this->app['config'];
        if ($config->get('correlateops.driver') !== 'local') {
            return new SettingsSnapshot($config);
        }
        try {
            $state = $this->read();
            if (! $state['saved']) {
                return new SettingsSnapshot($config, $state);
            }
            $copy = new Repository($config->all());
            foreach ($state['values'] as $key => $value) {
                $copy->set('correlateops.'.$key, $value);
            }

            return new SettingsSnapshot($copy, $state);
        } catch (Throwable $problem) {
            // Unknown choices must never enable a collector or switch a queued producer to sync.
            $copy = new Repository($config->all());
            $copy->set('correlateops.enabled', false);
            $copy->set('correlateops.event_processing', null);
            $copy->set('correlateops.retention_days', null);
            $copy->set('correlateops.schedule_pruning', false);
            foreach (self::COLLECTORS as $key => $label) {
                $copy->set('correlateops.capture_'.$key, false);
            }

            return new SettingsSnapshot($copy, problem: $problem instanceof SettingsProblem ? $problem->getMessage() : null);
        }
    }

    /** Pruning and storage checks must never fall back to a shorter period on a read failure. */
    public function retentionPolicy(): ?array
    {
        return $this->inspect()->retention();
    }

    public function hasOtherScopes(): bool
    {
        try {
            return $this->storage()->hasOtherScopes();
        } catch (Throwable) {
            // This advisory check must not interrupt the health page.
            return false;
        }
    }

    /** Activity cache contents are untrusted and may have been written by an older release. */
    public static function observedRevision(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{12}\z/', $value) ? $value : null;
    }

    public function read(): array
    {
        $storage = $this->storage();

        return $this->state($storage, $this->load($storage));
    }

    private function load(SettingsStore $storage): array
    {
        $saved = $storage->read();
        if ($saved !== null) {
            return $saved;
        }
        if ($this->legacy($storage)->pending()) {
            throw new SettingsProblem('Monitoring settings need to be imported. Run php artisan correlateops:install --upgrade with the original storage directory.');
        }
        if ($this->app['config']->get('correlateops.require_settings_file', false) !== false) {
            throw new SettingsProblem('Required monitoring settings are missing. Check the database and selected scope.');
        }

        return ['overrides' => [], 'updated' => null];
    }

    /** Called by the installer after schema verification, never on a dashboard read. */
    public function importLegacy(): bool
    {
        $storage = $this->storage();
        $row = $storage->read();
        if ($row !== null) {
            $this->state($storage, $row);

            return false;
        }
        $imported = $this->legacy($storage)->import(function (string $json) use ($storage): void {
            $saved = $storage->decode($json);
            $state = $this->state($storage, $saved);
            $storage->save(null, $state['saved'] ? self::snapshot($state['values']) : [], $saved['revision'], $saved['updated']);
        });
        if (! $imported) {
            $this->load($storage);
        }

        return $imported;
    }

    private function state(SettingsStore $storage, array $saved): array
    {
        $defaults = $this->defaults();
        try {
            $overrides = $saved['overrides'];
            $configured = $overrides !== [];
            if ($configured && ! isset($saved['format'])) {
                // Only complete, unversioned snapshots can predate the queue option.
                $overrides += ['event_processing' => 'sync'];
            }
            // Earlier complete snapshots predate one or both opt-ins.
            $values = $configured ? $this->validate($overrides + self::OPTIONAL_DETAILS, true) : $defaults;
        } catch (SettingsProblem) {
            throw new SettingsProblem('Stored settings are invalid. Restore the saved settings from backup.');
        }

        $ordered = self::snapshot($values);
        ksort($ordered);

        return [
            'version' => hash('sha256', $storage->key.json_encode([$saved, $defaults], JSON_THROW_ON_ERROR)),
            'revision' => substr(hash('sha256', $storage->key.json_encode([$saved['revision'] ?? null, $ordered], JSON_THROW_ON_ERROR)), 0, 12),
            'values' => $values, 'defaults' => $defaults, 'saved' => $configured,
            'overrides' => array_filter($values, static fn ($value, $key) => $defaults[$key] !== $value, ARRAY_FILTER_USE_BOTH),
            'updated' => $saved['updated'],
        ];
    }

    /** Passing null restores package defaults. */
    public function save(string $version, ?array $input, bool $confirmed = false): void
    {
        if ($this->app['config']->get('correlateops.driver') !== 'local' || $this->store->configurationError() !== null) {
            throw new SettingsProblem('Check local storage configuration before saving settings.');
        }
        $storage = $this->storage();
        $saved = $this->load($storage);
        $state = $this->state($storage, $saved);
        $this->checkVersion($state, $version);
        $values = $input === null ? $state['defaults'] : $this->validate($input, true);
        if ($values['event_processing'] === 'queue' && $state['values']['event_processing'] !== 'queue') {
            $queue = $this->app->make(LocalEventQueue::class);
            $check = $this->app->make(EventDelivery::class)->withoutReporting($queue->check(...));
            if ($check['error'] !== null) {
                throw new SettingsProblem($check['error'], 422, 'event_processing');
            }
        }
        $days = $values['retention_days'];
        $scheduling = $values['schedule_pruning'] && ! $state['values']['schedule_pruning'];
        if (! $confirmed && $scheduling) {
            throw new SettingsProblem('Confirm automatic removal of expired events before scheduling pruning.', 422, 'schedule_pruning');
        }
        $currentDays = $state['values']['retention_days'];
        if (! $confirmed && ($input === null || $currentDays === null || $days < $currentDays)) {
            throw new SettingsProblem('Confirm the change before saving.', 422, $input === null ? 'reset' : 'retention_days');
        }
        // A save pins all choices, including those equal to today's defaults.
        $storage->save($saved['revision'] ?? null, $input === null ? [] : self::snapshot($values));
    }

    /** Preserve older snapshot shapes and revisions while extra details are off. */
    private static function snapshot(array $values): array
    {
        foreach (self::OPTIONAL_DETAILS as $key => $default) {
            if ($values[$key] === $default) {
                unset($values[$key]);
            }
        }

        return $values;
    }

    public function preview(array $state, string $version, array $input): int
    {
        return $this->previewRetention($state, $version, $input)['eligible'];
    }

    /** @return array{eligible: int, protected: int, limited: bool, needs_upgrade?: true} */
    public function previewRetention(array $state, string $version, array $input): array
    {
        $this->checkVersion($state, $version);
        $values = $this->validate($input, true);
        $scope = ['service' => $this->store->service(), 'environment' => $this->app['config']->get('app.env', 'production')];
        try {
            return (new EventRetention($this->store->events(), $values['retention_days'], $scope))->summary();
        } catch (Throwable) {
            throw new SettingsProblem('Cannot preview retention. Check the local event tables and try again.');
        }
    }

    private function checkVersion(array $state, string $version): void
    {
        if (! hash_equals($state['version'], $version)) {
            throw new SettingsProblem('Settings changed since you opened this page. Review the current values and try again.', 409);
        }
    }

    /** Retain only individually validated fields when redisplaying a rejected form. */
    public function draft(array $input): array
    {
        $draft = [];
        foreach (array_intersect_key($input, $this->defaults()) as $key => $value) {
            try {
                $draft += $this->validate([$key => $value], false);
            } catch (SettingsProblem) {
                $draft[$key] = null;
            }
        }

        return $draft;
    }

    private function defaults(): array
    {
        $config = $this->app['config'];
        $defaults = [];
        foreach (self::COLLECTORS as $key => $name) {
            $defaults['capture_'.$key] = $config->get('correlateops.capture_'.$key) === true;
        }
        foreach (self::DURATIONS as $key) {
            $defaults[$key] = DurationThreshold::milliseconds($config->get('correlateops.'.$key));
        }
        $defaults['log_level'] = LogCapture::level($config->get('correlateops.log_level'))?->toPsrLogLevel();
        $defaults['event_processing'] = 'sync';
        $defaults['schedule_pruning'] = false;
        $defaults['retention_days'] = PruneEvents::retention($config->get('correlateops.retention_days'));
        foreach (self::OPTIONAL_DETAILS as $key => $default) {
            $defaults[$key] = $config->get('correlateops.'.$key, $default) === true;
        }

        return $defaults;
    }

    private function validate(array $values, bool $complete): array
    {
        $keys = $this->defaults();
        if (array_diff_key($values, $keys) || ($complete && array_diff_key($keys, $values))) {
            throw new SettingsProblem('Unexpected or missing fields. Refresh the settings page and try again.', 422);
        }
        foreach ($values as $key => $value) {
            if ($key === 'schedule_pruning' || str_starts_with($key, 'capture_')) {
                if (! in_array($value, [true, false, '1', '0'], true)) {
                    throw new SettingsProblem('Choose whether to capture this activity.', 422, $key);
                }
                $values[$key] = (bool) $value;
            } elseif ($key === 'event_processing') {
                if (! in_array($value, ['sync', 'queue'], true)) {
                    throw new SettingsProblem('Choose synchronous or queued event storage.', 422, $key);
                }
            } elseif ($key === 'log_level') {
                if (! is_string($value) || ! in_array($value, array_map(static fn ($level) => $level->toPsrLogLevel(), Level::cases()), true)) {
                    throw new SettingsProblem('Choose a minimum log level.', 422, $key);
                }
            } elseif ($key === 'retention_days') {
                $values[$key] = PruneEvents::retention($value)
                    ?? throw new SettingsProblem('Enter a whole number from 1 to 3,650 days.', 422, $key);
            } else {
                $values[$key] = DurationThreshold::milliseconds($value)
                    ?? throw new SettingsProblem('Enter a positive whole number of milliseconds.', 422, $key);
            }
        }

        return $values;
    }

    private function storage(): SettingsStore
    {
        try {
            return new SettingsStore($this->store, $this->app->make(EventDelivery::class));
        } catch (Throwable) {
            throw new SettingsProblem('Check the service, environment and monitoring connection.');
        }
    }

    private function legacy(SettingsStore $storage): SettingsFile
    {
        return new SettingsFile($this->app->storagePath('app/private/correlateops'), $storage->key);
    }
}
