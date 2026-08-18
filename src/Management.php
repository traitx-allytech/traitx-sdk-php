<?php

declare(strict_types=1);

namespace TraitX;

use DateTimeInterface;

/**
 * The portal policy and list APIs (SPEC.md §2).
 *
 * These calls authenticate with a bearer JWT obtained by a human operator logging in, not
 * with the private key, and they are application-scoped. Unlike TraitXClient::evaluate(),
 * they throw on failure: an admin script should fail loudly, not silently no-op.
 *
 * Typical uses: assert at boot that the policies you rely on are enabled, and push a
 * confirmed-fraud device or IP onto a blocklist after a chargeback.
 */
final class Management
{
    private ?string $token = null;

    public function __construct(
        private readonly Config $config,
        private readonly Transport $transport,
    ) {
    }

    /**
     * Supplies the portal JWT.
     *
     * Obtain it however your operations tooling prefers — `POST /api/v1/user/login` plus
     * OTP verification returns one. The SDK does not perform the login flow because it
     * involves a second factor.
     */
    public function withToken(string $jwt): self
    {
        $cleaned = trim($jwt);
        if ($cleaned === '') {
            throw new ConfigurationException('a non-empty JWT is required');
        }
        $this->token = str_starts_with($cleaned, 'Bearer ') ? substr($cleaned, 7) : $cleaned;

        return $this;
    }

    // -- policies -----------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function listPolicies(?string $applicationId = null): array
    {
        $body = $this->call('GET', '/api/v1/policies', [
            'application_id' => $this->appId($applicationId),
        ]);

        return $this->records($body, 'policies');
    }

    /** @return array<string, mixed> */
    public function getPolicy(string $policyId): array
    {
        return $this->call('GET', '/api/v1/policies/' . rawurlencode($policyId));
    }

    public function enablePolicy(string $policyId): void
    {
        $this->call('PATCH', '/api/v1/policies/' . rawurlencode($policyId) . '/enable');
    }

    public function disablePolicy(string $policyId): void
    {
        $this->call('PATCH', '/api/v1/policies/' . rawurlencode($policyId) . '/disable');
    }

    /** Puts a policy into shadow mode: it evaluates and logs but does not enforce. */
    public function enableShadowMode(string $policyId): void
    {
        $this->call(
            'PATCH',
            '/api/v1/policies/' . rawurlencode($policyId) . '/pass-through/enable'
        );
    }

    /** Promotes a policy out of shadow mode so its action is enforced. */
    public function disableShadowMode(string $policyId): void
    {
        $this->call(
            'PATCH',
            '/api/v1/policies/' . rawurlencode($policyId) . '/pass-through/disable'
        );
    }

    /**
     * Reports which policies are live, shadowed or disabled. Run it at boot and log the
     * result rather than assuming the control plane matches your code.
     *
     * @return array{total: int, live: list<string>, shadow: list<string>, disabled: list<string>}
     */
    public function auditPolicies(?string $applicationId = null): array
    {
        $policies = $this->listPolicies($applicationId);

        $live = [];
        $shadow = [];
        $disabled = [];

        foreach ($policies as $policy) {
            $name = is_string($policy['name'] ?? null) ? $policy['name'] : ($policy['id'] ?? '');
            if (($policy['enabled'] ?? false) !== true) {
                $disabled[] = $name;
            } elseif (($policy['pass_through'] ?? false) === true) {
                $shadow[] = $name;
            } else {
                $live[] = $name;
            }
        }

        return [
            'total' => count($policies),
            'live' => $live,
            'shadow' => $shadow,
            'disabled' => $disabled,
        ];
    }

    // -- lists --------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function listLists(?string $applicationId = null): array
    {
        $body = $this->call('GET', '/api/v1/lists', [
            'application_id' => $this->appId($applicationId),
        ]);

        return $this->records($body, 'lists');
    }

    /** @return list<array<string, mixed>> */
    public function listEntries(string $listId, int $limit = 100, int $offset = 0): array
    {
        $body = $this->call('GET', '/api/v1/lists/' . rawurlencode($listId) . '/entries', [
            'limit' => (string) ($limit <= 0 ? 100 : $limit),
            'offset' => (string) max(0, $offset),
        ]);

        return $this->records($body, 'entries');
    }

    /**
     * Adds one value — a device id, IP, email domain, BIN — to a list.
     *
     * @return array<string, mixed>
     */
    public function addListEntry(
        string $listId,
        string $value,
        ?string $comment = null,
        ?DateTimeInterface $expiresAt = null,
    ): array {
        if (trim($value) === '') {
            throw new ValidationException('value is required');
        }

        $body = ['value' => $value];
        if ($comment !== null && $comment !== '') {
            $body['comment'] = $comment;
        }
        if ($expiresAt !== null) {
            $body['expires_at'] = Serializer::isoTime($expiresAt);
        }

        return $this->call(
            'POST',
            '/api/v1/lists/' . rawurlencode($listId) . '/entries',
            body: $body
        );
    }

    /**
     * Bulk add. The API accepts at most 1000 entries per call.
     *
     * @param list<array{value: string, comment?: string, expires_at?: DateTimeInterface}> $entries
     * @return array<string, mixed>
     */
    public function addListEntries(string $listId, array $entries): array
    {
        if ($entries === []) {
            throw new ValidationException('at least one entry is required');
        }
        if (count($entries) > 1000) {
            throw new ValidationException(sprintf(
                'the API accepts at most 1000 entries per call, got %d',
                count($entries)
            ));
        }

        $prepared = [];
        foreach ($entries as $entry) {
            $item = ['value' => $entry['value']];
            if (isset($entry['comment']) && $entry['comment'] !== '') {
                $item['comment'] = $entry['comment'];
            }
            if (isset($entry['expires_at'])) {
                $item['expires_at'] = Serializer::isoTime($entry['expires_at']);
            }
            $prepared[] = $item;
        }

        return $this->call(
            'POST',
            '/api/v1/lists/' . rawurlencode($listId) . '/entries/bulk',
            body: ['entries' => $prepared]
        );
    }

    public function archiveListEntry(string $listId, string $entryId): void
    {
        $this->call(
            'PATCH',
            '/api/v1/lists/' . rawurlencode($listId) . '/entries/'
                . rawurlencode($entryId) . '/archive'
        );
    }

    public function deleteListEntry(string $listId, string $entryId): void
    {
        $this->call(
            'DELETE',
            '/api/v1/lists/' . rawurlencode($listId) . '/entries/' . rawurlencode($entryId)
        );
    }

    // -- internals ----------------------------------------------------------

    private function appId(?string $override): ?string
    {
        return ($override !== null && $override !== '') ? $override : $this->config->applicationId;
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    private function records(array $body, string $key): array
    {
        $raw = $body[$key] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, 'is_array'));
    }

    /**
     * @param array<string, string|null> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function call(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
    ): array {
        if ($this->token === null) {
            throw new ConfigurationException(
                'management calls need a portal JWT: $client->management->withToken($jwt). '
                . 'The private API key does not authorise the policy and list endpoints.'
            );
        }

        $outcome = $this->transport->send(
            $method,
            $path,
            query: $query,
            body: $body,
            headers: ['Authorization' => 'Bearer ' . $this->token],
            omitApiKey: true,
        );

        if ($outcome->transportError !== null) {
            throw new ApiException($outcome->transportError, $outcome->statusCode, $outcome->body);
        }
        if ($outcome->statusCode >= 400) {
            $detail = 'no detail';
            if (is_array($outcome->body)) {
                foreach (['error', 'message'] as $field) {
                    if (isset($outcome->body[$field]) && is_string($outcome->body[$field])) {
                        $detail = $outcome->body[$field];
                        break;
                    }
                }
            }

            throw new ApiException(
                sprintf('%s %s failed: HTTP %d — %s', $method, $path, $outcome->statusCode, $detail),
                $outcome->statusCode,
                $outcome->body
            );
        }

        return $outcome->body ?? [];
    }
}
