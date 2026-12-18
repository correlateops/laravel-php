<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use stdClass;
use Throwable;

/** @internal Private per-scope snapshots. Readers never observe a partially written file. */
final readonly class SettingsFile
{
    private const FORMAT = 1;

    private const MAX_BYTES = 4096;

    private string $path;

    public function __construct(private string $directory, public string $key)
    {
        $this->path = $directory.'/'.$key.'.json';
    }

    public function read(): array
    {
        try {
            clearstatcache(true, $this->path);
            if (! file_exists($this->path) && ! is_link($this->path)) {
                $this->checkParent();
                // Legacy saves also left empty locks. Only a known first attempt is safe.
                $lock = $this->path.'.lock';
                if (is_link($lock) || (file_exists($lock) && (! is_file($lock) || @file_get_contents($lock, length: 4) !== 'new'))) {
                    throw new SettingsProblem('Saved monitoring settings are missing. Restore the private file from backup.');
                }

                return ['overrides' => [], 'updated' => null];
            }
            if (is_file($this->path) && ! is_link($this->path)) {
                $json = @file_get_contents($this->path, length: self::MAX_BYTES + 1);
                if (is_string($json) && strlen($json) <= self::MAX_BYTES) {
                    return $this->decode($json);
                }
            }
        } catch (SettingsProblem $problem) {
            throw $problem;
        } catch (Throwable) {
            // Never disclose a path, parser error or file contents.
        }
        throw new SettingsProblem('Cannot read monitoring settings. Check the private storage directory.');
    }

    private function decode(string $json): array
    {
        $state = json_decode($json, false, 4, JSON_THROW_ON_ERROR);
        $fields = ['overrides', 'updated', 'revision'];
        if (! $state instanceof stdClass || ! isset($state->overrides) || ! is_int($state->updated ?? null)
            || ! is_string($state->revision ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $state->revision)
            || ($state->overrides !== [] && (! $state->overrides instanceof stdClass || ! (array) $state->overrides))) {
            throw new SettingsProblem('Invalid monitoring settings. Restore the private file from backup.');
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

    public function writable(): bool
    {
        $lock = $this->path.'.lock';

        return is_writable($this->checkParent()) && ! is_link($lock)
            && (! file_exists($lock) || (is_file($lock) && is_readable($lock) && is_writable($lock) && stat($lock)['nlink'] === 1));
    }

    /** Bounded deployment hint only. Never open another scope's private settings. */
    public function hasOtherScopes(): bool
    {
        if (! is_dir($this->directory) || ! ($directory = @opendir($this->directory))) {
            return false;
        }
        try {
            for ($i = 0; $i < 64 && ($name = readdir($directory)) !== false; $i++) {
                if ($name !== $this->key.'.json' && preg_match('/\A[a-f0-9]{64}\.json\z/', $name)) {
                    return true;
                }
            }
        } finally {
            closedir($directory);
        }

        return false;
    }

    /** file_exists also returns false below a broken mount or an inaccessible parent. */
    private function checkParent(): string
    {
        $path = $this->directory;
        while (! file_exists($path)) {
            if (is_link($path) || dirname($path) === $path) {
                throw new SettingsProblem('Settings directory unavailable.');
            }
            $path = dirname($path);
        }
        if (! is_dir($path) || ! is_readable($path) || ! is_executable($path)) {
            throw new SettingsProblem('Settings directory unavailable.');
        }

        return $path;
    }

    public function update(Closure $changes): void
    {
        $lock = $temp = null;
        try {
            if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
                throw new SettingsProblem('Cannot create the settings directory. Check private storage permissions.');
            }
            $path = $this->path.'.lock';
            if (is_link($path) || (file_exists($path) && ! is_file($path))) {
                throw new SettingsProblem('Cannot lock monitoring settings. Check private storage permissions.');
            }
            $lock = @fopen($path, 'x');
            $created = is_resource($lock);
            if (! $created) {
                $lock = @fopen($path, 'r+');
            }
            if (! $lock || fstat($lock)['nlink'] !== 1) {
                throw new SettingsProblem('Cannot lock monitoring settings. Check private storage permissions.');
            }
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new SettingsProblem('Settings are busy. Refresh and retry.', 409);
            }
            clearstatcache(true, $this->path);
            $first = ! file_exists($this->path) && ! is_link($this->path);
            if ($created && $first && (fwrite($lock, 'new') !== 3 || ! fflush($lock))) {
                throw new SettingsProblem('Cannot initialize monitoring settings. Check private storage permissions.');
            }
            $data = [
                'format' => self::FORMAT, 'scope' => $this->key,
                'overrides' => $changes(), 'updated' => time(), 'revision' => bin2hex(random_bytes(16)),
            ];
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            $temp = $this->path.'.'.$data['revision'].'.tmp';
            if (strlen($json) > self::MAX_BYTES || ! touch($temp) || ! chmod($temp, 0600)
                || file_put_contents($temp, $json) !== strlen($json) || ! ftruncate($lock, 0)) {
                throw new SettingsProblem('Could not save settings. Check private storage permissions.');
            }
            if (! @rename($temp, $this->path)) {
                if ($first && rewind($lock)) {
                    fwrite($lock, 'new');
                    fflush($lock);
                }
                throw new SettingsProblem('Could not replace the settings file. Check private storage permissions.');
            }
        } catch (SettingsProblem $problem) {
            throw $problem;
        } catch (Throwable) {
            throw new SettingsProblem('Could not save settings. Check private storage permissions.');
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }
}
