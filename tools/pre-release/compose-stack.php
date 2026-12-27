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
 * Compose a release candidate with the capabilities applications install next to it, in one composer.lock.
 *
 *     php tools/pre-release/compose-stack.php --package=milpa/forms --profile=capability \
 *         --checkout=../forms --framework=../framework [--stack=operate|serve|auto]
 *
 * It builds its own house, enables the stack one by one with signed commands and a key made for the run, uses it
 * through the terminal, HTTP, MCP and a worker, and takes back what it added. When something breaks it repeats
 * everything without the candidate, so what the published packages already break is not blamed on it.
 *
 * 0: it composes and can be taken back. 1: the candidate breaks it. 2: it could not be known.
 */

use Milpa\DevTools\Tools\PreRelease\Candidate;
use Milpa\DevTools\Tools\PreRelease\ComposedStack;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\FreshHouse;
use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Signer;
use Milpa\DevTools\Tools\PreRelease\Verdict;

require __DIR__ . '/bootstrap.php';

exit(Gate::main(Options::argv(), ['package', 'profile', 'checkout'], ['framework', 'stack'], [], static function (Options $options, Verdict $verdict): void {
    $package = $options->value('package');
    $bench = Files::temporary('stack');
    $signer = null;
    try {
        $local = ['candidate' => Candidate::fromCheckout($package, $options->value('checkout'), "$bench/dist")];
        if ($package !== 'milpa/framework') {
            $local['framework'] = Candidate::fromCheckout('milpa/framework', $options->value('framework'), "$bench/dist");
        }
        $signer = Signer::create();
        $verdict->compared(static function (Verdict $verdict, bool $candidate) use ($options, $package, $local, $bench, $signer): void {
            $house = null;
            $verdict->check('a new house', static function () use ($package, $local, $bench, $candidate, &$house): string {
                $house = FreshHouse::build("$bench/" . ($candidate ? 'house' : 'base'), array_values($candidate ? $local : array_diff_key($local, ['candidate' => true])), true);

                return $candidate ? "offers $package {$local['candidate']->version} at {$local['candidate']->commit}" : 'built without the candidate';
            });
            if ($house === null) {
                return;
            }
            $everywhere = $package === 'milpa/framework' || isset($house->locked()[$package]);
            if ($candidate) {
                FreshHouse::profile($house, $package, $options->value('profile'));
            }
            [$siblings, $added] = ComposedStack::of($options->optional('stack') ?? 'auto', $package, $everywhere);
            // Enabling a stack writes its declarations in config/. Check the template at both
            // ends of that transaction. Libraries are checked once the stack has installed them.
            $template = $candidate && $package === 'milpa/framework';
            $verify = static fn (): string => $package . ' ' . $house->holds($package, $local['candidate']);
            if ($template && !$verdict->check('the house runs the candidate', $verify)) {
                return;
            }
            ComposedStack::prove($house->with($signer->environment()), $siblings, $added, $candidate && !$template ? $package : null, $verdict);
            if ($template && $verdict->regressions() === [] && $verdict->gaps() === []) {
                $verdict->check('the template is intact after taking back the stack', $verify);
            }
        });
    } finally {
        $signer?->discard();
        Files::remove($bench);
    }
}));
