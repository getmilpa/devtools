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

/** A fresh installation and, on regression, its control with all candidates withdrawn together. */
final readonly class Workbench
{
    /**
     * @param array<string, Candidate> $candidates
     * @param list<Candidate>          $control    the common template, unless it is itself being tested
     */
    private function __construct(
        private string $root,
        private array $candidates,
        private array $control,
        private ?string $primary,
        private Options $options,
    ) {
    }

    /**
     * Run the legacy or multi-candidate fresh-house command.
     *
     * @param list<string>                  $argv
     * @param null|(\Closure(string): void) $say
     */
    public static function main(array $argv, ?\Closure $say = null): int
    {
        return Gate::main(
            $argv,
            ['house'],
            ['package', 'profile', 'checkout', 'framework'],
            ['suites', 'no-dev', 'prefer-lowest'],
            self::run(...),
            $say,
            ['candidate'],
        );
    }

    /** Prepare the requested checkouts once, then run the same suites on both sides. */
    private static function run(Options $options, Verdict $verdict): void
    {
        if ($options->flag('suites') && $options->flag('no-dev')) {
            throw new Incomplete('--suites requires the development packages.');
        }
        $work = self::prepare($options);
        $bench = Files::temporary('base');
        try {
            $verdict->compared(static function (Verdict $side, bool $candidate) use ($work, $bench): void {
                $work->prove($candidate ? $work->root : "$bench/house", $candidate, $side);
            });
        } finally {
            Files::remove($bench);
        }
    }

    private static function prepare(Options $options): self
    {
        $rawRoot = $options->value('house');
        $root = $rawRoot === '/' ? '/' : rtrim($rawRoot, '/');
        $primary = null;
        $paths = [];
        if ($options->flag('package') || $options->flag('checkout') || $options->flag('profile')) {
            $primary = $options->value('package');
            $options->value('profile');
            $paths[$primary] = $options->value('checkout');
        }
        $paths = self::paths($options, $paths);
        if (isset($paths['milpa/framework']) && $primary !== 'milpa/framework' && $options->flag('framework')) {
            throw new Incomplete('Specify the template once, as --framework or as a candidate.');
        }

        $candidates = [];
        foreach ($paths as $package => $path) {
            $candidates[$package] = Candidate::fromCheckout($package, $path, "$root-dist");
        }
        $control = isset($paths['milpa/framework']) ? [] : [Candidate::fromCheckout('milpa/framework', $options->value('framework'), "$root-dist")];

        return new self($root, $candidates, $control, $primary, $options);
    }

    /**
     * @param array<string, string> $paths
     *
     * @return array<string, string>
     */
    private static function paths(Options $options, array $paths): array
    {
        foreach ($options->values('candidate') as $pair) {
            $parts = explode('=', $pair, 2);
            if (\count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new Incomplete('Write --candidate milpa/name=directory.');
            }
            if (isset($paths[$parts[0]])) {
                throw new Incomplete("Duplicate candidate $parts[0].");
            }
            $paths[$parts[0]] = $parts[1];
        }
        return $paths !== [] ? $paths : throw new Incomplete('At least one --candidate or --package is required.');
    }

    private function prove(string $root, bool $candidate, Verdict $verdict): void
    {
        $development = !$this->options->flag('no-dev');
        $lowest = $this->options->flag('prefer-lowest');
        $house = null;
        $ready = $verdict->check('a new house', function () use ($root, $candidate, $development, $lowest, &$house): string {
            $local = $candidate ? [...array_values($this->candidates), ...$this->control] : $this->control;
            $house = FreshHouse::build($root, $local, $development, preferLowest: $lowest);
            if ($candidate) {
                if ($this->primary !== null) {
                    FreshHouse::profile($house, $this->primary, $this->options->value('profile'));
                }
                FreshHouse::installTogether($house, array_keys($this->candidates), $development, $lowest);
            }
            $seen = [];
            foreach ($local as $item) {
                $seen[] = $item->package . ' ' . $house->holds($item->package, $item) . ' at ' . $item->commit;
            }
            $mode = $lowest ? ' (lowest stable)' : '';

            return $candidate ? "$root$mode runs " . implode(', ', $seen) : "built without the candidate$mode";
        });
        if ($ready && $house !== null && $this->options->flag('suites')) {
            // PHPStan otherwise writes a shared result cache when several houses run in parallel.
            $scratch = Files::temporary('suites');
            try {
                FreshHouse::suites($house->with(['TMPDIR' => $scratch]), $verdict, $lowest);
            } finally {
                Files::remove($scratch);
            }
        }
    }
}
