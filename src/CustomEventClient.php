<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Config\Repository;
use Throwable;

final readonly class CustomEventClient
{
    private const RESERVED = [
        'name', 'event_name', 'event_type', 'schema_version', 'severity', 'payload', 'attributes',
        'service', 'release', 'endpoint', 'error_fingerprint', 'external_event_id', 'idempotency_key',
        'occurred_at', 'received_at', 'created_at', 'updated_at', 'timestamp', 'trace_id', 'correlation_id',
        'causation_id', 'id', 'tenant', 'organization', 'project', 'application', 'environment', 'event_source',
    ];

    public function __construct(
        private EventDelivery $delivery,
        private Repository $config,
    ) {}

    public function report(
        mixed $name,
        mixed $severity = EventSeverity::Informational,
        mixed $fields = [],
    ): CustomEventResult {
        return $this->submit([compact('name', 'severity', 'fields')], false);
    }

    /** @internal Capture the CLI test through the same validation, sampling and delivery path. */
    public function reportTestEvent(LocalEventReceipt $receipt): CustomEventResult
    {
        if ($this->config->get('correlateops.driver') !== 'local') {
            return CustomEventResult::Unavailable;
        }

        return $this->submit([['name' => 'correlateops.test']], false, $receipt);
    }

    /** Supply an ordered list of items with a name, optional severity and optional fields. */
    public function reportBatch(mixed $events): CustomEventResult
    {
        if (! is_array($events) || $events === [] || count($events) > PreparedBatch::MAX_EVENTS || ! array_is_list($events)) {
            return CustomEventResult::Invalid;
        }

        return $this->submit($events, true);
    }

    /** @param list<mixed> $events */
    private function submit(array $events, bool $batch, ?LocalEventReceipt $receipt = null): CustomEventResult
    {
        try {
            if ($this->config->get('correlateops.enabled') !== true) {
                return CustomEventResult::Unavailable;
            }
            $allowed = $this->config->get('correlateops.custom_fields', []);
            if (! self::validAllowlist($allowed)) {
                return CustomEventResult::Unavailable;
            }
            $items = [];
            foreach ($events as $input) {
                if (! is_array($input) || count($input) > 3 || array_diff_key($input, ['name' => true, 'severity' => true, 'fields' => true])) {
                    return CustomEventResult::Invalid;
                }
                $input += ['severity' => EventSeverity::Informational, 'fields' => []];
                $item = $this->event($input['name'] ?? null, $input['severity'], $input['fields'], $allowed);
                if ($item === null) {
                    return CustomEventResult::Invalid;
                }
                $items[] = $item;
            }
            $metric = $this->delivery->capture(static fn (): array => $batch ? $items : $items[0], custom: true, receipt: $receipt);

            return match ($metric) {
                DeliveryMetric::Stored, DeliveryMetric::Accepted => CustomEventResult::Accepted,
                DeliveryMetric::Queued => CustomEventResult::Queued,
                DeliveryMetric::InvalidEvent => CustomEventResult::Invalid,
                DeliveryMetric::SampledOut, DeliveryMetric::RateLimited => CustomEventResult::Dropped,
                default => CustomEventResult::Unavailable,
            };
        } catch (Throwable) {
            return CustomEventResult::Unavailable;
        }
    }

    /**
     * @param  list<string>  $allowed
     * @return array<string, mixed>|null
     */
    private function event(mixed $name, mixed $severity, mixed $fields, array $allowed): ?array
    {
        if (is_string($severity)) {
            $severity = EventSeverity::tryFrom($severity);
        }
        if (! self::validName($name) || ! $severity instanceof EventSeverity || ! is_array($fields) || count($fields) > 16) {
            return null;
        }

        $payload = ['name' => $name];
        foreach ($fields as $key => $value) {
            if (! in_array($key, $allowed, true) || ! is_scalar($value)
                || (is_float($value) && ! is_finite($value))
                || (is_string($value) && ! self::safeString($value))) {
                return null;
            }
            $payload[$key] = $value;
        }

        return [
            'event_type' => 'custom.operational_event',
            'severity' => $severity->value,
            'attributes' => ['sdk_kind' => 'custom'],
            'payload' => $payload,
        ];
    }

    /** @internal */
    public static function validName(mixed $name): bool
    {
        return is_string($name) && strlen($name) <= 80 && preg_match('/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\z/', $name)
            && self::safeString($name);
    }

    /** @internal */
    public static function validAllowlist(mixed $keys): bool
    {
        if (! is_array($keys) || ! array_is_list($keys) || count($keys) > 64) {
            return false;
        }
        foreach ($keys as $key) {
            if (! is_string($key) || strlen($key) > 48 || ! preg_match('/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', $key)
                || in_array($key, self::RESERVED, true) || str_starts_with($key, 'sdk_') || str_ends_with($key, '_id')
                || preg_match('/credential|token|password|passwd|secret|authorization|cookie|api_?key|private_?key/', $key)) {
                return false;
            }
        }

        return true;
    }

    private static function safeString(string $value): bool
    {
        return strlen($value) <= 256
            && preg_match('/[\p{Cc}]|\b(?:basic|bearer)\s+/iu', $value) === 0
            && ! OperatorText::hasCredentials($value);
    }
}
