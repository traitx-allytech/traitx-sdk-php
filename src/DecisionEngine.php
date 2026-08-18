<?php

declare(strict_types=1);

namespace TraitX;

/**
 * The decision engine — SPEC.md §5 and §6.
 *
 * No I/O happens here. Everything is a pure function of the HTTP outcome plus
 * configuration, which is what makes sdk/conformance/vectors.json runnable directly
 * against it.
 */
final class DecisionEngine
{
    private const ACTION_ALIASES = [
        'allow' => 'allow',
        'pass' => 'allow',
        'accept' => 'allow',
        'approve' => 'allow',
        'challenge' => 'challenge',
        'stepup' => 'challenge',
        'step_up' => 'challenge',
        'review' => 'challenge',
        'deny' => 'deny',
        'block' => 'deny',
        'reject' => 'deny',
        'decline' => 'deny',
    ];

    private const CLIENT_ERROR_STATUSES = [400, 401, 403, 404, 405, 409, 422];

    /**
     * Parses an action from the wire. Case-insensitive, tolerates a leading `$`. Anything
     * unrecognised yields null — treated as *absent*, never as allow, so a future action
     * name can never silently open the gate.
     */
    public static function parseAction(mixed $value): ?Action
    {
        if (!is_string($value)) {
            return null;
        }
        $key = ltrim(strtolower(trim($value)), '$');
        $canonical = self::ACTION_ALIASES[$key] ?? null;

        return $canonical === null ? null : Action::from($canonical);
    }

    /**
     * @param array<string, mixed>|null $source
     */
    private static function first(?array $source, string ...$keys): mixed
    {
        if ($source === null) {
            return null;
        }
        foreach ($keys as $key) {
            if (isset($source[$key])) {
                return $source[$key];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function asMap(mixed $value): ?array
    {
        return is_array($value) && !array_is_list($value) ? $value : null;
    }

    private static function asBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', '1', 'yes'], true);
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        return false;
    }

    private static function asFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        return null;
    }

    /**
     * Reads the chain action from any shape the deployment may return.
     *
     * @param array<string, mixed> $body
     */
    public static function extractChainAction(array $body): ?Action
    {
        $policy = self::asMap($body['policy'] ?? null);
        $decision = self::asMap($body['decision'] ?? null);

        $candidates = [
            self::first($policy, 'action', 'decision', 'inline_action', 'inlineAction'),
            self::first($decision, 'action', 'decision'),
            $body['decision'] ?? null,
            $body['action'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $parsed = self::parseAction($candidate);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * Reads the matched-policy list from any shape the deployment may return.
     *
     * @param array<string, mixed> $body
     * @return list<MatchedPolicy>
     */
    public static function extractMatchedPolicies(array $body): array
    {
        $policy = self::asMap($body['policy'] ?? null);
        $raw = self::first($policy, 'matched', 'matched_policies', 'matchedPolicies', 'hits')
            ?? self::first($body, 'matched_policies', 'matchedPolicies', 'matched');

        if (!is_array($raw)) {
            return [];
        }

        $matched = [];
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                // Some deployments return a bare list of policy ids.
                $matched[] = new MatchedPolicy($entry, $entry);
                continue;
            }
            $record = self::asMap($entry);
            if ($record === null) {
                continue;
            }

            $id = self::first($record, 'id', 'policy_id', 'policyId');
            $name = self::first($record, 'name', 'policy_name', 'policyName');
            $group = self::first($record, 'event_group', 'eventGroup');

            $matched[] = new MatchedPolicy(
                id: is_string($id) ? $id : '',
                name: is_string($name) ? $name : '',
                action: self::parseAction(
                    self::first($record, 'action', 'inline_action', 'inlineAction')
                ),
                eventGroup: is_string($group) ? $group : null,
                passThrough: self::asBool(self::first(
                    $record,
                    'pass_through',
                    'passThrough',
                    'shadow',
                    'pass_through_mode'
                )),
            );
        }

        return $matched;
    }

    /** @param array<string, mixed> $body */
    public static function extractScore(array $body): float
    {
        $candidate = self::first($body, 'score', 'risk_score', 'riskScore')
            ?? self::first(self::asMap($body['data'] ?? null), 'score', 'risk_score', 'riskScore');

        return self::asFloat($candidate) ?? 0.0;
    }

    /**
     * @param array<string, mixed> $body
     * @return list<string>
     */
    public static function extractSignals(array $body): array
    {
        $candidate = self::first($body, 'signals', 'risk_signals', 'riskSignals')
            ?? self::first(
                self::asMap($body['data'] ?? null),
                'signals',
                'risk_signals',
                'riskSignals'
            );

        if (!is_array($candidate)) {
            return [];
        }

        return array_values(array_filter($candidate, 'is_string'));
    }

    /**
     * Is the chain's action suppressed because the deciding policies are shadow-mode?
     *
     * True only when the relevant matched policies are all flagged pass-through. If none
     * exposes a pass-through flag we assume the server is the authority and return false.
     * See SPEC.md §6.1.
     *
     * @param list<MatchedPolicy> $matched
     */
    public static function isShadowed(array $matched, Action $chainAction): bool
    {
        $deciding = array_values(array_filter(
            $matched,
            static fn (MatchedPolicy $policy): bool => $policy->action === $chainAction
        ));
        $relevant = $deciding !== [] ? $deciding : $matched;

        if ($relevant === []) {
            return false;
        }

        foreach ($relevant as $policy) {
            if (!$policy->passThrough) {
                return false;
            }
        }

        return true;
    }

    /** Turns an HTTP outcome into a Decision. Pure; unit-testable. */
    public static function resolve(HttpOutcome $outcome, Config $config, string $requestId): Decision
    {
        $body = $outcome->body ?? [];
        $score = self::extractScore($body);
        $riskLevel = RiskLevel::forScore($score);
        $signals = self::extractSignals($body);
        $matched = self::extractMatchedPolicies($body);
        $status = $outcome->statusCode;

        $build = static fn (
            Action $action,
            ?Action $observed,
            bool $enforced,
            Reason $reason,
            bool $degraded,
            ?string $error,
        ): Decision => new Decision(
            action: $action,
            reason: $reason,
            score: $score,
            riskLevel: $riskLevel,
            observedAction: $observed,
            enforced: $enforced,
            signals: $signals,
            matchedPolicies: $matched,
            degraded: $degraded,
            error: $error,
            statusCode: $status,
            requestId: $requestId,
            latencyMs: $outcome->latencyMs,
            raw: $body,
        );

        // Step 1 — transport failure.
        if ($outcome->transportError !== null || $status >= 500
            || $status === 429 || $status === 408 || $status === 0) {
            $error = $outcome->transportError ?? sprintf('risk api returned HTTP %d', $status);

            return $build($config->failureMode, null, false, Reason::Degraded, true, $error);
        }

        // Step 2 — client error. A rotated key is an engineering fault, not a verdict.
        if (in_array($status, self::CLIENT_ERROR_STATUSES, true) || $status >= 400) {
            return $build(
                $config->clientErrorMode,
                null,
                false,
                Reason::ClientError,
                true,
                self::describeApiError($status, $body)
            );
        }

        // A 2xx we could not decode is a transport failure, not an allow.
        if (!$outcome->bodyDecoded) {
            return $build(
                $config->failureMode,
                null,
                false,
                Reason::Degraded,
                true,
                sprintf('risk api returned HTTP %d with a body that is not JSON', $status)
            );
        }

        // Step 3 — the policy chain decided.
        $chainAction = self::extractChainAction($body);
        if ($chainAction !== null) {
            $shadowed = self::isShadowed($matched, $chainAction);
            $enforce = !$shadowed || $config->enforceShadowDecisions;
            $reason = ($shadowed && !$config->enforceShadowDecisions)
                ? Reason::Shadow
                : Reason::PolicyMatch;

            return $build(
                $enforce ? $chainAction : Action::Allow,
                $chainAction,
                !$shadowed,
                $reason,
                false,
                null
            );
        }

        // Step 4 — derive from score, then let configured signals escalate.
        $action = Action::Allow;
        $reason = Reason::NoMatch;

        if ($score >= $config->denyThreshold) {
            $action = Action::Deny;
            $reason = Reason::ScoreThreshold;
        } elseif ($score >= $config->challengeThreshold) {
            $action = Action::Challenge;
            $reason = Reason::ScoreThreshold;
        }

        $signalAction = Action::Allow;
        if (array_intersect($config->denyOnSignals, $signals) !== []) {
            $signalAction = Action::Deny;
        } elseif (array_intersect($config->challengeOnSignals, $signals) !== []) {
            $signalAction = Action::Challenge;
        }

        if ($signalAction->severity() > $action->severity()) {
            $action = $signalAction;
            $reason = Reason::SignalOverride;
        }

        return $build($action, null, true, $reason, false, null);
    }

    /** @param array<string, mixed> $body */
    private static function describeApiError(int $status, array $body): string
    {
        $parts = [];
        if (isset($body['error']) && is_string($body['error'])) {
            $parts[] = $body['error'];
        }
        if (isset($body['message']) && is_string($body['message'])) {
            $parts[] = $body['message'];
        }

        $base = sprintf('risk api rejected the request (HTTP %d)', $status);

        return $parts === [] ? $base : $base . ': ' . implode(': ', $parts);
    }
}
