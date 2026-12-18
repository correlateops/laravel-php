<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Incidents;

use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use CorrelateOps\LaravelPhp\LocalEventStore;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/** @internal */
final readonly class IncidentManager
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public const NEXT = [
        'declared' => 'investigate', 'investigating' => 'mitigate',
        'mitigating' => 'monitor', 'monitoring' => 'resolve',
    ];

    private const STATES = [
        'investigate' => 'investigating', 'mitigate' => 'mitigating',
        'monitor' => 'monitoring', 'resolve' => 'resolved',
    ];

    public function __construct(
        private LocalEventStore $store,
        private Repository $config,
        private IncidentReview $reviews,
    ) {}

    /** @param array<string, mixed> $input */
    public function declare(string $alertId, int $version, array $input, int $actor): string
    {
        $db = $this->connection();

        return $db->transaction(function () use ($db, $alertId, $version, $input, $actor): string {
            $scope = $this->scope();
            $alert = $db->table('correlateops_alerts')->where($scope)->where('public_id', $alertId)->lockForUpdate()->first();
            if (! $alert) {
                throw new IncidentProblem('Alert unavailable.', 404);
            }
            if (! $alert->active || (int) $alert->version !== $version
                || $db->table('correlateops_incidents')->where($scope)->where('alert_id', $alert->id)->exists()) {
                throw new IncidentProblem('Refresh the Alert to check its status and linked Incident.', 409);
            }
            $severity = $input['severity'] ?? null;
            if (! in_array($severity, self::SEVERITIES, true)) {
                throw new IncidentProblem('Choose an Incident severity.', 422, 'severity');
            }
            $publicId = (string) Str::uuid7();
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $id = $db->table('correlateops_incidents')->insertGetId($scope + [
                'public_id' => $publicId, 'alert_id' => $alert->id, 'signal_count' => $alert->signal_count,
                'first_seen' => $alert->first_seen, 'last_seen' => $alert->last_seen,
                'title' => IncidentText::required($input['title'] ?? null, singleLine: true, field: 'title'),
                'summary' => IncidentText::required($input['summary'] ?? null, field: 'summary'),
                'severity' => $severity, 'status' => 'declared', 'version' => 1,
                'declared_at' => $now, 'updated_at' => $now,
            ]);
            $this->record($db, $id, 1, $actor, 'declare', 'declared', null, $now);

            return $publicId;
        });
    }

    /** @param array<string, mixed> $input */
    public function change(string $id, int $version, string $action, array $input, int $actor): void
    {
        $db = $this->connection();
        $db->transaction(function () use ($db, $id, $version, $action, $input, $actor): void {
            $query = $db->table('correlateops_incidents')->where($this->scope())->where('public_id', $id);
            $incident = (clone $query)->lockForUpdate()->first();
            if (! $incident) {
                throw new IncidentProblem('Incident unavailable.', 404);
            }
            $closing = $action === 'close' && $incident->status === 'resolved';
            if ((! $closing && $incident->finished_at !== null) || (int) $incident->version !== $version) {
                throw new IncidentProblem('This Incident changed or has ended. Refresh before trying again.', 409);
            }

            $now = max($incident->updated_at, now('UTC')->format('Y-m-d H:i:s.u'));
            $early = in_array($incident->status, ['declared', 'investigating'], true);
            $owned = (int) $incident->owner_id === $actor;
            $changes = match (true) {
                $closing => ['status' => 'closed', 'finished_at' => $now],
                $action === 'claim' && ! $owned => ['owner_id' => $actor],
                $action === 'release' && $owned => ['owner_id' => null],
                $action === 'acknowledge' && $early && ! $incident->acknowledged_at => ['acknowledged_at' => $now],
                $action === 'note' => [],
                $action === 'cancel' && $early => ['status' => 'cancelled', 'finished_at' => $now],
                (self::NEXT[$incident->status] ?? null) === $action => ['status' => self::STATES[$action]],
                default => throw new IncidentProblem('That action is unavailable for this Incident.', 409),
            };
            $note = in_array($action, ['claim', 'acknowledge', 'investigate', 'close'], true)
                ? null : IncidentText::required($input['note'] ?? null, field: in_array($action, ['release', 'cancel'], true) ? 'reason' : 'note');
            if ($closing) {
                $this->reviews->record($db, $incident, $input, $actor, $now);
            } elseif ($action === 'resolve') {
                $changes += $this->recovery($db, $input) + ['finished_at' => $now];
            }
            if ($query->where('version', $version)->update($changes + ['updated_at' => $now, 'version' => $version + 1]) !== 1) {
                throw new IncidentProblem('This Incident changed. Refresh before trying again.', 409);
            }
            $this->record($db, (int) $incident->id, $version + 1, $actor, $action, $changes['status'] ?? $incident->status, $note, $now);
        });
    }

    private function recovery(ConnectionInterface $db, array $input): array
    {
        $id = $input['event_id'] ?? null;
        $event = is_string($id) && preg_match('/\A[a-f0-9]{32}\z/', $id)
            ? $db->table('correlateops_events')->where($this->scope())->where('event_id', $id)
                ->lockForUpdate()->first(['id', 'event_id', 'kind', 'occurred_at', 'release'])
            : null;
        if (! $event) {
            throw new IncidentProblem('Choose a retained Event from this service and environment.', 422, 'event_id');
        }
        if (DashboardTime::observedAt($event->occurred_at, time()) === null) {
            throw new IncidentProblem('Choose an Event with a valid time at or before now. Check the source clock if the Event is ahead.', 422, 'event_id');
        }

        return [
            'recovery_event_id' => $event->id, 'recovery_event_public_id' => $event->event_id,
            'recovery_kind' => $event->kind,
            'recovery_occurred_at' => $event->occurred_at, 'recovery_release' => $event->release,
            'assessment' => IncidentText::required($input['assessment'] ?? null, field: 'assessment'),
        ];
    }

    private function record(
        ConnectionInterface $db, int $id, int $version, int $actor,
        string $action, string $status, ?string $note, string $time,
    ): void {
        $db->table('correlateops_incident_timeline')->insert([
            'incident_id' => $id, 'version' => $version, 'actor_id' => $actor, 'action' => $action,
            'status' => $status, 'note' => $note, 'recorded_at' => $time,
        ]);
    }

    private function connection(): ConnectionInterface
    {
        if ($this->store->configurationError() !== null) {
            throw new IncidentProblem('Local storage is unavailable.', 503);
        }

        return $this->store->events()->getConnection();
    }

    private function scope(): array
    {
        return [
            'service' => $this->store->service(),
            'environment' => $this->config->get('app.env', 'production'),
        ];
    }
}
