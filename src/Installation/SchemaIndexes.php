<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use Illuminate\Database\Schema\Builder;

/** @internal */
final readonly class SchemaIndexes
{
    private const UNIQUE = [
        'events' => [['event_id']],
        'dashboard_admins' => [['email']],
        'signals' => [['group_key']],
        'signal_evidence' => [['event_id', 'type', 'policy_version']],
        'alert_rules' => [['public_id'], ['service', 'environment', 'name']],
        'alerts' => [['public_id']],
        'alert_occurrences' => [['rule_id', 'signal_id', 'signal_count']],
        'outbox' => [['alert_id']],
        'incidents' => [['public_id'], ['alert_id']],
        'incident_timeline' => [['incident_id', 'version']],
        'incident_reviews' => [['incident_id']],
        'rule_monitors' => [['rule_id']],
        'channel_outbox' => [['alert_id', 'channel']],
        'evidence_windows' => [['group_key']],
        'detection_failures' => [['event_id']],
        'detection_scopes' => [['scope_key']],
        'retention_scans' => [['scope_key']],
        'settings' => [['scope_key']],
    ];

    private const LOOKUPS = [
        'events' => [
            'events_scope_time' => ['service', 'environment', 'occurred_at'],
            'events_monitor_cursor' => ['service', 'environment', 'kind', 'schema_version', 'id'],
            'events_occurred_at_index' => ['occurred_at'],
            'events_fingerprint_occurred_at_index' => ['fingerprint', 'occurred_at'],
            'events_kind_occurred_at_index' => ['kind', 'occurred_at'],
        ],
        'signals' => ['signals_scope_time' => ['service', 'environment', 'last_seen'], 'signals_sample_event_id_index' => ['sample_event_id']],
        'signal_evidence' => ['evidence_snapshot' => ['signal_id', 'signal_count'], 'signal_evidence_group_key_index' => ['group_key']],
        'alerts' => [
            'alerts_scope' => ['service', 'environment', 'last_seen'],
            'alerts_rule' => ['rule_id', 'active'],
            'alerts_sample_event_id_index' => ['sample_event_id'],
            'alerts_signal_id_index' => ['signal_id'],
        ],
        'alert_occurrences' => ['alert_matches' => ['alert_id', 'signal_count'], 'alert_occurrences_signal_id_index' => ['signal_id']],
        'outbox' => ['outbox_due' => ['state', 'available_at']],
        'incidents' => ['incident_scope' => ['service', 'environment', 'updated_at'], 'incidents_recovery_event_id_index' => ['recovery_event_id']],
        'rule_monitors' => ['rule_monitors_checked_at_index' => ['checked_at']],
        'channel_outbox' => ['channel_due' => ['state', 'available_at']],
        'detection_failures' => ['detection_failures_checked_at_index' => ['checked_at']],
    ];

    public function __construct(private Builder $schema) {}

    /** @return list<string> */
    public function check(string $suffix, bool $execution = false): array
    {
        $table = 'correlateops_'.$suffix;
        $sqlServer = $this->schema->getConnection()->getDriverName() === 'sqlsrv';
        $primary = $active = false;
        $unique = self::UNIQUE[$suffix];
        $lookups = self::LOOKUPS[$suffix] ?? [];
        if ($execution) {
            $lookups['events_execution'] = ['execution_id', 'occurred_at', 'id'];
        }
        foreach ($this->indexes($table) as $index) {
            $columns = $index['columns'];
            if ($index['active_only'] ?? false) {
                if ($suffix === 'alerts' && $index['unique'] && $this->sameColumns($columns, ['signal_id', 'rule_id'])) {
                    $active = true;
                }

                continue;
            }

            $primary = $primary || ($index['primary'] && $columns === ['id']);
            if ($index['unique']) {
                if ($suffix === 'alerts' && $this->sameColumns($columns, ['signal_id', 'rule_id'])) {
                    throw new InstallProblem('An unfiltered unique rule and signal pair prevents retaining resolved alerts. Check the active alert index.');
                }
                if ($suffix === 'alerts' && $this->sameColumns($columns, ['signal_id', 'rule_id', 'active'])) {
                    if ($sqlServer || ($index['nulls_not_distinct'] ?? false)) {
                        throw new InstallProblem('The active alert index must allow multiple resolved alerts. Check NULL handling and the SQL Server filter.');
                    }
                    $active = true;
                }
                foreach ($unique as $key => $required) {
                    if ($this->sameColumns($columns, $required)) {
                        unset($unique[$key]);
                    }
                }
            }
            foreach ($lookups as $key => $required) {
                if (in_array($index['type'], [null, 'btree', 'clustered', 'nonclustered'], true)
                    && array_slice($columns, 0, count($required)) === $required) {
                    unset($lookups[$key]);
                }
            }
        }

        if (! $primary) {
            throw new InstallProblem("Expected {$table}.id as the sole primary key. Check index metadata permissions.");
        }
        if ($unique) {
            throw new InstallProblem("Expected a unique index on {$table} (".implode(', ', reset($unique)).').');
        }
        if ($suffix === 'alerts' && ! $active) {
            $key = $sqlServer ? '(signal_id, rule_id) WHERE active IS NOT NULL' : '(signal_id, active, rule_id)';
            throw new InstallProblem("Check the unique index on {$table} {$key}.");
        }

        $warnings = [];
        foreach ($lookups as $name => $columns) {
            $warnings[] = "Missing performance index correlateops_{$name} on {$table} (".implode(', ', $columns).').';
        }

        return $warnings;
    }

    private function sameColumns(array $actual, array $expected): bool
    {
        return count($actual) === count($expected) && ! array_diff($expected, $actual);
    }

    /** Supplement Laravel's index listing with details that change uniqueness or lookup coverage. */
    private function indexes(string $table): iterable
    {
        $db = $this->schema->getConnection();
        $driver = $db->getDriverName();
        $sql = match ($driver) {
            'sqlite' => "select i.name, m.sql, exists (select 1 from pragma_index_info(i.name, 'main') x where x.cid < 0) as expression
                from pragma_index_list(?, 'main') i left join main.sqlite_master m on m.type = 'index' and m.name = i.name
                where i.partial = 1 or expression",
            'pgsql' => 'select ic.relname as name, i.indnkeyatts as key_count,
                (i.indpred is not null or i.indexprs is not null or not i.indisvalid) as restricted, '
                .(version_compare($db->getServerVersion(), '15', '>=') ? 'i.indnullsnotdistinct' : 'false').' as nulls_not_distinct
                from pg_index i join pg_class ic on ic.oid = i.indexrelid
                join pg_class t on t.oid = i.indrelid join pg_namespace n on n.oid = t.relnamespace
                where n.nspname = current_schema() and t.relname = ?',
            'sqlsrv' => 'select i.name, i.is_disabled, i.is_hypothetical, i.has_filter, i.filter_definition,
                (select count(*) from sys.index_columns c where c.object_id = i.object_id
                 and c.index_id = i.index_id and c.key_ordinal > 0) as key_count
                from sys.indexes i join sys.tables t on i.object_id = t.object_id
                where t.schema_id = schema_id() and t.name = ?',
            default => 'select distinct index_name as name from information_schema.statistics
                where table_schema = database() and table_name = ? and (sub_part is not null or column_name is null)',
        };
        $details = [];
        foreach ($db->selectFromWriteConnection($sql, [$db->getTablePrefix().$table]) as $row) {
            $details[strtolower($row->name)] = $row;
        }

        foreach ($this->schema->getIndexes($table) as $index) {
            $detail = $details[$index['name']] ?? null;
            if ($driver === 'pgsql' || $driver === 'sqlsrv') {
                if (! $detail) {
                    throw new InstallProblem("Storage compatibility unknown. Check index metadata permissions for {$table}.");
                }
                // Laravel orders SQL Server's included columns first (ordinal zero), PostgreSQL's last.
                $count = (int) $detail->key_count;
                if ($driver === 'sqlsrv') {
                    if ($detail->is_disabled || $detail->is_hypothetical || ! $count) {
                        continue;
                    }
                    $index['columns'] = array_slice($index['columns'], -$count);
                    if ($detail->has_filter) {
                        if ($detail->filter_definition === null) {
                            throw new InstallProblem("Storage compatibility unknown. Check filtered index metadata permissions for {$table}.");
                        }
                        if (! preg_match('/^\s*\(*\s*(?:\[active\]|active)\s+is\s+not\s+null\s*\)*\s*$/i', $detail->filter_definition)) {
                            continue;
                        }
                        $index['active_only'] = true;
                    }
                } else {
                    if ($detail->restricted) {
                        continue;
                    }
                    $index['columns'] = array_slice($index['columns'], 0, $count);
                    $index['nulls_not_distinct'] = $detail->nulls_not_distinct;
                }
            } elseif ($detail) {
                // Only this exact SQLite predicate covers every linked event. Reject other
                // partial indexes, expressions and MySQL prefix indexes.
                if ($driver !== 'sqlite' || $detail->expression || $index['unique']
                    || $index['columns'] !== ['execution_id', 'occurred_at', 'id']
                    || ! preg_match('/\)\s+where\s+execution_id\s+is\s+not\s+null\s*\z/i', $detail->sql ?? '')) {
                    continue;
                }
            }

            yield $index;
        }
    }
}
