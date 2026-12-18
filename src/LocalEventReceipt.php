<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal Per submission. Never keep the last event on a shared delivery service. */
final class LocalEventReceipt
{
    public ?string $eventId = null;

    public function accepted(array $prepared): void
    {
        $this->eventId = $prepared[0]['external_event_id'];
    }
}
