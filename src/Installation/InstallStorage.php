<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Throwable;

/** @internal */
final readonly class InstallStorage
{
    public function __construct(private Application $app, private Filesystem $files) {}

    /** Run only package sources without loading host migrations or schema dumps. */
    public function run(Migrator $migrator, ?string $connection, bool $preview = false, bool $captureOnly = false): StoragePlan
    {
        $directory = PackageMigration::directory($this->app);
        $this->checkDirectories($directory);
        $migrations = PackageMigration::all($this->app);
        if ($captureOnly) {
            $migrations = array_intersect_key($migrations, ['correlateops-migrations' => true, 'correlateops-settings-migrations' => true]);
        }
        foreach ($migrations as $migration) {
            $this->checkFile($migration);
        }

        return $migrator->usingConnection($connection, function () use ($migrator, $migrations, $directory, $preview): StoragePlan {
            try {
                $schema = $migrator->resolveConnection(null)->getSchemaBuilder();
                $baseline = new SchemaBaseline($schema);
                $plan = $this->plan($migrator, $schema, $baseline, $migrations, $directory);
            } catch (InstallProblem $problem) {
                throw $problem;
            } catch (Throwable) {
                throw new InstallProblem('Storage compatibility unknown. Check the selected connection and metadata permissions. No migrations were applied.');
            }
            if ($preview) {
                return $plan;
            }

            foreach ($plan->publish as $migration) {
                $this->publish($migration->source, $migration->target);
            }
            if ($plan->createRepository) {
                $migrator->getRepository()->createRepository();
            }
            if (! $plan->pending) {
                return $plan;
            }

            $ran = $migrator->run(array_column($plan->pending, 'source'));
            if (count($ran) !== count($plan->pending)) {
                throw new InstallProblem('The migration plan changed during installation. Check the migration history and rerun --plan.');
            }
            $warnings = $plan->warnings;
            $changed = [];
            foreach ($plan->pending as $migration) {
                $this->checkTables($schema, $migration, true);
                array_push($changed, ...$migration->tables, ...array_keys($migration->columns));
            }
            foreach (array_unique($changed) as $suffix) {
                array_push($warnings, ...$baseline->check($suffix));
            }

            return new StoragePlan($plan->createRepository, $plan->pending, $plan->publish, array_values(array_unique($warnings)));
        });
    }

    /** @param array<string, PackageMigration> $migrations */
    private function plan(Migrator $migrator, Builder $schema, SchemaBaseline $baseline, array $migrations, string $directory): StoragePlan
    {
        $installed = $migrator->repositoryExists();
        $ran = $installed ? array_count_values($migrator->getRepository()->getRan()) : [];
        $db = $schema->getConnection();

        // Laravel skips a squashed host schema once any migration has been recorded.
        if (! $ran && $directory === 'migrations' && $db->getDriverName() !== 'sqlsrv') {
            $dump = $this->app->databasePath('schema/'.$db->getName().'-schema');
            if (is_file($dump.'.sql') || is_file($dump.'.dump')) {
                throw new InstallProblem('A host schema dump is pending. Initialize the application database before installing CorrelateOps.');
            }
        }

        // Laravel's hasView() lists the entire schema on each call. Read it once per install.
        $views = array_column($schema->getViews($baseline->namespace), 'name');
        $views = array_fill_keys(array_map('strtolower', $views), true);
        $pending = $publish = $warnings = [];
        foreach ($migrations as $migration) {
            $name = $migrator->getMigrationName($migration->source);
            if (($ran[$name] ?? 0) > 1) {
                throw new InstallProblem("Duplicate migration records for {$name}. Review the selected database history before retrying.");
            }
            if (! file_exists($migration->target)) {
                $publish[] = $migration;
            }
            $this->checkTables($schema, $migration, isset($ran[$name]), $views);
            if (! isset($ran[$name])) {
                $pending[] = $migration;

                continue;
            }
            foreach ($migration->tables as $suffix) {
                array_push($warnings, ...$baseline->check($suffix));
            }
        }

        return new StoragePlan(! $installed, $pending, $publish, $warnings);
    }

    private function checkDirectories(string $directory): void
    {
        foreach (array_unique(['migrations', $directory]) as $name) {
            $path = $this->app->databasePath($name);
            if (is_link($path)) {
                throw new InstallProblem("Review the symbolic link at database/{$name}. Use separate regular migration directories.");
            }
            $retired = $path.'/'.PackageMigration::RETIRED;
            if (is_link($retired) || file_exists($retired)) {
                throw new InstallProblem("Review the retired migration in database/{$name}/".PackageMigration::RETIRED.' before deploying.');
            }
        }
    }

    private function checkFile(PackageMigration $migration): void
    {
        $target = $migration->target;
        $file = basename($target);
        if ($migration->legacy !== null && (is_link($migration->legacy) || file_exists($migration->legacy))) {
            throw new InstallProblem("Found database/migrations/{$file}. Review both migration histories before deploying. Keep separate database copies in database/correlateops.");
        }
        if (is_link($target)) {
            throw new InstallProblem("Review the symbolic link for {$file}. Use a regular migration file and directory.");
        }
        if (! is_file($migration->source) || ! is_readable($migration->source)) {
            throw new InstallProblem("Missing package source {$file}. Check the Composer installation.");
        }
        if (file_exists($target) && (! is_file($target) || ! is_readable($target)
            || ! $this->matchesSource($migration->source, $target))) {
            throw new InstallProblem("Review the existing migration {$file} against the package source. No migrations were applied.");
        }
    }

    private function matchesSource(string $source, string $target): bool
    {
        // Git checkouts and distribution archives may use different line endings.
        // Compare both complete versions without normalizing edits in the host file.
        $contents = file_get_contents($source);
        if ($contents === false || $contents === '') {
            return false;
        }
        $lf = str_replace("\r\n", "\n", $contents);
        $crlf = str_replace("\n", "\r\n", $lf);
        $copy = file_get_contents($target, length: strlen($crlf) + 1);

        return $copy === $lf || $copy === $crlf;
    }

    /** @param array<string, true> $views */
    private function checkTables(Builder $schema, PackageMigration $migration, bool $applied, array $views = []): void
    {
        foreach ($migration->columns as $suffix => $column) {
            $table = 'correlateops_'.$suffix;
            $present = $schema->hasTable($table) && $schema->hasColumn($table, $column);
            if ($present !== $applied) {
                $problem = $applied ? "Missing {$table}.{$column}" : "Column {$table}.{$column} already exists without its migration record";
                throw new InstallProblem($problem.'. Check the selected database and migration history for '.basename($migration->source).'.');
            }
        }
        foreach ($migration->tables as $suffix) {
            $table = 'correlateops_'.$suffix;
            if (isset($views[strtolower($schema->getConnection()->getTablePrefix().$table)])) {
                throw new InstallProblem("A view already uses the name {$table}. Check the selected database and table prefix.");
            }
            if ($schema->hasTable($table) !== $applied) {
                $problem = $applied ? "Missing {$table}" : "Table {$table} already exists without its migration record";
                throw new InstallProblem($problem.'. Check the selected database and migration history for '.basename($migration->source).'.');
            }
        }
    }

    private function publish(string $source, string $target): void
    {
        $this->files->ensureDirectoryExists(dirname($target));
        $contents = $this->files->get($source);
        $file = fopen($target, 'xb');
        if (! $file) {
            throw new InstallProblem('Cannot publish migration.');
        }
        try {
            if (fwrite($file, $contents) !== strlen($contents)) {
                throw new InstallProblem('Incomplete migration.');
            }
        } finally {
            fclose($file);
        }
    }
}
