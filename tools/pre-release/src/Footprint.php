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

/** How much code one answer loads and one deployment carries. Counted, never timed. */
final class Footprint
{
    private const REQUESTS = 6;

    /**
     * The decided budgets.
     *
     * @return array{included_php_files: int, production_vendor_bytes: int}
     */
    public static function budgets(string $file): array
    {
        $budgets = Files::json($file);
        $read = static fn (string $name): int => \is_int($budgets[$name] ?? null) && $budgets[$name] > 0 ? $budgets[$name] : throw new Incomplete("$file has no budget for $name.");

        return ['included_php_files' => $read('included_php_files'), 'production_vendor_bytes' => $read('production_vendor_bytes')];
    }

    /**
     * Count both in a house built without its development packages.
     *
     * @param array{included_php_files: int, production_vendor_bytes: int} $budgets
     */
    public static function prove(House $house, array $budgets, Verdict $verdict): void
    {
        $verdict->check('a production vendor/ stays small', static function () use ($house, $budgets): string {
            $installed = Files::json("$house->root/vendor/composer/installed.json");
            if (($installed['dev'] ?? null) !== false) {
                throw new Incomplete('this house has its development packages: build it with --no-dev.');
            }
            $seen = \sprintf('%s bytes in %d packages, and the budget is %s', number_format(self::bytes("$house->root/vendor")), \count($house->installed()), number_format($budgets['production_vendor_bytes']));

            return self::bytes("$house->root/vendor") <= $budgets['production_vendor_bytes'] ? $seen : throw new Regression($seen);
        });

        $verdict->check('one declared operation loads what it needs', static function () use ($house, $budgets): string {
            $house->sowProbe();
            $loads = Server::on($house->root, static function (Server $web): array {
                for ($i = 0; $i < self::REQUESTS; ++$i) {
                    WebProof::reads($web);
                }

                return $web->loads();
            });
            if (\count(array_unique($loads)) !== 1) {
                throw new Incomplete('the same request loads a different number of files each time: ' . implode(', ', $loads));
            }
            $seen = "$loads[0] PHP files, and the budget is {$budgets['included_php_files']}";

            return $loads[0] <= $budgets['included_php_files'] ? $seen : throw new Regression($seen);
        });
    }

    /** The bytes of the files of a tree. Links weigh nothing. */
    public static function bytes(string $directory): int
    {
        $bytes = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $bytes += $file->isFile() && !$file->isLink() ? (int) $file->getSize() : 0;
        }

        return $bytes;
    }
}
