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
 *     php tools/pre-release/fresh-house.php --candidate milpa/framework=../framework \
 *         --candidate milpa/http=../http --house=trial --prefer-lowest --suites
 *
 * --suites also runs `composer test` and `composer phpstan` in it, and repeats them without the candidate when one
 * fails. --no-dev builds the house of a deployment. The house stays where it was asked for, and its packages next to
 * it in <house>-dist, which it needs. milpa/framework is its own template and takes no --framework.
 *
 * 0: it was built and its suites pass. 1: the candidate breaks it. 2: it could not be known.
 */

use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Workbench;

require __DIR__ . '/bootstrap.php';

exit(Workbench::main(Options::argv()));
