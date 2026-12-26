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

namespace Milpa\DevTools\Make;

/**
 * Adds a registration and its routes to the source of a plugin: at the `// {coa:*}` anchor when the file has one, and
 * inside `boot()` and `routes()` when it does not, adding the method if it is missing.
 *
 * What cannot be edited is refused with the reason, and the source is left for a person.
 */
final class PluginSplice
{
    public function __construct(
        private readonly MarkerInserter $markers = new MarkerInserter(),
        private readonly PluginSurgeon $surgeon = new PluginSurgeon(),
    ) {
    }

    /**
     * The plugin with `$statements` run by its `boot()`.
     *
     * @throws \RuntimeException when there is no place for them, saying why
     */
    public function services(string $plugin, string $statements): string
    {
        return match (true) {
            $this->markers->hasMarker($plugin, Markers::SERVICES) => $this->markers->insertBefore($plugin, Markers::SERVICES, $statements),
            $this->surgeon->hasMethod($plugin, 'boot') => $this->surgeon->insertIntoMethod($plugin, 'boot', $statements),
            default => $this->surgeon->appendMethod($plugin, $this->surgeon->wrapMethod('public function boot(): void', $statements)),
        };
    }

    /**
     * The plugin with `$routes`, one entry per line with its comma, in what its `routes()` returns.
     *
     * @throws \RuntimeException when there is no place for them, saying why
     */
    public function routes(string $plugin, string $routes): string
    {
        return match (true) {
            $this->markers->hasMarker($plugin, Markers::ROUTES) => $this->markers->insertBefore($plugin, Markers::ROUTES, $routes),
            $this->surgeon->hasMethod($plugin, 'routes') => $this->surgeon->insertIntoReturnArray($plugin, 'routes', $routes),
            default => $this->surgeon->appendMethod(
                $this->surgeon->ensureImplements($plugin, 'Milpa\\Runtime\\Http\\RouteProviderInterface'),
                $this->surgeon->wrapMethod(
                    "/** @return list<\\Milpa\\Http\\Routing\\Route> */\npublic function routes(): array",
                    "return [\n" . preg_replace('/^(?=.)/m', '    ', $routes) . "\n    // {" . Markers::ROUTES . "}\n];",
                ),
            ),
        };
    }
}
