<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Doctor;

use Milpa\DevTools\Support\ProcessRunner;

/** Shared command runner and post-install boot check for repair and update.
 *
 * @internal
 */
final class DoctorCommand
{
    /** Preserve the injected command seam, including its line-oriented transcript.
     * @return \Closure(string): array{int,list<string>}
     */
    public static function runner(string $root): \Closure
    {
        $runner = new ProcessRunner();
        return static function (string $command) use ($root, $runner): array {
            $timeout = str_starts_with($command, 'composer ') ? 180 : 60;
            $result = $runner->run(['sh', '-c', $command], $root, $timeout);
            return [$result['exit'], $result['output'] === '' ? [] : (preg_split('/\R/', rtrim($result['output'], "\r\n")) ?: [])];
        };
    }

    /** Installation and boot are separate observations. Report both, including the way back.
     *
     * @param callable(string):array{int,list<string>} $run
     * @param array<string,mixed>                      $installed
     *
     * @return array<string,mixed>
     */
    public static function checkBoot(callable $run, array $installed, string $error, string $hint): array
    {
        [$exit, $lines] = $run(escapeshellarg(PHP_BINARY) . ' bin/coa doctor');
        return ['ok' => $exit === 0, ...$installed, 'boots' => $exit === 0] + ($exit === 0 ? [] : [
            'error' => $error, 'boot_error' => implode("\n", array_slice($lines, -12)), 'hint' => $hint,
        ]);
    }
}
