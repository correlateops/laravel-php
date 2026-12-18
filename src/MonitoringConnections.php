<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use PDO;
use RuntimeException;
use WeakMap;

/** @internal Isolate monitoring inserts from the caller's lastInsertId and transaction. */
final class MonitoringConnections
{
    /** @var WeakMap<Connection, MonitoringWriter> */
    private WeakMap $writers;

    /** @var WeakMap<Connection, true> */
    private WeakMap $legacyEvents;

    public function __construct(private readonly ConnectionFactory $factory)
    {
        $this->writers = new WeakMap;
        $this->legacyEvents = new WeakMap;
    }

    /** Keep metadata queries off the capture path. Only an unknown column permits a legacy retry. */
    public function insertLinkedEvents(Builder $events, array $rows): bool
    {
        $db = $events->getConnection();
        if (! isset($this->legacyEvents[$db])) {
            try {
                return $events->insert($rows);
            } catch (QueryException $error) {
                // Inspect only the driver diagnostic, never the interpolated SQL or bindings.
                $message = explode("\n", $error->errorInfo[2] ?? '', 2)[0];
                $missing = match ($db->getDriverName()) {
                    'sqlite' => ($error->errorInfo[1] ?? null) === 1 && str_ends_with($message, 'has no column named execution_id'),
                    'pgsql' => $error->getCode() === '42703',
                    'mysql', 'mariadb', 'sqlsrv' => $error->getCode() === '42S22',
                    default => false,
                };
                if (! $missing || ! preg_match('/\bexecution_id\b/', $message)) {
                    throw $error;
                }
                $this->legacyEvents[$db] = true;
            }
        }
        foreach ($rows as $index => $row) {
            unset($rows[$index]['execution_id']);
        }

        return $events->insert($rows);
    }

    public function writer(Connection $source): Connection
    {
        self::assertIdle($source);
        if (! isset($this->writers[$source])) {
            // The resolved connection contains the write configuration, without read replicas.
            $settings = $source->getConfig();
            unset($settings['options'][PDO::ATTR_PERSISTENT]);
            if ($source->getDriverName() === 'sqlite') {
                $settings['busy_timeout'] = 50;
                $settings['options'][PDO::ATTR_TIMEOUT] = 0;
            }
            $this->writers[$source] = new MonitoringWriter($this->factory->make($settings));
        }

        $writer = $this->writers[$source]->connection;
        self::assertIdle($writer);

        return $writer;
    }

    private static function assertIdle(Connection $connection): void
    {
        $pdo = $connection->getRawPdo();
        if ($connection->pretending() || $connection->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
            throw new RuntimeException('The database connection is busy.');
        }
    }

    public static function checkRedis(object $client): void
    {
        // PhpRedis sends commands to the caller's transaction or pipeline outside atomic mode.
        if (method_exists($client, 'getMode') && $client->getMode() !== 0) {
            throw new RuntimeException('The Redis connection is busy.');
        }
    }
}
