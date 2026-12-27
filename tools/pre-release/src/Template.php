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

/**
 * Which application files the template delivered. Composer changes the root manifest and the birth
 * stamp outside these four trees. The gate itself makes exactly three changes to run its live probe.
 */
final class Template
{
    private const PROBE = 'src/ReleaseProbe.php';

    private const EDITS = [
        'config/operations.php' => ["\nreturn [\n", "\nreturn [\n    App\\ReleaseProbe::class,\n"],
        'config/http.php' => ["    'expose' => [],\n", "    'expose' => ['rcread', 'rcwrite'],\n"],
    ];

    /** Accept the archive itself, or its exact probe installation, never a partial one. */
    public static function verify(string $tree, string $root): void
    {
        $probe = !file_exists("$tree/" . self::PROBE) && is_file("$root/" . self::PROBE);
        $changes = $probe ? self::changes($tree) : [];
        foreach (['bin', 'public', 'config', 'src'] as $part) {
            $expected = self::hashes("$tree/$part");
            foreach ($changes as $path => $bytes) {
                if (\dirname($path) === $part) {
                    $expected[basename($path)] = hash('sha256', $bytes);
                }
            }
            ksort($expected);
            $found = self::hashes("$root/$part");
            ksort($found);
            if ($expected !== $found || (is_dir("$tree/$part") && !is_dir("$root/$part"))) {
                throw new Incomplete("$part/ in this house is not the one of the archive.");
            }
        }
    }

    /** Prepare every change before writing any file, so a changed template stops the probe. */
    public static function sowProbe(string $root): void
    {
        if (is_file("$root/" . self::PROBE)) {
            return;
        }
        foreach (self::changes($root) as $path => $bytes) {
            Files::write("$root/$path", $bytes);
        }
    }

    /** @return array<string, string> */
    private static function hashes(string $path): array
    {
        if (is_link($path)) {
            throw new Incomplete("$path must be a copy.");
        }

        return file_exists($path) ? Files::hashes($path) : [];
    }

    /** @return array<string, string> */
    private static function changes(string $root): array
    {
        $files = [];
        foreach (self::EDITS as $file => [$from, $to]) {
            $text = (string) file_get_contents("$root/$file");
            if (substr_count($text, $from) !== 1) {
                throw new Incomplete("The probe does not fit in $file: the template changed, and the gate has to change with it.");
            }
            $files[$file] = str_replace($from, $to, $text);
        }
        $files[self::PROBE] = (string) file_get_contents(\dirname(__DIR__) . '/stubs/ReleaseProbe.php.stub');

        return $files;
    }
}
