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

use Composer\Semver\Semver;

/** One local, read-only planner. Its output is independent of checkout paths and argument order. */
final class Train
{
    /**
     * Emit a complete graph or a diagnostic. Both formats share the same exit codes.
     *
     * @param list<string>                  $argv
     * @param null|(\Closure(string): void) $say
     */
    public static function main(array $argv, ?\Closure $say = null): int
    {
        $say ??= static function (string $text): void {
            echo $text, \PHP_EOL;
        };
        try {
            $options = Options::parse($argv, ['siblings'], [], ['json', 'production-only'], ['changed', 'published']);
            if (!class_exists(Semver::class)) {
                throw new Incomplete('Run composer install in devtools to load composer/semver.');
            }
            $plan = (new TrainGraph(TrainInput::read($options)))->plan();
            $code = $plan['blocked'] === [] ? Verdict::PASS : Verdict::REGRESSION;
        } catch (\Throwable $error) {
            $plan = ['error' => $error->getMessage()];
            $code = Verdict::INCOMPLETE;
        }
        $say(\in_array('--json', $argv, true)
            ? json_encode($plan, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)
            : self::describe($plan));

        return $code;
    }

    /** @param array<string, mixed> $plan */
    private static function describe(array $plan): string
    {
        if (isset($plan['error'])) {
            return 'INCOMPLETE: ' . $plan['error'];
        }
        $lines = ['Release train (' . $plan['scope'] . ')'];
        foreach ($plan['edges'] as $link) {
            $lines[] = "$link[before] -> $link[after] ($link[kind] $link[constraint])";
        }
        foreach ($plan['levels'] as $index => $names) {
            $lines[] = 'Level ' . ($index + 1) . ': ' . implode(', ', $names);
        }
        foreach ($plan['prefixes'] as $prefix) {
            $state = $prefix['installable'] ? 'installable' : 'conditional';
            $lines[] = "Prefix ($state): " . implode(', ', $prefix['packages']);
            foreach ($prefix['conditions'] as $condition) {
                $lines[] = "  $condition";
            }
        }
        foreach ($plan['cycles'] as $cycle) {
            $lines[] = 'Cycle, make a compatibility release first: ' . implode(', ', $cycle);
        }
        array_push($lines, ...$plan['incompatible']);
        if ($plan['blocked'] !== []) {
            $lines[] = 'Blocked: ' . implode(', ', $plan['blocked']);
        }
        $lines[] = 'Prove every prefix with fresh-house.php before tagging. Composer checks the full application.';

        return implode("\n", $lines);
    }
}
