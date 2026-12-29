<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Test;

use Milpa\DevTools\Support\ProcessRunner;

/** Run both ordinary and baseline suites with the same cache isolation and house-write witness.
 *
 * @internal
 */
final class PhpUnitRun
{
    private const MAX_OUTPUT = 12000;

    /** The caller resolves and authorizes the optional selector before allocating the cache.
     *
     * @param array<string,mixed> $input
     *
     * @return array{array{exit:int,output:string},string,list<string>|null}
     */
    public static function execute(
        ProcessRunner $runner,
        HouseWrites $witness,
        string $root,
        array $input,
        ?string $path = null,
        ?string $junit = null,
    ): array {
        // PHPUnit creates a cache directory even with the result cache off. Keep it outside
        // the house and clean it up before measuring the run's lasting writes (0523).
        $cache = TemporaryCache::create();
        try {
            $filter = is_string($input['filter'] ?? null) ? trim($input['filter']) : '';
            $timeout = is_int($input['timeout'] ?? null) ? $input['timeout'] : 300;
            $command = [
                PHP_BINARY, $root . '/vendor/bin/phpunit', '--colors=never', '--do-not-cache-result', '--fail-on-empty-test-suite', '--cache-directory', $cache,
                ...($junit === null ? [] : ['--log-junit', $junit]),
                ...($filter === '' ? [] : ['--filter', $filter]),
                ...($path === null ? [] : [$path]),
            ];
            $before = $witness->digest($root);
            $result = $runner->run($command, $root, max(1, min(3600, $timeout)));
        } finally {
            TemporaryCache::remove($cache);
        }
        return [$result, implode(' ', $command), $witness->between($before, $witness->digest($root))];
    }

    /** Keep the end of the output, where the summary and failures live. */
    public static function trim(string $output): string
    {
        return strlen($output) <= self::MAX_OUTPUT ? $output
            : '[…output trimmed, keeping the last ' . self::MAX_OUTPUT . " characters…]\n" . substr($output, -self::MAX_OUTPUT);
    }
}
