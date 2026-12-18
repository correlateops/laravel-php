<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal Stored event kinds, their capture controls and the views and filters that understand them. */
final class EventCatalog
{
    public const TYPES = [
        'exception' => [
            'label' => 'Exceptions', 'section' => 'exceptions', 'fields' => ['exception_class', 'fingerprint', 'route'],
            'capture' => 'exceptions', 'group' => 'Failures', 'help' => 'Exceptions reported by Laravel',
        ],
        'failed_job' => [
            'label' => 'Failed jobs', 'section' => 'jobs', 'fields' => ['job_class', 'exception_class'],
            'capture' => 'failed_jobs', 'group' => 'Failures', 'help' => 'Queue jobs that fail permanently',
        ],
        'http_failure' => [
            'label' => 'HTTP failures', 'monitor' => 'Outgoing HTTP failures',
            'section' => 'outgoing-http', 'fields' => ['method', 'status'],
            'capture' => 'http_failures', 'group' => 'Failures', 'help' => 'Outgoing connection errors and 4xx or 5xx responses',
        ],
        'slow_request' => [
            'label' => 'Slow requests', 'monitor' => 'Slow HTTP requests',
            'section' => 'slow-requests', 'fields' => ['method', 'route', 'status', 'duration'],
            'capture' => 'slow_requests', 'duration' => 'slow_request_ms', 'default' => 1000,
            'group' => 'Performance', 'help' => 'Incoming requests by route and method',
        ],
        'slow_query' => [
            'label' => 'Slow queries', 'section' => 'slow-queries', 'fields' => ['driver', 'duration'],
            'capture' => 'slow_queries', 'duration' => 'slow_query_ms', 'default' => 500,
            'group' => 'Performance', 'help' => 'Database queries grouped by driver',
        ],
        'slow_http' => [
            'label' => 'Slow outgoing HTTP', 'title' => 'Slow responses',
            'section' => 'outgoing-http', 'view' => 'slow', 'fields' => ['method', 'status', 'duration'],
            'capture' => 'slow_http', 'duration' => 'slow_http_ms', 'default' => 1000,
            'group' => 'Performance', 'help' => 'Outgoing responses from the Laravel HTTP client',
        ],
        'slow_job' => [
            'label' => 'Slow jobs', 'section' => 'jobs', 'view' => 'slow', 'fields' => ['job_class', 'outcome', 'duration'],
            'capture' => 'slow_jobs', 'duration' => 'slow_job_ms', 'default' => 1000,
            'group' => 'Performance', 'help' => 'Job execution time, excluding queue wait',
        ],
        'log' => [
            'label' => 'Logs', 'section' => 'events', 'fields' => ['level', 'event_severity'],
            'capture' => 'logs', 'group' => 'Application logs', 'help' => 'Messages at or above the selected level',
        ],
        'custom' => ['label' => 'Custom events', 'section' => 'events', 'fields' => ['event_name', 'event_severity']],
        'monitor_health' => ['label' => 'Monitoring health', 'section' => 'events'],
    ];

    /** Keep the existing event filter order. */
    public const LABELS = [
        'exception' => self::TYPES['exception']['label'], 'failed_job' => self::TYPES['failed_job']['label'],
        'slow_query' => self::TYPES['slow_query']['label'], 'slow_request' => self::TYPES['slow_request']['label'],
        'http_failure' => self::TYPES['http_failure']['label'], 'slow_http' => self::TYPES['slow_http']['label'],
        'slow_job' => self::TYPES['slow_job']['label'], 'log' => self::TYPES['log']['label'],
        'custom' => self::TYPES['custom']['label'], 'monitor_health' => self::TYPES['monitor_health']['label'],
    ];

    public static function settings(): array
    {
        $groups = [];
        foreach (self::TYPES as $type) {
            if (isset($type['capture'])) {
                $groups[$type['group']][$type['capture']] = $type['help'];
            }
        }

        return $groups;
    }

    /** @return array{?string, array<string,string>} */
    public static function destination(string $label): array
    {
        $kind = array_search($label, self::LABELS, true);
        if ($kind === false) {
            return [null, []];
        }
        $type = self::TYPES[$kind];
        $filters = $type['section'] === 'events' ? ['kind' => $kind] : [];
        if (isset($type['view'])) {
            $filters['view'] = $type['view'];
        }

        return [$type['section'], $filters];
    }
}
