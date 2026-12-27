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

/** What the archive of the candidate carries, and whether its manifest can be published. */
final class DistHygiene
{
    /** Judge the archive, not the working tree. */
    public static function prove(Candidate $candidate, Verdict $verdict): void
    {
        $verdict->check('the distribution leaves its tests at home', static function () use ($candidate): string {
            $files = array_keys(Files::hashes($candidate->tree));
            $tests = array_values(array_filter($files, static fn (string $file): bool => str_starts_with($file, 'tests/')));
            $count = \sprintf('%d %s under tests/', \count($tests), \count($tests) === 1 ? 'file' : 'files');
            if ($candidate->isTemplate()) {
                return "$count by design: an application is created with the tests of its house";
            }
            if ($tests !== []) {
                throw new Regression("$count: " . implode(', ', \array_slice($tests, 0, 3)) . '. Add «/tests export-ignore» to .gitattributes.');
            }

            return \count($files) . " files, $count";
        });

        $verdict->check('composer validate --strict', static function () use ($candidate): string {
            $outcome = Process::run(['composer', 'validate', '--strict', '--no-check-lock', '--no-interaction'], $candidate->tree, ['COMPOSER_ROOT_VERSION' => $candidate->version]);
            if (!\in_array($outcome->exit, [0, 1, 2, 3], true)) {
                throw new Incomplete($outcome->excerpt());
            }
            if ($outcome->exit !== 0) {
                throw new Regression($outcome->excerpt());
            }

            return 'valid at ' . $candidate->version;
        });
    }
}
