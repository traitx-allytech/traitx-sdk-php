<?php

declare(strict_types=1);

namespace TraitX;

/**
 * HTTP transport built on cURL, with a stream fallback.
 *
 * No Guzzle dependency: a fraud SDK that pins an HTTP client version breaks more
 * applications than it protects.
 *
 * Timeouts, retry with full jitter, `Retry-After` and breaker integration.
 * See SPEC.md §9 and §10.
 */
final class Transport
{
    private const RETRYABLE_STATUSES = [408, 429, 500, 502, 503, 504];
    private const RETRY_AFTER_CAP_MS = 5000;

    public function __construct(
        private readonly Config $config,
        private readonly CircuitBreaker $breaker,
    ) {
    }

    public function breaker(): CircuitBreaker
    {
        return $this->breaker;
    }

    /**
     * Performs a request, never throwing for transport or HTTP problems: the outcome is
     * data so the caller can turn it into a Decision.
     *
     * @param array<string, string|null> $query
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        array $headers = [],
        bool $omitApiKey = false,
    ): HttpOutcome {
        $started = microtime(true);

        if (!$this->breaker->allowRequest()) {
            return HttpOutcome::failure('circuit breaker open');
        }

        $url = $this->buildUrl($path, $query);
        $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        if ($payload === false) {
            $this->breaker->recordSuccess(); // an unencodable body is our bug, not theirs
            return HttpOutcome::failure('could not encode the request body as JSON');
        }

        $wireHeaders = $this->buildHeaders($payload !== null, $omitApiKey, $headers);

        $lastError = 'request failed';
        $lastStatus = 0;
        $lastBody = null;
        $retryAfterMs = null;

        for ($attempt = 0; $attempt <= $this->config->maxRetries; $attempt++) {
            if ($attempt > 0) {
                $waitMs = $retryAfterMs ?? $this->backoffMs($attempt);
                if ($waitMs > 0) {
                    usleep((int) round($waitMs * 1000));
                }
            }

            $this->debug(sprintf('-> %s %s', $method, $url));
            [$status, $rawBody, $responseHeaders, $error] =
                $this->attempt($method, $url, $wireHeaders, $payload);

            if ($error !== null) {
                $retryAfterMs = null;
                $lastError = $error;
                $this->debug(sprintf('x %s %s: %s', $method, $url, $error));
                if ($attempt >= $this->config->maxRetries) {
                    break;
                }
                continue;
            }

            $lastStatus = $status;
            $decoded = json_decode($rawBody, true);
            $lastBody = is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
            $retryAfterMs = $this->parseRetryAfter($responseHeaders['retry-after'] ?? null);

            $this->debug(sprintf('<- %d %s %s', $status, $method, substr($rawBody, 0, 2000)));

            if (in_array($status, self::RETRYABLE_STATUSES, true)
                && $attempt < $this->config->maxRetries) {
                $lastError = sprintf('risk api returned HTTP %d', $status);
                continue;
            }

            if ($status >= 500 || $status === 429 || $status === 408) {
                $this->breaker->recordFailure();
            } else {
                // A 401 is a settled answer from a healthy service; it must not count
                // towards opening the breaker.
                $this->breaker->recordSuccess();
            }

            $latency = $this->elapsedMs($started);

            return $lastBody === null
                ? HttpOutcome::undecodable($status, $latency)
                : HttpOutcome::ok($status, $lastBody, $latency);
        }

        $this->breaker->recordFailure();
        $reportedStatus = ($lastStatus >= 500 || $lastStatus === 429) ? $lastStatus : 0;

        return HttpOutcome::failure(
            $lastError,
            $reportedStatus,
            $this->elapsedMs($started),
            $lastBody
        );
    }

    /**
     * One HTTP attempt.
     *
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: array<string, string>, 3: string|null}
     */
    private function attempt(
        string $method,
        string $url,
        array $headers,
        ?string $payload,
    ): array {
        if (!function_exists('curl_init')) {
            return $this->attemptWithStreams($method, $url, $headers, $payload);
        }

        $handle = curl_init();
        $responseHeaders = [];

        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => $this->config->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $this->config->timeoutMs,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HEADERFUNCTION => static function ($_handle, string $line) use (
                &$responseHeaders
            ): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);

        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        $rawBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errorNumber = curl_errno($handle);
        $errorMessage = curl_error($handle);
        curl_close($handle);

        if ($errorNumber !== 0 || $rawBody === false) {
            $message = match ($errorNumber) {
                CURLE_OPERATION_TIMEDOUT => sprintf(
                    'risk api timed out after %dms',
                    $this->config->timeoutMs
                ),
                default => sprintf('curl error %d: %s', $errorNumber, $errorMessage),
            };

            return [0, '', [], $message];
        }

        return [$status, (string) $rawBody, $responseHeaders, null];
    }

    /**
     * Fallback for builds without cURL. Uses the HTTP stream wrapper.
     *
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: array<string, string>, 3: string|null}
     */
    private function attemptWithStreams(
        string $method,
        string $url,
        array $headers,
        ?string $payload,
    ): array {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $payload ?? '',
                'timeout' => $this->config->timeoutMs / 1000,
                'ignore_errors' => true,
            ],
        ]);

        $rawBody = @file_get_contents($url, false, $context);
        if ($rawBody === false) {
            return [0, '', [], 'http request failed (stream wrapper)'];
        }

        $status = 0;
        $responseHeaders = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return [$status, $rawBody, $responseHeaders, null];
    }

    /** @param array<string, string|null> $query */
    private function buildUrl(string $path, array $query): string
    {
        $url = $this->config->baseUrl . $path;
        $params = array_filter(
            $query,
            static fn (?string $value): bool => $value !== null && $value !== ''
        );

        return $params === [] ? $url : $url . '?' . http_build_query($params);
    }

    /**
     * @param array<string, string> $extra
     * @return list<string>
     */
    private function buildHeaders(bool $hasBody, bool $omitApiKey, array $extra): array
    {
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->config->resolvedUserAgent(),
        ];
        if ($hasBody) {
            $headers['Content-Type'] = 'application/json';
        }
        if (!$omitApiKey) {
            $headers['X-API-Key'] = $this->config->apiKey;
        }
        if ($this->config->applicationId !== null && $this->config->applicationId !== '') {
            $headers['X-Application-ID'] = $this->config->applicationId;
        }
        foreach ($extra as $name => $value) {
            $headers[$name] = $value;
        }

        $wire = [];
        foreach ($headers as $name => $value) {
            $wire[] = $name . ': ' . $value;
        }

        return $wire;
    }

    /** Full jitter: random(0, base * 2^(n-1)). See SPEC.md §9. */
    private function backoffMs(int $attempt): float
    {
        $ceiling = $this->config->retryBackoffMs * (2 ** ($attempt - 1));

        return $ceiling <= 0 ? 0.0 : mt_rand(0, (int) $ceiling);
    }

    private function parseRetryAfter(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $raw = trim($value);

        if (is_numeric($raw)) {
            $seconds = (float) $raw;

            return $seconds < 0 ? null : min($seconds * 1000, self::RETRY_AFTER_CAP_MS);
        }

        $timestamp = strtotime($raw);
        if ($timestamp === false) {
            return null;
        }

        return min(max(0, ($timestamp - time()) * 1000), self::RETRY_AFTER_CAP_MS);
    }

    private function elapsedMs(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    private function debug(string $message): void
    {
        if (!$this->config->debug) {
            return;
        }
        $line = sprintf(
            '[traitx] %s [key %s]',
            $message,
            Config::redactKey($this->config->apiKey)
        );

        if (is_callable($this->config->logger)) {
            ($this->config->logger)($line, null);

            return;
        }

        error_log($line);
    }
}
