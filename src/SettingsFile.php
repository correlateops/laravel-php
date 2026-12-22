<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Throwable;

/** @internal Read the previous release's policy during installation only. */
final readonly class SettingsFile
{
    private string $path;

    public function __construct(private string $directory, string $key)
    {
        $this->path = $directory.'/'.$key.'.json';
    }

    /** Normal boots never read the file contents or create directories. */
    public function pending(): bool
    {
        clearstatcache(true, $this->path);
        $this->checkParent();
        $lock = $this->path.'.lock';

        return file_exists($this->path) || is_link($this->path) || is_link($lock)
            || (file_exists($lock) && (! is_file($lock) || @file_get_contents($lock, length: 4) !== 'new'));
    }

    public function import(Closure $save): bool
    {
        $lock = $this->path.'.lock';
        clearstatcache(true, $lock);
        $handle = null;
        try {
            // Cooperate with older writers without creating or changing any file.
            if (is_link($lock) || file_exists($lock)) {
                if (is_link($lock) || ! is_file($lock) || ! ($handle = @fopen($lock, 'rb')) || fstat($handle)['nlink'] !== 1) {
                    throw new SettingsProblem('Cannot verify the previous monitoring settings lock. Check the original storage directory.');
                }
                if (! flock($handle, LOCK_SH | LOCK_NB)) {
                    throw new SettingsProblem('An older process is saving monitoring settings. Stop earlier writers and retry the upgrade.', 409);
                }
            }
            $json = $this->read();
            if ($json === null) {
                return false;
            }
            $save($json);

            return true;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    private function read(): ?string
    {
        try {
            if (! $this->pending()) {
                return null;
            }
            if (is_file($this->path) && ! is_link($this->path)) {
                $json = @file_get_contents($this->path, length: SettingsStore::MAX_BYTES + 1);
                if (is_string($json) && strlen($json) <= SettingsStore::MAX_BYTES) {
                    return $json;
                }
            }
        } catch (Throwable) {
            // Do not disclose private paths or file contents.
        }
        throw new SettingsProblem('Cannot import legacy monitoring settings. Restore the original snapshot and retry the upgrade.');
    }

    /** file_exists also returns false below a broken mount or an inaccessible parent. */
    private function checkParent(): void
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
    }
}
