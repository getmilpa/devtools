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
use Milpa\DevTools\Tools\PreRelease\Verdict;

require_once \dirname(__DIR__, 3) . '/tools/pre-release/bootstrap.php';
require_once __DIR__ . '/FakeHouse.php';

/** One directory of its own for each test, and a verdict whose lines can be read back. */
trait Workbench
{
    private string $bench = '';

    /** @var list<string> */
    private array $said = [];

    protected function setUp(): void
    {
        $this->bench = Files::temporary('bench');
        $this->said = [];
    }

    protected function tearDown(): void
    {
        Files::remove($this->bench);
    }

    private function verdict(): Verdict
    {
        return new Verdict(function (string $line): void {
            $this->said[] = $line;
        });
    }

    /** One thing broke, it was the one named, and the gate ends as a regression. */
    private static function assertOnlyBroke(string $check, Verdict $verdict): void
    {
        self::assertSame([$check], array_keys($verdict->regressions()), implode("\n", $verdict->regressions()));
        self::assertSame([], $verdict->gaps());
        self::assertSame(1, $verdict->close());
    }

    private static function assertClean(Verdict $verdict): void
    {
        self::assertSame([], $verdict->regressions());
        self::assertSame([], $verdict->gaps());
        self::assertSame(0, $verdict->close());
    }

    /** @param array<string, string> $files */
    private function repository(string $name, array $files): string
    {
        $root = $this->bench . '/' . $name;
        foreach ($files as $file => $text) {
            if (!is_dir(\dirname("$root/$file"))) {
                mkdir(\dirname("$root/$file"), 0777, true);
            }
            Files::write("$root/$file", $text);
        }
        $git = 'git -c user.name=Bench -c user.email=bench@example.invalid -c commit.gpgsign=false -c core.hooksPath=/dev/null -C ' . escapeshellarg($root);
        exec("git init -q " . escapeshellarg($root) . " && $git add -A && $git commit -qm bench 2>&1", $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));

        return $root;
    }
}
