<?php

declare(strict_types=1);

namespace TraitX;

/** A policy the chain reported as matched. */
final class MatchedPolicy
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        /** The policy's own action, or null when the response did not say. */
        public readonly ?Action $action = null,
        public readonly ?string $eventGroup = null,
        /** True when the policy is deployed in shadow mode and must not enforce. */
        public readonly bool $passThrough = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'action' => $this->action?->value,
            'event_group' => $this->eventGroup,
            'pass_through' => $this->passThrough,
        ];
    }

    public function __toString(): string
    {
        return ($this->name !== '' ? $this->name : $this->id)
            . ($this->passThrough ? ' (shadow)' : '');
    }
}
