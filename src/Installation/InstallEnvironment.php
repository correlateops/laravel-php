<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use Dotenv\Dotenv;
use Illuminate\Support\Env;

/** @internal Append only requested defaults to the active Laravel environment file. */
final class InstallEnvironment
{
    public function scheduleBlocker(string $path): ?string
    {
        $existing = Env::get('CORRELATEOPS_SCHEDULE_SIGNALS');

        return match (true) {
            $existing === false => 'Scheduling was explicitly disabled. Existing settings were preserved.',
            $existing !== null => 'Scheduling is already configured externally. Review CORRELATEOPS_SCHEDULE_SIGNALS.',
            is_link($path) || ! is_file($path) => 'No regular environment file is available. Configure scheduling in the host environment.',
            ! is_readable($path) || ! is_writable($path) => 'The environment file is read-only or inaccessible. Configure scheduling through deployment settings.',
            default => null,
        };
    }

    public function enable(string $path, array $keys): array
    {
        if (! $keys || is_link($path) || ! is_file($path) || ! is_writable($path)) {
            return [];
        }

        $file = fopen($path, 'r+b');
        if (! $file) {
            return [];
        }
        try {
            if (! flock($file, LOCK_EX | LOCK_NB)) {
                return [];
            }
            $contents = stream_get_contents($file);
            $values = Dotenv::parse($contents);
            $new = [];
            foreach ($keys as $key) {
                if (! array_key_exists($key, $values) && Env::get($key) === null) {
                    $new[$key] = $key.'=true';
                }
            }
            if (! $new) {
                return [];
            }
            $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
            $prefix = $contents === '' || str_ends_with($contents, "\n") ? '' : $newline;
            $addition = $prefix.implode($newline, $new).$newline;
            if (fseek($file, 0, SEEK_END) !== 0 || ftell($file) !== strlen($contents)) {
                return [];
            }
            if (fwrite($file, $addition) !== strlen($addition) || ! fflush($file)) {
                ftruncate($file, strlen($contents));
                throw new InstallProblem('Could not append the requested environment settings. Check the file and retry.');
            }

            return array_keys($new);
        } finally {
            fclose($file);
        }
    }
}
