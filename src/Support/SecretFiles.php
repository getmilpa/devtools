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

namespace Milpa\DevTools\Support;

use Milpa\Support\SecretFiles as CoreSecretFiles;

/**
 * Host secret/state guard for DevTools read operations (`source:read`, `source:page`).
 *
 * Delegates canonical secret classification, bearer credential stores (`var/passkey/sessions.json`,
 * `storage/confirm-tokens.json`), non-bearer authority state, and device+inode hardlink checks to
 * {@see \Milpa\Support\SecretFiles} so runtime copiers and source readers enforce one boundary
 * (greenhouse decisions/0618, 0625, 0650).
 */
final class SecretFiles
{
    /**
     * Whether `$relative` names a file that holds secrets (`.env*` excluding templates,
     * `.milpa/secrets.json`, or `auth.json` at any depth, case-insensitively).
     */
    public static function isSecret(string $relative): bool
    {
        return CoreSecretFiles::isSecret($relative);
    }

    /**
     * Whether a file already admitted by {@see SourcePath::inside()} holds a house secret,
     * raw bearer credential store, or authority ledger — matched by caller path, stored canonical path,
     * or device+inode against the house's real root and copy roots (fail-closed).
     */
    public static function holds(string $file, string $root): bool
    {
        $canonical = SourcePath::canonical($file, $root);
        if ($canonical === null) {
            return true;
        }

        $relative = SourcePath::relative($file, $root);

        return CoreSecretFiles::isSecret($relative)
            || CoreSecretFiles::isSecret($canonical)
            || CoreSecretFiles::withheldFromCopy($relative)
            || CoreSecretFiles::withheldFromCopy($canonical)
            || self::isOneOfTheSecretFiles($file, $root);
    }

    /**
     * Whether `(dev, ino)` is in the given inode set.
     *
     * @internal
     *
     * @param list<array{0: int, 1: int}> $inodes
     */
    public static function identityInSet(array $inodes, int $dev, int $ino): bool
    {
        return CoreSecretFiles::identityInSet($inodes, $dev, $ino);
    }

    private static function isOneOfTheSecretFiles(string $file, string $root): bool
    {
        $st = @stat($file);
        if ($st === false) {
            return false;
        }

        return CoreSecretFiles::identityInSet(
            CoreSecretFiles::secretInodes($root),
            (int) $st['dev'],
            (int) $st['ino'],
        );
    }
}
