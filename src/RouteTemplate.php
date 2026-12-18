<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal */
final class RouteTemplate
{
    public static function safe(?string $route): ?string
    {
        return $route !== null && preg_match('~\A[a-zA-Z0-9_{}?./-]{1,200}\z~', $route)
            && ! str_contains(str_replace('?}', '}', $route), '?') ? $route : null;
    }
}
