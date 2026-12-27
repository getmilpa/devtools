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

/** One script of the gate, from its arguments to its exit code. */
final class Gate
{
    /**
     * Read the arguments, run the proof and say the result. Nothing escapes without an exit code.
     *
     * @param list<string>                     $argv
     * @param list<string>                     $required
     * @param list<string>                     $optional
     * @param list<string>                     $flags
     * @param \Closure(Options, Verdict): void $proof
     * @param (\Closure(string): void)|null    $say
     * @param list<string>                     $repeatable
     */
    public static function main(array $argv, array $required, array $optional, array $flags, \Closure $proof, ?\Closure $say = null, array $repeatable = []): int
    {
        $verdict = new Verdict($say ?? static function (string $line): void {
            echo $line, \PHP_EOL;
        });

        // A warning here is a proof reading something that is not there.
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ((error_reporting() & $level) === 0) {
                return false;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            $options = Options::parse($argv, $required, $optional, $flags, $repeatable);
            $proof($options, $verdict);
        } catch (\Throwable $stopped) {
            $verdict->check('the gate', static fn () => throw $stopped);
        } finally {
            restore_error_handler();
        }

        return $verdict->close();
    }
}
