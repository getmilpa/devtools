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
 * Prove the command line and the web of a house built by fresh-house.php.
 *
 *     php tools/pre-release/surface-cli-proof.php --package=milpa/app-runtime --house=/directory
 *
 * It rehearses commands, which must write nothing, and then declares two operations of its own in the house.
 *
 * 0: every answer is the promised one. 1: one is not. 2: the house does not run the candidate, or cannot be asked.
 */

use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\House;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\SurfaceProof;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main(Options::argv(), ['package', 'house'], [], [], static function (Options $options, Verdict $verdict): void {
    $house = new House($options->value('house'));
    $verdict->check('the house runs the candidate', static fn (): string => $options->value('package') . ' ' . $house->holds($options->value('package')))
        && SurfaceProof::prove($house, $verdict);
}));
