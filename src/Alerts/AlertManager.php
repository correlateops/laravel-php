<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use CorrelateOps\LaravelPhp\DeliveryMetrics;
use CorrelateOps\LaravelPhp\LocalEventStore;
use CorrelateOps\LaravelPhp\Notifications\ChannelDestination;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/** @internal */
final readonly class AlertManager
{
    /** Retain only the foreign key target while Alerts still reference a deleted rule. */
    public const DELETED = 'deleted';

    public const RESOLUTIONS = [
        'fixed' => 'Fixed', 'mitigated' => 'Mitigated', 'false_positive' => 'False positive',
        'duplicate' => 'Duplicate', 'recovered' => 'Recovered without intervention',
    ];

    public function __construct(private LocalEventStore $store, private Repository $config, private DeliveryMetrics $metrics) {}

    /** @param array<string, mixed> $input */
    public function create(array $input, int $actor): void
    {
        $this->createWithReference($input, $actor);
    }

    public function createWithReference(array $input, int $actor): string
    {
        [$fields, $definition] = $this->prepare($input);
        $query = $this->query('correlateops_alert_rules');
        $db = $query->getConnection();
        $reference = (string) Str::uuid7();
        $db->transaction(function () use ($query, $fields, $definition, $actor, $reference): void {
            $id = $query->insertGetId($fields + $this->scope() + [
                'public_id' => $reference, 'created_by' => $actor, 'updated_by' => $actor,
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            if ($definition) {
                $this->validateChannels($definition);
                $this->startMonitor($this->monitors($query), $id, $definition);
            }
        });

        return $reference;
    }

    /** @param array<string, mixed> $input */
    public function change(string $id, int $version, string $action, array $input, int $actor): void
    {
        $this->changeWithResult($id, $version, $action, $input, $actor, restartConfirmed: true);
    }

    /** Returns false for a validated save that leaves the rule untouched. */
    public function changeWithResult(string $id, int $version, string $action, array $input, int $actor, bool $restartConfirmed): bool
    {
        $query = $this->query('correlateops_alert_rules')->where('public_id', $id)->where('minimum', '!=', self::DELETED);
        [$fields, $definition] = match ($action) {
            'save' => $this->prepare($input),
            'delete' => ($input['confirm_delete'] ?? null) === '1' ? [[], null]
                : throw AlertProblem::invalid(['confirm_delete' => 'Confirm deletion to remove this rule.']),
            'enable', 'disable' => [['enabled' => $action === 'enable'], null],
            default => throw new AlertProblem('Choose a valid rule action.', 422),
        };

        return $query->getConnection()->transaction(function () use (
            $query, $id, $version, $action, $fields, $actor, $definition, $restartConfirmed
        ): bool {
            $rule = (clone $query)->lockForUpdate()->first();
            if (! $rule) {
                throw new AlertProblem('Record unavailable.', 404);
            }
            if ($rule->version != $version || (isset($fields['enabled']) && (bool) $rule->enabled === $fields['enabled'])) {
                throw new AlertProblem('This record changed or is unavailable. Refresh before trying again.', 409);
            }
            if ($action === 'delete') {
                $this->deleteRule($query, $rule, $version, $actor);

                return true;
            }

            // Use the detector's lock order. Disabling must work even when settings cannot be read.
            $settings = $previous = null;
            if ($action !== 'disable' && ($rule->minimum === 'event' || $definition)) {
                $settings = $this->monitors($query);
                if ($rule->minimum === 'event') {
                    $previous = $this->storedDefinition($settings, (int) $rule->id);
                    if ($action === 'enable') {
                        $definition = $previous;
                    }
                }
                if ($definition) {
                    $this->validateChannels($definition);
                }
            }
            if ($action === 'save') {
                if ($rule->name === $fields['name'] && $rule->minimum === $fields['minimum']
                    && $rule->severity === $fields['severity'] && (! $definition || $previous?->sameAs($definition))) {
                    return false;
                }
                if ($settings && $rule->enabled && ! $restartConfirmed) {
                    throw AlertProblem::invalid(['confirm_restart' => 'Confirm the restart to save changes to this enabled rule.']);
                }
            }

            $this->update($query, $id, $version, $fields + [
                'updated_by' => $actor, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            if ($definition) {
                $this->startMonitor($settings, (int) $rule->id, $definition);
            } elseif ($settings) {
                $settings->where('rule_id', $rule->id)->delete();
            }

            return true;
        });
    }

    private function deleteRule(Builder $query, object $rule, int $version, int $actor): void
    {
        $db = $query->getConnection();
        if ($rule->minimum === 'event' && $db->getSchemaBuilder()->hasTable('correlateops_rule_monitors')) {
            $db->table('correlateops_rule_monitors')->where('rule_id', $rule->id)->delete();
        }
        if (! $db->table('correlateops_alerts')->where('rule_id', $rule->id)->exists()) {
            if ($query->where('version', $version)->delete() !== 1) {
                throw new AlertProblem('This rule changed. Refresh before deleting it.', 409);
            }

            return;
        }

        // Alerts and occurrences already store their original names. Release the unique name.
        $this->update($query, $rule->public_id, $version, [
            'enabled' => false, 'minimum' => self::DELETED, 'name' => (string) Str::uuid7(),
            'updated_by' => $actor, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function monitors(Builder $rules): Builder
    {
        $db = $rules->getConnection();
        if (! $db->getSchemaBuilder()->hasTable('correlateops_rule_monitors')) {
            throw new AlertProblem('Install the monitor rules migration first.', 422);
        }

        return $db->table('correlateops_rule_monitors');
    }

    private function storedDefinition(Builder $settings, int $id): MonitorRule
    {
        $stored = StoredMonitor::select((clone $settings)->select('cursor')->where('rule_id', $id))->lockForUpdate()->first();

        return StoredMonitor::fromRow($stored)?->rule
            ?? throw new AlertProblem('Restore the saved monitor settings before editing or enabling this rule.', 422);
    }

    private function validateChannels(MonitorRule $definition): void
    {
        if (array_diff($definition->channels, ChannelDestination::available($this->config))) {
            throw AlertProblem::invalid(['channels' => 'Configure the selected notification channels on the host first or uncheck them for dashboard-only alerts.']);
        }
    }

    private function startMonitor(Builder $settings, int $id, MonitorRule $definition): void
    {
        $db = $settings->getConnection();
        $values = [
            'started_at' => time(), 'cursor' => $db->table('correlateops_events')->max('id') ?? 0,
            'last_activity' => 0, 'cooldown_until' => 0, 'checked_at' => 0, 'loss_count' => null,
        ];
        $values['definition'] = (new StoredMonitor($definition, (int) $values['cursor']))->encode();
        if (in_array($definition->monitor, ['capture', 'storage'], true)) {
            $values['loss_count'] = $this->metrics->failures($definition->monitor === 'storage');
        }
        $settings->updateOrInsert(['rule_id' => $id], $values);
    }

    /** Count matched windows without touching detector state or storing draft inputs. */
    public function preview(array $input): array
    {
        $definition = MonitorRule::from($input);
        $hours = in_array($input['hours'] ?? null, ['1', '168'], true) ? (int) $input['hours'] : 24;
        $now = time();
        $kind = match ($definition->monitor) {
            'missing' => 'custom', 'capture', 'storage' => 'monitor_health',
            default => $definition->monitor,
        };
        $events = $this->query('correlateops_events')->where('schema_version', '1')->where('kind', $kind)
            ->where('occurred_at', '>=', gmdate('Y-m-d H:i:s', $now - $hours * 3600))
            ->where('occurred_at', '<', gmdate('Y-m-d H:i:s', $now + 1))
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(1001)->get();
        $limited = $events->count() > 1000;
        $buckets = $samples = [];
        foreach ($events->take(1000) as $event) {
            if (! DashboardTime::validStoredTime($event->occurred_at)) {
                continue;
            }
            if ($kind === 'monitor_health') {
                $issue = json_decode($event->payload, true, 4)['issue'] ?? null;
                $issues = $definition->monitor === 'capture' ? ['disabled', 'settings', 'loss'] : ['write', 'retention', 'invalid'];
                if (! in_array($issue, $issues, true)) {
                    continue;
                }
            } elseif (! $definition->matches($event)) {
                continue;
            }
            $window = $definition->window($event->occurred_at);
            $buckets[$window] = ($buckets[$window] ?? 0) + 1;
            if (count($samples) < 3) {
                $samples[] = ['id' => $event->event_id, 'date' => $event->occurred_at];
            }
        }
        $matches = array_sum($buckets);
        $windows = count(array_filter($buckets, static fn ($count) => $count >= $definition->threshold));

        return compact('matches', 'windows', 'samples', 'hours', 'limited', 'definition');
    }

    public function transition(string $id, int $version, string $action, ?string $reason, int $actor, mixed $rule = null): void
    {
        $query = $this->query('correlateops_alerts')->where('public_id', $id)->where('active', true);
        if ($rule !== null) {
            if (! is_string($rule) || ! Str::isUuid($rule)) {
                throw new AlertProblem('Record unavailable.', 404);
            }
            $query->whereIn('rule_id', $query->getConnection()->table('correlateops_alert_rules')
                ->where($this->scope())->where('public_id', $rule)->select('id'));
        }
        $time = now('UTC')->format('Y-m-d H:i:s.u');
        if ($action === 'acknowledge') {
            $query->where('status', 'open');
            $fields = ['status' => 'acknowledged', 'acknowledged_by' => $actor, 'acknowledged_at' => $time];
        } elseif ($action === 'resolve' && isset(self::RESOLUTIONS[$reason])) {
            $query->whereIn('status', ['open', 'acknowledged']);
            $fields = [
                'status' => 'resolved', 'active' => null, 'resolved_by' => $actor, 'resolved_at' => $time,
                'resolution' => $reason,
            ];
        } else {
            throw new AlertProblem('Choose a resolution reason.', 422);
        }
        $this->update($query, $id, $version, $fields);
    }

    /** @param array<string, mixed> $fields */
    private function update(Builder $query, string $id, int $version, array $fields): void
    {
        if ($query->where('version', $version)->update($fields + ['version' => $version + 1]) !== 1) {
            if (! $query->getConnection()->table($query->from)->where($this->scope())->where('public_id', $id)->exists()) {
                throw new AlertProblem('Record unavailable.', 404);
            }
            throw new AlertProblem('This record changed or is unavailable. Refresh before trying again.', 409);
        }
    }

    /** @return array{array<string, string>, ?MonitorRule} */
    private function prepare(array $input): array
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $event = ($input['monitor'] ?? 'signal') !== 'signal';
        $minimum = $event ? 'event' : ($input['minimum'] ?? null);
        $severity = $input['severity'] ?? null;
        $errors = [];
        if ($name === '' || ! MonitorRule::safeText($name, 80)) {
            $errors['name'] = 'Enter a single-line rule name of up to 80 characters without credentials.';
        }
        if (! $event && ! in_array($minimum, ['medium', 'high'], true)) {
            $errors['minimum'] = 'Choose the minimum Signal severity.';
        }
        if (! in_array($severity, ['medium', 'high', 'critical'], true)) {
            $errors['severity'] = 'Choose an alert severity.';
        }
        $definition = null;
        if ($event) {
            try {
                $definition = MonitorRule::from($input);
            } catch (AlertProblem $problem) {
                $errors += $problem->errors;
            }
        }
        if ($errors) {
            throw AlertProblem::invalid($errors);
        }

        return [compact('name', 'minimum', 'severity'), $definition];
    }

    private function query(string $table): Builder
    {
        if ($this->store->configurationError() !== null) {
            throw new AlertProblem('Local storage is unavailable.', 503);
        }

        return $this->store->events()->getConnection()->table($table)->where($this->scope());
    }

    private function scope(): array
    {
        return [
            'service' => $this->store->service(),
            'environment' => $this->config->get('app.env', 'production'),
        ];
    }
}
