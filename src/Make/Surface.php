<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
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
 * What a route serves, said in fields instead of prose (greenhouse decisions/0567 §2, slice BV-2).
 *
 * Measured (greenhouse evidence/1101): a resident read the contract of `make`, found no word for a page, and
 * chose «a controller that concatenates HTML» — the cheap path never asked what the route returns. `make` now
 * asks, and answers with this block: `kind` is `visual` (a page a visitor reads), `data` (an API) or
 * `undeclared` (the author has not said, and nothing is scaffolded until they do).
 *
 * A VISUAL SURFACE IS A SCREEN, AND `make` CANNOT DECLARE ONE. The screen store lives in the app runtime, which
 * this package does not know and must not write around (a second writer of `config/screens.json` would be a
 * second authority over what a declaration is). So a page is answered with {@see next()}: the exact
 * `screen:declare` call to run, the way a trial answers with `to_apply`.
 */
final class Surface
{
    /** What `returns` may say of a controller's GET route. */
    public const RETURNS = ['page', 'data'];

    /** The verbs a controller's route may answer; the first is the one it answers when nobody says. */
    private const VERBS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * The verb a controller's route answers, from what a caller typed in `method` — `GET` when nothing was.
     *
     * It is written into the plugin as code, so nothing but one of the five ever comes back.
     *
     * @throws \InvalidArgumentException when it is no verb of these, or not the one a page is read with
     */
    public static function method(mixed $typed, mixed $returns = null): string
    {
        $verb = \is_string($typed) ? strtoupper(trim($typed)) : ($typed === null ? '' : null);
        if ($verb === '') {
            return self::VERBS[0];
        }
        if (!\in_array($verb, self::VERBS, true)) {
            throw new \InvalidArgumentException('«method» is GET, POST, PUT, PATCH or DELETE: the one verb the route of a controller answers');
        }
        if ($returns === 'page' && $verb !== 'GET') {
            throw new \InvalidArgumentException("a page is read with GET: method={$verb} is for returns=data");
        }

        return $verb;
    }

    /**
     * A literal route as HTTP writes it — `/blog` — from what a caller typed (`blog`, `/blog/`).
     *
     * @throws \InvalidArgumentException naming what is wrong with it
     */
    public static function route(string $typed): string
    {
        $route = trim($typed);
        if (str_contains($route, ':')) {
            throw new \InvalidArgumentException("«{$typed}» is not a route: a route is a path that starts with /, not a URL");
        }
        if (str_contains($route, '{') || str_contains($route, '}')) {
            throw new \InvalidArgumentException("«{$typed}» is not a base route: it takes no parameters — the generator adds /{id} where one belongs");
        }
        $route = '/' . trim($route, '/');
        if (preg_match('~^/[A-Za-z0-9._\~/-]*$~D', $route) !== 1 || str_contains($route, '//')) {
            throw new \InvalidArgumentException("«{$typed}» is not a route: write it with letters, digits, and . _ ~ - between its slashes");
        }

        return $route;
    }

    /** What two spellings of one route share: no slash at either end, no case. */
    public static function key(string $route): string
    {
        return strtolower(trim($route, '/'));
    }

    /**
     * The block for a page: a visual surface whose governed authoring is a screen.
     *
     * @return array{kind: string, route: string, preferred_authoring: string, screen: string, declared: bool}
     */
    public static function visual(string $route, string $screen, bool $declared): array
    {
        return ['kind' => 'visual', 'route' => 'GET ' . $route, 'preferred_authoring' => 'screen', 'screen' => $screen, 'declared' => $declared];
    }

    /**
     * The block for a controller whose author has not said what its route returns. Only a GET can be a page.
     *
     * @return array{kind: string, route: string, ask: string, options: list<string>}
     */
    public static function undeclared(string $route, string $method = 'GET'): array
    {
        return ['kind' => 'undeclared', 'route' => "{$method} {$route}", 'ask' => 'returns', 'options' => $method === 'GET' ? self::RETURNS : ['data']];
    }

    /**
     * The block for a controller that answers data.
     *
     * @return array{kind: string, route: string}
     */
    public static function data(string $route, string $method = 'GET'): array
    {
        return ['kind' => 'data', 'route' => "{$method} {$route}"];
    }

    /**
     * The call that declares the page: `screen:declare`, with every argument filled.
     *
     * Two columns or more read as entries — the first is the title, the second the body, the rest are named
     * beside them (`content`). One column is a list (`data-table`): a readable entry needs a title AND a body.
     *
     * @param list<string> $columns the entity fields the page shows, in order
     *
     * @return array{operation: string, arguments: array<string, mixed>}
     */
    public static function next(string $screen, string $route, string $plugin, string $entity, array $columns): array
    {
        $arguments = ['name' => $screen, 'route' => $route, 'source' => ['entity' => $plugin . '/' . $entity, 'columns' => $columns]];
        if (\count($columns) < 2) {
            return ['operation' => 'screen:declare', 'arguments' => ['name' => $screen, 'type' => 'data-table'] + $arguments];
        }
        $roles = ['title' => $columns[0], 'body' => $columns[1]] + (\count($columns) > 2 ? ['meta' => \array_slice($columns, 2)] : []);

        return ['operation' => 'screen:declare', 'arguments' => [
            'name' => $screen,
            'type' => 'content',
            'route' => $route,
            'props' => ['heading' => ucfirst($screen), 'roles' => $roles],
            'source' => $arguments['source'],
        ]];
    }

    /**
     * Structured activation prerequisite when a booted house does not currently offer `screen:declare`.
     *
     * @return array{missing_operation: string, reason: string, plugin: string, config_file: string, action: string}
     */
    public static function screenPrerequisite(bool $livePluginAvailable): array
    {
        $plugin = 'Milpa\\AppRuntime\\Web\\LivePlugin';
        if ($livePluginAvailable) {
            return [
                'missing_operation' => 'screen:declare',
                'reason' => 'live_plugin_not_enabled',
                'plugin' => $plugin,
                'config_file' => 'config/plugins.php',
                'action' => "Add {$plugin}::class to config/plugins.php (and configure live.secret for live HTTP routes) so this house offers screen:declare.",
            ];
        }

        return [
            'missing_operation' => 'screen:declare',
            'reason' => 'live_plugin_not_installed',
            'plugin' => $plugin,
            'config_file' => 'config/plugins.php',
            'action' => "Install milpa/app-runtime and milpa/live-web, then add {$plugin}::class to config/plugins.php so this house offers screen:declare.",
        ];
    }

    /**
     * Human- and agent-readable next-step guidance for `make what=page`, naming the LivePlugin prerequisite first
     * whenever the booted house proves `screen:declare` is absent from its command catalogue — and then the call
     * that still gives the author a page when that prerequisite is out of reach ({@see PageController}).
     *
     * @param array{missing_operation: string, reason: string, plugin: string, config_file: string, action: string}|null $prerequisite
     */
    public static function pageGuidance(string $screen, string $route, string $operation, ?array $prerequisite = null, ?string $plugin = null): string
    {
        if ($prerequisite === null) {
            return "The page is NOT served yet: `make` scaffolds, and a screen is declared by the house. Once what this call scaffolded has landed in the house, run `next` exactly as given — "
                . "{$operation} declares the screen «{$screen}» and mounts it at GET {$route}, with the house's look and no HTML of yours.";
        }

        return "The page is NOT served yet, and `{$prerequisite['missing_operation']}` is NOT currently offered by this house ({$prerequisite['reason']}). "
            . "First: {$prerequisite['action']} Once that and what this call scaffolded have landed in the house, run `next` exactly as given — "
            . "{$operation} declares the screen «{$screen}» and mounts it at GET {$route}, with the house's look and no HTML of yours. "
            . "If {$prerequisite['config_file']} cannot be edited here, call make(what=controller, " . ($plugin === null ? '' : "plugin={$plugin}, ")
            . 'name=' . ucfirst($screen) . "Controller, route={$route}, returns=page) instead: it scaffolds a declarative page controller at GET {$route}, "
            . 'composed with milpa/live-web where the house has it (no raw HTML).';
    }
}
