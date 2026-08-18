<?php

declare(strict_types=1);

/**
 * Runs sdk/conformance/vectors.json against the PHP decision engine, plus serialisation,
 * validation, breaker and redaction checks.
 *
 *   cd sdk/php && php tests/conformance.php
 *
 * Deliberately dependency-free (no PHPUnit) so it runs offline from a bare checkout. Every
 * language SDK ships the equivalent of this file. If a vector fails here but passes
 * elsewhere, the bindings have drifted.
 */

require __DIR__ . '/../autoload.php';

use TraitX\Action;
use TraitX\CircuitBreaker;
use TraitX\Config;
use TraitX\ConfigurationException;
use TraitX\DecisionEngine;
use TraitX\EventAddress;
use TraitX\EventType;
use TraitX\EventUser;
use TraitX\HttpOutcome;
use TraitX\Reason;
use TraitX\RequestContext;
use TraitX\RiskEvent;
use TraitX\Serializer;
use TraitX\TraitXClient;
use TraitX\ValidationException;

$passed = 0;
/** @var list<string> $failures */
$failures = [];

$expectEqual = static function (
    string $scope,
    string $what,
    mixed $got,
    mixed $want,
) use (&$passed, &$failures): void {
    $normalise = static function (mixed $value): mixed {
        if (is_int($value)) {
            return (float) $value;
        }
        if ($value instanceof Action || $value instanceof Reason) {
            return $value->value;
        }
        if (is_object($value) && property_exists($value, 'value')) {
            return $value->value;
        }

        return $value;
    };

    if ($normalise($got) === $normalise($want)) {
        $passed++;

        return;
    }

    $failures[] = sprintf(
        '%s / %s: got %s, want %s',
        $scope,
        $what,
        var_export($got, true),
        var_export($want, true)
    );
};

$expectThrows = static function (
    string $scope,
    string $what,
    string $expectedClass,
    callable $action,
) use (&$passed, &$failures): void {
    try {
        $action();
        $failures[] = sprintf('%s / %s: expected %s, nothing thrown', $scope, $what, $expectedClass);
    } catch (Throwable $error) {
        if ($error instanceof $expectedClass) {
            $passed++;

            return;
        }
        $failures[] = sprintf(
            '%s / %s: expected %s, got %s (%s)',
            $scope,
            $what,
            $expectedClass,
            $error::class,
            $error->getMessage()
        );
    }
};

// -- locate and load the shared fixture --------------------------------------

// Walk up looking for the shared fixture, so this runs whether the SDK sits in the
// monorepo or at the root of its own repository.
$vectorsPath = null;
$dir = __DIR__;
for ($i = 0; $i < 6; $i++) {
    $candidate = $dir . '/conformance/vectors.json';
    if (is_file($candidate)) {
        $vectorsPath = realpath($candidate);
        break;
    }
    $parent = dirname($dir);
    if ($parent === $dir) {
        break;
    }
    $dir = $parent;
}

if ($vectorsPath === null) {
    fwrite(STDERR, "could not find conformance/vectors.json\n");
    exit(2);
}

$suite = json_decode((string) file_get_contents($vectorsPath), true, flags: JSON_THROW_ON_ERROR);
$defaults = $suite['defaults']['config'] ?? [];
$vectors = $suite['vectors'] ?? [];

printf("running %d conformance vectors from %s\n", count($vectors), $vectorsPath);

/** @param array<string, mixed> $overrides */
$configFor = static function (array $defaults, array $overrides): Config {
    $merged = array_merge($defaults, $overrides);
    $thresholds = array_merge(
        $defaults['thresholds'] ?? [],
        $overrides['thresholds'] ?? []
    );

    return new Config(
        baseUrl: 'https://example.test',
        apiKey: 'trx_pvk_conformance_key_0000',
        failureMode: DecisionEngine::parseAction($merged['failureMode'] ?? 'allow') ?? Action::Allow,
        clientErrorMode: DecisionEngine::parseAction($merged['clientErrorMode'] ?? 'allow')
            ?? Action::Allow,
        challengeThreshold: (float) ($thresholds['challenge'] ?? 40),
        denyThreshold: (float) ($thresholds['deny'] ?? 70),
        denyOnSignals: $merged['denyOnSignals'] ?? [],
        challengeOnSignals: $merged['challengeOnSignals'] ?? [],
        enforceShadowDecisions: (bool) ($merged['enforceShadowDecisions'] ?? false),
    );
};

/** @param array<string, mixed> $http */
$outcomeFor = static function (array $http): HttpOutcome {
    if (isset($http['transportError'])) {
        return HttpOutcome::failure((string) $http['transportError'], 0, 3);
    }

    $status = (int) $http['status'];

    if (array_key_exists('rawBody', $http)) {
        // A body that is not decodable JSON reaches the engine undecoded.
        return HttpOutcome::undecodable($status, 3);
    }

    $body = $http['body'] ?? [];

    if ($status >= 500 || $status === 429 || $status === 408) {
        return HttpOutcome::failure(
            sprintf('risk api returned HTTP %d', $status),
            $status,
            3,
            $body
        );
    }

    return HttpOutcome::ok($status, $body, 3);
};

// -- vectors -----------------------------------------------------------------

foreach ($vectors as $vector) {
    $name = (string) $vector['name'];

    try {
        $config = $configFor($defaults, $vector['config'] ?? []);
        $decision = DecisionEngine::resolve(
            $outcomeFor($vector['http']),
            $config,
            'req_conformance'
        );
        $expect = $vector['expect'];

        $expectEqual($name, 'action', $decision->action->value, $expect['action']);

        if (array_key_exists('observedAction', $expect)) {
            $expectEqual(
                $name,
                'observedAction',
                $decision->observedAction?->value,
                $expect['observedAction']
            );
        }
        if (array_key_exists('enforced', $expect)) {
            $expectEqual($name, 'enforced', $decision->enforced, $expect['enforced']);
        }
        if (array_key_exists('reason', $expect)) {
            $expectEqual($name, 'reason', $decision->reason->value, $expect['reason']);
        }
        if (array_key_exists('score', $expect)) {
            $expectEqual($name, 'score', $decision->score, (float) $expect['score']);
        }
        if (array_key_exists('riskLevel', $expect)) {
            $expectEqual($name, 'riskLevel', $decision->riskLevel->value, $expect['riskLevel']);
        }
        if (array_key_exists('degraded', $expect)) {
            $expectEqual($name, 'degraded', $decision->degraded, $expect['degraded']);
        }
        if (array_key_exists('statusCode', $expect)) {
            $expectEqual($name, 'statusCode', $decision->statusCode, $expect['statusCode']);
        }
        if (array_key_exists('matchedCount', $expect)) {
            $expectEqual(
                $name,
                'matchedCount',
                count($decision->matchedPolicies),
                $expect['matchedCount']
            );
        }
        if (array_key_exists('firstMatchedId', $expect)) {
            $expectEqual(
                $name,
                'firstMatchedId',
                $decision->matchedPolicies[0]->id,
                $expect['firstMatchedId']
            );
        }
        if (array_key_exists('firstMatchedName', $expect)) {
            $expectEqual(
                $name,
                'firstMatchedName',
                $decision->matchedPolicies[0]->name,
                $expect['firstMatchedName']
            );
        }
        if (array_key_exists('hasError', $expect)) {
            $expectEqual($name, 'hasError', $decision->error !== null, $expect['hasError']);
        }
        if (array_key_exists('hasDeviceContext', $expect)) {
            $expectEqual(
                $name,
                'hasDeviceContext',
                $decision->hasDeviceContext(),
                $expect['hasDeviceContext']
            );
        }

        // Invariants that hold for every vector.
        $expectEqual(
            $name,
            'isAllowed agrees with action',
            $decision->isAllowed(),
            $decision->action === Action::Allow
        );
        $expectEqual(
            $name,
            'not both allowed and denied',
            $decision->isAllowed() && $decision->isDenied(),
            false
        );
    } catch (Throwable $error) {
        $failures[] = sprintf('%s: threw %s (%s)', $name, $error::class, $error->getMessage());
    }
}

// Every reason code must be exercised by the shared fixture.
$seenReasons = array_column(array_column($vectors, 'expect'), 'reason');
foreach ([
    'policy_match', 'shadow', 'score_threshold', 'signal_override', 'no_match', 'degraded',
    'client_error',
] as $reason) {
    $expectEqual('reason coverage', $reason, in_array($reason, $seenReasons, true), true);
}

// -- serialisation -----------------------------------------------------------

$payload = Serializer::serialize(
    new RiskEvent(
        requestId: 'req_2',
        type: EventType::Transaction,
        context: new RequestContext(
            ip: '66.118.160.25',
            headers: [['User-Agent', 'curl/8'], ['Accept-Language', 'ar-SA']],
        ),
        user: new EventUser(
            id: 'u1',
            email: 'a@b.c',
            firstName: 'Sara',
            address: EventAddress::ofCountry('SA'),
        ),
        attributes: ['amount' => 5000, 'merchant.mcc' => '5967'],
    ),
    new DateTimeImmutable('@0')
);

$json = json_encode($payload, JSON_UNESCAPED_SLASHES);
$expectEqual(
    'serializer',
    'headers are pairs',
    str_contains((string) $json, '[["User-Agent","curl/8"],["Accept-Language","ar-SA"]]'),
    true
);
$expectEqual('serializer', 'amount at root', $payload['amount'], 5000);
$expectEqual('serializer', 'dotted key stays literal', $payload['merchant.mcc'], '5967');
$expectEqual('serializer', 'status defaults', $payload['status'], '$succeeded');
$expectEqual(
    'serializer',
    'created_at is iso millis',
    $payload['created_at'],
    '1970-01-01T00:00:00.000Z'
);
$expectEqual('serializer', 'first_name snake_case', $payload['user']['first_name'], 'Sara');
$expectEqual('serializer', 'country_code nested', $payload['user']['address']['country_code'], 'SA');

// -- validation --------------------------------------------------------------

$expectThrows('validation', 'missing requestId', ValidationException::class, static function (): void {
    Serializer::serialize(
        new RiskEvent(requestId: '', type: EventType::Login),
        new DateTimeImmutable('@0')
    );
});

$expectThrows('validation', 'chain hook rejected', ValidationException::class, static function (): void {
    Serializer::serialize(
        new RiskEvent(requestId: 'r', type: '$before_all'),
        new DateTimeImmutable('@0')
    );
});

$expectThrows(
    'validation',
    'reserved attribute rejected',
    ValidationException::class,
    static function (): void {
        Serializer::serialize(
            new RiskEvent(requestId: 'r', type: EventType::Login, attributes: ['user' => 'x']),
            new DateTimeImmutable('@0')
        );
    }
);

// -- configuration -----------------------------------------------------------

$expectThrows('config', 'public key rejected', ConfigurationException::class, static function (): void {
    new Config(baseUrl: 'https://x.test', apiKey: 'trx_116d72cb');
});

$expectThrows(
    'config',
    'relative base url rejected',
    ConfigurationException::class,
    static function (): void {
        new Config(baseUrl: 'traitx.example', apiKey: 'trx_pvk_k');
    }
);

$expectThrows(
    'config',
    'inverted thresholds rejected',
    ConfigurationException::class,
    static function (): void {
        new Config(
            baseUrl: 'https://x.test',
            apiKey: 'trx_pvk_k',
            challengeThreshold: 90,
            denyThreshold: 50
        );
    }
);

$trimmed = new Config(baseUrl: 'https://traitx.example///', apiKey: 'trx_pvk_k');
$expectEqual('config', 'trailing slashes trimmed', $trimmed->baseUrl, 'https://traitx.example');

// -- request context ---------------------------------------------------------

$context = RequestContext::fromServer([
    'HTTP_X_FORWARDED_FOR' => '66.118.160.25, 10.0.0.1',
    'HTTP_USER_AGENT' => 'Mozilla/5.0',
    'REMOTE_ADDR' => '10.0.0.1',
]);
$expectEqual('context', 'first forwarded hop wins', $context->ip, '66.118.160.25');
$expectEqual('context', 'user agent forwarded', $context->headers[0], ['User-Agent', 'Mozilla/5.0']);

$fallback = RequestContext::fromServer(['REMOTE_ADDR' => '203.0.113.9']);
$expectEqual('context', 'falls back to remote addr', $fallback->ip, '203.0.113.9');

$fromHeaders = RequestContext::fromHeaders(['X-Forwarded-For' => '1.2.3.4'], '10.0.0.1');
$expectEqual('context', 'fromHeaders honours forwarded', $fromHeaders->ip, '1.2.3.4');

// -- circuit breaker ---------------------------------------------------------

$now = 0.0;
$breaker = new CircuitBreaker(2, 30_000, static function () use (&$now): float {
    return $now;
});
$expectEqual('breaker', 'closed allows', $breaker->allowRequest(), true);
$breaker->recordFailure();
$breaker->recordFailure();
$expectEqual('breaker', 'opens at threshold', $breaker->state()->value, 'open');
$expectEqual('breaker', 'open short-circuits', $breaker->allowRequest(), false);
$now += 31.0;
$expectEqual('breaker', 'half-open after reset', $breaker->state()->value, 'half_open');
$expectEqual('breaker', 'one probe admitted', $breaker->allowRequest(), true);
$expectEqual('breaker', 'second probe rejected', $breaker->allowRequest(), false);
$breaker->recordSuccess();
$expectEqual('breaker', 'closes on success', $breaker->state()->value, 'closed');

// -- action parsing and redaction -------------------------------------------

$expectEqual('parse', 'BLOCK is deny', DecisionEngine::parseAction('BLOCK'), Action::Deny);
$expectEqual(
    'parse',
    '$step_up is challenge',
    DecisionEngine::parseAction('$step_up'),
    Action::Challenge
);
$expectEqual('parse', 'unknown is absent', DecisionEngine::parseAction('quarantine'), null);
$expectEqual('parse', 'non-string is absent', DecisionEngine::parseAction(42), null);

$redacted = Config::redactKey('trx_pvk_abcdefghijklmnop');
$expectEqual('redaction', 'middle removed', str_contains($redacted, 'ghijkl'), false);
$expectEqual('redaction', 'tail kept', str_ends_with($redacted, 'mnop'), true);

// -- management refuses to run unauthenticated -------------------------------

$client = new TraitXClient(new Config(baseUrl: 'https://traitx.example', apiKey: 'trx_pvk_k'));
$expectThrows(
    'management',
    'requires a portal token',
    ConfigurationException::class,
    static fn (): array => $client->management->listPolicies()
);

// -- report ------------------------------------------------------------------

echo "\n";
printf("%d checks passed, %d failed\n", $passed, count($failures));

if ($failures !== []) {
    foreach ($failures as $failure) {
        echo '  FAIL ' . $failure . "\n";
    }
    exit(1);
}

echo "OK\n";
