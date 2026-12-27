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

use Milpa\DevTools\Tools\PreRelease\ReleaseReview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';
require_once __DIR__ . '/ReleaseEvidence.php';

final class OnlyTheVerifiedCommitCanBeSignedTest extends TestCase
{
    private function review(ReleaseEvidence $evidence, int $expected, string ...$options): string
    {
        $lines = [];
        $args = $options === [] ? ['--sha=' . ReleaseEvidence::SHA] : $options;
        $code = ReleaseReview::main(
            ['review', '--repository=' . $evidence->repo, ...$args],
            $evidence->read(...),
            999,
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );
        $text = implode("\n", $lines);
        self::assertSame($expected, $code, $text);

        return $text;
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function profiles(): iterable
    {
        yield 'capability' => ['getmilpa/devtools', 'capability', 6];
        yield 'core' => ['getmilpa/http', 'core', 9];
        yield 'template' => ['getmilpa/framework', 'core', 9];
    }

    #[DataProvider('profiles')]
    public function testEveryJobIsIndividuallyNecessary(string $repo, string $profile, int $number): void
    {
        $evidence = new ReleaseEvidence($repo, $profile);
        $report = $this->review($evidence, 0);
        self::assertStringContainsString(ReleaseEvidence::SHA, $report);
        self::assertSame($evidence->reads[0], $evidence->reads[4]);
        self::assertStringEndsWith('/commits/refs/heads/main', $evidence->reads[0]);
        for ($i = 0; $i < $number; ++$i) {
            $one = new ReleaseEvidence($repo, $profile);
            $name = $one->jobs[$i]['name'];
            self::assertStringContainsString($name, $report);
            unset($one->jobs[$i]);
            self::assertStringContainsString($name, $this->review($one, 2));
        }
    }

    public function testThePostPublicationGuardResolvesTheExactTagBothTimes(): void
    {
        $evidence = new ReleaseEvidence();
        $this->review($evidence, 0, '--tag=v1.2.3');
        self::assertStringEndsWith('/commits/refs/tags/v1.2.3', $evidence->reads[0]);
        self::assertSame($evidence->reads[0], $evidence->reads[4]);
    }

    public function testOnlyTheExactCurrentRunAndReleaseEventsAreExemptFromWaiting(): void
    {
        $evidence = new ReleaseEvidence();
        $evidence->runs[] = ['id' => 999, 'event' => 'workflow_dispatch', 'status' => 'in_progress'];
        $evidence->runs[] = ['id' => 998, 'event' => 'release', 'status' => 'in_progress'];
        $evidence->jobs[] = ['name' => 'quality', 'status' => 'in_progress', 'details_url' => 'https://github.com/getmilpa/devtools/actions/runs/999/job/1'];
        $this->review($evidence, 0);
        $evidence->runs[3]['id'] = 997;
        $this->review($evidence, 2);
    }

    public function testALaterDispatchCannotBorrowJobsFromAnOlderGreenRun(): void
    {
        $evidence = new ReleaseEvidence();
        $evidence->runs[] = ['id' => 103, 'check_suite_id' => 303] + $evidence->runs[2];
        $this->review($evidence, 2);
        $evidence->runs = array_reverse($evidence->runs);
        $this->review($evidence, 2);
        $evidence->runs[0]['conclusion'] = 'failure';
        $this->review($evidence, 1);
    }

    /** @return iterable<string, array{\Closure(ReleaseEvidence): mixed, int}> */
    public static function faults(): iterable
    {
        yield 'wrong candidate' => [static fn ($e) => $e->tip = str_repeat('1', 40), 2];
        yield 'bad sha' => [static fn ($e) => $e->tip = '123', 2];
        yield 'main moved' => [static fn ($e) => $e->end = str_repeat('2', 40), 2];
        yield 'caller does not pin' => [static fn ($e) => $e->caller = preg_replace('/@[0-9a-f]{40}/', '@main', $e->caller), 2];
        yield 'wrong package' => [static fn ($e) => $e->caller = str_replace('package: milpa/devtools', 'package: milpa/something', $e->caller), 2];
        yield 'wrong profile' => [static fn ($e) => $e->caller = str_replace('capability', 'unknown', $e->caller), 2];
        yield 'no workflow runs' => [static fn ($e) => $e->runs = [], 2];
        yield 'no jobs' => [static fn ($e) => $e->jobs = [], 2];
        yield 'partial runs' => [static fn ($e) => ++$e->moreRuns, 2];
        yield 'partial checks' => [static fn ($e) => ++$e->moreChecks, 2];
        yield 'one green job only' => [static fn ($e) => $e->jobs = [$e->jobs[0]], 2];
        yield 'historical gap, no RC' => [static fn ($e) => $e->runs = \array_slice($e->runs, 0, 2), 2];
        yield 'PR dispatch' => [static fn ($e) => $e->runs[2]['event'] = 'pull_request', 2];
        yield 'dispatch on another branch' => [static fn ($e) => $e->runs[2]['head_branch'] = 'topic', 2];
        yield 'wrong producer' => [static fn ($e) => $e->runs[0]['path'] = '.github/workflows/docs.yml', 2];
        yield 'PR CI' => [static fn ($e) => $e->runs[0]['event'] = 'pull_request', 2];
        yield 'wrong run SHA' => [static fn ($e) => $e->runs[0]['head_sha'] = str_repeat('a', 40), 2];
        yield 'wrong check SHA' => [static fn ($e) => $e->jobs[3]['head_sha'] = str_repeat('b', 40), 2];
        yield 'another app' => [static fn ($e) => $e->jobs[3]['app']['id'] = 77, 2];
        yield 'another run' => [static fn ($e) => $e->jobs[3]['details_url'] = $e->jobs[0]['details_url'], 2];
        yield 'another suite' => [static fn ($e) => $e->jobs[3]['check_suite']['id'] = 8888, 2];
        yield 'no suite' => [static fn ($e) => $e->runs[2]['check_suite_id'] = null, 2];
        yield 'pending release job' => [static fn ($e) => $e->jobs[4]['status'] = 'queued', 2];
        yield 'suite still running' => [static fn ($e) => $e->runs[1]['status'] = 'in_progress', 2];
        yield 'malformed runs' => [static fn ($e) => $e->runs[0] = 1, 2];
        yield 'malformed jobs' => [static fn ($e) => $e->jobs[0] = [], 2];
        yield 'job twice' => [static fn ($e) => $e->jobs[] = $e->jobs[0], 2];
        yield 'skipped relevant' => [static fn ($e) => $e->jobs[3]['conclusion'] = 'skipped', 1];
        yield 'skipped under green aggregate' => [static fn ($e) => $e->jobs[5]['conclusion'] = 'skipped', 1];
        yield 'red' => [static fn ($e) => $e->jobs[2]['conclusion'] = 'failure', 1];
        yield 'cancelled' => [static fn ($e) => $e->runs[0]['conclusion'] = 'cancelled', 1];
        yield 'other quality check red' => [static fn ($e) => $e->jobs[] = ['name' => 'quality', 'conclusion' => 'failure'] + $e->jobs[1], 1];
    }

    #[DataProvider('faults')]
    public function testOneFaultClosesTheGate(\Closure $change, int $expected): void
    {
        $evidence = new ReleaseEvidence();
        $change($evidence);
        self::assertStringContainsString('CI, Family Gates and Release candidate', $this->review($evidence, $expected));
    }

    public function testNoManualSelectionOfALighterProfileOrAmbiguousTarget(): void
    {
        $evidence = new ReleaseEvidence();
        $this->review($evidence, 2, '--tag=v1.2.3', '--sha=' . ReleaseEvidence::SHA);
        $this->review($evidence, 2, '--profile=capability');
        $evidence->repo = 'other/repository';
        $this->review($evidence, 2);
        self::assertSame([], $evidence->reads);
    }

    public function testTheCallerMustBeReadableAtTheVerifiedSha(): void
    {
        $evidence = new ReleaseEvidence();
        $exit = ReleaseReview::main(
            ['review', '--repository=' . $evidence->repo, '--sha=' . ReleaseEvidence::SHA],
            static fn (string $path): array => str_contains($path, '/contents/') ? ['content' => 'not base64', 'encoding' => 'base64'] : $evidence->read($path),
            say: static function (string $line): void {
            },
        );
        self::assertSame(2, $exit);
    }
}
