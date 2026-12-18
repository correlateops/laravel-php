<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

enum EventSeverity: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
    case Informational = 'informational';
    case Unknown = 'unknown';
}
