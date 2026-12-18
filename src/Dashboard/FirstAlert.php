<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use Illuminate\Database\Query\Builder;

/** @internal Read-only defaults for the optional setup walkthrough. */
final class FirstAlert
{
    public const EXAMPLE = [
        'name' => 'First alert', 'monitor' => 'custom', 'event_name' => 'correlateops.test',
        'threshold' => 1, 'minutes' => 5, 'channels' => [],
    ];

    /** A past alert can guide cleanup. Only the operator can verify the exact receipt. */
    public static function step(object $example, Builder $alerts): ?string
    {
        if (! $example->monitor?->sameAs(MonitorRule::from(self::EXAMPLE))) {
            return null;
        }

        return match (true) {
            $example->unresolved > 0 => 'verify',
            ! $example->enabled => (int) $example->version === 1 ? 'enable' : null,
            $alerts->where('rule_id', $example->id)->exists() => 'cleanup',
            $example->pending > 0 => 'detect',
            default => 'record',
        };
    }

    public static function installed(Builder $events): bool
    {
        $schema = $events->getConnection()->getSchemaBuilder();
        foreach (['rule_monitors', 'channel_outbox', 'alert_rules', 'alerts', 'alert_occurrences', 'signals', 'signal_evidence'] as $table) {
            if (! $schema->hasTable('correlateops_'.$table)) {
                return false;
            }
        }

        // The detector uses both tables together, or neither on an older installation.
        return $schema->hasTable('correlateops_detection_failures') === $schema->hasTable('correlateops_detection_scopes');
    }
}
