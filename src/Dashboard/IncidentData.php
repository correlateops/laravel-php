<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\OperatorText;
use CorrelateOps\LaravelPhp\Signals\RepeatedExceptions;
use Illuminate\Database\Query\Builder;

/** @internal */
final readonly class IncidentData
{
    public function __construct(private SignalData $signals) {}

    public function read(
        Builder $events, string $service, string $environment, int $page, ?string $id, string $status, bool $evidence,
    ): array {
        $db = $events->getConnection();
        if (! $db->getSchemaBuilder()->hasTable('correlateops_incidents')) {
            return ['installed' => false, 'rows' => []];
        }

        $scope = compact('service', 'environment');
        $reviewsInstalled = $db->getSchemaBuilder()->hasTable('correlateops_incident_reviews');
        $query = $db->table('correlateops_incidents as incident')->useWritePdo()
            ->where('incident.service', $service)->where('incident.environment', $environment);
        if ($id === null && $status === 'follow-ups') {
            if (! $reviewsInstalled) {
                return ['installed' => true, 'reviewsInstalled' => false, 'rows' => []];
            }

            return ['installed' => true, 'reviewsInstalled' => true] + $this->followUps($query, $page);
        }

        $query->leftJoin('correlateops_dashboard_admins as owner', 'owner.id', '=', 'incident.owner_id')
            ->select(['incident.*', 'owner.email as owner_email']);
        if ($id === null) {
            if ($status === 'active') {
                $query->whereNull('incident.finished_at');
            } else {
                $query->where('incident.status', $status);
            }

            return ['installed' => true, 'reviewsInstalled' => $reviewsInstalled]
                + $this->page($query->orderByDesc('incident.updated_at')->orderByDesc('incident.id'), $page);
        }

        return $db->transaction(function () use ($db, $query, $events, $scope, $id, $page, $evidence, $reviewsInstalled): array {
            $incident = $query->where('incident.public_id', $id)->first();
            $source = $incident ? $db->table('correlateops_alerts')->where($scope)->where('id', $incident->alert_id)
                ->first(['public_id', 'signal_id', 'rule_id', 'status', 'rule_name']) : null;
            if (! $source) {
                return ['installed' => true, 'rows' => []];
            }

            OperatorText::mask($incident, 'title', 'summary', 'assessment');
            OperatorText::mask($source, 'rule_name');
            $detail = ['installed' => true] + compact('incident', 'source', 'reviewsInstalled');
            if ($evidence) {
                $signal = $db->table('correlateops_signals')->where($scope)->where('id', $source->signal_id)
                    ->where('policy_version', RepeatedExceptions::VERSION)->first();
                if (! $signal || ! $this->signals->belongsTo($signal, (int) $source->rule_id)) {
                    return ['installed' => true, 'rows' => []];
                }
                $exceptions = (clone $events)->where($scope)->where('schema_version', '1');

                return $detail + $this->signals->evidence($exceptions, $signal, $page, $incident);
            }

            $timeline = $db->table('correlateops_incident_timeline as entry')->where('entry.incident_id', $incident->id)
                ->leftJoin('correlateops_dashboard_admins as actor', 'actor.id', '=', 'entry.actor_id')
                ->select(['entry.*', 'actor.email as actor_email'])->orderByDesc('entry.version');
            $now = time();
            $recent = $incident->status === 'monitoring'
                ? (clone $events)->where($scope)->where('occurred_at', '<', gmdate('Y-m-d H:i:s', $now + 1))
                    ->orderByDesc('occurred_at')->orderByDesc('id')->limit(20)->get(['event_id', 'kind', 'occurred_at', 'release'])
                    ->filter(static fn (object $event): bool => DashboardTime::observedAt($event->occurred_at, $now) !== null)
                : [];
            $review = $reviewsInstalled && $incident->status === 'closed'
                ? $db->table('correlateops_incident_reviews as review')->where('review.incident_id', $incident->id)
                    ->leftJoin('correlateops_dashboard_admins as reviewer', 'reviewer.id', '=', 'review.reviewer_id')
                    ->leftJoin('correlateops_dashboard_admins as recipient', 'recipient.id', '=', 'review.follow_up_owner_id')
                    ->first(['review.*', 'reviewer.email as reviewer_email', 'recipient.email as recipient_email'])
                : null;

            if ($review) {
                OperatorText::mask($review, 'root_cause', 'lessons', 'blocking_assessment', 'follow_up_summary', 'reference');
            }

            return $detail + compact('recent', 'review') + $this->page($timeline, $page);
        });
    }

    private function followUps(Builder $incidents, int $page): array
    {
        // Closure is the final update. The scope index orders the list even after an admin is revoked.
        $query = $incidents->join('correlateops_incident_reviews as review', 'review.incident_id', '=', 'incident.id')
            ->leftJoin('correlateops_dashboard_admins as recipient', 'recipient.id', '=', 'review.follow_up_owner_id')
            ->where('incident.status', 'closed')->where('review.follow_up', 'handed_off')
            ->whereColumn('review.incident_version', 'incident.version')
            ->select(['incident.public_id', 'incident.title', 'review.follow_up_summary', 'review.reference',
                'review.closed_at', 'recipient.email as recipient_email'])
            ->orderByDesc('incident.updated_at')->orderByDesc('incident.id');

        return $this->page($query, $page);
    }

    private function page(Builder $query, int $page): array
    {
        $pages = max(1, (int) ceil($query->count() / 20));
        $page = min($pages, max(1, $page));
        $rows = $query->forPage($page, 20)->get()->all();
        foreach ($rows as $record) {
            OperatorText::mask($record, 'title', 'summary', 'assessment', 'note', 'follow_up_summary', 'reference');
        }

        return compact('page', 'pages', 'rows');
    }
}
