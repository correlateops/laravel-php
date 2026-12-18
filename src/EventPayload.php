<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use DateTimeImmutable;
use DateTimeZone;
use LengthException;

/** @internal */
final class EventPayload
{
    /** @param array<string, mixed> $attributes */
    public static function kind(array $attributes): string
    {
        return $attributes['sdk_kind'] ?? (isset($attributes['job_class']) ? 'failed_job' : 'exception');
    }

    /** @param array<string, mixed> $config */
    public static function configurationError(array $config): ?string
    {
        foreach (['service', 'release'] as $name) {
            $value = $config[$name] ?? null;
            if ($name === 'release' && $value === null) {
                continue;
            }
            if (! self::validIdentifier($value)) {
                return 'Set CORRELATEOPS_'.strtoupper($name).' to a short identifier without spaces.';
            }
        }

        return null;
    }

    public static function validIdentifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.+-]{0,127}\z/', $value) === 1;
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public static function capture(array $event, string $service, ?string $release): array
    {
        $id = bin2hex(random_bytes(16));
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $event['external_event_id'] = $id;
        $event['schema_version'] = '1';
        $event['occurred_at'] = $now->format('Y-m-d\TH:i:s.u\Z');
        $event['attributes']['service'] = $service;
        if ($release !== null) {
            $event['attributes']['release'] = $release;
        }

        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        $payloadBytes = strlen(json_encode($event['payload'] ?? [], $flags));
        if ($payloadBytes + strlen(json_encode($event['attributes'], $flags)) > 65_536) {
            throw new LengthException('Event payload and attributes exceed 64 KiB.');
        }

        return $event;
    }
}
