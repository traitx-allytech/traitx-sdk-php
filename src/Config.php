<?php

declare(strict_types=1);

namespace TraitX;

/**
 * Client configuration. See SPEC.md §8.
 *
 * Immutable and validated at construction, so a misconfigured deployment fails at boot
 * rather than on the first checkout.
 */
final class Config
{
    public const SDK_VERSION = '1.0.0';

    public readonly string $baseUrl;
    public readonly string $apiKey;

    /**
     * @param list<string> $denyOnSignals
     * @param list<string> $challengeOnSignals
     * @param (callable(string, mixed): void)|null $logger
     * @param (callable(Decision): ?Decision)|null $onDecision
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        public readonly ?string $applicationId = null,
        public readonly int $timeoutMs = 2500,
        public readonly int $maxRetries = 2,
        public readonly int $retryBackoffMs = 100,
        public readonly Action $failureMode = Action::Allow,
        public readonly Action $clientErrorMode = Action::Allow,
        public readonly float $challengeThreshold = 40.0,
        public readonly float $denyThreshold = 70.0,
        public readonly array $denyOnSignals = [],
        public readonly array $challengeOnSignals = [],
        public readonly bool $enforceShadowDecisions = false,
        public readonly int $breakerFailureThreshold = 5,
        public readonly int $breakerResetAfterMs = 30_000,
        public readonly ?string $userAgent = null,
        public readonly bool $debug = false,
        public readonly mixed $logger = null,
        public readonly mixed $onDecision = null,
    ) {
        $trimmedUrl = rtrim(trim($baseUrl), '/');
        if ($trimmedUrl === '') {
            throw new ConfigurationException('baseUrl is required');
        }
        if (!str_starts_with($trimmedUrl, 'http://') && !str_starts_with($trimmedUrl, 'https://')) {
            throw new ConfigurationException(
                sprintf('baseUrl must be an absolute http(s) URL, got "%s"', $baseUrl)
            );
        }

        $trimmedKey = trim($apiKey);
        if ($trimmedKey === '') {
            throw new ConfigurationException('apiKey is required');
        }
        if (str_starts_with($trimmedKey, 'trx_') && !str_starts_with($trimmedKey, 'trx_pvk_')) {
            throw new ConfigurationException(
                'apiKey looks like a PUBLIC collector key (trx_...). The decision SDK needs the '
                . 'PRIVATE key (trx_pvk_...) and must only ever run server-side.'
            );
        }

        if ($challengeThreshold > $denyThreshold) {
            throw new ConfigurationException(sprintf(
                'challengeThreshold (%s) must not exceed denyThreshold (%s)',
                $challengeThreshold,
                $denyThreshold
            ));
        }
        if ($timeoutMs <= 0) {
            throw new ConfigurationException('timeoutMs must be greater than 0');
        }
        if ($maxRetries < 0) {
            throw new ConfigurationException('maxRetries must not be negative');
        }

        $this->baseUrl = $trimmedUrl;
        $this->apiKey = $trimmedKey;
    }

    public function resolvedUserAgent(): string
    {
        return $this->userAgent ?? 'traitx-sdk-php/' . self::SDK_VERSION;
    }

    /** Renders a key for logs: `trx_pvk_...a9f3`. Never log the full value. */
    public static function redactKey(string $key): string
    {
        if ($key === '') {
            return '<empty>';
        }
        if (strlen($key) <= 12) {
            return substr($key, 0, min(4, strlen($key))) . '...';
        }

        return substr($key, 0, 8) . '...' . substr($key, -4);
    }

    /**
     * Builds a config from environment variables, which is how most deployments will do it.
     *
     * Reads TRAITX_BASE_URL, TRAITX_PRIVATE_KEY, TRAITX_APPLICATION_ID and
     * TRAITX_TIMEOUT_MS.
     */
    public static function fromEnvironment(): self
    {
        $baseUrl = getenv('TRAITX_BASE_URL');
        $apiKey = getenv('TRAITX_PRIVATE_KEY');

        if ($baseUrl === false || $apiKey === false) {
            throw new ConfigurationException(
                'set TRAITX_BASE_URL and TRAITX_PRIVATE_KEY, or construct Config directly'
            );
        }

        $applicationId = getenv('TRAITX_APPLICATION_ID');
        $timeout = getenv('TRAITX_TIMEOUT_MS');

        return new self(
            baseUrl: $baseUrl,
            apiKey: $apiKey,
            applicationId: $applicationId === false || $applicationId === '' ? null : $applicationId,
            timeoutMs: $timeout === false ? 2500 : (int) $timeout,
        );
    }
}
