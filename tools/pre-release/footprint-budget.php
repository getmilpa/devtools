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
 * Count what a deployment carries and what one answer loads, in a house built with fresh-house.php --no-dev.
 *
 *     php tools/pre-release/footprint-budget.php --package=milpa/app-runtime --house=/directory [--budgets=file.json]
 *
 * The budgets are in budgets.json. Nothing here is timed: the same tree gives the same numbers on any machine.
 *
 * 0: within budget. 1: over it. 2: the house does not run the candidate, or the numbers cannot be trusted.
 */

use Milpa\DevTools\Tools\PreRelease\Footprint;
use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\House;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main(Options::argv(), ['package', 'house'], ['budgets'], [], static function (Options $options, Verdict $verdict): void {
    $house = new House($options->value('house'));
    $budgets = Footprint::budgets($options->optional('budgets') ?? __DIR__ . '/budgets.json');
    $verdict->check('the house runs the candidate', static fn (): string => $options->value('package') . ' ' . $house->holds($options->value('package')))
        && Footprint::prove($house, $budgets, $verdict);
}));
