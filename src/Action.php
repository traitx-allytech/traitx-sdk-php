<?php

declare(strict_types=1);

namespace TraitX;

/** One of the three answers the SDK can give. See SPEC.md §1. */
enum Action: string
{
    case Allow = 'allow';
    case Challenge = 'challenge';
    case Deny = 'deny';

    /** Ordering used when escalating between actions. See SPEC.md §6. */
    public function severity(): int
    {
        return match ($this) {
            self::Deny => 2,
            self::Challenge => 1,
            self::Allow => 0,
        };
    }
}
