<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** @internal Only dashboard GET routes and their own bounded, validated query values may survive sign-in. */
final class DashboardLocation
{
    public static function requestQuery(Request $request): array
    {
        $query = $request->query();
        if (! ReportRule::selection($query['report'] ?? null)) {
            return $query;
        }

        // PHP keeps only the last repeated key. An event ID followed by "all" must not become a list.
        $expected = [];
        foreach ($query['report'] as $field => $value) {
            $expected["report[$field]"] = [$value];
        }
        $fields = HeaderUtils::parseQuery((string) $request->server->get('QUERY_STRING'), ignoreBrackets: true);
        $report = array_filter($fields, static fn ($key) => $key === 'report' || str_starts_with((string) $key, 'report['), ARRAY_FILTER_USE_KEY);
        if ($report !== $expected) {
            $query['report'] = 'unavailable';
        }

        return $query;
    }

    public static function destination(mixed $name, array $route, array $query): ?array
    {
        if (! is_string($name) || ! str_starts_with($name, DashboardRoutes::PREFIX)) {
            return null;
        }
        $section = substr($name, strlen(DashboardRoutes::PREFIX));
        if (! isset(DashboardRoutes::SCREENS[$section])) {
            return null;
        }

        $key = match ($section) {
            'exceptions' => 'fingerprint',
            'signals' => 'signalId',
            'incidents' => 'incidentId',
            'alerts' => 'alertId',
            default => null,
        };
        $path = [];
        if ($key !== null && isset($route[$key])) {
            $id = $route[$key];
            if (! is_string($id) || ! match ($key) {
                'fingerprint' => preg_match('/\Av1:[a-f0-9]{64}\z/', $id),
                'signalId' => preg_match('/\A[a-f0-9]{64}\z/', $id),
                default => Str::isUuid($id),
            }) {
                return null;
            }
            $path[$key] = $id;
        }

        $filters = self::filters($section, $query, $path !== []);
        if (ReportRule::lostScope($section, $query, $filters)) {
            // Preserve rejection across sign-in without storing any rejected values in the session.
            return [DashboardRoutes::PREFIX.'alert-rules', ['report' => 'unavailable']];
        }

        return [$name, $path + $filters];
    }

    /** A single report or evidence detail, never a URL or another event. */
    public static function origin(mixed $value): ?array
    {
        if (! is_array($value) || count($value) > 10 || ! isset($value['screen'], $value['anchor'])) {
            return null;
        }
        foreach ($value as $item) {
            if (! is_string($item) || strlen($item) > 67) {
                return null;
            }
        }
        $screen = $value['screen'];
        if (! EventInvestigation::validEvent($value['anchor']) || ! match ($screen) {
            'slow-requests', 'jobs', 'outgoing-http' => isset($value['group']),
            'slow-queries' => true,
            'signals' => isset($value['signalId']),
            'exceptions' => isset($value['fingerprint']),
            'alerts' => isset($value['alertId']),
            'incidents' => isset($value['incidentId']),
            default => false,
        }) {
            return null;
        }
        $params = array_diff_key($value, ['screen' => true, 'anchor' => true]);
        $target = self::destination(DashboardRoutes::PREFIX.$screen, $params, $params);

        return $target && count($target[1]) === count($params) && ! array_diff_assoc($params, $target[1]) ? $value : null;
    }

    public static function eventLogin(array $query): array
    {
        $target = self::filters('events', $query);

        return isset($target['event']) ? $target : [];
    }

    public static function filters(string $section, array $query, bool $detail = false): array
    {
        if (! isset(DashboardRoutes::SCREENS[$section]) || $section === 'settings') {
            return [];
        }
        if ($section === 'health') {
            return ($query['queue'] ?? null) === '1' ? ['queue' => '1'] : [];
        }

        $filters = match ($section) {
            'slow-requests', 'outgoing-http', 'jobs' => CollectorData::filters($query, $section),
            'slow-queries' => SlowQueryData::filters($query['driver'] ?? null, $query['sort'] ?? null, $query['source'] ?? null),
            'events' => EventInvestigation::filters($query),
            'overview' => ($query['setup'] ?? null) === '1' ? ['setup' => '1'] : [],
            default => [],
        };
        if ($section === 'events' && isset($filters['event']) && ($origin = self::origin($query['origin'] ?? null))) {
            $filters['origin'] = $origin;
        }
        if (in_array($section, ['alerts', 'alert-rules'], true) && Str::isUuid($query['rule'] ?? null)) {
            $filters['rule'] = $query['rule'];
        } elseif ($section === 'alert-rules' && ! array_key_exists('rule', $query) && ($query['example'] ?? null) === 'first-alert') {
            $filters['example'] = 'first-alert';
        } elseif ($section === 'alert-rules' && ! array_key_exists('rule', $query) && ($report = ReportRule::selection($query['report'] ?? null))) {
            $filters['report'] = $report;
        }
        $status = $query['status'] ?? null;
        if (($section === 'alerts' && AlertData::statusFilter($status) !== null)
            || ($section === 'incidents' && in_array($status, ['active', 'resolved', 'closed', 'cancelled', 'follow-ups'], true))) {
            $filters['status'] = $status;
        }
        if ($detail && $section === 'incidents' && in_array($query['view'] ?? null, ['review', 'evidence'], true)) {
            $filters['view'] = $query['view'];
        }
        if (! in_array($section, ['alerts', 'alert-rules', 'incidents'], true) && in_array($query['hours'] ?? null, ['1', '24', '168'], true)) {
            $filters['hours'] = $query['hours'];
        }
        if ($section !== 'overview' && AlertData::returnPage($query['page'] ?? null) > 1) {
            $filters['page'] = $query['page'];
        }
        if (($detail || isset($filters['group'])) && AlertData::returnPage($query['from'] ?? null) > 1) {
            $filters['from'] = $query['from'];
        }

        return $filters;
    }
}
