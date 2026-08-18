<?php

declare(strict_types=1);

namespace TraitX;

/** The outcome of the business event being reported. */
enum EventStatus: string
{
    case Succeeded = '$succeeded';
    case Failed = '$failed';
}
