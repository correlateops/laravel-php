<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/** @internal A hint for finding candidates. It confers no permission to delete them. */
final readonly class RetentionCursor
{
    private const TABLE = 'correlateops_retention_scans';

    private string $key;

    public function __construct(private ConnectionInterface $db, ?array $scope)
    {
        if ($scope !== null) {
            ksort($scope);
        }
        $this->key = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }

    /** @return array{after_id:int, through_id:int, days:int}|null */
    public function read(): ?array
    {
        $row = $this->db->table(self::TABLE)->useWritePdo()->where('scope_key', $this->key)->first();

        return $row ? ['after_id' => (int) $row->after_id, 'through_id' => (int) $row->through_id, 'days' => (int) $row->days] : null;
    }

    public static function installed(ConnectionInterface $db): bool
    {
        return $db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /** Never move a newer scan back if an overlapping run finishes late. */
    public function advance(?array $before, ?array $next): void
    {
        if ($before === $next) {
            return;
        }
        $table = $this->db->table(self::TABLE);
        if ($before === null) {
            try {
                $table->insert(['scope_key' => $this->key] + $next);
            } catch (UniqueConstraintViolationException) {
                // A concurrent run already established a position for this scope.
            }

            return;
        }
        $current = $table->where('scope_key', $this->key)->where($before);
        if ($next === null) {
            $current->delete();
        } else {
            $current->update($next);
        }
    }
}
