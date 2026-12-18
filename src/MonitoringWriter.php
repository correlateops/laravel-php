<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Database\Connection;
use Throwable;

/** @internal Owns only the separate connection created by MonitoringConnections. */
final readonly class MonitoringWriter
{
    public function __construct(public Connection $connection) {}

    public function __destruct()
    {
        // Laravel's grammar refers back to its connection. Release the PDO at scope
        // teardown or when the source disappears, without waiting for cyclic GC.
        try {
            $this->connection->disconnect();
        } catch (Throwable) {
            // Cleanup must never interrupt the host worker.
        }
    }
}
