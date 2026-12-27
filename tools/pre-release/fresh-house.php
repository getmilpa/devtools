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

/*
 * Build a new milpa/framework house that runs a release candidate, served from its checkout.
 *
 *     php tools/pre-release/fresh-house.php --package=milpa/forms --profile=capability \
 *         --checkout=../forms --framework=../framework --house=/new/directory [--suites] [--no-dev]
 *
 * --suites also runs `composer test` and `composer phpstan` in it, and repeats them without the candidate when one
 * fails. --no-dev builds the house of a deployment. The house stays where it was asked for, and its packages next to
 * it in <house>-dist, which it needs. milpa/framework is its own template and takes no --framework.
 *
 * 0: it was built and its suites pass. 1: the candidate breaks it. 2: it could not be known.
 */

use Milpa\DevTools\Tools\PreRelease\Candidate;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\FreshHouse;
use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main($argv, ['package', 'profile', 'checkout', 'house'], ['framework'], ['suites', 'no-dev'], static function (Options $options, Verdict $verdict): void {
    $package = $options->value('package');
    $house = $options->value('house');
    $local = ['candidate' => Candidate::fromCheckout($package, $options->value('checkout'), "$house-dist")];
    if ($package !== 'milpa/framework') {
        $local['framework'] = Candidate::fromCheckout('milpa/framework', $options->value('framework'), "$house-dist");
    }
    $bench = Files::temporary('base');
    try {
        $verdict->compared(static function (Verdict $verdict, bool $candidate) use ($options, $package, $house, $local, $bench): void {
            $built = null;
            $verdict->check('a new house', static function () use ($options, $package, $house, $local, $bench, $candidate, &$built): string {
                $root = $candidate ? $house : "$bench/house";
                $built = FreshHouse::build($root, array_values($candidate ? $local : array_diff_key($local, ['candidate' => true])), !$options->flag('no-dev'));
                if (!$candidate) {
                    return 'built without the candidate';
                }
                FreshHouse::profile($built, $package, $options->value('profile'));
                FreshHouse::install($built, $package);

                return "$root runs $package " . $built->holds($package) . ' at ' . $local['candidate']->commit;
            });
            if ($built !== null && $options->flag('suites')) {
                FreshHouse::suites($built, $verdict);
            }
        });
    } finally {
        Files::remove($bench);
    }
}));
