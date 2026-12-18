<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Signals;

use CorrelateOps\LaravelPhp\Installation\ActivitySnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** @internal */
final readonly class DetectionProgress
{
    private const RUN_FIELDS = [
        'time', 'processed', 'invalid', 'webhook_failures', 'checked', 'unavailable', 'backlogged',
        'fresh', 'matched', 'opened', 'updated', 'suppressed',
    ];

    public bool $tracksFailures;

    public function __construct(
        private Builder $events,
        private string $service,
        private string $environment,
    ) {
        $this->tracksFailures = $events->getConnection()->getSchemaBuilder()->hasTable('correlateops_detection_failures');
    }

    public function candidates(): Builder
    {
        return (clone $this->events)->where('service', $this->service)->where('environment', $this->environment)
            ->where('kind', 'exception')->where('event_type', 'application.error')->where('schema_version', '1')
            ->where('fingerprint', 'like', 'v1:%')->where('occurred_at', '<=', gmdate('Y-m-d H:i:s').'.999999');
    }

    /**
     * Fresh and repaired rows are disjoint, yet can contribute to one group. Take the same
     * write lock before either selection, including on SQLite where FOR UPDATE is ignored.
     */
    public function lockScope(): void
    {
        if ($this->tracksFailures) {
            $key = hash('sha256', json_encode([$this->service, $this->environment], JSON_THROW_ON_ERROR));
            $this->events->getConnection()->table('correlateops_detection_scopes')->upsert([
                ['scope_key' => $key, 'checked_at' => time()],
            ], ['scope_key'], ['checked_at']);
        }
    }

    public function pending(bool $retry = false): Builder
    {
        $query = $this->candidates();
        if ($retry) {
            return $query->join('correlateops_detection_failures as failed', 'failed.event_id', '=', 'correlateops_events.id')
                ->orderBy('failed.checked_at')->orderBy('failed.id');
        }
        if ($this->tracksFailures) {
            $query->whereNotExists(static fn (Builder $q) => $q->from('correlateops_detection_failures as failed')
                ->whereColumn('failed.event_id', 'correlateops_events.id'));
        }

        return $query->whereNotExists($this->evidence()->whereColumn('event_id', 'correlateops_events.id'));
    }

    public function evidence(): Builder
    {
        return $this->events->getConnection()->table('correlateops_signal_evidence')->useWritePdo()
            ->where('type', RepeatedExceptions::TYPE)->where('policy_version', RepeatedExceptions::VERSION);
    }

    /** Record only a reason code and a retry clock. This is never proof of a processed event. */
    public function record(array $failures, array $repaired): void
    {
        if (! $this->tracksFailures) {
            return;
        }
        $db = $this->events->getConnection();
        if ($failures) {
            $db->table('correlateops_detection_failures')->upsert($failures, ['event_id'], ['reason', 'checked_at']);
        }
        if ($repaired) {
            $db->table('correlateops_detection_failures')->whereIn('event_id', $repaired)->delete();
        }
    }

    /** A recent attempt and a complete successful run mean different things. */
    public function finished(array $report): void
    {
        try {
            $time = time();
            $key = $this->key();
            $snapshot = self::snapshot(compact('time') + $report);
            if ($snapshot) {
                Cache::put($key.':run', $snapshot, 7 * 86400);
            }
            if (! $report['invalid'] && ! $report['unavailable'] && ! $report['webhook_failures']) {
                Cache::put($key, $time, 7 * 86400);
            }
        } catch (Throwable) {
            // A cache outage must not turn a committed detection run into a failure.
        }
    }

    private static function snapshot(mixed $value): ?array
    {
        if (! is_array($value) || ! is_bool($value['deferred'] ?? null)) {
            return null;
        }
        $snapshot = ['deferred' => $value['deferred']];
        // Runs cached before webhook failures were counted remain readable.
        $value += ['webhook_failures' => 0];
        foreach (self::RUN_FIELDS as $field) {
            if (! is_int($value[$field] ?? null) || $value[$field] < 0) {
                return null;
            }
            $snapshot[$field] = $value[$field];
        }

        return $snapshot;
    }

    /** @return array{pending:int, last:?int, invalid?:int, reason?:string, reference?:?string, run?:array} */
    public function read(bool $inspect = false): array
    {
        $pending = $this->pending()->limit(SignalDetector::BATCH + 1)->get(['id'])->count();
        try {
            $key = $this->key();
            if ($inspect) {
                $activity = ActivitySnapshot::read(Cache::store(), [$key, $key.':run']);
                $last = $activity[$key] ?? null;
                $run = self::snapshot($activity[$key.':run'] ?? null);
            } else {
                $last = Cache::get($key);
            }
        } catch (Throwable) {
            $last = null;
        }

        $result = ['pending' => $pending, 'last' => is_int($last) ? $last : null];
        if (isset($run)) {
            $result['run'] = $run;
        }
        if ($this->tracksFailures) {
            $failed = (clone $this->events)->where('service', $this->service)->where('environment', $this->environment)
                ->join('correlateops_detection_failures as failed', 'failed.event_id', '=', 'correlateops_events.id')
                ->whereNotExists($this->evidence()->whereColumn('event_id', 'correlateops_events.id'))
                ->orderBy('failed.checked_at')->orderBy('failed.id')->limit(SignalDetector::BATCH + 1)
                ->get(['correlateops_events.event_id', 'failed.reason']);
            if ($first = $failed->first()) {
                $result['invalid'] = $failed->count();
                $result['reason'] = match ($first->reason) {
                    'fingerprint' => 'Invalid fingerprint',
                    'timestamp' => 'Invalid occurrence time',
                    default => 'Unreadable exception',
                };
                $result['reference'] = preg_match('/\A[a-f0-9]{32}\z/', $first->event_id) ? $first->event_id : null;
            }
        }

        return $result;
    }

    private function key(): string
    {
        $db = $this->events->getConnection();

        return 'correlateops:signals:last:'.hash('sha256', json_encode([
            $db->getName(), $db->getDatabaseName(), $db->getTablePrefix(), $this->service, $this->environment,
            RepeatedExceptions::TYPE, RepeatedExceptions::VERSION,
        ], JSON_THROW_ON_ERROR));
    }
}
