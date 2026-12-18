<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Foundation\Application;
use Throwable;

/** @internal */
final readonly class VolumeControl
{
    // Reserve all items together. Only the first admission starts the 60-second window.
    private const RESERVE = <<<'LUA'
        local used = tonumber(redis.call('GET', KEYS[1]) or '0')
        local count = tonumber(ARGV[1])
        if used + count > tonumber(ARGV[2]) then return 0 end
        if redis.call('INCRBY', KEYS[1], count) == count then
            redis.call('EXPIRE', KEYS[1], 60)
        end
        return 1
        LUA;

    public function __construct(private Application $app) {}

    public function configurationError(): ?string
    {
        $settings = $this->app['config']->get('correlateops.volume', []);
        if (! is_array($settings)) {
            return 'Restore the CorrelateOps volume settings and rebuild cached configuration.';
        }
        foreach ($settings as $kind => $rule) {
            if (! is_string($kind) || ! is_array($rule)) {
                return 'Restore the CorrelateOps collector settings and rebuild cached configuration.';
            }
            $prefix = 'CORRELATEOPS_'.strtoupper($kind);
            if (! self::valid($rule['sample_percent'] ?? 100, 0, 100)) {
                return "Set {$prefix}_SAMPLE_PERCENT to a whole number from 0 to 100.";
            }
            if (isset($rule['per_minute'])) {
                if (! self::valid($rule['per_minute'], 1, 1_000_000)) {
                    return "Set {$prefix}_PER_MINUTE to a whole number from 1 to 1000000 or remove it.";
                }
                if ($this->connection() === null) {
                    return 'Set CORRELATEOPS_LIMIT_CONNECTION to a dedicated, non-default Redis connection for per-minute limits.';
                }
            }
        }

        return null;
    }

    private static function valid(mixed $value, int $min, int $max): bool
    {
        return (is_string($value) || is_int($value))
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) !== false;
    }

    private function connection(): ?string
    {
        $config = $this->app['config'];
        $name = $config->get('correlateops.limit_connection');
        if (! is_string($name) || ! preg_match('/\A[\w-]+\z/', $name)
            || in_array($name, ['default', 'cache', 'options', 'clusters'], true)
            || ! is_array($config->get('database.redis.'.$name))) {
            return null;
        }

        return $name;
    }

    public function dropReason(string $kind, int $count): ?DeliveryMetric
    {
        $rule = $this->app['config']->get('correlateops.volume.'.$kind, []);
        if (! is_array($rule) || ! self::valid($rule['sample_percent'] ?? 100, 0, 100)) {
            return DeliveryMetric::InvalidConfiguration;
        }
        $percent = (int) ($rule['sample_percent'] ?? 100);
        if ($percent === 0 || ($percent < 100 && random_int(1, 100) > $percent)) {
            return DeliveryMetric::SampledOut;
        }
        $limit = $rule['per_minute'] ?? null;
        if ($limit === null) {
            return null;
        }
        $connection = $this->connection();
        if ($connection === null || ! self::valid($limit, 1, 1_000_000)) {
            return DeliveryMetric::InvalidConfiguration;
        }

        try {
            $redis = $this->app['redis']->connection($connection);

            return match ($redis->eval(self::RESERVE, 1, 'correlateops:budget:'.$kind, $count, (int) $limit)) {
                1 => null,
                0 => DeliveryMetric::RateLimited,
                default => DeliveryMetric::LimitUnavailable,
            };
        } catch (Throwable) {
            return DeliveryMetric::LimitUnavailable;
        }
    }
}
