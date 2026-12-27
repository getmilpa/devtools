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

namespace Milpa\DevTools\Tools\PreRelease;

/**
 * One process that answers eight requests, the way a persistent worker does.
 *
 * Each answer is compared with the one a process of its own would give: what crosses from one request to the
 * next is a tenant, a receipt or a secret in the hands of someone else.
 */
final class Isolation
{
    public const PROBE = __DIR__ . '/../stubs/isolation.php.stub';

    /** The packages the probe composes. */
    public const NEEDS = ['milpa/roadrunner', 'milpa/telemetry', 'milpa/idempotency-receipts', 'milpa/webhooks'];

    /** What each request must get, in order: its status, and the tenant, memory and call number of its answer. */
    private const EXPECTED = [
        'an order of tenant a' => [200, ['tenant' => 'a', 'remembered' => null, 'call' => 1]],
        'the same order again, from its receipt' => [200, ['tenant' => 'a', 'remembered' => null, 'call' => 1]],
        'the same key from tenant b' => [200, ['tenant' => 'b', 'remembered' => null, 'call' => 2]],
        'the same key without a tenant' => [403, null],
        'a signed delivery' => [200, ['tenant' => null, 'remembered' => null, 'call' => 3]],
        'the same delivery again' => [409, null],
        'a forged delivery' => [401, null],
        'a page without a tenant' => [200, ['tenant' => null, 'remembered' => null, 'call' => 4]],
    ];

    /** Run the probe inside the house and compare what it says. */
    public static function prove(House $house): string
    {
        $outcome = Process::run([\PHP_BINARY, self::PROBE, $house->root], $house->root);
        $said = json_decode($outcome->out, true);
        if (!\is_array($said) || !\is_array($said['answers'] ?? null)) {
            throw new Regression("the worker ended in {$outcome->exit} without its answers: " . $outcome->excerpt());
        }

        $position = 0;
        foreach (self::EXPECTED as $request => [$status, $body]) {
            $answer = $said['answers'][$position++] ?? null;
            if ($answer !== ['status' => $status, 'body' => $body]) {
                throw new Regression("$request got " . json_encode($answer));
            }
        }
        $rest = [$said['calls'] ?? null, $said['spans'] ?? null, $said['leaked'] ?? null, $said['stopped'] ?? null];
        if ($rest !== [4, \count(self::EXPECTED), false, 'graceful_shutdown']) {
            throw new Regression('calls, spans, a secret in a span and the end of the worker were ' . json_encode($rest));
        }

        return \count(self::EXPECTED) . ' requests in one process, 4 of them reached the operation';
    }
}
