<?php

declare(strict_types=1);

namespace TraitX;

/** The result of TraitXClient::evaluate(). See SPEC.md §7. */
final class Decision
{
    /**
     * @param list<string> $signals
     * @param list<MatchedPolicy> $matchedPolicies
     * @param array<string, mixed> $raw
     */
    public function __construct(
        /** The answer to act on. */
        public readonly Action $action,
        public readonly Reason $reason,
        public readonly float $score = 0.0,
        public readonly RiskLevel $riskLevel = RiskLevel::Low,
        /** What the chain said, even when not enforced. */
        public readonly ?Action $observedAction = null,
        /** False when the deciding policy was shadow-mode. */
        public readonly bool $enforced = true,
        public readonly array $signals = [],
        public readonly array $matchedPolicies = [],
        /** True when the decision did not come from a healthy evaluation. */
        public readonly bool $degraded = false,
        public readonly ?string $error = null,
        public readonly int $statusCode = 0,
        public readonly string $requestId = '',
        public readonly int $latencyMs = 0,
        /** The full decoded response body. */
        public readonly array $raw = [],
    ) {
    }

    /**
     * True only for Action::Allow.
     *
     * Do not branch on `!isDenied()` — that lets challenges through unchallenged, which is
     * the most common way this integration goes wrong.
     */
    public function isAllowed(): bool
    {
        return $this->action === Action::Allow;
    }

    public function requiresChallenge(): bool
    {
        return $this->action === Action::Challenge;
    }

    public function isDenied(): bool
    {
        return $this->action === Action::Deny;
    }

    /** True when a policy matched but was deployed pass-through. */
    public function isShadow(): bool
    {
        return $this->reason === Reason::Shadow;
    }

    /**
     * False when no device enrichment was attached to this `request_id`, which means every
     * `ip_enrichment.*` and `threats.*` trigger was unreachable and those policies could
     * not have matched. See SPEC.md §13.
     */
    public function hasDeviceContext(): bool
    {
        $debug = $this->raw['debug'] ?? null;
        if (!is_array($debug)) {
            return true;
        }
        foreach ($debug as $entry) {
            if (is_array($entry) && ($entry['reason'] ?? null) === 'no_enrichment_data') {
                return false;
            }
        }

        return true;
    }

    /**
     * A log-friendly array. Excludes `raw`, which can be large.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'action' => $this->action->value,
            'observed_action' => $this->observedAction?->value,
            'enforced' => $this->enforced,
            'reason' => $this->reason->value,
            'score' => $this->score,
            'risk_level' => $this->riskLevel->value,
            'signals' => $this->signals,
            'matched_policies' => array_map(
                static fn (MatchedPolicy $policy): array => $policy->toArray(),
                $this->matchedPolicies
            ),
            'degraded' => $this->degraded,
            'error' => $this->error,
            'status_code' => $this->statusCode,
            'request_id' => $this->requestId,
            'latency_ms' => $this->latencyMs,
        ];
    }

    public function __toString(): string
    {
        $bits = [
            'action=' . $this->action->value,
            'reason=' . $this->reason->value,
            'score=' . $this->score,
        ];
        if (!$this->enforced && $this->observedAction !== null) {
            $bits[] = 'observed=' . $this->observedAction->value;
        }
        if ($this->degraded) {
            $bits[] = 'degraded';
        }

        return 'TraitXDecision(' . implode(' ', $bits) . ')';
    }
}
