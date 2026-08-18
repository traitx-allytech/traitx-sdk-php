<?php

declare(strict_types=1);

namespace TraitX;

use DateTimeInterface;

/** One input to TraitXClient::evaluate(). */
final class RiskEvent
{
    /**
     * @param array<string, mixed> $attributes Business attributes merged into the event
     *     root, e.g. `['amount' => 5000, 'merchant.mcc' => '5967']`. A dotted key is a
     *     literal key name, never a nested object. See SPEC.md §3.2.
     */
    public function __construct(
        public readonly string $requestId,
        public readonly EventType|string $type,
        public readonly EventStatus $status = EventStatus::Succeeded,
        public readonly ?DateTimeInterface $createdAt = null,
        public readonly ?EventSession $session = null,
        public readonly ?RequestContext $context = null,
        public readonly ?EventUser $user = null,
        public readonly array $attributes = [],
    ) {
    }

    public function typeValue(): string
    {
        return $this->type instanceof EventType ? $this->type->value : $this->type;
    }

    public function withType(EventType|string $type): self
    {
        return $this->copy(type: $type);
    }

    public function withStatus(EventStatus $status): self
    {
        return $this->copy(status: $status);
    }

    /** @param array<string, mixed> $attributes merged over the existing ones */
    public function withAttributes(array $attributes): self
    {
        return $this->copy(attributes: array_merge($this->attributes, $attributes));
    }

    /** @param array<string, mixed>|null $attributes */
    private function copy(
        EventType|string|null $type = null,
        ?EventStatus $status = null,
        ?array $attributes = null,
    ): self {
        return new self(
            requestId: $this->requestId,
            type: $type ?? $this->type,
            status: $status ?? $this->status,
            createdAt: $this->createdAt,
            session: $this->session,
            context: $this->context,
            user: $this->user,
            attributes: $attributes ?? $this->attributes,
        );
    }
}
