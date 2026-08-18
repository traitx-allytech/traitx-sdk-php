<?php

declare(strict_types=1);

namespace TraitX;

/**
 * A policy event group, mirroring PolicyEventGroup in models/policy.go.
 *
 * `$before_all` and `$after_all` are intentionally absent: they are chain hooks that run
 * on every event, not event types you can send. See SPEC.md §4.
 */
enum EventType: string
{
    case Login = '$login';
    case Registration = '$registration';
    case Logout = '$logout';
    case Transaction = '$transaction';
    case Challenge = '$challenge';
    case Profile = '$profile';
    case ProfileUpdate = '$profile_update';
    case ProfileReset = '$profile_reset';
    case PasswordResetRequest = '$password_reset_request';
    case Custom = '$custom';
    case Generic = '$generic';
}
