<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Fixtures;

use Milpa\Command\Declaration\DeclaredOperation;
use Milpa\Command\Declaration\Operation;
use Milpa\Command\Declaration\Reads;

/**
 * An operation over one service, called to know whether the installed `milpa/command` tells its resolver the name of
 * the parameter (0.32.3). It is asked, and not looked up by version: what the tests need is that it does it.
 */
#[Operation(name: 'devtools:told', description: 'Answers whether its resolver was told a name.')]
#[Reads]
final readonly class ResolverToldTheName
{
    public const string OTHERWISE = 'the installed milpa/command tells a resolver the type alone: an operation over several entities runs from 0.32.3 on';

    /** @return array<string, mixed> */
    public function run(\ArrayObject $service): array
    {
        return ['told' => $service->getArrayCopy()];
    }

    public static function byTheInstalledCommand(): bool
    {
        $operation = DeclaredOperation::from(self::class, static fn (string ...$asked): object => new \ArrayObject($asked));

        return ($operation->handler)([]) === ['told' => [\ArrayObject::class, 'service']];
    }
}
