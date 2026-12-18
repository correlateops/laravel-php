<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use DateMalformedStringException;
use JsonException;
use Random\RandomException;

/** @internal */
final readonly class PreparedEvent
{
    private function __construct(
        public string $id,
        public string $body,
        public string $destination,
    ) {}

    public function isValid(): bool
    {
        $body = json_decode($this->body, true);

        return ($body['schema_version'] ?? null) === '1' && ($body['external_event_id'] ?? null) === $this->id;
    }

    /** @param array<string, mixed> $event
     * @throws DateMalformedStringException
     * @throws RandomException
     * @throws JsonException
     */
    public static function capture(array $event, string $service, ?string $release, string $destination): self
    {
        $event = EventPayload::capture($event, $service, $release);

        return new self($event['external_event_id'], json_encode($event, JSON_THROW_ON_ERROR), $destination);
    }
}
