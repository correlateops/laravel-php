<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LengthException;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class LocalEventStore
{
    public function __construct(private Application $app) {}

    public function service(): string
    {
        $config = $this->app['config'];
        $service = $config->get('correlateops.service');
        if ($service !== null) {
            return is_string($service) ? $service : '';
        }

        $name = $config->get('app.name', 'laravel');
        if (! is_string($name)) {
            return '';
        }

        return EventPayload::validIdentifier($name) ? $name : Str::slug($name);
    }

    /** The local settings scope is fixed when automatic listeners are registered. */
    public function scope(): array
    {
        $config = $this->app['config'];

        return [
            $this->service(), $config->get('app.env', 'production'),
            $config->get('correlateops.connection') ?? $config->get('database.default'),
        ];
    }

    public function configurationError(): ?string
    {
        $config = $this->app['config']->get('correlateops');
        if (($config['driver'] ?? null) !== 'local' || $this->app['config']->get('correlateops.delivery', 'sync') !== 'sync') {
            return 'Local storage requires CORRELATEOPS_DRIVER=local and CORRELATEOPS_DELIVERY=sync.';
        }
        $config['service'] ??= $this->service();
        $environment = $this->app['config']->get('app.env', 'production');
        if (! EventPayload::validIdentifier($environment)) {
            return 'Use a short application environment identifier without spaces.';
        }

        return EventPayload::configurationError($config);
    }

    public function events(): Builder
    {
        $name = $this->app['config']->get('correlateops.connection');
        if ($name !== null && (! is_string($name) || ! preg_match('/\A[\w-]+\z/', $name))) {
            throw new RuntimeException('Invalid storage connection.');
        }
        $db = $this->app['db']->connection($name);
        if ($db->pretending() || $db->transactionLevel() !== 0) {
            throw new RuntimeException('Storage connection is busy.');
        }
        // A separate file handle bounds SQLite lock waits without altering the host session.
        if ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() !== ':memory:') {
            $db = $this->app->make(MonitoringConnections::class)->writer($db);
        } elseif ($db->getPdo()->inTransaction()) {
            throw new RuntimeException('Storage connection is busy.');
        }

        return $db->table('correlateops_events')->useWritePdo();
    }

    public function prune(int $days, ?array $scope = null, bool $dryRun = false): int
    {
        $retention = new EventRetention($this->events(), $days, $scope);

        return $dryRun ? $retention->preview() : $retention->prune();
    }

    public function available(): bool
    {
        try {
            $this->events()->first(['id', 'event_id', 'occurred_at']);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param list<array<string, mixed>> $events */
    public function capture(array $events, ?LocalEventReceipt $receipt = null, ?Closure $querySource = null): DeliveryMetric
    {
        if ($this->configurationError() !== null) {
            return DeliveryMetric::InvalidConfiguration;
        }

        $prepared = $this->prepare($events);

        $fromQuery = ($prepared[0]['attributes']['sdk_kind'] ?? null) === 'slow_query';
        $result = $this->insert($prepared, $fromQuery, $querySource);
        if ($result === DeliveryMetric::Stored) {
            $receipt?->accepted($prepared);
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public function prepare(array $events): array
    {
        $config = $this->app['config'];
        $service = $this->service();
        $release = $config->get('correlateops.release');
        $execution = $this->app->bound(ExecutionContext::class) ? $this->app->make(ExecutionContext::class)->current() : null;
        $prepared = [];
        $bytes = strlen('{"events":[]}');
        foreach ($events as $event) {
            unset($event['execution_id']);
            $item = EventPayload::capture($event, $service, $release);
            if (count($events) > 1) {
                $bytes += strlen(json_encode($item, JSON_THROW_ON_ERROR)) + ($prepared === [] ? 0 : 1);
                if ($bytes > PreparedBatch::MAX_BYTES) {
                    throw new LengthException('The encoded batch exceeds 512 KiB.');
                }
            }
            $prepared[] = $item;
        }

        // Keep the original batch limit. Near the limit prefer all events without links.
        if ($execution !== null && $bytes + count($events) * strlen(',"execution_id":"'.$execution.'"') <= PreparedBatch::MAX_BYTES) {
            foreach ($prepared as $index => $item) {
                $prepared[$index]['execution_id'] = $execution;
            }
        }

        return $prepared;
    }

    /** @param list<array<string, mixed>> $events Already sanitized and assigned occurrence IDs. */
    public function store(array $events): DeliveryMetric
    {
        return $this->insert($events, fromQuery: false);
    }

    private function insert(array $events, bool $fromQuery, ?Closure $querySource = null): DeliveryMetric
    {
        try {
            $table = $this->events();
            // QueryExecuted runs before the host reads lastInsertId on these drivers.
            if ($fromQuery && in_array($table->getConnection()->getDriverName(), ['mysql', 'mariadb', 'sqlsrv'], true)) {
                $writer = $this->app->make(MonitoringConnections::class)->writer($table->getConnection());
                $table = $writer->table('correlateops_events')->useWritePdo();
            }
        } catch (Throwable) {
            return DeliveryMetric::StorageUnavailable;
        }

        if ($querySource !== null) {
            SlowQuerySource::attach($events[0], $querySource);
        }
        $rows = [];
        $linked = false;
        foreach ($events as $event) {
            $attributes = $event['attributes'];
            $linked = $linked || isset($event['execution_id']);
            $rows[] = [
                'event_id' => $event['external_event_id'],
                'schema_version' => $event['schema_version'],
                'event_type' => $event['event_type'],
                'kind' => EventPayload::kind($attributes),
                'fingerprint' => $attributes['error_fingerprint'] ?? null,
                'severity' => $event['severity'] ?? null,
                'service' => $attributes['service'],
                'environment' => $this->app['config']->get('app.env', 'production'),
                'release' => $attributes['release'] ?? null,
                'attributes' => json_encode($attributes, JSON_THROW_ON_ERROR),
                'payload' => json_encode($event['payload'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'occurred_at' => str_replace(['T', 'Z'], [' ', ''], $event['occurred_at']),
            ];
        }

        try {
            if ($linked) {
                foreach (array_values($events) as $i => $event) {
                    $id = $event['execution_id'] ?? null;
                    $rows[$i]['execution_id'] = ExecutionContext::valid($id) ? $id : null;
                }
            }
            try {
                $stored = $linked
                    ? $this->app->make(MonitoringConnections::class)->insertLinkedEvents($table, $rows)
                    : $table->insert($rows);

                return $stored ? DeliveryMetric::Stored : DeliveryMetric::StorageUnavailable;
            } catch (UniqueConstraintViolationException) {
                // A replay of an already committed batch must never overwrite evidence.
                if ($table->whereIn('event_id', array_column($rows, 'event_id'))->count() === count($rows)) {
                    return DeliveryMetric::Stored;
                }
            }
        } catch (Throwable) {
            // Do not expose SQL, bindings or host database errors.
        }

        return DeliveryMetric::StorageUnavailable;
    }
}
