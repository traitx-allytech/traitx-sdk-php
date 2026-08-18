<?php

declare(strict_types=1);

namespace TraitX;

use DateTimeInterface;

/** The account the event belongs to. */
final class EventUser
{
    public function __construct(
        public readonly ?string $id = null,
        public readonly ?string $email = null,
        public readonly ?string $name = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $username = null,
        public readonly ?string $phone = null,
        public readonly ?string $nationalId = null,
        public readonly ?DateTimeInterface $createdAt = null,
        public readonly ?DateTimeInterface $registeredAt = null,
        public readonly ?DateTimeInterface $updatedAt = null,
        public readonly ?EventAddress $address = null,
    ) {
    }
}
