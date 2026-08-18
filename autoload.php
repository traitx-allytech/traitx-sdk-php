<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 autoloader for the TraitX\ namespace.
 *
 * Use `composer require allytech/traitx-sdk` in a real application. This file exists so the
 * SDK and its conformance suite can run straight from a checkout with no Composer install,
 * which is also how CI runs them offline.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'TraitX\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
