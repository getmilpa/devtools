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

/** Runs a real process and waits for it, with a limit. */
final class Process
{
    /**
     * A process that cannot start or does not end is a gap: it answered nothing that can be judged.
     *
     * @param list<string>          $command
     * @param array<string, string> $environment added to this one's, which never lends its MILPA_* variables
     */
    public static function run(array $command, string $directory, array $environment = [], float $seconds = 120.0, string $input = ''): Outcome
    {
        [$in, $out, $err] = [tmpfile(), tmpfile(), tmpfile()];
        if ($in === false || $out === false || $err === false) {
            throw new Incomplete('No temporary file could be opened.');
        }
        fwrite($in, $input);
        rewind($in);

        $process = is_dir($directory) ? @proc_open($command, [$in, $out, $err], $pipes, $directory, self::environment($environment)) : false;
        if ($process === false) {
            throw new Incomplete("«{$command[0]}» could not be started in $directory.");
        }
        $limit = microtime(true) + $seconds;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $limit) {
                proc_terminate($process, 9);
                proc_close($process);
                throw new Incomplete(\sprintf('«%s» did not finish in %g seconds.', self::name($command), $seconds));
            }
            usleep(5000);
        }
        proc_close($process);

        // The process moved the position these handles share with it.
        rewind($out);
        rewind($err);

        return new Outcome($status['exitcode'], (string) stream_get_contents($out), (string) stream_get_contents($err));
    }

    /**
     * This environment without what belongs to a house of this machine.
     *
     * @param array<string, string> $added
     *
     * @return array<string, string>
     */
    public static function environment(array $added): array
    {
        return $added + array_filter(getenv(), static fn (string $name): bool => !str_starts_with($name, 'MILPA_'), \ARRAY_FILTER_USE_KEY);
    }

    /** @param list<string> $command */
    private static function name(array $command): string
    {
        return implode(' ', \array_slice(array_map(basename(...), $command), 0, 4));
    }
}
