<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final readonly class DeliveryResult
{
    private const HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    private const DELAYS = [1 => 5, 2 => 30, 3 => 120];

    public const MAX_ATTEMPTS = 4;

    public function __construct(
        public DeliveryOutcome $outcome,
        private int|DateTimeImmutable|null $retryAfter = null,
    ) {}

    public static function fromResponse(ResponseInterface $response): self
    {
        $status = $response->getStatusCode();
        $outcome = DeliveryOutcome::fromStatus($status);
        if ($status !== 429 && $status !== 503) {
            return new self($outcome);
        }

        $value = trim($response->getHeaderLine('Retry-After'), " \t");
        if (preg_match('/\A[0-9]+\z/', $value)) {
            return new self($outcome, (int) $value);
        }
        if (strlen($value) === 29 && ! str_contains($value, "\0")) {
            $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE, $value, new DateTimeZone('UTC'));
            if ($date && $date->format(self::HTTP_DATE) === $value) {
                return new self($outcome, $date);
            }
        }

        return new self($outcome);
    }

    /** @param callable(int, int): int $random */
    public function retryDelay(int $attempt, int $now, int $expiresAt, callable $random): ?int
    {
        $base = self::DELAYS[$attempt] ?? null;
        if (! $this->outcome->retryable() || $base === null || $now >= $expiresAt) {
            return null;
        }

        $minimum = $this->retryAfter instanceof DateTimeImmutable
            ? $this->retryAfter->getTimestamp() - $now
            : ($this->retryAfter ?? 0);
        $delay = max($minimum, $base + $random(0, intdiv($base, 5)));

        return $delay < $expiresAt - $now ? $delay : null;
    }
}
