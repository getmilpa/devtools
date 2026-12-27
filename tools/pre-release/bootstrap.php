<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

// The gate loads itself: it runs from a bare checkout, before anything is installed.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Milpa\\DevTools\\Tools\\PreRelease\\';
    $file = __DIR__ . '/src/' . substr($class, \strlen($prefix)) . '.php';
    if (str_starts_with($class, $prefix) && is_file($file)) {
        require_once $file;
    }
});
