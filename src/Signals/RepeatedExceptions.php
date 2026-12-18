<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Signals;

/** @internal */
final class RepeatedExceptions
{
    public const TYPE = 'repeated-application-errors';
    public const VERSION = 1;
    public const WINDOW = 900;
    public const MEDIUM = 3;
    public const HIGH = 10;

    public static function window(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', intdiv($timestamp, self::WINDOW) * self::WINDOW);
    }

    public static function key(string $service, string $environment, string $fingerprint, string $window): string
    {
        return hash('sha256', json_encode([
            self::TYPE, self::VERSION, $service, $environment, $fingerprint, $window,
        ], JSON_THROW_ON_ERROR));
    }

    public static function severity(int $count): ?string
    {
        return match (true) {
            $count >= self::HIGH => 'high',
            $count >= self::MEDIUM => 'medium',
            default => null,
        };
    }
}
