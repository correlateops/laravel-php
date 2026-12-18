<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Log\Events\MessageLogged;
use Monolog\Level;
use Throwable;
use UnhandledMatchError;

/** @internal */
final readonly class LogCapture
{
    public function __construct(
        private EventDelivery $delivery,
        private Level $minimum,
        private string $basePath,
    ) {}

    public static function level(mixed $value): ?Level
    {
        if (! is_string($value)) {
            return null;
        }
        try {
            return Level::fromName($value);
        } catch (UnhandledMatchError) {
            return null;
        }
    }

    public static function severity(Level $level): EventSeverity
    {
        return match ($level) {
            Level::Emergency, Level::Alert, Level::Critical => EventSeverity::Critical,
            Level::Error => EventSeverity::High,
            Level::Warning => EventSeverity::Medium,
            Level::Notice => EventSeverity::Low,
            Level::Info, Level::Debug => EventSeverity::Informational,
        };
    }

    public function logged(MessageLogged $event): void
    {
        $level = self::level($event->level);
        if ($level === null || ! $this->minimum->includes($level)) {
            return;
        }

        // Exception hooks own these occurrences, including excluded exceptions.
        foreach ($event->context as $value) {
            if ($value instanceof Throwable) {
                return;
            }
        }

        $this->delivery->capture(fn (): array => $this->build($level));
    }

    /** @return array<string, mixed> */
    private function build(Level $level): array
    {
        $name = $level->toPsrLogLevel();
        $payload = ['level' => $name];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {
            $origin = ApplicationOrigin::relative($this->basePath, $frame['file'] ?? '');
            if ($origin !== null) {
                $payload['origin'] = $origin;
                $payload['line'] = $frame['line'] ?? null;
                break;
            }
        }

        $error = Level::Error->includes($level);
        $attributes = ['sdk_kind' => 'log'];
        if ($error) {
            $attributes['error_fingerprint'] = 'log-v1:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        }

        return [
            'event_type' => $error ? 'application.error' : 'custom.operational_event',
            'severity' => self::severity($level)->value,
            'attributes' => $attributes,
            'payload' => $payload,
        ];
    }
}
