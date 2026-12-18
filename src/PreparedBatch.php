<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use LengthException;

/** @internal */
final readonly class PreparedBatch
{
    public const MAX_EVENTS = 100;

    public const MAX_BYTES = 524_288;

    private function __construct(
        public string $id,
        public string $body,
        public string $destination,
    ) {}

    /** @param array<array-key, array<string, mixed>> $events */
    public static function capture(array $events, string $service, ?string $release, string $destination): self
    {
        if ($events === [] || count($events) > self::MAX_EVENTS || ! array_is_list($events)) {
            throw new LengthException('Supply an ordered list of 1 to 100 events.');
        }

        $body = '{"events":[';
        foreach ($events as $index => $event) {
            $item = PreparedEvent::capture($event, $service, $release, $destination);
            $body .= ($index === 0 ? '' : ',').$item->body;
            if (strlen($body) + 2 > self::MAX_BYTES) {
                throw new LengthException('The encoded batch exceeds 512 KiB.');
            }
        }

        return new self(bin2hex(random_bytes(16)), $body.']}', $destination);
    }

    public function isValid(): bool
    {
        if (strlen($this->body) > self::MAX_BYTES || ! preg_match('/\A[a-f0-9]{32}\z/', $this->id)) {
            return false;
        }
        $events = json_decode($this->body, true)['events'] ?? null;
        if (! is_array($events) || ! array_is_list($events) || $events === [] || count($events) > self::MAX_EVENTS) {
            return false;
        }
        foreach ($events as $event) {
            if (($event['schema_version'] ?? null) !== '1' || ! is_string($event['external_event_id'] ?? null)
                || ! preg_match('/\A[a-f0-9]{32}\z/', $event['external_event_id'])) {
                return false;
            }
        }

        return true;
    }
}
