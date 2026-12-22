<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use JsonException;
use stdClass;
use Throwable;

/** @internal One settings document per service, environment and Laravel connection. */
final readonly class SettingsStore
{
    private const FORMAT = 1;

    public const MAX_BYTES = 4096;

    public string $key;

    public function __construct(private LocalEventStore $store, private EventDelivery $delivery)
    {
        $this->key = hash('sha256', json_encode($store->scope(), JSON_THROW_ON_ERROR));
    }

    /** Access the writer even on read/write split connections. Never join a host transaction. */
    private function query(Closure $operation): mixed
    {
        try {
            return $this->delivery->withoutReporting(function () use ($operation) {
                $connection = $this->store->events()->getConnection();

                return $operation($connection->table('correlateops_settings')->useWritePdo());
            });
        } catch (SettingsProblem $problem) {
            throw $problem;
        } catch (UniqueConstraintViolationException) {
            // Two administrators attempted the first save simultaneously.
            throw $this->conflict();
        } catch (Throwable) {
            throw new SettingsProblem('Monitoring settings unavailable. Check the database connection, permissions and CorrelateOps migrations.');
        }
    }

    public function read(): ?array
    {
        $row = $this->query(function (Builder $table) {
            // Bound the transfer even if the stored text is corrupt. Keep one extra
            // character so the byte limit rejects an oversized but valid prefix.
            $limit = self::MAX_BYTES + 1;
            $payload = $table->getConnection()->getDriverName() === 'sqlite'
                ? "substr(cast(payload as blob), 1, {$limit})"
                : "substring(payload, 1, {$limit})";

            return $table->where('scope_key', $this->key)->select('revision')->selectRaw("{$payload} as payload")->first();
        });
        if ($row === null) {
            return null;
        }
        $saved = $this->decode($row->payload);
        if (! isset($saved['format']) || $row->revision !== $saved['revision']) {
            throw new SettingsProblem('Invalid monitoring settings revision. Restore the database record from backup.');
        }

        return $saved;
    }

    public function hasOtherScopes(): bool
    {
        return $this->query(fn (Builder $table) => $table->where('scope_key', '<>', $this->key)->exists());
    }

    public function decode(mixed $json): array
    {
        try {
            $state = is_string($json) && strlen($json) <= self::MAX_BYTES ? json_decode($json, false, 4, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $state = null;
        }
        $fields = ['overrides', 'updated', 'revision'];
        if (! $state instanceof stdClass || ! isset($state->overrides) || ! is_int($state->updated ?? null)
            || ! is_string($state->revision ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $state->revision)
            || ($state->overrides !== [] && (! $state->overrides instanceof stdClass || ! (array) $state->overrides))) {
            throw new SettingsProblem('Invalid monitoring settings. Restore the saved settings from backup.');
        }
        if (property_exists($state, 'format')) {
            if ($state->format !== self::FORMAT) {
                throw new SettingsProblem('Unsupported monitoring settings format. Use a compatible package release.');
            }
            if (($state->scope ?? null) !== $this->key) {
                throw new SettingsProblem('Monitoring scope mismatch. Check the service, environment and connection.');
            }
            $fields[] = 'format';
            $fields[] = 'scope';
        }
        if (array_diff(array_keys((array) $state), $fields)) {
            throw new SettingsProblem('Unexpected monitoring settings. Check the installed package version.');
        }
        $state->overrides = (array) $state->overrides;

        return (array) $state;
    }

    /** A reset keeps a row so a later upgrade cannot resurrect an old file. */
    public function save(?string $expected, array $overrides, ?string $revision = null, ?int $updated = null): void
    {
        $revision ??= bin2hex(random_bytes(16));
        $payload = json_encode([
            'format' => self::FORMAT, 'scope' => $this->key, 'overrides' => $overrides,
            'updated' => $updated ?? time(), 'revision' => $revision,
        ], JSON_THROW_ON_ERROR);
        if (strlen($payload) > self::MAX_BYTES) {
            throw new SettingsProblem('Monitoring settings exceed the storage limit.');
        }

        $this->query(function (Builder $table) use ($expected, $revision, $payload): void {
            $values = ['revision' => $revision, 'payload' => $payload];
            if ($expected === null) {
                if (! $table->insert(['scope_key' => $this->key] + $values)) {
                    throw new SettingsProblem('Could not save monitoring settings.');
                }
            } elseif ($table->where('scope_key', $this->key)->where('revision', $expected)->update($values) !== 1) {
                throw $this->conflict();
            }
        });
    }

    private function conflict(): SettingsProblem
    {
        return new SettingsProblem('Settings changed since you opened this page. Review the current values and try again.', 409);
    }
}
