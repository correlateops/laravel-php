<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use RuntimeException;

/** @internal */
final class SettingsProblem extends RuntimeException
{
    public function __construct(string $message, int $status = 503, public readonly ?string $field = null)
    {
        parent::__construct($message, $status);
    }
}
