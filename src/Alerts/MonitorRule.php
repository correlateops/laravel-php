<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use CorrelateOps\LaravelPhp\CustomEventClient;
use CorrelateOps\LaravelPhp\EventCatalog;
use CorrelateOps\LaravelPhp\EventSeverity;
use CorrelateOps\LaravelPhp\HttpMethod;
use CorrelateOps\LaravelPhp\LogCapture;
use CorrelateOps\LaravelPhp\OperatorText;
use CorrelateOps\LaravelPhp\PhpSymbol;
use CorrelateOps\LaravelPhp\RouteTemplate;
use CorrelateOps\LaravelPhp\SlowQueryCapture;

/** @internal */
final readonly class MonitorRule
{
    public const LABELS = [
        'slow_query' => EventCatalog::LABELS['slow_query'], 'slow_request' => EventCatalog::TYPES['slow_request']['monitor'],
        'slow_http' => EventCatalog::LABELS['slow_http'], 'http_failure' => EventCatalog::TYPES['http_failure']['monitor'],
        'exception' => EventCatalog::LABELS['exception'], 'failed_job' => EventCatalog::LABELS['failed_job'],
        'slow_job' => EventCatalog::LABELS['slow_job'], 'log' => EventCatalog::LABELS['log'], 'custom' => EventCatalog::LABELS['custom'],
        'missing' => 'Missing custom event', 'capture' => 'Capture failures', 'storage' => 'Storage health',
    ];

    public const FIELDS = [
        'slow_query' => EventCatalog::TYPES['slow_query']['fields'], 'slow_request' => EventCatalog::TYPES['slow_request']['fields'],
        'slow_http' => EventCatalog::TYPES['slow_http']['fields'], 'http_failure' => EventCatalog::TYPES['http_failure']['fields'],
        'exception' => EventCatalog::TYPES['exception']['fields'], 'failed_job' => EventCatalog::TYPES['failed_job']['fields'],
        'slow_job' => EventCatalog::TYPES['slow_job']['fields'], 'log' => EventCatalog::TYPES['log']['fields'],
        'custom' => EventCatalog::TYPES['custom']['fields'], 'missing' => ['event_name'], 'capture' => [], 'storage' => [],
    ];

    public const CHANNELS = ['email' => 'Email', 'slack' => 'Slack', 'discord' => 'Discord', 'telegram' => 'Telegram', 'webhook' => 'Signed webhook'];

    public const HEALTH = ['missing', 'capture', 'storage'];

    private function __construct(
        public string $monitor,
        public string $description,
        public int $threshold,
        public int $minutes,
        public int $cooldown,
        public int $recovery,
        public array $conditions,
        public array $channels,
    ) {}

    public static function safeText(mixed $value, int $max): bool
    {
        return OperatorText::safe($value, $max);
    }

    public function sameAs(self $other): bool
    {
        return $this->policy() === $other->policy();
    }

    /** Compare typed values without depending on JSON key order or checkbox order. */
    private function policy(): array
    {
        $values = (array) $this;
        ksort($values['conditions']);
        sort($values['channels'], SORT_STRING);

        return $values;
    }

    public static function from(array $input): self
    {
        $monitor = $input['monitor'] ?? null;
        if (! is_string($monitor) || ! isset(self::FIELDS[$monitor])) {
            throw AlertProblem::invalid(['monitor' => 'Choose a monitor.']);
        }
        $errors = [];
        $description = $input['description'] ?? '';
        if (! self::safeText($description, 240)) {
            $errors['description'] = 'Use one line of up to 240 characters without credentials.';
        }
        $channels = $input['channels'] ?? [];
        if (! is_array($channels) || ! array_is_list($channels) || count($channels) > count(self::CHANNELS)) {
            $errors['channels'] = 'Choose valid notification channels.';
        } else {
            foreach ($channels as $channel) {
                if (! is_string($channel) || ! isset(self::CHANNELS[$channel])) {
                    $errors['channels'] = 'Choose valid notification channels.';
                    break;
                }
            }
        }
        $conditions = [];
        foreach (self::FIELDS[$monitor] as $field) {
            $value = $input[$field] ?? '';
            if ($value === '' && ! ($monitor === 'missing' && $field === 'event_name')) {
                continue;
            }
            if ($field === 'duration') {
                $conditions[$field] = self::number($value, 1, 86400000, 'duration', 'duration in milliseconds', $errors);

                continue;
            }
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (! self::safeText($value, 200) || ! self::valid($field, $value, $monitor)) {
                $errors[$field] = match ($field) {
                    'route' => 'Use the exact Laravel route template, such as demo/orders/{order}. Wildcards (*) and query strings are unsupported.',
                    'status' => $monitor === 'http_failure'
                        ? 'Enter a 4xx or 5xx status, a code such as 503, or connection.'
                        : 'Enter a status code from 100 to 599 or a range such as 5xx.',
                    'exception_class', 'job_class' => 'Enter the full PHP class name without a leading backslash.',
                    'fingerprint' => 'Copy the full exception fingerprint, including the v1: prefix.',
                    'event_name' => 'Enter a valid custom event name, such as checkout.started.',
                    default => 'Choose a valid '.str_replace('_', ' ', $field).'.',
                };

                continue;
            }
            $conditions[$field] = $field === 'route' && $value !== '/' ? ltrim($value, '/') : $value;
        }

        $threshold = in_array($monitor, self::HEALTH, true) ? 1
            : self::number($input['threshold'] ?? null, 1, 100000, 'threshold', 'occurrence count', $errors);
        $minutes = self::number($input['minutes'] ?? null, 1, 1440, 'minutes', 'window in minutes', $errors);
        $cooldown = self::number($input['cooldown'] ?? 0, 0, 10080, 'cooldown', 'cooldown in minutes', $errors);
        $recovery = self::number($input['recovery'] ?? 0, 0, 10080, 'recovery', 'auto-resolve time in minutes', $errors);
        if ($errors) {
            throw AlertProblem::invalid($errors);
        }

        return new self($monitor, trim($description), $threshold, $minutes, $cooldown, $recovery,
            $conditions, array_values(array_unique($channels)));
    }

    public static function decode(string $json): self
    {
        return StoredMonitor::read($json)?->rule ?? throw new AlertProblem('Stored monitor settings are unavailable.', 422);
    }

    /** Read persisted values independently of form defaults, ignored fields and validation messages. */
    public static function restore(array $values, bool $legacy): ?self
    {
        $fields = ['monitor', 'description', 'threshold', 'minutes', 'cooldown', 'recovery', 'conditions', 'channels'];
        if ($legacy) {
            $values += ['description' => '', 'cooldown' => 0, 'recovery' => 0, 'channels' => []];
        }
        if (array_diff(array_keys($values), $fields) || array_diff($fields, array_keys($values))) {
            return null;
        }
        $monitor = $values['monitor'];
        $conditions = $values['conditions'];
        $channels = $values['channels'];
        if (! is_string($monitor) || ! isset(self::FIELDS[$monitor]) || ! is_array($conditions)
            || array_diff(array_keys($conditions), self::FIELDS[$monitor])
            || ($monitor === 'missing' && ! isset($conditions['event_name']))
            || ! is_array($channels) || ! array_is_list($channels) || count($channels) > count(self::CHANNELS)) {
            return null;
        }
        foreach ($channels as $channel) {
            if (! is_string($channel) || ! isset(self::CHANNELS[$channel])) {
                return null;
            }
        }
        foreach (['threshold' => 100000, 'minutes' => 1440, 'cooldown' => 10080, 'recovery' => 10080] as $key => $max) {
            $min = in_array($key, ['threshold', 'minutes'], true) ? 1 : 0;
            if (! is_int($values[$key]) || $values[$key] < $min || $values[$key] > $max) {
                return null;
            }
        }
        if (in_array($monitor, self::HEALTH, true) && $values['threshold'] !== 1) {
            return null;
        }
        foreach ($conditions as $key => $value) {
            if ($key === 'duration') {
                if (! is_int($value) || $value < 1 || $value > 86400000) {
                    return null;
                }
            } elseif (! self::safeText($value, 200) || ! self::valid($key, $value, $monitor)) {
                return null;
            }
        }

        $description = self::safeText($values['description'], 240) ? trim($values['description']) : '[removed]';

        return new self($monitor, $description, $values['threshold'], $values['minutes'], $values['cooldown'],
            $values['recovery'], $conditions, array_values(array_unique($channels)));
    }

    private static function number(mixed $value, int $min, int $max, string $field, string $label, array &$errors): ?int
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/\A[0-9]{1,8}\z/', (string) $value)
            || (int) $value < $min || (int) $value > $max) {
            $errors[$field] = "Enter a whole number from {$min} to {$max} for the {$label}.";

            return null;
        }

        return (int) $value;
    }

    private static function valid(string $field, string $value, string $monitor): bool
    {
        return match ($field) {
            'driver' => in_array($value, SlowQueryCapture::DRIVERS, true),
            'method' => HttpMethod::safe($value) === $value,
            'route' => RouteTemplate::safe($value) !== null && ! str_starts_with($value, '//'),
            'status' => ($monitor === 'http_failure' && $value === 'connection')
                || (preg_match('/\A[1-5](?:[0-9]{2}|xx)\z/', $value) && ($monitor !== 'http_failure' || (int) $value[0] >= 4)),
            'exception_class', 'job_class' => PhpSymbol::safe($value) !== null,
            'fingerprint' => (bool) preg_match('/\Av1:[a-f0-9]{64}\z/', $value),
            'outcome' => in_array($value, ['succeeded', 'released', 'failed'], true),
            'level' => LogCapture::level($value)?->toPsrLogLevel() === $value,
            'event_severity' => EventSeverity::tryFrom($value) !== null,
            'event_name' => CustomEventClient::validName($value),
        };
    }

    public function window(string $date): string
    {
        $seconds = $this->minutes * 60;

        return gmdate('Y-m-d H:i:s', intdiv(strtotime($date.' UTC'), $seconds) * $seconds);
    }

    public function matches(object $event): bool
    {
        if ($event->kind !== ($this->monitor === 'missing' ? 'custom' : $this->monitor)) {
            return false;
        }
        $payload = json_decode($event->payload, true, 8);
        $attributes = json_decode($event->attributes, true, 8);
        if (! is_array($payload) || ! is_array($attributes)) {
            return false;
        }
        foreach (self::FIELDS[$this->monitor] as $key) {
            $actual = match ($key) {
                'route', 'job_class' => $attributes[$key] ?? null,
                'status' => $payload['status_code'] ?? $payload['failure'] ?? null,
                'duration' => $payload['duration_ms'] ?? null,
                'event_name' => $payload['name'] ?? null,
                'fingerprint' => $event->fingerprint,
                'event_severity' => $event->severity,
                default => $payload[$key] ?? null,
            };
            $expected = $this->conditions[$key] ?? null;
            if ($key === 'duration') {
                if ((! is_int($actual) && ! is_float($actual)) || ! is_finite($actual) || $actual <= ($expected ?? 0)) {
                    return false;
                }

                continue;
            }
            if ($expected === null) {
                continue;
            }
            if ($key === 'status' && is_int($actual)) {
                $actual = str_ends_with($expected, 'xx') ? intdiv($actual, 100).'xx' : (string) $actual;
            }
            if ($actual !== $expected) {
                return false;
            }
        }

        return true;
    }
}
