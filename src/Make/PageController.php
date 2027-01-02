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
 * A page served by a controller, for a house that booted and offers no `screen:declare` (getmilpa/framework#275).
 *
 * A page is a screen wherever a screen can be declared (greenhouse decisions/0567), and {@see Surface} answers with that
 * call. Where it cannot, the author still has a page to serve, so `make` writes the controller: composed with
 * `milpa/live-web` when the house has it, and a plain document when it does not.
 *
 * @internal
 */
final class PageController
{
    /** The class a composed page is made of, asked by its file: an older release of the package does not have it, and one PHP cannot read is no use to a page. */
    private const string PUBLIC_PAGE = '/vendor/milpa/live-web/src/Http/PublicPage.php';

    /** What describes a screen over an entity, and says nothing to a controller. */
    private const array OF_A_SCREEN = ['fields', 'public_when', 'entity', 'columns'];

    /** The stub this house can run. */
    public static function stub(string $root): string
    {
        return self::composes($root) ? 'page-controller.runtime.php.stub' : 'page-controller-plain.runtime.php.stub';
    }

    /** The title of the page, read from the name of its class: `PriceListController` is «Price List». */
    public static function title(string $class): string
    {
        $words = preg_replace(['/Controller$/', '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])|_+/'], ['', ' '], $class);

        return trim((string) $words) ?: $class;
    }

    /**
     * Why the page is a controller, what to write in it, and what this call was given that it does not use.
     *
     * @param array{missing_operation: string, reason: string, plugin: string, config_file: string, action: string} $prerequisite
     * @param array<string, mixed>                                                                                  $input
     */
    public static function guidance(string $root, string $class, string $route, array $prerequisite, array $input): string
    {
        $unused = array_filter(self::OF_A_SCREEN, static fn (string $key): bool => !\in_array($input[$key] ?? '', ['', null], true));

        return "`{$prerequisite['missing_operation']}` is NOT currently offered by this house ({$prerequisite['reason']}), "
            . "so the page is a controller instead of a screen: a declarative page controller for GET {$route}, "
            . (self::composes($root)
                ? "composed with milpa/live-web and with no raw HTML to write. Say what the page says in {$class}::entries()."
                : 'plain because this house has no PublicPage of milpa/live-web. Escape every value it prints.')
            . ($unused === [] ? '' : ' Not used, because it is for a screen only: ' . implode(', ', $unused) . '. This controller reads no entity until you write that.')
            . " To declare it as a screen instead: {$prerequisite['action']}";
    }

    /**
     * Actionable fallback appended to `make what=page` refusals when no boolean `PUBLIC_WHEN` predicate applies.
     */
    public static function withoutPublicWhenGuidance(string $plugin, string $screen, string $route): string
    {
        $controller = ucfirst($screen) . 'Controller';

        return 'For a multi-entity or non-public-flag page without PUBLIC_WHEN, scaffold a declarative page controller instead: '
            . "make what=controller plugin={$plugin} name={$controller} returns=page route={$route} "
            . '(uses PublicPage + DesignTokens::urls() with zero inline styles).';
    }

    private static function composes(string $root): bool
    {
        $file = rtrim($root, '/') . self::PUBLIC_PAGE;

        return is_file($file) && is_readable($file);
    }
}
