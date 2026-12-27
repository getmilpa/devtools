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

/** Builds a house as a person would, with the candidate served from the disk in place of the registry. */
final class FreshHouse
{
    /**
     * `composer create-project milpa/framework`, with a local repository for each candidate.
     *
     * The repositories stay in the composer.json of the house, so whatever it installs later takes the candidate too.
     *
     * @param list<Candidate>       $local       none for a house of published packages only
     * @param array<string, string> $environment
     * @param list<string>          $composer
     */
    public static function build(string $root, array $local, bool $development, array $environment = [], array $composer = ['composer']): House
    {
        if (file_exists($root)) {
            throw new Incomplete("$root already exists, and a house is built from nothing.");
        }
        $command = [...$composer, 'create-project', '--no-interaction', '--no-progress'];
        $version = [];
        foreach ($local as $candidate) {
            $command[] = '--repository=' . $candidate->repository();
            if ($candidate->package === 'milpa/framework') {
                $version = [$candidate->version];
            }
        }
        if ($local !== []) {
            $command[] = '--add-repository';
        }
        if (!$development) {
            $command[] = '--no-dev';
        }
        $outcome = Process::run([...$command, 'milpa/framework', $root, ...$version], \dirname($root), $environment, 300.0);
        self::judge($outcome, 'composer create-project');

        return new House($root, $environment, $composer);
    }

    /** Require the candidate by its version when the template does not bring it. */
    public static function install(House $house, string $package): void
    {
        if ($package !== 'milpa/framework' && !isset($house->locked()[$package])) {
            self::judge($house->composer('require', '--no-interaction', '--no-progress', $package . ':' . $house->offered($package)[0]), "composer require $package");
        }
    }

    /** The profile has to be the one of the package: a core package judged as a capability would skip half of its proofs. */
    public static function profile(House $house, string $package, string $profile): string
    {
        $expected = $package === 'milpa/framework' || isset($house->locked()[$package]) ? 'core' : 'capability';
        if ($profile !== $expected) {
            throw new Incomplete("The profile of $package is «{$expected}», and the gate was called with «{$profile}».");
        }

        return $profile;
    }

    /** The two suites every house is born with. */
    public static function suites(House $house, Verdict $verdict): void
    {
        foreach (['test', 'phpstan'] as $suite) {
            $verdict->check("composer $suite in the house", static function () use ($house, $suite): string {
                $outcome = $house->composer($suite);
                if ($outcome->exit !== 0) {
                    throw new Regression("it ended in {$outcome->exit}: " . $outcome->excerpt(1200));
                }

                return $outcome->excerpt(120);
            });
        }
    }

    /** Composer says 100 when a server did not answer; that is not the fault of the candidate. */
    private static function judge(Outcome $outcome, string $what): void
    {
        if ($outcome->exit === 100) {
            throw new Incomplete("$what could not reach a server: " . $outcome->excerpt());
        }
        if ($outcome->exit !== 0) {
            throw new Regression("$what ended in {$outcome->exit}: " . $outcome->excerpt(1200));
        }
    }
}
