<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Notifications;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use CorrelateOps\LaravelPhp\DeliveryOutcome;
use CorrelateOps\LaravelPhp\DeliveryResult;
use CorrelateOps\LaravelPhp\LocalEventStore;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use RuntimeException;

/** @internal */
final readonly class NotificationOutbox
{
    private const BATCH = 10;

    public const LEASE = 60;

    private const LIFETIME = 86400;

    public function __construct(private LocalEventStore $store, private Repository $config) {}

    /** Return the number of deliveries that failed configuration at opening. */
    public function opened(ConnectionInterface $db, int $alert, string $severity, int $count, ?array $channels = null): int
    {
        $legacy = $channels === null;
        if ($legacy && ! WebhookDestination::enabled($this->config)) {
            return 0;
        }
        $table = $legacy ? 'correlateops_outbox' : 'correlateops_channel_outbox';
        $now = time();
        $row = [
            'alert_id' => $alert, 'severity' => $severity, 'occurrences' => $count,
            'available_at' => $now, 'expires_at' => $now + self::LIFETIME,
        ];
        $failed = 0;
        foreach ($channels ?? ['webhook'] as $channel) {
            $target = ChannelDestination::configured($this->config, $channel);
            // An unverified target can never be replayed. Keep the failed row
            // atomic with its alert, including when the storage write fails.
            $stored = $db->table($table)->insert($row + ($legacy ? [] : ['channel' => $channel]) + [
                'destination' => $target?->fingerprint() ?? '',
                'state' => $target ? 'pending' : 'failed', 'outcome' => $target ? null : 'InvalidConfiguration',
            ]);
            if (! $stored) {
                throw new RuntimeException('Could not store Alert delivery.');
            }
            if (! $target) {
                $failed++;
            }
        }

        return $failed;
    }

    /** @return array<string, Builder> */
    private function queues(?ConnectionInterface $db = null): array
    {
        if ($this->store->configurationError() !== null) {
            throw new RuntimeException('Invalid local configuration.');
        }
        $db ??= $this->store->events()->getConnection();
        $queues = [];
        foreach (['correlateops_outbox', 'correlateops_channel_outbox'] as $table) {
            if ($db->getSchemaBuilder()->hasTable($table)) {
                $queues[$table] = $db->table($table.' as outbox')->useWritePdo()
                    ->join('correlateops_alerts as alert', 'alert.id', '=', 'outbox.alert_id')
                    ->where('alert.service', $this->store->service())
                    ->where('alert.environment', $this->config->get('app.env', 'production'));
            }
        }

        return $queues;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->queues() as $query) {
            $states = $query->select('outbox.state')->selectRaw('count(*) as total')->groupBy('outbox.state');
            foreach ($states->get() as $row) {
                $counts[$row->state] = ($counts[$row->state] ?? 0) + $row->total;
            }
        }

        return $counts;
    }

    /** Project only safe reasons. Never group by a destination or return its hash to a view. */
    private function withReason(Builder $query, string $table, int $now): Builder
    {
        $channelQueue = $table === 'correlateops_channel_outbox';
        $query->select('outbox.state', 'outbox.available_at');
        if ($channelQueue) {
            $query->addSelect('outbox.channel');
        }
        $case = "case
            when outbox.state = 'failed' and outbox.outcome = 'InvalidConfiguration' and outbox.attempts = 0 then 'unconfigured'
            when outbox.state = 'failed' and outbox.outcome = 'InvalidConfiguration' then 'sender_config'
            when outbox.state = 'failed' and outbox.outcome = 'Expired' then 'expired'
            when outbox.state = 'failed' and outbox.outcome = 'DestinationChanged' then 'changed'
            when outbox.state not in ('pending', 'processing') then 'final'
            when outbox.state = 'processing' and outbox.available_at > ? then 'sending'
            when alert.status <> 'open' then 'responded'
            when outbox.expires_at <= ? then 'expired'";
        $bindings = [$now, $now];
        foreach (array_keys(MonitorRule::CHANNELS) as $channel) {
            if (! $channelQueue && $channel !== 'webhook') {
                continue;
            }
            $target = ChannelDestination::configured($this->config, $channel);
            if ($target) {
                $case .= $channelQueue ? ' when outbox.channel = ?' : ' when 1 = 1';
                if ($channelQueue) {
                    $bindings[] = $channel;
                }
                $case .= " then case when outbox.destination = ? then 'ready' else 'changed' end";
                $bindings[] = $target->fingerprint();
            }
        }

        $grammar = $query->getGrammar();
        $case = strtr($case, ['outbox.' => $grammar->wrapTable('outbox').'.', 'alert.' => $grammar->wrapTable('alert').'.']);

        return $query->selectRaw($case." else 'paused' end as reason", $bindings);
    }

    /** @return array{notification: ?object, deliveries: list<object>, channelsInstalled: bool} */
    public function forAlert(ConnectionInterface $db, int $id): array
    {
        $queues = $this->queues($db);
        $channelsInstalled = isset($queues['correlateops_channel_outbox']);
        $deliveries = [];
        $notification = null;
        $now = time();
        foreach ($queues as $table => $query) {
            $records = $this->withReason($query, $table, $now)->where('outbox.alert_id', $id)
                ->addSelect('outbox.attempts', 'outbox.outcome', 'outbox.expires_at')->orderBy('outbox.id');
            if ($table === 'correlateops_outbox') {
                $notification = $records->first();
            } else {
                $deliveries = $records->get()->all();
            }
        }
        if ($notification) {
            $deliveries[] = $notification;
        }

        return compact('notification', 'deliveries', 'channelsInstalled');
    }

    /** @return array{counts: array<string, int>, channels: array<string, array<string, int|null>>, legacyOutbox: bool} */
    public function summary(): array
    {
        $counts = $channels = [];
        $now = time();
        $queues = $this->queues();
        foreach ($queues as $table => $query) {
            $rows = $query->getConnection()->query()->useWritePdo()->fromSub($this->withReason($query, $table, $now), 'messages')
                ->select('state', 'reason')->groupBy('state', 'reason')
                ->selectRaw('count(*) as total, min(available_at) as earliest');
            if ($table === 'correlateops_channel_outbox') {
                $rows->addSelect('channel')->groupBy('channel');
            }
            foreach ($rows->get() as $row) {
                $channel = $row->channel ?? 'webhook';
                $state = $row->state;
                $counts[$state] = ($counts[$state] ?? 0) + $row->total;
                $channels[$channel] ??= ['due' => null];
                $channels[$channel][$state] = ($channels[$channel][$state] ?? 0) + $row->total;
                if (in_array($row->reason, ['paused', 'expired', 'changed', 'unconfigured', 'sender_config'], true)) {
                    $channels[$channel][$row->reason] = ($channels[$channel][$row->reason] ?? 0) + $row->total;
                }
                if ($row->reason === 'ready' && $row->earliest <= $now) {
                    $channels[$channel]['due'] = min($channels[$channel]['due'] ?? $now, (int) $row->earliest);
                }
            }
        }
        ksort($channels);

        return compact('counts', 'channels') + ['legacyOutbox' => isset($queues['correlateops_outbox'])];
    }

    /** @return list<string> */
    public function failedAlerts(): array
    {
        $failed = [];
        foreach ($this->queues() as $query) {
            $failed += $query->where('outbox.state', 'failed')->groupBy('alert.public_id')
                ->select('alert.public_id')->selectRaw('max(outbox.available_at) as latest')
                ->orderByDesc('latest')->limit(5)->pluck('latest', 'public_id')->all();
        }
        arsort($failed);

        return array_slice(array_keys($failed), 0, 5);
    }

    /** @return array<string, int> Counts for this batch only. */
    public function dispatch(?WebhookDestination $destination, WebhookClient $client): array
    {
        $messages = [];
        $queues = $this->queues();
        foreach ($queues as $table => $query) {
            $now = time();
            $channels = $table === 'correlateops_channel_outbox';
            if ($channels || ! $destination) {
                // Filter before limiting so paused messages never occupy a sender batch.
                $query->where(function (Builder $work) use ($now, $channels): void {
                    $work->where('alert.status', '!=', 'open')->orWhere('outbox.expires_at', '<=', $now);
                    if ($channels) {
                        $work->orWhereIn('outbox.channel', ChannelDestination::available($this->config));
                    }
                });
            }
            $columns = ['outbox.*', 'alert.public_id', 'alert.service', 'alert.environment', 'alert.status', 'alert.opened_at'];
            if ($table === 'correlateops_channel_outbox') {
                $query->join('correlateops_signals as source', 'source.id', '=', 'alert.signal_id');
                $columns[] = 'source.fingerprint as monitor';
            }
            $due = $query->whereIn('outbox.state', ['pending', 'processing'])->where('outbox.available_at', '<=', $now)
                ->orderBy('outbox.available_at')->orderBy('outbox.id')->limit(self::BATCH)
                ->get($columns);
            foreach ($due as $message) {
                $message->table = $table;
                $messages[] = $message;
            }
        }
        usort($messages, static fn ($a, $b) => $a->available_at <=> $b->available_at);
        $counts = [];
        foreach (array_slice($messages, 0, self::BATCH) as $message) {
            $target = isset($message->channel) ? ChannelDestination::configured($this->config, $message->channel) : $destination;
            $state = $this->process($queues[$message->table]->getConnection(), $target, $client, $message);
            if ($state !== null) {
                $counts[$state] = ($counts[$state] ?? 0) + 1;
            }
        }

        return $counts;
    }

    private function process(
        ConnectionInterface $db, ChannelDestination|WebhookDestination|null $destination, WebhookClient $client, object $message,
    ): ?string {
        $now = time();
        $alert = $db->table('correlateops_alerts')->select('id')->where('id', $message->alert_id)
            ->where('service', $message->service)->where('environment', $message->environment);
        $scoped = $db->table($message->table)->where('id', $message->id)->where('alert_id', $message->alert_id);
        $row = (clone $scoped)->whereIn('alert_id', (clone $alert)->where('status', $message->status))
            ->where('state', $message->state)->where('attempts', $message->attempts);
        if ($message->status !== 'open') {
            return $row->update(['state' => 'cancelled', 'outcome' => 'Responded']) ? 'cancelled' : null;
        }
        $failure = match (true) {
            $message->expires_at <= $now => 'Expired',
            $destination && $message->destination !== $destination->fingerprint() => 'DestinationChanged',
            $message->attempts >= DeliveryResult::MAX_ATTEMPTS => 'AttemptsExhausted',
            default => null,
        };
        if ($failure !== null) {
            return $row->update(['state' => 'failed', 'outcome' => $failure]) ? 'failed' : null;
        }
        if (! $destination) {
            return null;
        }

        // Claim only a still-open Alert. Never hold a transaction during delivery.
        $attempt = $message->attempts + 1;
        if (! $row->update([
            'state' => 'processing', 'attempts' => $attempt, 'available_at' => $now + self::LEASE,
        ])) {
            return null;
        }

        $result = $client->send($destination, $message);
        $now = time();
        $delay = $result->retryDelay($attempt, $now, (int) $message->expires_at, random_int(...));
        $state = match (true) {
            $result->outcome === DeliveryOutcome::Accepted => 'sent',
            $delay !== null => 'pending',
            default => 'failed',
        };
        // A worker returning after its lease must not overwrite a newer attempt.
        $saved = $scoped->whereIn('alert_id', $alert)
            ->where('attempts', $attempt)->where('state', 'processing')->update([
                'state' => $state, 'available_at' => $now + ($delay ?? 0), 'outcome' => $result->outcome->name,
            ]);

        return $saved ? $state : null;
    }
}
