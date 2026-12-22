<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Config\Repository;

/** @internal Consistent capture and diagnostics for one boot or inspection. Never cache across requests. */
final readonly class SettingsSnapshot
{
    public function __construct(
        public Repository $config,
        private ?array $state = null,
        private ?string $problem = null,
    ) {}

    public function state(): array
    {
        return $this->state ?? throw new SettingsProblem($this->problem ?? 'Monitoring settings cannot be read.');
    }

    public function revision(): ?string
    {
        return $this->state['revision'] ?? null;
    }

    public function retention(): ?array
    {
        $values = $this->state['values'] ?? null;

        return isset($values['retention_days']) ? ['days' => $values['retention_days'], 'scheduled' => $values['schedule_pruning']] : null;
    }
}
