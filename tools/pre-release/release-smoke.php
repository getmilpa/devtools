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
 * Run milpa/framework's full pre-release smoke with one sibling release candidate overlaid from disk.
 *
 *     php tools/pre-release/release-smoke.php --package=milpa/forms --checkout=../forms --framework=../framework
 *
 * 0: base house, MCP, all five recipes and headless browser CDP passed with the candidate overlaid.
 * 1: the candidate broke an assertion. 2: the checkout, framework or environment could not prove it.
 */

use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\ReleaseSmoke;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main(Options::argv(), ['package', 'checkout', 'framework'], [], [], static function (Options $options, Verdict $verdict): void {
    ReleaseSmoke::prove(
        $options->value('package'),
        $options->value('checkout'),
        $options->value('framework'),
        $verdict,
    );
}));
