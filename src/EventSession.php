<?php

declare(strict_types=1);

namespace TraitX;

use DateTimeInterface;

/** The user's session. */
final class EventSession
{
    public function __construct(
        public readonly ?string $id = null,
        public readonly ?DateTimeInterface $createdAt = null,
    ) {
    }
}
