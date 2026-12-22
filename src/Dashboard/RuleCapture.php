<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\StoredMonitor;
use CorrelateOps\LaravelPhp\DurationThreshold;
use CorrelateOps\LaravelPhp\EventCatalog;
use CorrelateOps\LaravelPhp\LogCapture;
use CorrelateOps\LaravelPhp\MonitoringSettings;
use CorrelateOps\LaravelPhp\OperatorText;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use Monolog\Level;

/** @internal Describe which new events can reach each monitor. */
final readonly class RuleCapture
{
    private static function collectors(): array
    {
        $keys = [];
        foreach (EventCatalog::TYPES as $kind => $type) {
            if (isset($type['capture'])) {
                $keys[$kind] = $type['capture'];
            }
        }
        $keys['signal'] = $keys['exception'];

        return $keys;
    }

    private function __construct(
        public ?string $field,
        public string $message,
        public ?string $hint = null,
        public ?int $duration = null,
        public ?array $levels = null,
    ) {}

    /** @return array{collectors:array<string,list<string>>,limited:bool} */
    public static function dependencies(Builder $events, string $service, string $environment): array
    {
        $db = $events->getConnection();
        $schema = $db->getSchemaBuilder();
        $collectors = [];
        if (! $schema->hasTable('correlateops_alert_rules')) {
            return ['collectors' => [], 'limited' => false];
        }
        $query = $db->table('correlateops_alert_rules as r')->useWritePdo()
            ->where('r.service', $service)->where('r.environment', $environment)->where('r.enabled', true)
            ->select(['r.name', 'r.minimum']);
        if ($schema->hasTable('correlateops_rule_monitors')) {
            $query->leftJoin('correlateops_rule_monitors as m', 'm.rule_id', '=', 'r.id')->addSelect('m.cursor');
            StoredMonitor::select($query, joined: true);
        }
        $rules = $query->orderBy('r.name')->limit(101)->get();
        $limited = $rules->count() > 100;
        $keys = self::collectors();
        foreach ($rules->take(100) as $rule) {
            $monitor = $rule->minimum === 'event' ? StoredMonitor::fromRow($rule)?->rule->monitor : 'signal';
            if ($monitor === null) {
                $limited = true;

                continue;
            }
            if (isset($keys[$monitor])) {
                OperatorText::mask($rule, 'name');
                $collectors[$keys[$monitor]][] = $rule->name;
            }
        }

        return compact('collectors', 'limited');
    }

    /** @return array<string,self> */
    public static function hints(Repository $config, bool $settingsUnavailable = false): array
    {
        if ($settingsUnavailable || $config->get('correlateops.enabled') !== true) {
            $message = $settingsUnavailable
                ? 'Capture is paused. Check Capture health and restore the monitoring settings.'
                : 'Reporting is off. Set CORRELATEOPS_ENABLED=true in Laravel to collect new events.';

            return array_fill_keys([...array_keys(self::collectors()), 'custom', 'missing'],
                new self(null, $message));
        }
        $hints = [];
        foreach (self::collectors() as $monitor => $name) {
            $field = 'capture_'.$name;
            if ($config->get('correlateops.'.$field) !== true) {
                $label = MonitoringSettings::COLLECTORS[$name];
                $hints[$monitor] = new self($field, "Capture is off. Enable {$label} to collect new events.");
            } elseif (isset(MonitoringSettings::DURATIONS[$name])) {
                $field = MonitoringSettings::DURATIONS[$name];
                $ms = DurationThreshold::milliseconds($config->get('correlateops.'.$field));
                $hints[$monitor] = $ms === null
                    ? new self($field, 'Capture needs a valid duration.')
                    : new self($field, "Capture starts at {$ms} ms. Shorter events cannot count toward this rule.",
                        "Capture threshold · {$ms} ms. Only stored events can match.", $ms);
            } elseif ($monitor === 'log') {
                $level = LogCapture::level($config->get('correlateops.log_level'));
                if (! $level) {
                    $hints[$monitor] = new self('log_level', 'Capture needs a valid minimum log level.');

                    continue;
                }
                $levels = [];
                foreach (Level::cases() as $candidate) {
                    if ($level->includes($candidate)) {
                        $levels[$candidate->toPsrLogLevel()] = LogCapture::severity($candidate)->value;
                    }
                }
                $hints[$monitor] = new self('log_level',
                    "No captured log can match these filters. Check the level and event severity. Capture starts at {$level->name}.",
                    "Minimum captured log level · {$level->name}.", levels: $levels);
            }
        }

        return $hints;
    }

    public function warns(array $conditions): bool
    {
        if ($this->duration !== null) {
            return isset($conditions['duration']) && $conditions['duration'] < $this->duration;
        }
        if ($this->levels !== null) {
            foreach ($this->levels as $level => $severity) {
                if (($conditions['level'] ?? $level) === $level && ($conditions['event_severity'] ?? $severity) === $severity) {
                    return false;
                }
            }
        }

        return true;
    }
}
