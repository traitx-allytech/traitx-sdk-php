<?php

declare(strict_types=1);

namespace TraitX;

/**
 * Request context describing the **end user**, not your server.
 *
 * `$headers` is a list of `[name, value]` pairs because headers can repeat and the policy
 * engine matches on ordered pairs. See SPEC.md §3.1.
 */
final class RequestContext
{
    /** @param list<array{0: string, 1: string}> $headers */
    public function __construct(
        public readonly ?string $ip = null,
        public readonly array $headers = [],
    ) {
    }

    /** Headers worth forwarding from an inbound request. */
    private const INTERESTING = [
        'HTTP_USER_AGENT' => 'User-Agent',
        'HTTP_ACCEPT_LANGUAGE' => 'Accept-Language',
        'HTTP_ACCEPT' => 'Accept',
        'HTTP_REFERER' => 'Referer',
        'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For',
    ];

    /**
     * Builds a context from a PHP server array, honouring `X-Forwarded-For` so you send
     * the client IP rather than your proxy's.
     *
     * Only trust `X-Forwarded-For` when your edge sets it. If clients can reach your
     * service directly they can forge it, so strip or overwrite the header at the proxy.
     *
     * @param array<string, mixed> $server usually $_SERVER
     */
    public static function fromServer(array $server): self
    {
        $headers = [];
        foreach (self::INTERESTING as $key => $name) {
            $value = $server[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $headers[] = [$name, $value];
            }
        }

        $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? null;
        $ip = null;
        if (is_string($forwarded) && $forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);
            if ($first !== '') {
                $ip = $first;
            }
        }
        if ($ip === null) {
            $remote = $server['REMOTE_ADDR'] ?? null;
            $ip = is_string($remote) && $remote !== '' ? $remote : null;
        }

        return new self($ip, $headers);
    }

    /**
     * Builds a context from an already-normalised header map, for frameworks that expose
     * one (Laravel, Symfony).
     *
     * @param array<string, string> $headers
     */
    public static function fromHeaders(array $headers, ?string $remoteAddress = null): self
    {
        $lowered = [];
        foreach ($headers as $name => $value) {
            $lowered[strtolower((string) $name)] = (string) $value;
        }

        $collected = [];
        foreach (['user-agent', 'accept-language', 'accept', 'referer', 'x-forwarded-for'] as $name) {
            if (isset($lowered[$name]) && $lowered[$name] !== '') {
                $collected[] = [self::canonical($name), $lowered[$name]];
            }
        }

        $ip = null;
        if (isset($lowered['x-forwarded-for']) && $lowered['x-forwarded-for'] !== '') {
            $first = trim(explode(',', $lowered['x-forwarded-for'])[0]);
            if ($first !== '') {
                $ip = $first;
            }
        }
        $ip ??= ($remoteAddress !== null && $remoteAddress !== '' ? $remoteAddress : null);

        return new self($ip, $collected);
    }

    private static function canonical(string $lower): string
    {
        return implode('-', array_map(static fn (string $part): string => ucfirst($part),
            explode('-', $lower)));
    }
}
