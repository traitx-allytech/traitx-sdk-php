<?php

declare(strict_types=1);

namespace TraitX;

use DateTimeImmutable;

/**
 * The object your application holds.
 *
 * Build one per request lifecycle (or once per long-lived worker) and reuse it: the
 * circuit breaker state lives on the instance.
 *
 * ```php
 * $traitx = new TraitXClient(Config::fromEnvironment());
 *
 * $decision = $traitx->evaluateLogin(
 *     requestId: $_SERVER['HTTP_X_TRAITX_REQUEST_ID'] ?? '',
 *     user: new EventUser(id: $user->id, email: $user->email),
 *     context: RequestContext::fromServer($_SERVER),
 * );
 *
 * if ($decision->isDenied()) {
 *     http_response_code(403);
 *     exit;
 * }
 * if ($decision->requiresChallenge()) {
 *     return sendOtp($user);
 * }
 * ```
 */
final class TraitXClient
{
    public const VERSION = Config::SDK_VERSION;

    private readonly CircuitBreaker $breaker;
    private readonly Transport $transport;
    public readonly Management $management;

    public function __construct(public readonly Config $config)
    {
        $this->breaker = new CircuitBreaker(
            $config->breakerFailureThreshold,
            $config->breakerResetAfterMs
        );
        $this->transport = new Transport($config, $this->breaker);
        $this->management = new Management($config, $this->transport);
    }

    /** The circuit breaker state, for your own health endpoint. */
    public function breakerState(): BreakerState
    {
        return $this->breaker->state();
    }

    /**
     * Evaluates an event and returns the decision to act on.
     *
     * Never throws for network or API problems — those degrade to `failureMode` /
     * `clientErrorMode` with `degraded = true`, so a TraitX outage cannot take your login
     * or checkout path down. It *does* throw ValidationException for an event the SDK will
     * not send, because that is a bug in the calling code.
     */
    public function evaluate(RiskEvent $event): Decision
    {
        $payload = Serializer::serialize($event, new DateTimeImmutable('now'));

        $outcome = $this->transport->send('POST', '/api/v1/risk', body: $payload);
        $decision = DecisionEngine::resolve($outcome, $this->config, $event->requestId);

        if (is_callable($this->config->onDecision)) {
            $replacement = ($this->config->onDecision)($decision);
            if ($replacement instanceof Decision) {
                $decision = $replacement;
            }
        }

        if ($this->config->debug) {
            if (is_callable($this->config->logger)) {
                ($this->config->logger)((string) $decision, $decision->toArray());
            } else {
                error_log('[traitx] ' . $decision);
            }
        }

        return $decision;
    }

    /** `$login` shorthand. */
    public function evaluateLogin(
        string $requestId,
        ?EventUser $user = null,
        ?RequestContext $context = null,
        ?EventSession $session = null,
        array $attributes = [],
    ): Decision {
        return $this->evaluate(new RiskEvent(
            requestId: $requestId,
            type: EventType::Login,
            session: $session,
            context: $context,
            user: $user,
            attributes: $attributes,
        ));
    }

    /** `$registration` shorthand. */
    public function evaluateRegistration(
        string $requestId,
        ?EventUser $user = null,
        ?RequestContext $context = null,
        array $attributes = [],
    ): Decision {
        return $this->evaluate(new RiskEvent(
            requestId: $requestId,
            type: EventType::Registration,
            context: $context,
            user: $user,
            attributes: $attributes,
        ));
    }

    /** `$password_reset_request` shorthand. */
    public function evaluatePasswordReset(
        string $requestId,
        ?EventUser $user = null,
        ?RequestContext $context = null,
    ): Decision {
        return $this->evaluate(new RiskEvent(
            requestId: $requestId,
            type: EventType::PasswordResetRequest,
            context: $context,
            user: $user,
        ));
    }

    /** `$profile_update` shorthand. */
    public function evaluateProfileUpdate(
        string $requestId,
        ?EventUser $user = null,
        ?RequestContext $context = null,
        array $attributes = [],
    ): Decision {
        return $this->evaluate(new RiskEvent(
            requestId: $requestId,
            type: EventType::ProfileUpdate,
            context: $context,
            user: $user,
            attributes: $attributes,
        ));
    }

    /**
     * `$transaction` shorthand.
     *
     * `amount`, `currency` and `payeeId` are sent as root-level attributes, which is where
     * transaction policy triggers look for them.
     *
     * @param array<string, mixed> $attributes extra business fields, e.g.
     *     `['merchant.mcc' => '5967']`
     */
    public function evaluateTransaction(
        string $requestId,
        ?float $amount = null,
        ?string $currency = null,
        ?string $payeeId = null,
        ?EventUser $user = null,
        ?RequestContext $context = null,
        array $attributes = [],
    ): Decision {
        $merged = [];
        if ($amount !== null) {
            $merged['amount'] = $amount;
        }
        if ($currency !== null) {
            $merged['currency'] = $currency;
        }
        if ($payeeId !== null) {
            $merged['payee_id'] = $payeeId;
        }

        return $this->evaluate(new RiskEvent(
            requestId: $requestId,
            type: EventType::Transaction,
            context: $context,
            user: $user,
            attributes: array_merge($merged, $attributes),
        ));
    }

    /**
     * Reports the outcome of a step-up you issued, so `$challenge` policies can react to
     * repeated failures.
     */
    public function reportChallengeOutcome(
        string $requestId,
        bool $passed,
        ?EventUser $user = null,
        ?RequestContext $context = null,
    ): Decision {
        return $this->evaluate(new RiskEvent(
            requestId: $requestId,
            type: EventType::Challenge,
            status: $passed ? EventStatus::Succeeded : EventStatus::Failed,
            context: $context,
            user: $user,
        ));
    }

    /**
     * The full device fingerprint for a collector `requestId`. Useful for case review and
     * for enriching your own fraud store; not needed for a decision.
     *
     * @return array<string, mixed>
     * @throws ApiException when the lookup fails
     */
    public function fingerprint(string $requestId): array
    {
        if (trim($requestId) === '') {
            throw new ValidationException('requestId is required');
        }

        $outcome = $this->transport->send(
            'GET',
            '/api/v1/fingerprint/' . rawurlencode($requestId)
        );

        if ($outcome->transportError !== null) {
            throw new ApiException($outcome->transportError, $outcome->statusCode, $outcome->body);
        }
        if ($outcome->statusCode >= 400) {
            throw new ApiException(
                sprintf('fingerprint lookup failed with HTTP %d', $outcome->statusCode),
                $outcome->statusCode,
                $outcome->body
            );
        }

        return $outcome->body ?? [];
    }

    /** Liveness probe against GET /health. */
    public function health(): bool
    {
        $outcome = $this->transport->send('GET', '/health');

        return $outcome->transportError === null
            && $outcome->statusCode >= 200
            && $outcome->statusCode < 300;
    }

    /**
     * Connectivity and configuration self-check, returning findings rather than throwing so
     * it can run at boot or from a CLI. See SPEC.md §13.
     *
     * @return array{ok: bool, findings: list<array{check: string, ok: bool, detail: string}>}
     */
    public function doctor(?string $probeRequestId = null): array
    {
        $findings = [];

        $isPrivate = str_starts_with($this->config->apiKey, 'trx_pvk_');
        $findings[] = [
            'check' => 'api key class',
            'ok' => $isPrivate,
            'detail' => $isPrivate
                ? 'private key ' . Config::redactKey($this->config->apiKey)
                : 'key ' . Config::redactKey($this->config->apiKey)
                    . ' is not a trx_pvk_ private key',
        ];

        $healthy = $this->health();
        $findings[] = [
            'check' => 'deployment reachable',
            'ok' => $healthy,
            'detail' => $this->config->baseUrl . '/health '
                . ($healthy ? 'responded' : 'did not respond'),
        ];

        $scoped = $this->config->applicationId !== null && $this->config->applicationId !== '';
        $findings[] = [
            'check' => 'application scoping',
            'ok' => $scoped,
            'detail' => $scoped
                ? 'X-Application-ID ' . $this->config->applicationId
                : 'no applicationId set — management calls will fall back to the tenant\'s '
                    . 'oldest active application, which is rarely the one holding your policies',
        ];

        if ($probeRequestId !== null && $probeRequestId !== '') {
            $decision = $this->evaluateLogin($probeRequestId);

            $findings[] = [
                'check' => 'risk api accepts the key',
                'ok' => $decision->reason !== Reason::ClientError,
                'detail' => $decision->error ?? sprintf(
                    'HTTP %d, reason %s',
                    $decision->statusCode,
                    $decision->reason->value
                ),
            ];
            $findings[] = [
                'check' => 'device enrichment present',
                'ok' => $decision->hasDeviceContext(),
                'detail' => $decision->hasDeviceContext()
                    ? 'IP enrichment attached; ip_enrichment.* policies can match'
                    : 'no enrichment for this request_id — ip_enrichment.* triggers cannot match',
            ];
            $findings[] = [
                'check' => 'policy chain returns an action',
                'ok' => $decision->observedAction !== null,
                'detail' => $decision->observedAction !== null
                    ? sprintf(
                        'chain action %s, %d matched',
                        $decision->observedAction->value,
                        count($decision->matchedPolicies)
                    )
                    : 'no chain action in the response; decisions will fall back to score '
                        . 'thresholds',
            ];
        }

        $ok = true;
        foreach ($findings as $finding) {
            $ok = $ok && $finding['ok'];
        }

        return ['ok' => $ok, 'findings' => $findings];
    }
}
