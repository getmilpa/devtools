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
 * Judge the archive Composer would download of a release candidate.
 *
 *     php tools/pre-release/dist-hygiene.php --package=milpa/forms --checkout=../forms
 *
 * 0: it leaves its tests out and its manifest is publishable. 1: it does not. 2: it could not be read.
 */

use Milpa\DevTools\Tools\PreRelease\Candidate;
use Milpa\DevTools\Tools\PreRelease\DistHygiene;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main(Options::argv(), ['package', 'checkout'], [], [], static function (Options $options, Verdict $verdict): void {
    $bench = Files::temporary('dist');
    try {
        DistHygiene::prove(Candidate::fromCheckout($options->value('package'), $options->value('checkout'), $bench), $verdict);
    } finally {
        Files::remove($bench);
    }
}));
