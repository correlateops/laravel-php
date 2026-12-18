<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use Illuminate\Database\Query\Builder;

/** @internal The storage format is independent of the editable rule's version. */
final readonly class StoredMonitor
{
    private const FORMAT = 1;

    private const MAX_BYTES = 16384;

    private const TOTALS = ['time', 'matched', 'peak', 'opened', 'updated', 'suppressed'];

    public function __construct(
        public MonitorRule $rule,
        public ?int $startId,
        public ?array $evaluation = null,
        public ?int $recheck = null,
    ) {}

    /** Bound every projection before PDO allocates the result. One extra character flags truncation. */
    public static function select(Builder $query, bool $joined = false): Builder
    {
        $column = $query->getGrammar()->wrap($joined ? 'm.definition' : 'definition');
        $limit = self::MAX_BYTES + 1;
        $projection = match ($query->getConnection()->getDriverName()) {
            'pgsql' => "left(cast({$column} as text), {$limit})",
            'sqlite' => "substr({$column}, 1, {$limit})",
            default => "substring({$column}, 1, {$limit})",
        };

        return $query->selectRaw($projection.' as definition');
    }

    public static function fromRow(?object $row): ?self
    {
        $saved = self::read($row->definition ?? null);
        $cursor = $row->cursor ?? null;
        if (! $saved || (! is_int($cursor) && ! (is_string($cursor) && ctype_digit($cursor)))
            || (int) $cursor < ($saved->startId ?? 0) || (int) $cursor < ($saved->recheck ?? 0)) {
            return null;
        }

        return $saved;
    }

    /** A corrupt display snapshot can be discarded. An unknown filter must never be ignored. */
    public static function read(mixed $json): ?self
    {
        if (! is_string($json) || strlen($json) > self::MAX_BYTES) {
            return null;
        }
        $values = json_decode($json, true, 6);
        if (! is_array($values)) {
            return null;
        }
        $legacy = ! array_key_exists('format', $values);
        if (! $legacy && $values['format'] !== self::FORMAT) {
            return null;
        }
        $start = $values['start_id'] ?? null;
        if ((! $legacy || array_key_exists('start_id', $values)) && (! is_int($start) || $start < 0)) {
            return null;
        }
        $evaluation = $values['evaluation'] ?? null;
        $recheck = $values['recheck'] ?? null;
        if ($recheck !== null && (! is_int($recheck) || $recheck <= ($start ?? 0))) {
            return null;
        }
        unset($values['format'], $values['start_id'], $values['evaluation'], $values['recheck']);
        $rule = MonitorRule::restore($values, $legacy);

        return $rule ? new self($rule, $start, self::snapshot($evaluation, $rule->monitor), $recheck) : null;
    }

    /** Retain the original flat keys so earlier readers can finish a rolling deployment. */
    public function encode(?array $evaluation = null, ?int $recheck = null): string
    {
        $values = ['format' => self::FORMAT] + (array) $this->rule + ['start_id' => $this->startId];
        if ($evaluation !== null) {
            $values['evaluation'] = $evaluation;
        }
        if ($recheck !== null) {
            $values['recheck'] = $recheck;
        }

        return json_encode($values, JSON_THROW_ON_ERROR);
    }

    private static function snapshot(mixed $result, string $monitor): ?array
    {
        if (! is_array($result)) {
            return null;
        }
        if (in_array($monitor, MonitorRule::HEALTH, true)) {
            if (! array_key_exists('issue', $result)) {
                return null;
            }
            $issue = $result['issue'];
            $scan = $result['retention'] ?? null;
            if ($monitor === 'storage' && $issue === false && is_array($scan)) {
                if ($scan === [] || (is_int($scan['days'] ?? null) && is_int($scan['after_id'] ?? null) && is_int($scan['through_id'] ?? null))) {
                    return ['issue' => false, 'retention' => array_intersect_key($scan, array_flip(['days', 'after_id', 'through_id']))];
                }
            }

            return $issue === null || $issue === false || (is_string($issue) && isset(MonitorHealth::ISSUES[$issue]))
                ? ['issue' => $issue] : null;
        }
        $summary = [];
        foreach (self::TOTALS as $field) {
            if (! is_int($result[$field] ?? null) || $result[$field] < 0) {
                return null;
            }
            $summary[$field] = $result[$field];
        }

        foreach (['fresh', 'rechecked', 'windows'] as $field) {
            if (! is_int($result[$field] ?? null) || $result[$field] < 0 || $result[$field] > MonitorEvaluator::BATCH) {
                return $summary;
            }
        }
        $summary += array_intersect_key($result, array_flip(['fresh', 'rechecked', 'windows']));
        if (is_int($result['peakStart'] ?? null) && $result['peakStart'] >= -62135596800 && $result['peakStart'] < 253402300800) {
            $summary['peakStart'] = $result['peakStart'];
        }

        return $summary;
    }
}
