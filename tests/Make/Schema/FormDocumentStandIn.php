<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */
declare(strict_types=1);

namespace Milpa\Forms;

/** Stands in for the class milpa/forms ships, which this package does not install: the same name and signature. */
final class FormDocument
{
    public static function wrap(string $title, string $bodyHtml, string $lang = 'en', ?string $notice = null): string
    {
        return '<!doctype html><html lang="' . $lang . '"><title>milpa/forms</title><body><main><h1>' . htmlspecialchars($title) . '</h1>' . $bodyHtml . $notice . '</main></body></html>';
    }
}
