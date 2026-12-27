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

namespace Milpa\DevTools\Tools\PreRelease;

use Composer\Semver\VersionParser;

/** A deterministic snapshot of the changed packages and any explicitly known prior versions. */
final readonly class TrainInput
{
    /**
     * @param array<string, ?string> $versions
     * @param array<string, string>  $published
     * @param list<TrainLink>        $links
     */
    private function __construct(
        public array $versions,
        public array $published,
        public array $links,
        public bool $productionOnly,
    ) {
    }

    /** Match direct siblings by Composer name, independently of checkout names and argument order. */
    public static function read(Options $options): self
    {
        $changed = self::changed($options->values('changed'));
        $directories = self::locate($options->value('siblings'), $changed);
        $published = self::published($options->values('published'), $changed);
        $production = $options->flag('production-only');
        $kinds = $production ? ['require', 'conflict'] : ['require', 'require-dev', 'conflict'];
        $versions = $links = [];
        foreach ($directories as $name => [$root, $data]) {
            $versions[$name] = is_file("$root/.github/.release-please-manifest.json")
                ? Candidate::versionAt($name, $root)
                : (array_key_exists('version', $data) ? self::version($name, $data['version']) : null);
            foreach ($kinds as $kind) {
                $group = array_key_exists($kind, $data) ? $data[$kind] : [];
                array_push($links, ...self::links($name, $kind, $group, $changed));
            }
        }

        return new self($versions, $published, $links, $production);
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, true>
     */
    private static function changed(array $groups): array
    {
        $names = [];
        foreach ($groups as $group) {
            foreach (explode(',', $group) as $raw) {
                $name = self::name(trim($raw));
                if (isset($names[$name])) {
                    throw new Incomplete("Duplicate changed package $name.");
                }
                $names[$name] = true;
            }
        }

        return $names !== [] ? $names : throw new Incomplete('--changed is required.');
    }

    private static function name(string $raw): string
    {
        $name = str_contains($raw, '/') ? $raw : "milpa/$raw";

        return preg_match('~^[a-z0-9][a-z0-9._-]*/[a-z0-9][a-z0-9._-]*$~D', $name) === 1
            ? $name
            : throw new Incomplete('Expected a Composer package name.');
    }

    /**
     * @param array<string, true> $changed
     *
     * @return array<string, array{string, array<mixed>}>
     */
    private static function locate(string $root, array $changed): array
    {
        $entries = is_dir($root) ? scandir($root) : false;
        if ($entries === false) {
            throw new Incomplete('Cannot read --siblings.');
        }
        $directories = [];
        foreach ($entries as $entry) {
            if ($entry[0] === '.' || !is_file("$root/$entry/composer.json")) {
                continue;
            }
            $data = Files::json("$root/$entry/composer.json");
            $name = $data['name'] ?? null;
            if (!\is_string($name) || !isset($changed[$name])) {
                continue;
            }
            if (isset($directories[$name])) {
                throw new Incomplete("Several siblings declare $name.");
            }
            $directories[$name] = ["$root/$entry", $data];
        }
        self::requireAll(array_keys(array_diff_key($changed, $directories)));
        ksort($directories);

        return $directories;
    }

    /** @param list<string> $missing */
    private static function requireAll(array $missing): void
    {
        if ($missing !== []) {
            sort($missing);

            throw new Incomplete('Missing siblings: ' . implode(', ', $missing));
        }
    }

    /**
     * @param list<string>        $pairs
     * @param array<string, true> $changed
     *
     * @return array<string, string>
     */
    private static function published(array $pairs, array $changed): array
    {
        $versions = [];
        foreach ($pairs as $pair) {
            $parts = explode('=', $pair, 2);
            $name = self::name($parts[0]);
            if (!isset($changed[$name]) || isset($versions[$name])) {
                throw new Incomplete("Unknown or duplicate --published package $name.");
            }
            $versions[$name] = self::version($name, $parts[1] ?? null);
        }
        ksort($versions);

        return $versions;
    }

    private static function version(string $name, mixed $value): string
    {
        if (!\is_string($value) || preg_match('/^v?\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.+-]+)?$/D', $value) !== 1) {
            throw new Incomplete("Expected an exact version for $name.");
        }
        (new VersionParser())->normalize($value);

        return ltrim($value, 'v');
    }

    /**
     * @param array<string, true> $changed
     *
     * @return list<TrainLink>
     */
    private static function links(string $name, string $kind, mixed $group, array $changed): array
    {
        if (!\is_array($group)) {
            throw new Incomplete("$name has an invalid $kind section.");
        }
        ksort($group);
        $links = [];
        foreach ($group as $target => $constraint) {
            if (!\is_string($target) || !\is_string($constraint) || trim($constraint) === '') {
                throw new Incomplete("$name has an invalid $kind link.");
            }
            if (isset($changed[$target])) {
                $links[] = new TrainLink($name, $kind, $target, $constraint);
            }
        }

        return $links;
    }
}
