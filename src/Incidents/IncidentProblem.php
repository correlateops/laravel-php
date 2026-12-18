<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Incidents;

use RuntimeException;

/** @internal */
final class IncidentProblem extends RuntimeException
{
    public function __construct(string $message, int $code, public readonly ?string $field = null)
    {
        parent::__construct($message, $code);
    }
}
