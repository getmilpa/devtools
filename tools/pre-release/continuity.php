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
 * Put the packages of a release candidate under houses born with earlier templates.
 *
 *     php tools/pre-release/continuity.php --package=milpa/app-runtime --house=/directory
 *
 * The templates are taken from the registry at their versions, and vendor/ from a house built by fresh-house.php.
 *
 * 0: each old house answers, or is stopped with a reason before it goes dark. 1: one is not. 2: it could not be known.
 */

use Milpa\DevTools\Tools\PreRelease\Continuity;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\House;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main(Options::argv(), ['package', 'house'], [], [], static function (Options $options, Verdict $verdict): void {
    $house = new House($options->value('house'));
    if (!$verdict->check('the house runs the candidate', static fn (): string => $options->value('package') . ' ' . $house->holds($options->value('package')))) {
        return;
    }
    $bench = Files::temporary('born');
    try {
        Continuity::prove($house, Continuity::fetch("$bench/templates"), $verdict);
    } finally {
        Files::remove($bench);
    }
}));
