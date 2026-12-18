<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use CorrelateOps\LaravelPhp\RouteTemplate;

/** @internal Keep only bounded form fields for this response. Never flash the request. */
final class RuleDraft
{
    public static function from(array $input, array $errors): array
    {
        $text = static function (string $key, int $limit = 200) use ($input): string {
            $value = $input[$key] ?? '';

            return MonitorRule::safeText($value, $limit) ? $value : '';
        };
        $monitor = $text('monitor') ?: 'signal';
        $conditions = [];
        foreach (MonitorRule::FIELDS[$monitor] ?? [] as $field) {
            $value = $text($field);
            if (isset($errors[$field]) && ($input[$field] ?? '') !== '' && in_array($field, ['route', 'status', 'job_class', 'exception_class', 'fingerprint', 'event_name'], true)) {
                // A discarded filter must not silently become "match any" on the next save.
                $conditions[$field] = '[removed]';
            }
            if ($field === 'route') {
                // Keep a correctable wildcard, but discard pasted URLs and query strings.
                if (str_starts_with($value, '//') || RouteTemplate::safe(str_replace('*', 'x', $value)) === null) {
                    continue;
                }
            } elseif (! preg_match('~\A[A-Za-z0-9._:\\\\-]+\z~', $value)) {
                continue;
            }
            $conditions[$field] = $value;
        }
        $channels = is_array($input['channels'] ?? null) ? array_slice($input['channels'], 0, count(MonitorRule::CHANNELS)) : [];
        $definition = [
            'monitor' => $monitor, 'conditions' => $conditions, 'description' => $text('description', 240),
            'channels' => array_filter(array_keys(MonitorRule::CHANNELS), static fn ($channel) => in_array($channel, $channels, true)),
        ];
        foreach (['threshold', 'minutes', 'cooldown', 'recovery'] as $field) {
            $value = $text($field, 10);
            $definition[$field] = preg_match('/\A-?[0-9]+\z/', $value) ? $value : '';
        }

        return [
            'name' => $text('name', 80), 'severity' => $text('severity'), 'minimum' => $text('minimum'),
            'hours' => (int) $text('hours', 3), 'definition' => (object) $definition,
        ];
    }
}
