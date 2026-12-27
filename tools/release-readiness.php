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
 * php tools/release-readiness.php --repository=getmilpa/devtools --sha=<full main SHA>
 * The post-publication workflow supplies --tag instead. This command only reads GitHub.
 */

use Milpa\DevTools\Tools\PreRelease\Incomplete;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Process;
use Milpa\DevTools\Tools\PreRelease\ReleaseReview;

require __DIR__ . '/pre-release/bootstrap.php';

exit(ReleaseReview::main(Options::argv(), static function (string $path): array {
    $result = Process::run(['gh', 'api', '--method', 'GET', $path], __DIR__, seconds: 45.0);
    if ($result->exit !== 0) {
        throw new Incomplete('GitHub did not return the requested evidence.');
    }
    $page = json_decode($result->out, true, flags: \JSON_THROW_ON_ERROR);

    return \is_array($page) ? $page : throw new Incomplete('Unexpected GitHub response.');
}, (int) getenv('GITHUB_RUN_ID')));
