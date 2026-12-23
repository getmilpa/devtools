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

namespace Milpa\DevTools\Operations;

/**
 * What the booted house serves, asked of the house itself (greenhouse decisions/0567 §3, slice BV-2).
 *
 * `make` scaffolds a route; whether something already answers there is a fact of the running house — its
 * router — not of any file this package could read. A declared screen in particular is mounted by the app
 * runtime from its own store, which this package does not know. So this asks the way the construction judge
 * asks ({@see ConstructionProbe}): the same child process boots the house at its root and prints its route
 * table and offered operations. A house that does not boot, or is not a `milpa/runtime` house, answers nothing
 * — never a guess.
 */
final class ServedRoutes
{
    /** The prefix the app runtime gives the route of a mounted screen: `live.screen.<screen>`. */
    private const SCREEN = 'live.screen.';

    public function __construct(private readonly ?string $php = null)
    {
    }

    /**
     * Inspect the booted house's served route table, offered operation names, and LivePlugin availability.
     *
     * @return array{booted: bool, reason: ?string, served: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool}
     */
    public function houseSurface(string $root): array
    {
        if (!is_file($root . '/vendor/autoload.php')) {
            return self::unbooted('this app has no vendor/autoload.php');
        }
        exec('timeout 60 ' . escapeshellarg($this->php ?? \PHP_BINARY) . ' ' . escapeshellarg(ConstructionProbe::SCRIPT) . ' '
            . escapeshellarg($root) . " '' 2>/dev/null", $lines, $exit);
        $answer = json_decode(implode("\n", $lines), true);
        if (!\is_array($answer)) {
            return self::unbooted('the house gave no answer when booted (exit ' . $exit . ')');
        }
        if (($answer['booted'] ?? false) !== true) {
            return self::unbooted(self::reason($answer['reason'] ?? null));
        }
        if ($exit !== 0) {
            return self::unbooted('the house probe exited non-zero (exit ' . $exit . ')');
        }

        return self::booted($answer);
    }

    /** Keep diagnostics bounded even if the child returned a different protocol. */
    private static function reason(mixed $reason): string
    {
        return match ($reason) {
            'route and command inspection failed', 'this app is not a milpa/runtime house (no Kernel or no config/boot.php)' => $reason,
            default => 'house boot failed',
        };
    }

    /**
     * @param array<mixed> $answer
     *
     * @return array{booted: bool, reason: ?string, served: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool}
     */
    private static function booted(array $answer): array
    {
        $commands = $answer['commands'] ?? null;
        $served = $answer['served'] ?? null;
        if (!\is_array($served) || !\is_array($commands)) {
            return self::unbooted('route and command inspection failed');
        }

        $routes = self::parseRoutes($served);
        $names = array_values(array_filter($commands, static fn ($name): bool => \is_string($name) && $name !== ''));
        if (\count($routes) !== \count($served) || \count($names) !== \count($commands)) {
            return self::unbooted('route and command inspection failed');
        }

        return [
            'booted' => true,
            'reason' => null,
            'served' => $routes,
            'commands' => $names,
            'livePluginAvailable' => ($answer['live_plugin_available'] ?? false) === true,
        ];
    }

    /**
     * The house's route table, or `[]` when it cannot be asked.
     *
     * @return list<array{method: string, path: string, name: string}>
     */
    public function table(string $root): array
    {
        return $this->houseSurface($root)['served'];
    }

    /**
     * The routes declared screens are mounted at, each with its screen.
     *
     * @return array<string, string> route → screen name
     */
    public function mountedScreens(string $root): array
    {
        return self::mountedScreensFrom($this->table($root));
    }

    /**
     * Extract mounted screen paths from an already-read route table.
     *
     * @param list<array{method: string, path: string, name: string}> $rows
     *
     * @return array<string, string> route → screen name
     */
    public static function mountedScreensFrom(array $rows): array
    {
        $mounted = [];
        foreach ($rows as $row) {
            if (str_starts_with($row['name'], self::SCREEN) && \in_array('GET', explode('|', $row['method']), true)) {
                $mounted[$row['path']] = substr($row['name'], \strlen(self::SCREEN));
            }
        }

        return $mounted;
    }

    /**
     * @return array{booted: bool, reason: string, served: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool}
     */
    private static function unbooted(string $reason): array
    {
        return ['booted' => false, 'reason' => $reason, 'served' => [], 'commands' => [], 'livePluginAvailable' => false];
    }

    /**
     * @param array<mixed> $raw
     *
     * @return list<array{method: string, path: string, name: string}>
     */
    private static function parseRoutes(array $raw): array
    {
        $rows = [];
        foreach ($raw as $row) {
            if (\is_array($row) && \is_string($row['method'] ?? null) && \is_string($row['path'] ?? null)) {
                $rows[] = ['method' => $row['method'], 'path' => $row['path'], 'name' => \is_string($row['name'] ?? null) ? $row['name'] : ''];
            }
        }

        return $rows;
    }
}
