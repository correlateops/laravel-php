<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Incidents;

use CorrelateOps\LaravelPhp\Dashboard\DashboardAdmin;
use CorrelateOps\LaravelPhp\OperatorText;

/** @internal */
final class IncidentText
{
    public static function required(mixed $value, bool $singleLine = false, string $field = 'note'): string
    {
        $label = match ($field) {
            'assessment' => 'recovery assessment',
            'lessons' => 'lessons learned',
            'follow_up_summary' => 'follow-up summary',
            'reference' => 'tracking reference',
            default => str_replace('_', ' ', $field),
        };
        $name = $field === 'reason' ? 'note' : $field;
        $limit = $singleLine ? 120 : 500;
        $value = is_string($value) ? trim(str_replace(["\r\n", "\r"], "\n", $value)) : '';
        if (strlen($value) > $limit * 4 || mb_strlen($value) > $limit || ! preg_match('/\S/u', $value)) {
            $length = $singleLine ? "one line of up to {$limit} characters" : "up to {$limit} characters";
            throw new IncidentProblem("Check the {$label}. Enter a nonblank value with {$length}.", 422, $name);
        }
        if (! OperatorText::safe($value, $limit, multiline: ! $singleLine)) {
            throw new IncidentProblem("Check the {$label}. Remove possible credentials and control characters before submitting.", 422, $name);
        }

        return $value;
    }

    public static function responseDraft(string $action, array $input): array
    {
        $fields = match ($action) {
            'declare' => ['title', 'summary', 'severity'],
            'resolve' => ['note', 'assessment', 'event_id'],
            'close' => IncidentReview::FIELDS,
            'mitigate', 'monitor', 'note', 'release', 'cancel' => ['note'],
            default => [],
        };
        $draft = [];
        foreach ($fields as $field) {
            $draft[$field] = self::draft($field, $input[$field] ?? null);
        }

        return $draft;
    }

    /** A different validation error can occur before any of the text fields are checked. */
    public static function draft(string $field, mixed $value): string
    {
        return match ($field) {
            'follow_up' => in_array($value, ['none_required', 'handed_off'], true) ? $value : '',
            'follow_up_owner' => OperatorText::safe($value, 254) ? (DashboardAdmin::normalizeEmail($value) ?? '') : '',
            'severity' => in_array($value, IncidentManager::SEVERITIES, true) ? $value : '',
            'event_id' => is_string($value) && preg_match('/\A[a-f0-9]{32}\z/', $value) ? $value : '',
            'title', 'reference' => OperatorText::safe($value, 120) ? $value : '',
            'note', 'assessment', 'summary', 'root_cause', 'lessons', 'blocking_assessment', 'follow_up_summary' => OperatorText::safe($value, 500, multiline: true) ? $value : '',
            default => '',
        };
    }
}
