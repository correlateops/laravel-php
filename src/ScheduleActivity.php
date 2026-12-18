<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use CorrelateOps\LaravelPhp\Installation\ActivitySnapshot;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** @internal Only the package scheduler callbacks record activity. Manual commands do not. */
final readonly class ScheduleActivity
{
    private const STALE_SECONDS = 180;

    private const PRUNE_SECONDS = 65 * 60;

    public function __construct(private LocalEventStore $store, private Repository $config, private EventDelivery $delivery) {}

    public function finished(string $command, bool $success): void
    {
        try {
            Cache::put($this->prefix().$command, [
                'time' => now()->timestamp, 'success' => $success, 'revision' => $this->delivery->settingsRevision(),
            ], 7 * 86400);
        } catch (Throwable) {
            // Diagnostics must not cause a completed schedule to fail.
        }
    }

    public function pruned(int $days, int $count): void
    {
        try {
            $runs = $count === EventRetention::LIMIT ? $this->pruningStreak($days) + 1 : 0;
            Cache::put($this->prefix().'prune-limit', ['days' => $days, 'time' => now()->timestamp, 'runs' => $runs], self::PRUNE_SECONDS);
        } catch (Throwable) {
            // A missing cache must not invalidate committed batches.
        }
    }

    public function pruningStreak(int $days): int
    {
        try {
            $key = $this->prefix().'prune-limit';
            $data = ActivitySnapshot::read(Cache::store(), [$key])[$key] ?? null;
            if (($data['days'] ?? null) === $days && is_int($data['time'] ?? null)
                && $data['time'] <= now()->timestamp
                && now()->timestamp - $data['time'] < self::PRUNE_SECONDS
                && is_int($data['runs'] ?? null) && $data['runs'] > 0) {
                return $data['runs'];
            }
        } catch (Throwable) {
            // There is no recent evidence of repeated saturation.
        }

        return 0;
    }

    /** @return array<string, array{status: string, last: ?int, revision: ?string}> */
    public function read(bool $pruning = false, bool $inspect = false): array
    {
        $tasks = $this->config->get('correlateops.schedule_signals') === true ? ['signals', 'notify'] : [];
        if ($pruning) {
            $tasks[] = 'prune';
        }
        $result = array_fill_keys(['signals', 'notify', 'prune'], ['status' => 'off', 'last' => null, 'revision' => null]);
        if (! $tasks) {
            return $result;
        }
        try {
            $prefix = $this->prefix();
            $keys = array_map(static fn ($task) => $prefix.$task, $tasks);
            $values = $inspect ? ActivitySnapshot::read(Cache::store(), $keys) : Cache::many($keys);
        } catch (Throwable) {
            return array_fill_keys($tasks, ['status' => 'unavailable', 'last' => null, 'revision' => null]) + $result;
        }

        foreach ($tasks as $task) {
            $record = $values[$prefix.$task] ?? null;
            $last = is_int($record['time'] ?? null) ? $record['time'] : null;
            $status = match (true) {
                $last === null => 'unknown',
                now()->timestamp - $last >= ($task === 'prune' ? self::PRUNE_SECONDS : self::STALE_SECONDS) => 'stale',
                ($record['success'] ?? false) !== true => 'failed',
                default => 'ok',
            };
            $revision = in_array($status, ['ok', 'failed'], true)
                ? MonitoringSettings::observedRevision($record['revision'] ?? null) : null;
            $result[$task] = compact('status', 'last', 'revision');
        }

        return $result;
    }

    private function prefix(): string
    {
        $db = $this->store->events()->getConnection();

        return 'correlateops:schedule:'.hash('sha256', json_encode([
            $db->getName(), $db->getDatabaseName(), $db->getTablePrefix(),
            $this->store->service(), $this->config->get('app.env', 'production'),
        ], JSON_THROW_ON_ERROR)).':';
    }
}
