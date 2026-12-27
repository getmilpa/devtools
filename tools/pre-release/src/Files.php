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

/** Trees of files: compared by content, copied whole, removed without following a link. */
final class Files
{
    /**
     * Read a JSON object or list.
     *
     * @return array<mixed>
     */
    public static function json(string $file): array
    {
        $text = is_file($file) ? file_get_contents($file) : false;
        if ($text === false) {
            throw new Incomplete("$file cannot be read.");
        }
        $data = json_decode($text, true);

        return \is_array($data) ? $data : throw new Incomplete("$file is not JSON.");
    }

    /** Write a file whole, or stop. */
    public static function write(string $file, string $text): void
    {
        if (@file_put_contents($file, $text) !== \strlen($text)) {
            throw new Incomplete("$file cannot be written.");
        }
    }

    /**
     * Every file under a directory with the hash of its content.
     *
     * @param list<string> $except entries of the root left out
     *
     * @return array<string, string> relative path => hash
     */
    public static function hashes(string $root, array $except = []): array
    {
        $hashes = [];
        foreach (self::entries($root) as $entry) {
            if (!\in_array($entry, $except, true)) {
                self::hash($root, $entry, $hashes);
            }
        }

        return $hashes;
    }

    /** Copy a tree with its modes and links. The destination must not exist. */
    public static function copy(string $from, string $to): void
    {
        if (is_link($from)) {
            symlink((string) readlink($from), $to);
        } elseif (is_dir($from)) {
            mkdir($to, 0777, true);
            foreach (self::entries($from) as $entry) {
                self::copy("$from/$entry", "$to/$entry");
            }
        } else {
            copy($from, $to);
            chmod($to, (int) fileperms($from) & 0777);
        }
    }

    /** Remove a tree this gate made. */
    public static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (self::entries($path) as $entry) {
                self::remove("$path/$entry");
            }
            rmdir($path);
        } elseif (is_link($path) || file_exists($path)) {
            unlink($path);
        }
    }

    /** A new private directory. Its name is short because a GnuPG socket has to fit in it. */
    public static function temporary(string $for): string
    {
        $directory = (string) realpath(sys_get_temp_dir()) . '/rc-' . $for . '-' . bin2hex(random_bytes(4));
        if (!@mkdir($directory, 0700)) {
            throw new Incomplete("$directory cannot be created.");
        }

        return $directory;
    }

    /** @param array<string, string> $hashes */
    private static function hash(string $root, string $path, array &$hashes): void
    {
        $file = "$root/$path";
        if (is_link($file)) {
            $hashes[$path] = 'link to ' . readlink($file);
        } elseif (is_dir($file)) {
            foreach (self::entries($file) as $entry) {
                self::hash($root, "$path/$entry", $hashes);
            }
        } else {
            $hashes[$path] = (string) hash_file('sha256', $file);
        }
    }

    /** @return list<string> */
    private static function entries(string $directory): array
    {
        $entries = is_dir($directory) ? scandir($directory) : false;
        if ($entries === false) {
            throw new Incomplete("$directory cannot be read.");
        }

        return array_values(array_diff($entries, ['.', '..']));
    }
}
