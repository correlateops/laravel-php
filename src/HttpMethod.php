<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal */
final class HttpMethod
{
    public const ALL = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'CONNECT', 'QUERY'];

    public static function safe(string $method): string
    {
        $method = strtoupper($method);

        return in_array($method, self::ALL, true)
            ? $method
            : 'OTHER';
    }
}
