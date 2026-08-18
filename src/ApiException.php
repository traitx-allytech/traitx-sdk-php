<?php

declare(strict_types=1);

namespace TraitX;

/**
 * Thrown by the management client (policies, lists). Those calls are administrative, so
 * they fail loudly instead of degrading to an Action.
 */
final class ApiException extends TraitXException
{
    /** @param array<string, mixed>|null $body */
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?array $body = null,
    ) {
        parent::__construct($message);
    }
}
