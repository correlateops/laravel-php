<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Signals;

use Illuminate\Database\Query\Builder;

/** @internal */
final class EvidenceGroups
{
    /** Link contributions atomically, publishing only groups meeting the policy's threshold. */
    public static function record(Builder $events, string $service, string $environment, array $groups, array $links, callable $grade): array
    {
        $db = $events->getConnection();
        foreach (array_chunk($links, 100) as $chunk) {
            $db->table('correlateops_signal_evidence')->insert($chunk);
        }

        // A partial prune may have removed some rows from an existing signal. Its count and
        // time range are durable. Only unlinked contributions (including those waiting to
        // reach the threshold) may advance the snapshot used by alerts and incidents.
        $scoped = $db->table('correlateops_signals')->where('service', $service)->where('environment', $environment);
        $previous = (clone $scoped)->select('group_key', 'occurrences', 'first_seen', 'last_seen', 'sample_event_id');
        $fields = ['evidence.group_key', 'previous.occurrences', 'previous.first_seen', 'previous.last_seen', 'previous.sample_event_id'];
        $eventId = $events->getGrammar()->wrap('correlateops_events.id');
        $summaries = $events->join('correlateops_signal_evidence as evidence', 'evidence.event_id', '=', 'correlateops_events.id')
            ->leftJoinSub($previous, 'previous', 'previous.group_key', '=', 'evidence.group_key')
            ->whereIn('evidence.group_key', array_keys($groups))->whereNull('evidence.signal_id')
            ->groupBy(...$fields)->select($fields)->selectRaw('count(*) as additions, min(occurred_at) as earliest,
                max(occurred_at) as latest')->selectRaw("min({$eventId}) as sample")->get();
        $signals = [];
        foreach ($summaries as $summary) {
            $count = (int) $summary->occurrences + (int) $summary->additions;
            $severity = $grade($count, $summary->group_key);
            if ($severity === null) {
                continue;
            }
            $signals[] = $groups[$summary->group_key] + [
                'group_key' => $summary->group_key, 'type' => $links[0]['type'],
                'policy_version' => RepeatedExceptions::VERSION, 'service' => $service, 'environment' => $environment,
                'severity' => $severity, 'occurrences' => $count,
                'first_seen' => min($summary->first_seen ?? $summary->earliest, $summary->earliest),
                'last_seen' => max($summary->last_seen ?? $summary->latest, $summary->latest),
                'sample_event_id' => min($summary->sample_event_id ?? $summary->sample, $summary->sample),
            ];
        }
        if (! $signals) {
            return [];
        }

        // All writers take the signal rows in the same order before attaching evidence.
        $keys = array_column($signals, 'group_key');
        $ordered = array_combine($keys, $signals);
        ksort($ordered);
        foreach (array_chunk($ordered, 50) as $chunk) {
            $db->table('correlateops_signals')->upsert($chunk, ['group_key'],
                ['severity', 'occurrences', 'first_seen', 'last_seen', 'sample_event_id']);
        }
        $ids = (clone $scoped)->whereIn('group_key', $keys)->pluck('id', 'group_key');
        foreach ($signals as $index => $signal) {
            $signals[$index]['id'] = $ids[$signal['group_key']];
        }

        // Include earlier contributions but never rewrite a previous snapshot. Each group key
        // looks up one unique signal just upserted in this transaction.
        $source = $scoped->whereColumn('correlateops_signals.group_key', 'correlateops_signal_evidence.group_key');
        foreach (array_chunk(array_keys($ordered), 50) as $chunk) {
            $db->table('correlateops_signal_evidence')->whereIn('group_key', $chunk)->whereNull('signal_id')
                ->update(count($chunk) === 1
                    ? ['signal_id' => $ids[$chunk[0]], 'signal_count' => $ordered[$chunk[0]]['occurrences']]
                    : ['signal_id' => (clone $source)->select('id'), 'signal_count' => (clone $source)->select('occurrences')]);
        }

        return $signals;
    }
}
