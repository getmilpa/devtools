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

/** Composer and activation proofs shared by the stack and its control. */
final class StackInstallation
{
    /**
     * Activate each package and confirm both boots without logging the activation payload.
     *
     * @param list<string> $packages
     */
    public static function enable(House $house, array $packages, Verdict $verdict): bool
    {
        foreach ($packages as $package) {
            if (!$verdict->check("enable $package", static function () use ($house, $package): string {
                $result = $house->result('capabilities:enable', $package, '--sign');
                // It boots twice: with the packages, and with what the package registers, when it registers something.
                $booted = \is_array($result['composer'] ?? null) ? $result['composer']['house_boots'] ?? null : null;
                // Enablement may issue a one-time invitation. Print only the failed assertion.
                $failure = match (true) {
                    $booted !== true => 'the Composer boot was not confirmed',
                    ($result['house_boots'] ?? true) !== true => 'the declarations did not boot',
                    ($result['plugins_refused'] ?? null) !== [] => 'plugin acceptance was not confirmed',
                    default => null,
                };
                if ($failure !== null) {
                    throw new Regression("the house did not take $package whole: $failure");
                }

                return ($house->locked()[$package] ?? 'enabled') . ', and the house boots';
            })) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check the whole lock and the optimized class map after the last addition.
     *
     * @param list<string> $stack
     */
    public static function verify(House $house, array $stack, Verdict $verdict): void
    {
        $verdict->check('one lock holds the whole stack', static function () use ($house, $stack): string {
            $missing = array_diff($stack, array_keys($house->locked()));

            return $missing === [] ? \count($house->locked()) . ' packages' : throw new Regression('composer.lock does not have ' . implode(', ', $missing));
        });
        $verdict->check('no class is defined twice', static function () use ($house): string {
            $outcome = $house->composer('dump-autoload', '--dry-run', '--optimize', '--strict-ambiguous', '--no-interaction');

            return $outcome->exit === 0 ? 'the autoloader is not ambiguous' : throw new Regression($outcome->excerpt());
        });
    }
}
