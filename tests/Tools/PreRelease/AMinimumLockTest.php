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

namespace Milpa\DevTools\Tests\Tools\PreRelease;

use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\FreshHouse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** Observe the solver invocation even when a published template happens to carry a lock. */
final class AMinimumLockTest extends TestCase
{
    use Workbench;

    private const COMPOSER = <<<'PHP'
        <?php
        if ($argv[1] === 'create-project' && in_array('--no-install', $argv, true)) {
            $root = end($argv);
            mkdir("$root/bin", 0777, true);
            mkdir("$root/config");
            foreach (['composer.json', 'bin/coa', 'config/http.php', 'config/operations.php'] as $path) {
                touch("$root/$path");
            }
            file_put_contents("$root/composer.lock", '{"old":true}');
            exit(0);
        }
        if ($argv[1] !== 'update' || file_exists('composer.lock')) {
            echo 'Expected a fresh update, with no lock';
            exit(1);
        }
        $lock = [];
        foreach (['prefer-lowest', 'prefer-stable'] as $flag) {
            if ($flag !== getenv('OMIT')) {
                $lock[$flag] = in_array("--$flag", $argv, true);
            }
        }
        file_put_contents('composer.lock', json_encode($lock));
        PHP;

    /** @return iterable<string, array{string}> */
    public static function omissions(): iterable
    {
        yield 'no flag lost' => ['none'];
        yield 'solver did not confirm lowest' => ['prefer-lowest'];
        yield 'solver did not confirm stable' => ['prefer-stable'];
    }

    #[DataProvider('omissions')]
    public function testTheSolverReceivesNoExistingLockAndConfirmsBothFlags(string $omit): void
    {
        $composer = "$this->bench/composer.php";
        Files::write($composer, self::COMPOSER);
        $verdict = $this->verdict();
        $root = "$this->bench/minimum";
        $verdict->check('minimum lock', static fn (): string => FreshHouse::build(
            $root,
            [],
            true,
            ['OMIT' => $omit],
            [\PHP_BINARY, $composer],
            true,
        )->root);
        if ($omit !== 'none') {
            self::assertSame(2, $verdict->close());
            self::assertSame([], $verdict->regressions());
            self::assertSame(['minimum lock'], array_keys($verdict->gaps()));
            self::assertStringContainsString('does not confirm', $verdict->gaps()['minimum lock']);

            return;
        }
        self::assertClean($verdict);
        self::assertSame(['prefer-lowest' => true, 'prefer-stable' => true], Files::json("$root/composer.lock"));
    }
}
