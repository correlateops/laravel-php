<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/** @internal */
final readonly class DeliveryMetrics
{
    private const PREFIX = 'correlateops:delivery:';

    public function __construct(private Application $app) {}

    private function store(): ?Repository
    {
        $config = $this->app['config'];
        $name = $config->get('correlateops.metrics_store');
        if (! is_string($name) || $name === '' || $name === $config->get('cache.default')) {
            return null;
        }
        $driver = $config->get('cache.stores', [])[$name]['driver'] ?? null;
        if (! in_array($driver, ['redis', 'file'], true)) {
            return null;
        }

        return $this->app['cache']->store($name);
    }

    public function record(DeliveryMetric $metric, int $count = 1, bool $monitorLoss = true): void
    {
        try {
            $store = $this->store();
            if ($store === null) {
                return;
            }

            $key = self::PREFIX.$metric->value;
            $store->increment($key, $count);
            if ($monitorLoss && $metric->isLoss() && $this->app['config']->get('correlateops.driver') === 'local') {
                $store->increment($this->failureKey($metric === DeliveryMetric::StorageUnavailable), $count);
            }
            if ($metric->isLoss() && $this->app['config']->get('correlateops.diagnostics') === true
                && $store->add($key.':warning', 1, 60)) {
                error_log('CorrelateOps delivery: '.$metric->value);
            }
        } catch (Throwable) {
            // Diagnostics must not disrupt reporting or change a reservation's outcome.
        }
    }

    private function failureKey(bool $storage): string
    {
        $scope = $this->app->make(LocalEventStore::class)->scope();

        return self::PREFIX.'failures:'.hash('sha256', json_encode([$scope, $storage], JSON_THROW_ON_ERROR));
    }

    public function failures(bool $storage): ?int
    {
        try {
            $store = $this->store();

            if ($store === null) {
                return null;
            }

            // Redis may return a decimal string. Never turn a failed or corrupt read into zero.
            $value = $store->get($this->failureKey($storage), 0);
            if (! is_int($value) && ! is_string($value)) {
                return null;
            }
            $count = (int) $value;

            return $count >= 0 && (string) $count === (string) $value ? $count : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, int>|null */
    public function totals(): ?array
    {
        try {
            $store = $this->store();
            if ($store === null) {
                return null;
            }
            $totals = [];
            foreach (DeliveryMetric::cases() as $metric) {
                $totals[$metric->value] = (int) $store->get(self::PREFIX.$metric->value, 0);
            }

            return $totals;
        } catch (Throwable) {
            return null;
        }
    }
}
