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
    /**
     * @param array<string, string|true>  $given
     * @param array<string, list<string>> $lists
     */
    private function __construct(private array $given, private array $lists)
    {
    }

    /**
     * Reads CLI arguments from `$_SERVER['argv']` so static analysis stays portable across PHP 8.3–8.5.
     *
     * @return list<string>
     */
    public static function argv(): array
    {
        $raw = $_SERVER['argv'] ?? [];

        return \is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
    }

    /**
     * Read the arguments of a script, or stop.
     *
     * @param list<string> $argv
     * @param list<string> $required
     * @param list<string> $optional
     * @param list<string> $flags
     * @param list<string> $repeatable
     */
    public static function parse(array $argv, array $required, array $optional, array $flags, array $repeatable = []): self
    {
        $given = [];
        $lists = [];
        for ($i = 1; $i < \count($argv); ++$i) {
            [$name, $value] = self::split($argv[$i]);
            if (\in_array($name, $repeatable, true)) {
                if ($value === null) {
                    ++$i;
                    $value = $argv[$i] ?? '';
                }
                $lists[$name][] = self::entry($name, $value);
                continue;
            }
            $given[$name] = match (true) {
                isset($given[$name]) => throw new Incomplete("--$name is given twice."),
                \in_array($name, $flags, true) => $value === null ? true : throw new Incomplete("--$name takes no value."),
                \in_array($name, [...$required, ...$optional], true) => $value ?? '',
                default => throw new Incomplete("There is no option --$name."),
            };
        }
        foreach ($required as $name) {
            if (($given[$name] ?? '') === '') {
                throw new Incomplete("--$name is required.");
            }
        }

        return new self($given, $lists);
    }

    /**
     * Every occurrence of a repeatable option in command line order.
     *
     * @return list<string>
     */
    public function values(string $name): array
    {
        return $this->lists[$name] ?? [];
    }

    private static function entry(string $name, string $entry): string
    {
        if ($entry === '' || str_starts_with($entry, '--')) {
            throw new Incomplete("--$name needs a value.");
        }

        return $entry;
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
