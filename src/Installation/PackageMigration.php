<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use Illuminate\Contracts\Foundation\Application;

/** @internal */
final readonly class PackageMigration
{
    public const RETIRED = '2026_12_16_000001_use_integer_correlateops_event_keys.php';

    private const FILES = [
        'correlateops-migrations' => ['2026_12_15_000000_create_correlateops_events_table.php', ['events']],
        'correlateops-dashboard-migrations' => ['2026_12_15_000001_create_correlateops_dashboard_admins_table.php', ['dashboard_admins']],
        'correlateops-signal-migrations' => ['2026_12_15_000002_create_correlateops_signals_tables.php', ['signals', 'signal_evidence']],
        'correlateops-alert-migrations' => ['2026_12_15_000003_create_correlateops_alerts_tables.php', ['alert_rules', 'alerts', 'alert_occurrences']],
        'correlateops-notification-migrations' => ['2026_12_15_000004_create_correlateops_outbox_table.php', ['outbox']],
        'correlateops-incident-migrations' => ['2026_12_15_000005_create_correlateops_incidents_tables.php', ['incidents', 'incident_timeline']],
        'correlateops-review-migrations' => ['2026_12_16_000000_create_correlateops_incident_reviews_table.php', ['incident_reviews']],
        'correlateops-monitor-migrations' => ['2026_12_16_000001_create_correlateops_monitor_rules_tables.php', ['rule_monitors', 'channel_outbox']],
        'correlateops-window-migrations' => ['2026_12_17_000000_create_correlateops_evidence_windows_table.php', ['evidence_windows']],
        'correlateops-detection-migrations' => ['2026_12_17_000001_create_correlateops_detection_failures_table.php', ['detection_scopes', 'detection_failures']],
        'correlateops-execution-migrations' => ['2026_12_17_000002_add_execution_id_to_correlateops_events_table.php', [], ['events' => 'execution_id']],
        'correlateops-retention-migrations' => ['2026_12_18_000000_create_correlateops_retention_scans_table.php', ['retention_scans']],
        'correlateops-settings-migrations' => ['2026_12_22_000000_create_correlateops_settings_table.php', ['settings']],
    ];

    /**
     * @param  list<string>  $tables  Tables created by this migration.
     * @param  array<string, string>  $columns  Columns added to existing tables, keyed by table suffix.
     */
    private function __construct(
        public string $source,
        public string $target,
        public ?string $legacy,
        public array $tables,
        public array $columns,
    ) {}

    public static function directory(Application $app): string
    {
        // Resolve before Migrator::usingConnection temporarily changes Laravel's default.
        $connection = $app['config']->get('correlateops.connection');

        return $connection !== null && $connection !== $app['config']->get('database.default') ? 'correlateops' : 'migrations';
    }

    /** @return array<string, self> Indexed by the existing vendor:publish tags. */
    public static function all(Application $app): array
    {
        $directory = self::directory($app);
        $files = [];
        foreach (self::FILES as $tag => $definition) {
            [$file, $tables] = $definition;
            $files[$tag] = new self(
                __DIR__.'/../../database/migrations/'.$file,
                $app->databasePath($directory.'/'.$file),
                $directory === 'migrations' ? null : $app->databasePath('migrations/'.$file),
                $tables,
                $definition[2] ?? [],
            );
        }

        return $files;
    }
}
