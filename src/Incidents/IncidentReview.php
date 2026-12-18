<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Incidents;

use CorrelateOps\LaravelPhp\Dashboard\DashboardAdmin;
use Illuminate\Database\ConnectionInterface;

/** @internal */
final class IncidentReview
{
    public const FIELDS = [
        'root_cause', 'lessons', 'blocking_assessment', 'follow_up', 'follow_up_summary',
        'follow_up_owner', 'reference',
    ];

    /** Save the review inside the originating Incident transaction. */
    public function record(ConnectionInterface $db, object $incident, array $input, int $actor, string $time): void
    {
        if (! $db->getSchemaBuilder()->hasTable('correlateops_incident_reviews')) {
            throw new IncidentProblem('Install the Incident review migration before closing an Incident.', 503);
        }
        if (! $incident->finished_at || ! $incident->recovery_event_public_id || ! $incident->recovery_occurred_at
            || trim((string) $incident->assessment) === '' || ! $db->table('correlateops_incident_timeline')
                ->where('incident_id', $incident->id)->where('version', $incident->version)
                ->where('action', 'resolve')->whereNotNull('note')->exists()) {
            throw new IncidentProblem('The saved resolution or recovery evidence is incomplete.', 409);
        }
        $followUp = $input['follow_up'] ?? null;
        if (! in_array($followUp, ['none_required', 'handed_off'], true)) {
            throw new IncidentProblem('Choose a follow-up decision.', 422, 'follow_up');
        }
        if (array_diff(array_keys($input), self::FIELDS)) {
            throw new IncidentProblem('Check the review fields and choose a follow-up decision.', 422);
        }

        $admins = $db->table('correlateops_dashboard_admins')->lockForUpdate();
        if (! (clone $admins)->where('id', $actor)->first(['id'])) {
            throw new IncidentProblem('Sign in with an active dashboard admin account.', 403);
        }
        $owner = $reference = null;
        if ($followUp === 'handed_off') {
            $email = DashboardAdmin::normalizeEmail($input['follow_up_owner'] ?? null);
            $owner = $email ? $admins->where('email', $email)->value('id') : null;
            if (! $owner) {
                throw new IncidentProblem('Enter the email of an active dashboard admin for the handoff.', 422, 'follow_up_owner');
            }
            $reference = IncidentText::required($input['reference'] ?? null, singleLine: true, field: 'reference');
        } elseif (($input['follow_up_owner'] ?? '') !== '' || ($input['reference'] ?? '') !== '') {
            $field = ($input['follow_up_owner'] ?? '') !== '' ? 'follow_up_owner' : 'reference';
            throw new IncidentProblem('Remove the owner and tracking reference when no work remains.', 422, $field);
        }

        $db->table('correlateops_incident_reviews')->insert([
            'incident_id' => $incident->id, 'incident_version' => $incident->version + 1,
            'reviewer_id' => $actor, 'closed_at' => $time, 'resolved_at' => $incident->finished_at,
            'root_cause' => IncidentText::required($input['root_cause'] ?? null, field: 'root_cause'),
            'lessons' => IncidentText::required($input['lessons'] ?? null, field: 'lessons'),
            'blocking_assessment' => IncidentText::required($input['blocking_assessment'] ?? null, field: 'blocking_assessment'),
            'follow_up' => $followUp,
            'follow_up_summary' => IncidentText::required($input['follow_up_summary'] ?? null, field: 'follow_up_summary'),
            'follow_up_owner_id' => $owner, 'reference' => $reference,
        ]);
    }
}
