<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

enum CustomEventResult: string
{
    case Accepted = 'accepted';
    case Queued = 'queued';
    case Invalid = 'invalid';
    case Dropped = 'dropped';
    case Unavailable = 'unavailable';
}
