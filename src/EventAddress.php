<?php

declare(strict_types=1);

namespace TraitX;

/** The user's postal address, if you hold one. */
final class EventAddress
{
    public function __construct(
        public readonly ?string $line1 = null,
        public readonly ?string $line2 = null,
        public readonly ?string $city = null,
        public readonly ?string $regionCode = null,
        public readonly ?string $postalCode = null,
        public readonly ?string $countryCode = null,
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
    ) {
    }

    /** The common case: just a country, which is what most policies key on. */
    public static function ofCountry(string $countryCode): self
    {
        return new self(countryCode: $countryCode);
    }
}
