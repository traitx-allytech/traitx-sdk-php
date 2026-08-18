<?php

declare(strict_types=1);

namespace TraitX;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Event to wire payload. See SPEC.md §3.
 *
 * The Risk API is snake_case, expects `context.headers` as a list of `[name, value]`
 * pairs, and takes custom attributes at the event root.
 */
final class Serializer
{
    private const CHAIN_HOOKS = ['$before_all', '$after_all'];

    /** Fields the SDK owns; a custom attribute may not shadow them. */
    private const RESERVED_ROOT_KEYS = [
        'request_id', 'type', 'status', 'created_at', 'session', 'context', 'user',
    ];

    /** RFC 3339 with milliseconds in UTC — what the Risk API expects. */
    public static function isoTime(DateTimeInterface $value): string
    {
        return (new DateTimeImmutable('@' . $value->format('U.u')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Rejects events the SDK will not send. */
    public static function validate(RiskEvent $event): void
    {
        $type = trim($event->typeValue());

        if ($type === '') {
            throw new ValidationException('event type is required, e.g. EventType::Login');
        }
        if (in_array($type, self::CHAIN_HOOKS, true)) {
            throw new ValidationException(sprintf(
                '"%s" is a policy chain hook, not an event type — it runs automatically on '
                . 'every event. Send the concrete group instead (EventType::Login, '
                . 'EventType::Transaction, ...).',
                $type
            ));
        }
        if (!str_starts_with($type, '$')) {
            $known = array_map(
                static fn (EventType $case): string => $case->value,
                EventType::cases()
            );
            throw new ValidationException(sprintf(
                'event type must be a policy event group starting with "$", got "%s". '
                . 'Known groups: %s.',
                $type,
                implode(', ', $known)
            ));
        }

        if (trim($event->requestId) === '') {
            throw new ValidationException(
                'requestId is required — it is the requestId returned by the browser '
                . "collector's get(). Without it the event carries no device context and "
                . 'device/IP policies cannot match.'
            );
        }

        foreach (array_keys($event->attributes) as $key) {
            if (in_array($key, self::RESERVED_ROOT_KEYS, true)) {
                throw new ValidationException(sprintf(
                    'attribute "%s" collides with a reserved root field; use a different name',
                    $key
                ));
            }
        }
    }

    /**
     * Builds the JSON body for POST /api/v1/risk.
     *
     * @return array<string, mixed>
     */
    public static function serialize(RiskEvent $event, DateTimeInterface $now): array
    {
        self::validate($event);

        $payload = [
            'request_id' => trim($event->requestId),
            'type' => $event->typeValue(),
            'status' => $event->status->value,
            'created_at' => self::isoTime($event->createdAt ?? $now),
        ];

        if ($event->session !== null) {
            $session = [];
            self::put($session, 'id', $event->session->id);
            self::putTime($session, 'created_at', $event->session->createdAt);
            if ($session !== []) {
                $payload['session'] = $session;
            }
        }

        if ($event->context !== null) {
            $context = [];
            self::put($context, 'ip', $event->context->ip);
            if ($event->context->headers !== []) {
                // Pairs, not an object — see SPEC.md §3.1.
                $context['headers'] = array_map(
                    static fn (array $pair): array => [(string) $pair[0], (string) $pair[1]],
                    $event->context->headers
                );
            }
            if ($context !== []) {
                $payload['context'] = $context;
            }
        }

        if ($event->user !== null) {
            $user = [];
            self::put($user, 'id', $event->user->id);
            self::put($user, 'email', $event->user->email);
            self::put($user, 'name', $event->user->name);
            self::put($user, 'first_name', $event->user->firstName);
            self::put($user, 'last_name', $event->user->lastName);
            self::put($user, 'username', $event->user->username);
            self::put($user, 'phone', $event->user->phone);
            self::put($user, 'national_id', $event->user->nationalId);
            self::putTime($user, 'created_at', $event->user->createdAt);
            self::putTime($user, 'registered_at', $event->user->registeredAt);
            self::putTime($user, 'updated_at', $event->user->updatedAt);

            if ($event->user->address !== null) {
                $address = [];
                self::put($address, 'line1', $event->user->address->line1);
                self::put($address, 'line2', $event->user->address->line2);
                self::put($address, 'city', $event->user->address->city);
                self::put($address, 'region_code', $event->user->address->regionCode);
                self::put($address, 'postal_code', $event->user->address->postalCode);
                self::put($address, 'country_code', $event->user->address->countryCode);
                if ($event->user->address->latitude !== null) {
                    $address['latitude'] = $event->user->address->latitude;
                }
                if ($event->user->address->longitude !== null) {
                    $address['longitude'] = $event->user->address->longitude;
                }
                if ($address !== []) {
                    $user['address'] = $address;
                }
            }

            if ($user !== []) {
                $payload['user'] = $user;
            }
        }

        foreach ($event->attributes as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    /** @param array<string, mixed> $target */
    private static function put(array &$target, string $key, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $target[$key] = $value;
        }
    }

    /** @param array<string, mixed> $target */
    private static function putTime(array &$target, string $key, ?DateTimeInterface $value): void
    {
        if ($value !== null) {
            $target[$key] = self::isoTime($value);
        }
    }
}
