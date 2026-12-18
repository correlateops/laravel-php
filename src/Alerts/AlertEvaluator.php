<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use CorrelateOps\LaravelPhp\Notifications\NotificationOutbox;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

/** @internal */
final readonly class AlertEvaluator
{
    public function __construct(private NotificationOutbox $notifications) {}

    /**
     * Called inside the detector transaction, once per batch of changed exception Signals.
     *
     * @param  list<array<string, mixed>>  $signals
     * @return int Repeated-exception webhooks that failed at opening.
     */
    public function evaluate(ConnectionInterface $db, array $signals): int
    {
        if (! $signals || ! $db->getSchemaBuilder()->hasTable('correlateops_alerts')) {
            return 0;
        }

        $failed = 0;
        $scope = ['service' => $signals[0]['service'], 'environment' => $signals[0]['environment']];
        $rules = $db->table('correlateops_alert_rules')->where($scope)->whereIn('minimum', ['medium', 'high'])->where('enabled', true)
            ->orderBy('id')->lockForUpdate();
        foreach ($rules->lazyById(25) as $rule) {
            $active = $db->table('correlateops_alerts')->where($scope)->where('rule_id', $rule->id)
                ->where('active', true)->whereIn('signal_id', array_column($signals, 'id'))
                ->lockForUpdate()->get()->keyBy('signal_id');
            foreach ($signals as $signal) {
                if ($signal['severity'] === 'high' || $rule->minimum === 'medium') {
                    $failed += $this->match($db, $signal, $rule, $active->get($signal['id']));
                }
            }
        }

        return $failed;
    }

    /**
     * @param  array<string, mixed>  $signal
     * @return int Deliveries that failed at opening.
     */
    public function match(ConnectionInterface $db, array $signal, object $rule, ?object $current): int
    {
        $failed = 0;
        $time = now('UTC')->format('Y-m-d H:i:s.u');
        $id = $current?->id;
        $values = [
            'rule_name' => $rule->name, 'severity' => $rule->severity, 'signal_count' => $signal['occurrences'],
            'sample_event_id' => $signal['sample_event_id'],
            'first_seen' => $signal['first_seen'], 'last_seen' => $signal['last_seen'],
            'version' => ($current->version ?? 0) + 1,
        ];
        $alerts = $db->table('correlateops_alerts');
        if ($current === null) {
            $id = $alerts->insertGetId($values + [
                'public_id' => (string) Str::uuid7(), 'service' => $rule->service, 'environment' => $rule->environment,
                'signal_id' => $signal['id'], 'rule_id' => $rule->id,
                'status' => 'open', 'opened_at' => $time, 'active' => true,
            ]);
            $failed = $this->notifications->opened($db, $id, $rule->severity, (int) $signal['occurrences'], $rule->channels ?? null);
        } elseif ($alerts->where('id', $id)->where('version', $current->version)
            ->where('active', true)->update($values) !== 1) {
            throw new RuntimeException('Alert changed during evaluation.');
        }

        $db->table('correlateops_alert_occurrences')->insert([
            'alert_id' => $id, 'rule_id' => $rule->id, 'rule_version' => $rule->version,
            'rule_name' => $rule->name, 'minimum' => $rule->minimum, 'severity' => $rule->severity,
            'signal_id' => $signal['id'], 'signal_count' => $signal['occurrences'],
            'signal_severity' => $signal['severity'], 'recorded_at' => $time,
        ]);

        return $failed;
    }
}
