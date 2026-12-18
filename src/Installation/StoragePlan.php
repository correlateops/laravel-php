<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

/** @internal */
final readonly class StoragePlan
{
    /**
     * @param  list<PackageMigration>  $pending
     * @param  list<PackageMigration>  $publish
     * @param  list<string>  $warnings
     */
    public function __construct(
        public bool $createRepository,
        public array $pending,
        public array $publish,
        public array $warnings,
    ) {}
}
