<?php

declare(strict_types=1);

namespace TraitX;

/**
 * What the transport managed to obtain. It is data, never a thrown exception, so the
 * decision engine can stay a pure function of it.
 */
final class HttpOutcome
{
    /** @param array<string, mixed>|null $body */
    private function __construct(
        public readonly int $statusCode,
        public readonly ?array $body,
        public readonly ?string $transportError,
        public readonly int $latencyMs,
        /** Distinguishes "no body" from "body that was not JSON". */
        public readonly bool $bodyDecoded,
    ) {
    }

    /**
     * A settled response whose body decoded as a JSON object.
     *
     * @param array<string, mixed> $body
     */
    public static function ok(int $statusCode, array $body, int $latencyMs): self
    {
        return new self($statusCode, $body, null, $latencyMs, true);
    }

    /** A settled response whose body was absent or not decodable JSON. */
    public static function undecodable(int $statusCode, int $latencyMs): self
    {
        return new self($statusCode, null, null, $latencyMs, false);
    }

    /**
     * The request never produced a usable response.
     *
     * @param array<string, mixed>|null $body
     */
    public static function failure(
        string $transportError,
        int $statusCode = 0,
        int $latencyMs = 0,
        ?array $body = null,
    ): self {
        return new self($statusCode, $body, $transportError, $latencyMs, $body !== null);
    }
}
