<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use RuntimeException;

/** @internal The storage monitor already counted this terminal job failure. */
final class LocalWriteFailure extends RuntimeException {}
