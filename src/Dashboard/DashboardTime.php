<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use DateTimeImmutable;
use DateTimeZone;

/** @internal */
final readonly class DashboardTime
{
    private DateTimeZone $zone;

    public function __construct(public string $timezone)
    {
        $this->zone = new DateTimeZone($timezone);
    }

    public static function validStoredTime(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A(\d{4})-(\d{2})-(\d{2}) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?\z/', $value, $date)
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
    }

    /** Match preview's inclusive UTC second without letting the parser repair invalid dates. */
    public static function observedAt(mixed $value, int $now): ?int
    {
        if (! self::validStoredTime($value)) {
            return null;
        }
        $second = strtotime($value.' UTC');

        return $second !== false && $second <= $now ? $second : null;
    }

    public function local(int|string $instant): DateTimeImmutable
    {
        $utc = is_int($instant)
            ? new DateTimeImmutable('@'.$instant)
            : new DateTimeImmutable($instant, new DateTimeZone('UTC'));

        return $utc->setTimezone($this->zone);
    }

    public function exact(int|string $instant): string
    {
        return $this->local($instant)->format('Y-m-d H:i:s \U\T\CP');
    }

    /** The chart bins whole seconds by flooring the bin index. Round its inverse up. */
    public function boundaries(int $start, int $end, int $intervals): array
    {
        $times = [];
        for ($i = 0; $i <= $intervals; $i++) {
            $times[] = $this->exact($start + intdiv($i * ($end - $start) + $intervals - 1, $intervals));
        }

        return $times;
    }

    public function window(int $start, int $seconds, bool $showOffset = false): string
    {
        $from = $this->local($start);
        $to = $this->local($start + $seconds);
        $offset = $showOffset ? ' \U\T\CP' : ($from->getOffset() === $to->getOffset() ? '' : ' P');
        $end = $from->format('Y-m-d') === $to->format('Y-m-d') ? 'H:i' : 'M j, H:i';

        return $from->format('M j, H:i'.$offset).'–'.$to->format($end.$offset);
    }
}
