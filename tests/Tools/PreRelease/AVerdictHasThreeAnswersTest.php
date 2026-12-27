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
use Milpa\DevTools\Tools\PreRelease\Gate;
use Milpa\DevTools\Tools\PreRelease\Incomplete;
use Milpa\DevTools\Tools\PreRelease\Options;
use Milpa\DevTools\Tools\PreRelease\Outcome;
use Milpa\DevTools\Tools\PreRelease\Process;
use Milpa\DevTools\Tools\PreRelease\Regression;
use Milpa\DevTools\Tools\PreRelease\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** 0 is proven, 1 is broken by the candidate, 2 is not known; nothing else, and never 0 for the last two. */
final class AVerdictHasThreeAnswersTest extends TestCase
{
    use Workbench;

    public function testItPassesWhenSomethingWasProvenAndNothingBroke(): void
    {
        $verdict = $this->verdict();
        self::assertTrue($verdict->check('a', static fn (): string => 'seen'));
        self::assertSame(0, $verdict->close());
        self::assertSame(['ok    a: seen', 'PASS: 1 proven.'], $this->said);
    }

    public function testNothingProvenIsNotAPass(): void
    {
        self::assertSame(2, $this->verdict()->close());
    }

    public function testARegressionDoesNotHideTheNextOne(): void
    {
        $verdict = $this->verdict();
        self::assertFalse($verdict->check('a', static fn () => throw new Regression('first')));
        $verdict->check('b', static fn () => throw new Regression('second'));
        self::assertSame(['a' => 'first', 'b' => 'second'], $verdict->regressions());
        self::assertSame(1, $verdict->close());
    }

    public function testAnythingElseThrownIsAGapAndNeverAPass(): void
    {
        foreach ([new Incomplete('no network'), new \LogicException('oops'), new \TypeError('null')] as $thrown) {
            $verdict = $this->verdict();
            $verdict->check('a', static fn (): string => 'seen');
            self::assertFalse($verdict->check('b', static fn () => throw $thrown));
            self::assertSame(['b' => $thrown->getMessage()], $verdict->gaps());
            self::assertSame(2, $verdict->close());
        }
    }

    public function testAProvenRegressionOutweighsAGap(): void
    {
        $verdict = $this->verdict();
        $verdict->check('a', static fn () => throw new Regression('broken'));
        $verdict->check('b', static fn () => throw new Incomplete('no network'));
        self::assertSame(1, $verdict->close());
    }

    public function testWhatAlsoBreaksWithoutTheCandidateProvesNothingAboutIt(): void
    {
        $runs = [];
        $verdict = $this->verdict();
        $verdict->compared(static function (Verdict $verdict, bool $candidate) use (&$runs): void {
            $runs[] = $candidate;
            $verdict->check('both', static fn () => throw new Regression('red'));
        });
        self::assertSame([true, false], $runs);
        self::assertSame([], $verdict->regressions());
        self::assertSame(2, $verdict->close());
    }

    public function testWhatOnlyBreaksWithTheCandidateIsItsRegression(): void
    {
        $verdict = $this->verdict();
        $verdict->compared(static function (Verdict $verdict, bool $candidate): void {
            $verdict->check('mine', static fn (): string => $candidate ? throw new Regression('red') : 'green');
        });
        self::assertSame(['mine' => 'red'], $verdict->regressions());
        self::assertSame(1, $verdict->close());
    }

    public function testAComparisonThatCouldNotReachTheCheckDecidesNothing(): void
    {
        $verdict = $this->verdict();
        $verdict->compared(static function (Verdict $verdict, bool $candidate): void {
            if (!$candidate) {
                $verdict->check('network', static fn () => throw new Incomplete('down'));

                return;
            }
            $verdict->check('mine', static fn () => throw new Regression('red'));
        });
        self::assertSame(2, $verdict->close());
    }

    public function testNothingIsComparedWhenNothingBroke(): void
    {
        $runs = 0;
        $verdict = $this->verdict();
        $verdict->compared(static function (Verdict $verdict) use (&$runs): void {
            ++$runs;
            $verdict->check('a', static fn (): string => 'seen');
        });
        self::assertSame(1, $runs);
        self::assertSame(0, $verdict->close());
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function unusableArguments(): iterable
    {
        yield 'one is missing' => [['x', '--package=milpa/a'], '--house is required'];
        yield 'one is empty' => [['x', '--package=milpa/a', '--house='], '--house is required'];
        yield 'one is unknown' => [['x', '--package=milpa/a', '--house=h', '--hose=h'], '--hose'];
        yield 'one is not an option' => [['x', '--package=milpa/a', '--house=h', 'h'], '«h»'];
        yield 'a flag with a value' => [['x', '--package=milpa/a', '--house=h', '--no-dev=no'], '--no-dev'];
        yield 'one is given twice' => [['x', '--package=milpa/a', '--house=h', '--house=i'], '--house'];
    }

    /** @param list<string> $argv */
    #[DataProvider('unusableArguments')]
    public function testUnusableArgumentsRunNothing(array $argv, string $names): void
    {
        $ran = false;
        $exit = Gate::main($argv, ['package', 'house'], ['stack'], ['no-dev'], static function () use (&$ran): void {
            $ran = true;
        }, function (string $line): void {
            $this->said[] = $line;
        });
        self::assertSame(2, $exit);
        self::assertFalse($ran);
        self::assertStringContainsString($names, implode("\n", $this->said));
    }

    public function testArgumentsReachTheProof(): void
    {
        $exit = Gate::main(['x', '--package=milpa/a', '--house=h=1', '--no-dev'], ['package', 'house'], ['stack'], ['no-dev'], static function (Options $options, Verdict $verdict): void {
            self::assertSame(['milpa/a', 'h=1', null, true], [$options->value('package'), $options->value('house'), $options->optional('stack'), $options->flag('no-dev')]);
            $verdict->check('a', static fn (): string => 'seen');
        }, static function (): void {
        });
        self::assertSame(0, $exit);
    }

    public function testAWarningIsAGapAndNotAPass(): void
    {
        // PHPUnit keeps warnings for itself; the gate runs without it.
        $level = error_reporting(\E_ALL);
        $exit = Gate::main(['x'], [], [], [], static function (Options $options, Verdict $verdict): void {
            $verdict->check('a', static fn (): string => 'seen');
            $verdict->check('b', static fn (): string => (string) file_get_contents('/no/such/file'));
        }, function (string $line): void {
            $this->said[] = $line;
        });
        error_reporting($level);
        self::assertSame(2, $exit);
        self::assertStringContainsString('/no/such/file', implode("\n", $this->said));
    }

    public function testAProcessIsReadWhole(): void
    {
        $code = 'fwrite(STDERR, str_repeat("e", 200000)); echo getenv("RC"), getcwd(), stream_get_contents(STDIN), str_repeat("o", 200000); exit(7);';
        $outcome = Process::run([\PHP_BINARY, '-r', $code], $this->bench, ['RC' => 'env '], 20.0, 'in');
        self::assertSame(7, $outcome->exit);
        self::assertSame('env ' . realpath($this->bench) . 'in' . str_repeat('o', 200000), $outcome->out);
        self::assertSame(200000, \strlen($outcome->err));
    }

    public function testAnExcerptKeepsBothEnds(): void
    {
        self::assertSame('(no output)', (new Outcome(0, " \n", ''))->excerpt());
        self::assertSame('out err', (new Outcome(0, "out\n", "\n err"))->excerpt());
        self::assertSame('aaaa […] bbbb', (new Outcome(1, str_repeat('a', 50), str_repeat('b', 50)))->excerpt(8));
    }

    public function testAProcessThatDoesNotEndIsAGap(): void
    {
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('did not finish');
        Process::run([\PHP_BINARY, '-r', 'sleep(20);'], $this->bench, [], 0.3);
    }

    public function testAProgramThatIsNotThereIsAGap(): void
    {
        $this->expectException(Incomplete::class);
        Process::run(['no-such-program-here'], $this->bench);
    }

    public function testTheVariablesOfThisMachinesHouseDoNotReachTheOther(): void
    {
        putenv('MILPA_TOKEN=mine');
        try {
            $outcome = Process::run([\PHP_BINARY, '-r', 'var_dump(getenv("MILPA_TOKEN"));'], $this->bench);
        } finally {
            putenv('MILPA_TOKEN');
        }
        self::assertSame("bool(false)\n", $outcome->out);
    }

    public function testFilesAreComparedCopiedAndRemovedWithoutFollowingLinks(): void
    {
        mkdir($this->bench . '/a/b', 0777, true);
        mkdir($this->bench . '/outside');
        Files::write($this->bench . '/outside/kept', 'kept');
        Files::write($this->bench . '/a/b/run', '#!');
        chmod($this->bench . '/a/b/run', 0755);
        Files::write($this->bench . '/a/c', 'c');
        symlink($this->bench . '/outside', $this->bench . '/a/link');

        Files::copy($this->bench . '/a', $this->bench . '/z');
        self::assertSame(['b/run', 'c', 'link'], array_keys(Files::hashes($this->bench . '/a')));
        self::assertSame(Files::hashes($this->bench . '/a'), Files::hashes($this->bench . '/z'));
        self::assertSame(['c', 'link'], array_keys(Files::hashes($this->bench . '/a', ['b'])));
        self::assertTrue(is_executable($this->bench . '/z/b/run'));

        Files::remove($this->bench . '/a');
        self::assertFileDoesNotExist($this->bench . '/a');
        self::assertSame('kept', file_get_contents($this->bench . '/outside/kept'));
    }

    public function testAFileThatIsNotJsonIsAGap(): void
    {
        Files::write($this->bench . '/x.json', '{');
        foreach (['x.json', 'absent.json'] as $file) {
            try {
                Files::json($this->bench . '/' . $file);
                self::fail($file);
            } catch (Incomplete $gap) {
                self::assertStringContainsString($file, $gap->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        foreach (['dist-hygiene', 'fresh-house', 'compose-stack', 'surface-cli-proof', 'footprint-budget', 'continuity'] as $script) {
            yield $script => [$script];
        }
    }

    #[DataProvider('scripts')]
    public function testEachScriptEndsInTwoWithoutWhatItNeeds(string $script): void
    {
        $file = \dirname(__DIR__, 3) . "/tools/pre-release/$script.php";
        $bare = Process::run([\PHP_BINARY, $file], $this->bench);
        self::assertSame(2, $bare->exit, $bare->out . $bare->err);
        self::assertStringContainsString('is required', $bare->out);

        $absent = array_map(fn (string $name): string => "--$name=" . $this->bench . '/absent', ['checkout', 'framework', 'house']);
        $wanted = match ($script) {
            'dist-hygiene' => [$absent[0]],
            'fresh-house' => [...$absent, '--profile=capability'],
            'compose-stack' => [$absent[0], $absent[1], '--profile=capability'],
            default => [$absent[2]],
        };
        $missing = Process::run([\PHP_BINARY, $file, '--package=milpa/forms', ...$wanted], $this->bench);
        self::assertSame(2, $missing->exit, $missing->out . $missing->err);
        self::assertStringContainsString('absent', $missing->out);
    }

    public function testAnEarlierFailureOnTheControlCannotProveALaterRegression(): void
    {
        $verdict = $this->verdict();
        $verdict->compared(static function (Verdict $side, bool $candidate): void {
            if ($side->check('build', static fn (): string => $candidate ? 'installed' : throw new Regression('solver failed'))) {
                $side->check('test', static fn () => throw new Regression('failed'));
            }
        });

        self::assertSame([], $verdict->regressions());
        self::assertSame(2, $verdict->close());
    }
}
