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

/** Run milpa/framework's full pre-release smoke with one unreleased sibling candidate overlaid from disk. */
final class ReleaseSmoke
{
    public const SCRIPT = 'scripts/ci/release-smoke.sh';

    /** Run framework's pre-release smoke with the candidate overlaid from disk and report 0/1/2 via the verdict. */
    public static function prove(string $package, string $checkout, string $framework, Verdict $verdict, float $seconds = 600.0): bool
    {
        return $verdict->check('pre-release smoke with candidate overlay', static function () use ($package, $checkout, $framework, $seconds): string {
            if (preg_match('~^milpa/[a-z0-9]+(?:-[a-z0-9]+)*$~D', $package) !== 1) {
                throw new Incomplete('A candidate must be named milpa/<name>.');
            }
            if (!is_dir($checkout)) {
                throw new Incomplete("There is no checkout of $package at $checkout.");
            }
            if (!is_dir($framework)) {
                throw new Incomplete("There is no checkout of milpa/framework at $framework.");
            }
            $checkoutPath = (string) realpath($checkout);
            $frameworkPath = (string) realpath($framework);
            $script = $frameworkPath . '/' . self::SCRIPT;
            if (!is_file($script)) {
                throw new Incomplete("The framework checkout at $frameworkPath does not ship " . self::SCRIPT . '.');
            }

            $outcome = Process::run(
                [
                    'bash',
                    $script,
                    "--framework-dir=$frameworkPath",
                    "--candidate-package=$package",
                    "--candidate-dir=$checkoutPath",
                ],
                $frameworkPath,
                seconds: $seconds,
            );

            if ($outcome->exit === 0) {
                if (!str_contains($outcome->out, 'PRE_RELEASE_SMOKE_PASSED')) {
                    throw new Incomplete("Pre-release smoke for $package exited 0 without PRE_RELEASE_SMOKE_PASSED.");
                }

                return "$package passed base house, MCP, all 5 recipes and headless browser CDP";
            }
            if ($outcome->exit === 1) {
                throw new Regression("Pre-release smoke failed for $package: " . $outcome->excerpt());
            }

            throw new Incomplete("Pre-release smoke could not finish for $package (exit $outcome->exit): " . $outcome->excerpt());
        });
    }
}
