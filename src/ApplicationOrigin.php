<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal */
final class ApplicationOrigin
{
    public static function relative(string $basePath, string $file): ?string
    {
        $file = str_replace('\\', '/', $file);
        $root = rtrim(str_replace('\\', '/', $basePath), '/').'/app/';
        $origin = str_starts_with($file, $root) ? substr($file, strlen($root)) : '';

        return self::safe('app/'.$origin);
    }

    public static function safe(string $origin): ?string
    {
        return preg_match('~\Aapp/[a-zA-Z0-9_/]{1,200}\.php\z~', $origin) ? $origin : null;
    }
}
