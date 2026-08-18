<?php

declare(strict_types=1);

namespace TraitX;

/**
 * Circuit breaker — SPEC.md §10.
 *
 * Counts transport failures only. Its whole purpose is that one unreachable dependency
 * costs you one timeout, not a timeout on every login.
 *
 * Note on PHP-FPM: state lives in the request's process, so with a fresh worker per
 * request the breaker protects long-lived workers and CLI/queue processes, not one-shot
 * requests. Where that matters, keep `timeoutMs` low and `maxRetries` at 0–1 — that is the
 * real latency guard in a share-nothing runtime.
 */
final class CircuitBreaker
{
    private int $failures = 0;
    private float $openedAt = 0.0;
    private bool $probeInFlight = false;

    /** @var callable(): float */
    private $clock;

    public function __construct(
        private readonly int $failureThreshold,
        private readonly int $resetAfterMs,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function state(): BreakerState
    {
        if ($this->failures < $this->failureThreshold) {
            return BreakerState::Closed;
        }

        $elapsedMs = (($this->clock)() - $this->openedAt) * 1000;

        return $elapsedMs >= $this->resetAfterMs ? BreakerState::HalfOpen : BreakerState::Open;
    }

    /**
     * True when the call may touch the network. In half-open exactly one probe is admitted;
     * later callers in the same process are short-circuited until it settles.
     */
    public function allowRequest(): bool
    {
        return match ($this->state()) {
            BreakerState::Closed => true,
            BreakerState::Open => false,
            BreakerState::HalfOpen => $this->admitProbe(),
        };
    }

    private function admitProbe(): bool
    {
        if ($this->probeInFlight) {
            return false;
        }
        $this->probeInFlight = true;

        return true;
    }

    public function recordSuccess(): void
    {
        $this->failures = 0;
        $this->openedAt = 0.0;
        $this->probeInFlight = false;
    }

    public function recordFailure(): void
    {
        $this->probeInFlight = false;
        $this->failures++;
        if ($this->failures >= $this->failureThreshold) {
            $this->openedAt = ($this->clock)();
        }
    }

    public function reset(): void
    {
        $this->recordSuccess();
    }
}
