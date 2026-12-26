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
 * The line a generated file carries so it can be told from one a person edited: the SHA-256 of the rest of it.
 *
 * It proves nothing against somebody who wants to fool it. It is there so that running `make` again never throws away
 * work done by hand in the wrong file.
 */
final class GeneratedMark
{
    private const string LINE = '/@generated sha256:([0-9a-f]{64})/';

    /** Writes into `$contents` the mark that belongs to it. A text with no `@generated` line comes back as it was. */
    public static function stamp(string $contents): string
    {
        return (string) preg_replace(self::LINE, '@generated sha256:' . self::digest($contents), $contents, 1);
    }

    /** Whether `$contents` is still, byte for byte, what was stamped. The line endings do not count. */
    public static function intact(string $contents): bool
    {
        return preg_match(self::LINE, $contents, $mark) === 1 && hash_equals(self::digest($contents), $mark[1]);
    }

    private static function digest(string $contents): string
    {
        // Git may have checked the file out with other line endings, which nobody edited.
        return hash('sha256', (string) preg_replace(self::LINE, '', str_replace("\r\n", "\n", $contents), 1));
    }
}
