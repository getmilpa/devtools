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

namespace Milpa\DevTools\Doctor;

/**
 * Shared reader over `vendor/composer/installed.json` used by {@see AppDoctor}, {@see Repair},
 * {@see Update}, and {@see \Milpa\DevTools\Operations\DiscoverHandler} (greenhouse decisions/0650).
 */
final class InstalledPackages
{
    /**
     * Raw package entries from `vendor/composer/installed.json`, or empty when missing/unreadable.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(string $root): array
    {
        $file = rtrim($root, '/') . '/vendor/composer/installed.json';
        if (!is_file($file)) {
            return [];
        }

        $json = json_decode((string) file_get_contents($file), true);
        if (!\is_array($json)) {
            return [];
        }

        $raw = \is_array($json['packages'] ?? null) ? $json['packages'] : $json;
        $entries = [];
        foreach ($raw as $entry) {
            if (\is_array($entry) && \is_string($entry['name'] ?? null)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Map of installed package name => version string read from disk.
     *
     * @return array<string, string>
     */
    public static function versions(string $root): array
    {
        $versions = [];
        foreach (self::all($root) as $entry) {
            if (\is_string($entry['version'] ?? null)) {
                $versions[(string) $entry['name']] = $entry['version'];
            }
        }

        return $versions;
    }

    /**
     * Whether `$package` is recorded in `vendor/composer/installed.json`.
     */
    public static function has(string $root, string $package): bool
    {
        foreach (self::all($root) as $entry) {
            if ($entry['name'] === $package) {
                return true;
            }
        }

        return false;
    }

    /**
     * Installed packages declaring `type: milpa-capability` or `extra.milpa.capability`.
     *
     * @return list<array{package: string, id: string, title: string, provides: list<string>, unlocks: list<string>, installPath: ?string}>
     */
    public static function capabilities(string $root): array
    {
        $composerDir = rtrim($root, '/') . '/vendor/composer';
        $out = [];
        foreach (self::all($root) as $entry) {
            $cap = \is_array($entry['extra']['milpa']['capability'] ?? null) ? $entry['extra']['milpa']['capability'] : null;
            if ($cap === null && ($entry['type'] ?? null) !== 'milpa-capability') {
                continue;
            }
            $name = (string) $entry['name'];
            $relPath = \is_string($entry['install-path'] ?? null) ? $entry['install-path'] : null;
            $resolved = $relPath !== null ? realpath($composerDir . '/' . $relPath) : false;

            $out[] = [
                'package' => $name,
                'id' => \is_string($cap['id'] ?? null) ? $cap['id'] : $name,
                'title' => \is_string($cap['title'] ?? null) ? $cap['title'] : (\is_string($entry['description'] ?? null) ? $entry['description'] : ''),
                'provides' => \is_array($cap['provides'] ?? null) ? array_values(array_filter($cap['provides'], 'is_string')) : [],
                'unlocks' => \is_array($cap['unlocks'] ?? null) ? array_values(array_filter($cap['unlocks'], 'is_string')) : [],
                'installPath' => \is_string($resolved) && is_dir($resolved) ? $resolved : null,
            ];
        }

        return $out;
    }
}
