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
 * php tools/pre-release/plan-train.php --siblings=.. --changed=milpa/http,milpa/runtime \
 *     --published=milpa/http=0.8.1 --published=milpa/runtime=0.20.0 [--json]
 */

use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Train;

require __DIR__ . '/bootstrap.php';

$autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

exit(Train::main(Options::argv()));
