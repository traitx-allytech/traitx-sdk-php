<?php

declare(strict_types=1);

namespace TraitX;

/** The circuit breaker's current state. */
enum BreakerState: string
{
    case Closed = 'closed';
    case Open = 'open';
    case HalfOpen = 'half_open';
}
