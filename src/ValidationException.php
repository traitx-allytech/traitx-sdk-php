<?php

declare(strict_types=1);

namespace TraitX;

/**
 * Thrown for an event the SDK refuses to send.
 *
 * Deliberately an exception rather than a degraded decision: it means the calling code is
 * wrong, and it should fail in tests, not in production.
 */
final class ValidationException extends TraitXException
{
}
