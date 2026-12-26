<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */
declare(strict_types=1);

/** `make` in a process of its own, inside the app given on stdin, as the terminal runs it. */

use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\Plugin\BootWitnessInterface;

/** @var array{root: string, input: array<string, mixed>} $given */
$given = unserialize((string) stream_get_contents(\STDIN), ['allowed_classes' => false]);
require $given['root'] . '/vendor/autoload.php';

echo json_encode((new MakeHandler(
    new RootResolver($given['root']),
    static fn (): ?BootWitnessInterface => null,
    static fn (): array => [],
))->handle($given['input']), \JSON_THROW_ON_ERROR);
