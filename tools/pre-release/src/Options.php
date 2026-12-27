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

/** The arguments of one script: `--name=value` and `--flag`. Anything it does not know stops it. */
final readonly class Options
{
    /** @param array<string, string|true> $given */
    private function __construct(private array $given)
    {
    }

    /**
     * Read the arguments of a script, or stop.
     *
     * @param list<string> $argv
     * @param list<string> $required
     * @param list<string> $optional
     * @param list<string> $flags
     */
    public static function parse(array $argv, array $required, array $optional, array $flags): self
    {
        $given = [];
        foreach (\array_slice($argv, 1) as $argument) {
            [$name, $value] = self::split($argument);
            if (isset($given[$name])) {
                throw new Incomplete("--$name is given twice.");
            }
            if (\in_array($name, $flags, true)) {
                $given[$name] = $value === null ? true : throw new Incomplete("--$name takes no value.");
            } elseif (\in_array($name, [...$required, ...$optional], true)) {
                $given[$name] = $value ?? '';
            } else {
                throw new Incomplete("There is no option --$name.");
            }
        }
        foreach ($required as $name) {
            if (($given[$name] ?? '') === '') {
                throw new Incomplete("--$name is required.");
            }
        }

        return new self($given);
    }

    /** @return array{string, ?string} */
    private static function split(string $argument): array
    {
        if (preg_match('/^--([a-z][a-z-]*)(?:=(.*))?$/sD', $argument, $m) !== 1) {
            throw new Incomplete("«{$argument}» is not an option. Write --name=value.");
        }

        return [$m[1], $m[2] ?? null];
    }

    /** A required value. */
    public function value(string $name): string
    {
        return $this->optional($name) ?? throw new Incomplete("--$name is required.");
    }

    /** A value that may be absent. */
    public function optional(string $name): ?string
    {
        $value = $this->given[$name] ?? '';

        return \is_string($value) && $value !== '' ? $value : null;
    }

    /** Whether a flag was given. */
    public function flag(string $name): bool
    {
        return isset($this->given[$name]);
    }
}
