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
use Milpa\DevTools\Tools\PreRelease\Outcome;
use Milpa\DevTools\Tools\PreRelease\Process;
use Milpa\DevTools\Tools\PreRelease\Train;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** Each step must have a reproducible reason and a prefix that can be tried in a fresh house. */
final class AReleaseTrainTest extends TestCase
{
    use Workbench;

    /** @param array<string, mixed> $extra */
    private function sibling(string $name, array $extra = [], ?string $version = '1.0.0', ?string $directory = null): void
    {
        $root = $this->bench . '/' . ($directory ?? $name);
        mkdir("$root/.github", 0777, true);
        Files::write("$root/composer.json", json_encode(['name' => "milpa/$name"] + $extra, \JSON_THROW_ON_ERROR));
        if ($version !== null) {
            Files::write("$root/.github/.release-please-manifest.json", json_encode(['.' => $version], \JSON_THROW_ON_ERROR));
        }
    }

    private function command(string ...$args): Outcome
    {
        return Process::run([\PHP_BINARY, \dirname(__DIR__, 3) . '/tools/pre-release/plan-train.php', '--siblings=.', ...$args], $this->bench);
    }

    /** @return array<string, mixed> */
    private function plan(int $expected, string ...$args): array
    {
        $lines = [];
        $exit = Train::main(['plan-train', '--siblings=' . $this->bench, '--json', ...$args], static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        self::assertCount(1, $lines);
        self::assertSame($expected, $exit, $lines[0]);

        return json_decode($lines[0], true, flags: \JSON_THROW_ON_ERROR);
    }

    private function http(string $range = '>=0.6 <1.0', string $runtime = '0.20.1'): void
    {
        $this->sibling('runtime', ['require' => ['milpa/http' => $range]], $runtime);
        $this->sibling('http', ['conflict' => ['milpa/runtime' => '<0.20.1']], '0.8.2', 'getmilpa-http');
    }

    public function testConflictOrdersTheRealBridgeAndEveryPrefixIsExplained(): void
    {
        $this->http();
        $first = $this->command('--changed=milpa/http,milpa/runtime', '--published=milpa/http=0.8.1', '--published=milpa/runtime=0.20.0', '--json');
        self::assertSame(0, $first->exit, $first->err . $first->out);
        $second = $this->command('--json', '--published', 'milpa/runtime=0.20.0', '--changed', 'runtime', '--changed', 'http', '--published', 'milpa/http=0.8.1');
        self::assertSame($first->out, $second->out);
        $result = json_decode($first->out, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([['milpa/runtime'], ['milpa/http']], $result['levels']);
        self::assertSame([['milpa/runtime'], ['milpa/runtime', 'milpa/http']], array_column($result['prefixes'], 'packages'));
        self::assertSame([true, true], array_column($result['prefixes'], 'installable'));
        self::assertSame('conflict', $result['edges'][0]['kind']);
        self::assertSame('<0.20.1', $result['edges'][0]['constraint']);
        self::assertSame('milpa/runtime', $result['edges'][0]['before']);
        self::assertSame('milpa/http', $result['edges'][0]['after']);
        self::assertStringNotContainsString($this->bench, $first->out);
    }

    public function testTheFirstPrefixIsConditionalUntilTheEarlierHttpIsKnown(): void
    {
        $this->http();
        $plan = $this->plan(0, '--changed=runtime,http');
        self::assertSame([['milpa/runtime'], ['milpa/http']], $plan['levels']);
        self::assertSame([null, true], array_column($plan['prefixes'], 'installable'));
        self::assertStringContainsString('milpa/http >=0.6 <1.0', $plan['prefixes'][0]['conditions'][0]);
        $human = $this->command('--changed=runtime,http');
        self::assertSame(0, $human->exit, $human->out);
        self::assertStringContainsString('conditional', $human->out);
        self::assertStringContainsString('installable', $human->out);
        self::assertStringContainsString('conflict', $human->out);
    }

    public function testWhenBothBridgesAreNeededTheCycleCannotBeWishedAway(): void
    {
        $this->http('>=0.8.2 <1.0');
        $plan = $this->plan(1, '--changed=http,runtime');
        self::assertSame([['milpa/http', 'milpa/runtime']], $plan['cycles']);
        self::assertSame([], $plan['prefixes']);
        $human = $this->command('--changed=http,runtime');
        self::assertSame(1, $human->exit);
        self::assertStringContainsString('compatibility', $human->out);
        self::assertStringContainsString('milpa/http', $human->out);
    }

    public function testAnIncompatibleFinalPairCannotGetAGreenOrder(): void
    {
        $this->http(runtime: '0.20.0');
        $plan = $this->plan(1, '--changed=runtime,http');
        self::assertStringContainsString('milpa/runtime 0.20.0', $plan['incompatible'][0]);
        self::assertContains('milpa/http', $plan['blocked']);
        self::assertNotContains('milpa/http', array_merge(...$plan['levels']));
    }

    public function testOnlyTheCycleMembersNeedACutAndTheIndependentPrefixSurvives(): void
    {
        $this->sibling('a', ['require' => ['milpa/b' => '*']]);
        $this->sibling('b', ['require-dev' => ['milpa/a' => '^1']]);
        $this->sibling('downstream', ['require' => ['milpa/a' => '~1.0']]);
        $this->sibling('other');
        $all = '--changed=other,downstream,b,a';
        $plan = $this->plan(1, $all);
        self::assertSame([['milpa/a', 'milpa/b']], $plan['cycles']);
        self::assertSame(['milpa/a', 'milpa/b', 'milpa/downstream'], $plan['blocked']);
        self::assertSame([['milpa/other']], $plan['levels']);
        self::assertSame(['milpa/other'], $plan['prefixes'][0]['packages']);
        $production = $this->plan(0, $all, '--production-only');
        self::assertSame([['milpa/b', 'milpa/other'], ['milpa/a'], ['milpa/downstream']], $production['levels']);
        self::assertSame([true, true, true, true], array_column($production['prefixes'], 'installable'));
        self::assertSame([], $production['cycles']);
    }

    public function testConflictsWithFutureVersionsDoNotAddAFalsePrerequisite(): void
    {
        $this->sibling('bridge', ['conflict' => ['milpa/core' => '>=3.0.0']]);
        $this->sibling('core', ['version' => 'v2.1.0'], null);
        $plan = $this->plan(0, '--changed=bridge,core');
        self::assertSame([['milpa/bridge', 'milpa/core']], $plan['levels']);
        self::assertSame([], $plan['edges']);
        self::assertSame('2.1.0', $plan['versions']['milpa/core']);
    }

    public function testTheExactPublishedVersionCanExposeAnOtherwiseConditionalCycle(): void
    {
        $this->http();
        $plan = $this->plan(1, '--changed=http,runtime', '--published=http=0.5.0', '--published=runtime=0.20.0');
        self::assertSame([['milpa/http', 'milpa/runtime']], $plan['cycles']);
    }

    public function testALinkWithAnUnknownVersionCannotCertifyAPrefix(): void
    {
        $this->sibling('a', ['require' => ['milpa/b' => '^1 || ^2']]);
        $this->sibling('b', [], null);
        $plan = $this->plan(0, '--changed=a,b');
        self::assertSame([['milpa/b'], ['milpa/a']], $plan['levels']);
        self::assertSame([true, null], array_column($plan['prefixes'], 'installable'));
        self::assertStringContainsString('candidate', $plan['prefixes'][1]['conditions'][0]);
    }

    public function testRequirementsRejectAnImpossibleTargetEvenIfTheOldVersionWorks(): void
    {
        $this->sibling('a', ['require' => ['milpa/b' => '^1 || ^2']]);
        $this->sibling('b', [], '3.0.0');
        $plan = $this->plan(1, '--changed=a,b', '--published=b=1.4.2');
        self::assertSame(['milpa/a'], $plan['blocked']);
        self::assertSame([['milpa/b']], $plan['levels']);
        self::assertStringContainsString('milpa/b 3.0.0', $plan['incompatible'][0]);
    }

    public function testSeparateCyclesAreReportedSeparatelyEvenWithAnEdgeBetweenThem(): void
    {
        $this->sibling('a', ['require' => ['milpa/b' => '*', 'milpa/c' => '*']]);
        $this->sibling('b', ['require' => ['milpa/a' => '*']]);
        $this->sibling('c', ['require' => ['milpa/d' => '*']]);
        $this->sibling('d', ['require' => ['milpa/e' => '*']]);
        $this->sibling('e', ['require' => ['milpa/c' => '*']]);
        $this->sibling('f', ['require-dev' => ['milpa/f' => '*']]);
        $plan = $this->plan(1, '--changed=a,b,c,d,e,f');
        self::assertSame([['milpa/a', 'milpa/b'], ['milpa/c', 'milpa/d', 'milpa/e'], ['milpa/f']], $plan['cycles']);
        self::assertSame([], $plan['levels']);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badInputs(): iterable
    {
        yield 'empty' => [[], '--changed is required'];
        yield 'no checkout' => [['--changed=no-such-package'], 'Missing siblings'];
        yield 'twice' => [['--changed=a,milpa/a'], 'Duplicate changed'];
        yield 'empty element' => [['--changed=a,'], 'name'];
        yield 'duplicate manifest' => [['--changed=b'], 'Several siblings'];
        yield 'unknown prior' => [['--changed=a', '--published=b=1.0.0'], 'Unknown'];
        yield 'duplicate prior' => [['--changed=a', '--published=a=1.0.0', '--published=milpa/a=1.0.0'], 'duplicate'];
        yield 'inexact prior' => [['--changed=a', '--published=a=^1.0'], 'exact version'];
        yield 'malformed dependency' => [['--changed=c'], 'invalid require link'];
        yield 'malformed section' => [['--changed=d'], 'invalid conflict section'];
        yield 'invalid range' => [['--changed=a,e'], 'constraint'];
        yield 'no directory' => [['--changed=a', '--unknown=..'], 'no option'];
    }

    /** @param list<string> $args */
    #[DataProvider('badInputs')]
    public function testIncompleteInputsDoNotPrintAnEmptySuccessfulPlan(array $args, string $reason): void
    {
        $this->sibling('a');
        $this->sibling('b');
        $this->sibling('b', directory: 'duplicate');
        $this->sibling('c', ['require' => ['milpa/a' => []]]);
        $this->sibling('d', ['conflict' => 'none']);
        $this->sibling('e', ['require' => ['milpa/a' => 'maybe!']]);
        $plan = $this->plan(2, ...$args);
        self::assertStringContainsString($reason, $plan['error']);
        self::assertArrayNotHasKey('prefixes', $plan);
    }

    public function testMissingRootFailsBeforePlanning(): void
    {
        $result = $this->command('--changed=missing');
        self::assertSame(2, $result->exit);
        self::assertStringContainsString('INCOMPLETE', $result->out);
        $result = Process::run([\PHP_BINARY, \dirname(__DIR__, 3) . '/tools/pre-release/plan-train.php', '--siblings=absent', '--changed=a'], $this->bench);
        self::assertSame(2, $result->exit);
        self::assertStringContainsString('Cannot read --siblings', $result->out);
    }

    public function testReciprocalConflictsCanBeDischargedWithAnActualCompatibleRelease(): void
    {
        $this->sibling('admin', ['conflict' => ['milpa/app-runtime' => '<0.154.1']], '0.40.2');
        $this->sibling('app-runtime', ['conflict' => ['milpa/admin' => '<0.39']], '0.254.1');
        $changed = '--changed=admin,app-runtime';
        self::assertSame([['milpa/admin', 'milpa/app-runtime']], $this->plan(1, $changed)['cycles']);
        $plan = $this->plan(0, $changed, '--published=admin=0.40.1');
        self::assertSame([['milpa/app-runtime'], ['milpa/admin']], $plan['levels']);
        self::assertSame([true, true], array_column($plan['prefixes'], 'installable'));
    }

    public function testTheHumanReportShowsACompatibilityCutAndThePrefixThatCanProceed(): void
    {
        $this->http();
        $this->sibling('blocked', ['require' => ['milpa/runtime' => '^2']]);
        $this->sibling('self', ['require-dev' => ['milpa/self' => '*']]);
        ob_start();
        try {
            $exit = Train::main(['plan-train', '--siblings=' . $this->bench, '--changed=http,runtime,blocked,self']);
            $report = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(1, $exit);
        self::assertStringContainsString('Level 1: milpa/runtime', $report);
        self::assertStringContainsString('Confirm published', $report);
        self::assertStringContainsString('Prefix (installable): milpa/runtime, milpa/http', $report);
        self::assertStringContainsString('compatibility release first: milpa/self', $report);
        self::assertStringContainsString('incompatible', $report);
        self::assertStringContainsString('Blocked: milpa/blocked, milpa/self', $report);
    }

    public function testAPlannerWithoutTheSiblingDirectoryStopsWithADiagnostic(): void
    {
        $lines = [];
        $exit = Train::main(['plan-train', '--siblings=' . $this->bench . '/missing', '--changed=http'], static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        self::assertSame(2, $exit);
        self::assertSame(['INCOMPLETE: Cannot read --siblings.'], $lines);
    }
}
