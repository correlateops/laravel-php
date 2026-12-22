<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use CorrelateOps\LaravelPhp\SettingsStore;
use Illuminate\Database\Schema\Builder;

/** @internal The integer-key development baseline. Only inspect metadata during setup. */
final readonly class SchemaBaseline
{
    // Keep the installed contract independent of migration PHP, which must never run during a preview.
    private const REQUIRED = [
        'events' => 'event_id schema_version event_type kind service environment attributes payload occurred_at',
        'dashboard_admins' => 'email password',
        'signals' => 'group_key type policy_version service environment fingerprint window_start first_seen last_seen occurrences severity sample_event_id',
        'signal_evidence' => 'event_id type policy_version group_key',
        'alert_rules' => 'public_id service environment name minimum severity enabled version created_by updated_by',
        'alerts' => 'public_id service environment rule_id signal_id sample_event_id rule_name severity status version signal_count first_seen last_seen opened_at',
        'alert_occurrences' => 'alert_id rule_id rule_version rule_name minimum signal_id signal_count signal_severity severity recorded_at',
        'outbox' => 'alert_id destination severity occurrences state attempts available_at expires_at',
        'incidents' => 'public_id service environment alert_id signal_count first_seen last_seen title summary severity status version declared_at updated_at',
        'incident_timeline' => 'incident_id version actor_id action status recorded_at',
        'incident_reviews' => 'incident_id incident_version resolved_at closed_at reviewer_id root_cause lessons blocking_assessment follow_up follow_up_summary',
        'rule_monitors' => 'rule_id definition cursor started_at checked_at last_activity cooldown_until',
        'channel_outbox' => 'alert_id channel destination severity occurrences state attempts available_at expires_at',
        'evidence_windows' => 'group_key ends_at',
        'detection_failures' => 'event_id reason checked_at',
        'detection_scopes' => 'scope_key checked_at',
        'retention_scans' => 'scope_key days after_id through_id',
        'settings' => 'scope_key revision payload',
    ];

    private const NULLABLE = [
        'events' => 'fingerprint severity release',
        'dashboard_admins' => 'created_at updated_at',
        'signal_evidence' => 'signal_id signal_count',
        'alert_rules' => 'created_at updated_at',
        'alerts' => 'acknowledged_by acknowledged_at resolved_by resolved_at resolution active',
        'outbox' => 'outcome',
        'incidents' => 'owner_id acknowledged_at finished_at recovery_event_id recovery_event_public_id recovery_kind recovery_occurred_at recovery_release assessment',
        'incident_timeline' => 'note',
        'incident_reviews' => 'follow_up_owner_id reference',
        'rule_monitors' => 'loss_count',
        'channel_outbox' => 'outcome',
    ];

    // These values are omitted by the writers. A different default can enable a rule or skip a delivery.
    private const DEFAULTS = [
        'alert_rules' => ['enabled' => '0', 'version' => '1'],
        'outbox' => ['state' => 'pending', 'attempts' => '0'],
        'channel_outbox' => ['state' => 'pending', 'attempts' => '0'],
    ];

    private const REFERENCES = [
        'signals' => ['sample_event_id' => ['events', 'restrict']],
        'signal_evidence' => ['event_id' => ['events', 'cascade'], 'signal_id' => ['signals', 'set null']],
        'alerts' => ['rule_id' => ['alert_rules', 'restrict'], 'signal_id' => ['signals', 'restrict'], 'sample_event_id' => ['events', 'restrict']],
        'alert_occurrences' => ['alert_id' => ['alerts', 'cascade'], 'rule_id' => ['alert_rules', 'restrict'], 'signal_id' => ['signals', 'restrict']],
        'outbox' => ['alert_id' => ['alerts', 'cascade']],
        'incidents' => ['alert_id' => ['alerts', 'restrict'], 'recovery_event_id' => ['events', 'set null']],
        'incident_timeline' => ['incident_id' => ['incidents', 'cascade']],
        'incident_reviews' => ['incident_id' => ['incidents', 'cascade']],
        'rule_monitors' => ['rule_id' => ['alert_rules', 'cascade']],
        'channel_outbox' => ['alert_id' => ['alerts', 'cascade']],
        'detection_failures' => ['event_id' => ['events', 'cascade']],
    ];

    private const NUMERIC = [
        'alert_rules' => ['created_by', 'updated_by'],
        'alerts' => ['acknowledged_by', 'resolved_by'],
        'incidents' => ['owner_id'],
        'incident_timeline' => ['actor_id'],
        'incident_reviews' => ['reviewer_id', 'follow_up_owner_id'],
        'rule_monitors' => ['cursor', 'started_at', 'checked_at', 'last_activity', 'cooldown_until', 'loss_count'],
        'outbox' => ['available_at', 'expires_at'],
        'channel_outbox' => ['available_at', 'expires_at'],
        'evidence_windows' => ['ends_at'],
        'detection_failures' => ['checked_at'],
        'detection_scopes' => ['checked_at'],
        'retention_scans' => ['after_id', 'through_id'],
    ];

    private const PUBLIC_KEYS = [
        'events' => ['event_id' => 32],
        'signals' => ['group_key' => 64],
        'signal_evidence' => ['group_key' => 64],
        'evidence_windows' => ['group_key' => 64],
        'detection_scopes' => ['scope_key' => 64],
        'retention_scans' => ['scope_key' => 64],
        'alert_rules' => ['public_id' => 36],
        'alerts' => ['public_id' => 36],
        'incidents' => ['public_id' => 36, 'recovery_event_public_id' => 32],
    ];

    private string $driver;

    public string $namespace;

    public function __construct(private Builder $schema)
    {
        $db = $schema->getConnection();
        $this->driver = (string) $db->getDriverName();
        $enforced = match ($this->driver) {
            'sqlite' => $db->scalar('pragma foreign_keys', [], false),
            'mysql', 'mariadb' => $db->scalar('select @@session.foreign_key_checks', [], false),
            'pgsql' => $db->scalar('show session_replication_role', [], false) !== 'replica',
            'sqlsrv' => true, // SQL Server enforcement is per constraint.
            default => throw new InstallProblem('Storage compatibility unknown. Use a supported database driver.'),
        };
        if (! $enforced) {
            throw new InstallProblem('Enable foreign key enforcement on the monitoring connection before setup. Retention and deletion rely on these constraints.');
        }

        // PostgreSQL skips absent or inaccessible schemas at the start of the search path.
        $namespace = $this->driver === 'pgsql' ? $db->scalar('select current_schema()', [], false) : $schema->getCurrentSchemaName();
        if (! is_string($namespace) || $namespace === '') {
            throw new InstallProblem('Storage compatibility unknown. Check the current schema and metadata permissions.');
        }
        $this->namespace = $namespace;
    }

    /** @return list<string> Non-blocking performance advice. */
    public function check(string $suffix): array
    {
        $table = 'correlateops_'.$suffix;
        $columns = array_column($this->schema->getColumns($table), null, 'name');
        if (! $columns) {
            throw new InstallProblem("Storage compatibility unknown. Check metadata permissions on {$table}.");
        }
        $this->checkColumns($suffix, $columns);
        $this->checkKeys($suffix, $columns);

        $execution = $suffix === 'events' && $this->checkExecution($table, $columns);

        return (new SchemaIndexes($this->schema))->check($suffix, $execution);
    }

    private function checkExecution(string $table, array $columns): bool
    {
        // Laravel's hasColumn matches case-insensitively. A quoted name can differ on PostgreSQL.
        $execution = $columns['execution_id'] ?? null;
        if (! $execution && ! isset(array_change_key_case($columns)['execution_id'])) {
            return false;
        }
        if (! $execution || ! $execution['nullable'] || ! $this->text($execution, 34)
            || ! in_array(strtolower(trim((string) $execution['default'], '() ')), ['', 'null'], true)
            || ! $this->caseSensitive($table, 'execution_id', $execution['collation'])) {
            throw new InstallProblem('Expected nullable, case-sensitive 34-character correlateops_events.execution_id with a null default.');
        }

        return true;
    }

    private function checkColumns(string $suffix, array $columns): void
    {
        $table = 'correlateops_'.$suffix;
        if (! isset($columns['id']) || ! $this->bigInteger($columns['id']) || ! $columns['id']['auto_increment']) {
            throw new InstallProblem("Expected an auto-incrementing 64-bit {$table}.id. Legacy character-key upgrades are unsupported. Keep a backup with the previous package or install into an empty database.");
        }

        $required = explode(' ', self::REQUIRED[$suffix]);
        $nullable = isset(self::NULLABLE[$suffix]) ? explode(' ', self::NULLABLE[$suffix]) : [];
        foreach (array_merge($required, $nullable) as $name) {
            if (! isset($columns[$name])) {
                throw new InstallProblem("Missing required column {$table}.{$name}. Review the installed schema before upgrading.");
            }
            $optional = in_array($name, $nullable, true);
            if ($columns[$name]['nullable'] !== $optional) {
                $expected = $optional ? 'allow' : 'reject';
                throw new InstallProblem("The column {$table}.{$name} must {$expected} NULL.");
            }
        }
        foreach (self::DEFAULTS[$suffix] ?? [] as $name => $expected) {
            $value = trim((string) $columns[$name]['default'], '() ');
            if ($this->driver === 'pgsql') {
                $value = preg_replace('/::(?:character varying|smallint)$/', '', $value);
                if ($name === 'enabled' && $value === 'false') {
                    $value = '0';
                }
            }
            if (! in_array($value, [$expected, "'{$expected}'", "N'{$expected}'"], true)) {
                throw new InstallProblem("Expected {$table}.{$name} to default to {$expected}.");
            }
        }
        if ($suffix === 'settings') {
            foreach (['scope_key' => 64, 'revision' => 32, 'payload' => SettingsStore::MAX_BYTES] as $name => $length) {
                if (! $this->text($columns[$name], $length)) {
                    throw new InstallProblem("Expected {$table}.{$name} to hold at least {$length} characters of text.");
                }
            }
        }
        if (in_array('service', $required, true)) {
            foreach (['service', 'environment'] as $name) {
                if (! $this->text($columns[$name], 128) || ! $this->caseSensitive($table, $name, $columns[$name]['collation'])) {
                    throw new InstallProblem("Expected a case-sensitive 128-character scope for {$table}.{$name}.");
                }
            }
        }
    }

    private function checkKeys(string $suffix, array $columns): void
    {
        $table = 'correlateops_'.$suffix;
        foreach (self::PUBLIC_KEYS[$suffix] ?? [] as $name => $length) {
            $column = $columns[$name];
            $uuid = $name === 'public_id' && in_array($column['type_name'], ['uuid', 'uniqueidentifier'], true);
            if (! $uuid && ! $this->text($column, $length)) {
                throw new InstallProblem("Check the public identifier {$table}.{$name}. It must preserve {$length}-character links.");
            }
        }
        foreach (self::NUMERIC[$suffix] ?? [] as $name) {
            if (! $this->bigInteger($columns[$name])) {
                throw new InstallProblem("Expected a 64-bit integer for {$table}.{$name}.");
            }
        }
        if (! isset(self::REFERENCES[$suffix])) {
            return;
        }
        $db = $this->schema->getConnection();
        if ($this->driver === 'sqlsrv' && $db->scalar(
            'select count(*) from sys.foreign_keys fk join sys.tables t on fk.parent_object_id = t.object_id
             where t.schema_id = schema_id() and t.name = ? and (fk.is_disabled = 1 or fk.is_not_trusted = 1)',
            [$db->getTablePrefix().$table], false
        )) {
            throw new InstallProblem("Check disabled or untrusted foreign keys on {$table}.");
        }
        $keys = $this->schema->getForeignKeys($table);
        foreach (self::REFERENCES[$suffix] as $name => [$parent, $action]) {
            $target = $db->getTablePrefix().'correlateops_'.$parent;
            if (! $this->bigInteger($columns[$name]) || ! $this->references($keys, $name, $target, $action)) {
                throw new InstallProblem("Check the 64-bit foreign key {$table}.{$name} to correlateops_{$parent}.id and its delete action ({$action}).");
            }
        }
    }

    private function bigInteger(array $column): bool
    {
        return match ($this->driver) {
            'sqlite' => $column['type_name'] === 'integer',
            'pgsql' => $column['type_name'] === 'int8',
            'sqlsrv' => $column['type_name'] === 'bigint',
            default => $column['type_name'] === 'bigint' && str_contains($column['type'], 'unsigned'),
        };
    }

    private function text(array $column, int $length): bool
    {
        if (! in_array($column['type_name'], ['varchar', 'char', 'bpchar', 'nvarchar', 'nchar', 'text'], true)) {
            return false;
        }
        if ($this->driver === 'sqlite') {
            return true;
        }

        // SQL Server reports the byte length of Unicode columns.
        $minimum = $this->driver === 'sqlsrv' && str_starts_with($column['type_name'], 'n') ? $length * 2 : $length;

        return ! preg_match('/\((\d+)\)/', $column['type'], $matches) || (int) $matches[1] >= $minimum;
    }

    private function caseSensitive(string $table, string $name, ?string $collation): bool
    {
        $db = $this->schema->getConnection();
        if ($this->driver === 'pgsql') {
            // Nondeterministic collations (PostgreSQL 12+) can fold case even for varchar.
            return version_compare($db->getServerVersion(), '12', '<') || (bool) $db->scalar(
                'select c.collisdeterministic from pg_attribute a join pg_class t on a.attrelid = t.oid
                 join pg_namespace n on n.oid = t.relnamespace join pg_collation c on c.oid = a.attcollation
                 where n.nspname = current_schema() and t.relname = ? and a.attname = ?',
                [$db->getTablePrefix().$table, $name], false
            );
        }
        $collation = strtolower((string) $collation);

        return match ($this->driver) {
            'sqlite' => in_array($collation, ['', 'binary'], true),
            'sqlsrv' => (bool) preg_match('/_(bin2?|cs)(_|$)/', $collation),
            default => (bool) preg_match('/_(bin|cs)(_|$)/', $collation),
        };
    }

    private function references(array $keys, string $name, string $parent, string $action): bool
    {
        foreach ($keys as $key) {
            if ($key['columns'] === [$name] && $key['foreign_table'] === $parent && $key['foreign_schema'] === $this->namespace
                && $key['foreign_columns'] === ['id'] && ($key['on_delete'] === 'no action' ? 'restrict' : $key['on_delete']) === $action) {
                return true;
            }
        }

        return false;
    }
}
