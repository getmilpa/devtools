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
 * Adds to the source of a plugin what it registers and what it provides: at the `// {coa:*}` anchor when the file has
 * one, and inside `boot()`, `routes()`, `operations()` or `migrations()` when it does not, adding the method if it is
 * missing.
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
     * The plugin as a `RouteProviderInterface` with `$routes`, one entry per line with its comma, in what its `routes()`
     * returns.
     *
     * @throws \RuntimeException when there is no place for them, saying why
     */
    public function routes(string $plugin, string $routes): string
    {
        $provider = $this->surgeon->ensureImplements($plugin, 'Milpa\\Runtime\\Http\\RouteProviderInterface');

        return $this->listed($provider, Markers::ROUTES, 'routes', '\\Milpa\\Http\\Routing\\Route', $routes);
    }

    /**
     * The plugin as a `CommandProvider` with `$entry`, one operation with its comma, in what its `operations()` returns.
     *
     * @throws \RuntimeException when there is no place for it, saying why
     */
    public function operations(string $plugin, string $entry): string
    {
        $provider = $this->surgeon->ensureImplements($plugin, 'Milpa\\Command\\CommandProvider');

        return $this->listed($provider, Markers::OPERATIONS, 'operations', '\\Milpa\\Command\\Operation', $entry);
    }

    /**
     * The plugin as a `MigrationProviderInterface` with `$entry`, one migration with its comma, in what its
     * `migrations()` returns.
     *
     * @throws \RuntimeException when there is no place for it, saying why
     */
    public function migrations(string $plugin, string $entry): string
    {
        $provider = $this->surgeon->ensureImplements($plugin, 'Milpa\\Sql\\MigrationProviderInterface');

        return $this->listed($provider, Markers::MIGRATIONS, 'migrations', '\\Milpa\\Sql\\MigrationInterface', $entry);
    }

    /** The plugin with `$entries` in the list `$method` returns, and with the method when it has none. */
    private function listed(string $plugin, string $marker, string $method, string $type, string $entries): string
    {
        return match (true) {
            $this->markers->hasMarker($plugin, $marker) => $this->markers->insertBefore($plugin, $marker, $entries),
            $this->surgeon->hasMethod($plugin, $method) => $this->surgeon->insertIntoReturnArray($plugin, $method, $entries),
            default => $this->surgeon->appendMethod($plugin, $this->surgeon->wrapMethod(
                "/** @return list<{$type}> */\npublic function {$method}(): array",
                "return [\n" . preg_replace('/^(?=.)/m', '    ', $entries) . "\n    // {{$marker}}\n];",
            )),
        };
    }
}
