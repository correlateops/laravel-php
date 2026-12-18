<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use RuntimeException;

/** @internal */
final class AlertProblem extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(string $message, int $status, public readonly array $errors = [])
    {
        parent::__construct($message, $status);
    }

    /** @param non-empty-array<string, string> $errors */
    public static function invalid(array $errors, int $status = 422): self
    {
        return new self(reset($errors), $status, $errors);
    }
}
