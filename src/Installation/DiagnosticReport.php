<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use JsonSerializable;

/** @internal Only approved scope fields and operator-facing messages belong in this report. */
final class DiagnosticReport implements JsonSerializable
{
    /** @var array<string, array{label:string, required:bool, status:string, message:string, action:string}> */
    public array $checks = [];

    public function __construct(
        public readonly ?string $driver,
        public readonly ?string $service,
        public readonly ?string $environment,
        public readonly ?string $connection,
        public readonly ?string $databaseDriver,
        public readonly ?string $dashboard,
    ) {}

    public function add(string $id, string $label, string $status, string $message, string $action = '', bool $required = true): void
    {
        $this->checks[$id] = compact('label', 'required', 'status', 'message', 'action');
    }

    public function ok(): bool
    {
        foreach ($this->checks as $check) {
            if ($check['required'] && $check['status'] === 'unavailable') {
                return false;
            }
        }

        return true;
    }

    public function jsonSerialize(): array
    {
        return [
            'ok' => $this->ok(), 'driver' => $this->driver, 'service' => $this->service,
            'environment' => $this->environment, 'connection' => $this->connection,
            'database_driver' => $this->databaseDriver, 'dashboard' => $this->dashboard,
            'checks' => $this->checks,
        ];
    }

    /** @return list<string> */
    public function scopeLines(): array
    {
        $lines = ['Capture checks · '.($this->driver ?? 'unknown driver')];
        $lines[] = 'Service '.($this->service ?? 'unavailable').' · Environment '.($this->environment ?? 'unavailable');
        if ($this->driver === 'local') {
            $lines[] = 'Connection '.($this->connection ?? 'unavailable').' · Database driver '.($this->databaseDriver ?? 'unavailable');
        }

        return $lines;
    }

    /** @return list<string> */
    public function lines(bool $withScope = true): array
    {
        $lines = $withScope ? $this->scopeLines() : [];
        foreach ($this->checks as $check) {
            $level = $check['required'] ? 'required' : 'optional';
            $lines[] = rtrim(sprintf('%s [%s, %s] %s %s', $check['label'], $level, $check['status'], $check['message'], $check['action']));
        }

        return $lines;
    }
}
