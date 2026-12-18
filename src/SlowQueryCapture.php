<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Database\Events\QueryExecuted;

/** @internal */
final readonly class SlowQueryCapture
{
    public const DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv', 'other'];

    public function __construct(
        private EventDelivery $delivery,
        private int $threshold,
        private ?string $telemetryConnection,
        private ?Closure $source = null,
    ) {}

    public function executed(QueryExecuted $event): void
    {
        $duration = $event->time;
        if ($duration === null || ! is_finite($duration) || $duration < $this->threshold) {
            return;
        }

        $connection = $event->connectionName;
        if ($this->telemetryConnection !== null && ($connection === $this->telemetryConnection
            || str_starts_with((string) $connection, $this->telemetryConnection.'::'))) {
            return;
        }

        $this->delivery->capture(static function () use ($event, $duration): ?array {
            if ($event->connection->pretending()) {
                return null;
            }
            $driver = $event->connection->getDriverName();

            return [
                'event_type' => 'custom.operational_event',
                'attributes' => ['sdk_kind' => 'slow_query'],
                'payload' => [
                    'duration_ms' => $duration,
                    'driver' => in_array($driver, self::DRIVERS, true) ? $driver : 'other',
                ],
            ];
        }, querySource: $this->source);
    }
}
