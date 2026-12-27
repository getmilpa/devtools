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
use Milpa\DevTools\Tools\WorkflowReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';
require_once __DIR__ . '/ReleaseEvidence.php';
require_once \dirname(__DIR__, 3) . '/tools/workflow-reader.php';

/** Execute the real shell and PHP entry point against an offline GitHub CLI double. */
final class TheGuardRunsBeforeSigningTest extends TestCase
{
    use Workbench;

    private const ROOT = __DIR__ . '/../../..';

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        return WorkflowReader::read((string) file_get_contents(self::ROOT . '/.github/workflows/release-guard.yml'));
    }

    public function testOnlyAFailedPostPublicationProofCanReachTheWriteToken(): void
    {
        $workflow = self::workflow();
        self::assertSame('true', $workflow['on']['workflow_dispatch']['inputs']['candidate_sha']['required']);
        self::assertSame('true', $workflow['on']['workflow_call']['inputs']['tag_name']['required']);
        self::assertSame(['contents' => 'read', 'actions' => 'read', 'checks' => 'read'], $workflow['permissions']);
        self::assertSame(['verificar', 'draft'], array_keys($workflow['jobs']));
        $proof = $workflow['jobs']['verificar'];
        self::assertArrayNotHasKey('permissions', $proof);
        self::assertArrayNotHasKey('continue-on-error', $proof);
        self::assertSame('${{ job.workflow_sha }}', $proof['steps'][0]['env']['GATE']);
        self::assertStringNotContainsString('${{', $proof['steps'][0]['run']);
        self::assertSame('getmilpa/devtools', $proof['steps'][1]['with']['repository']);
        self::assertSame('${{ job.workflow_sha }}', $proof['steps'][1]['with']['ref']);
        self::assertSame('false', $proof['steps'][1]['with']['persist-credentials']);
        self::assertSame('${{ inputs.candidate_sha }}', $proof['steps'][3]['env']['CANDIDATE']);
        self::assertSame('${{ inputs.tag_name || github.event.release.tag_name }}', $proof['steps'][3]['env']['TAG']);
        self::assertStringNotContainsString('${{', $proof['steps'][3]['run']);
        $draft = $workflow['jobs']['draft'];
        self::assertSame('verificar', $draft['needs']);
        self::assertSame("always() && needs.verificar.result != 'success' && (github.event_name == 'release' || inputs.tag_name != '')", $draft['if']);
        self::assertSame('10', (string) $draft['timeout-minutes']);
        self::assertSame(['contents' => 'write', 'issues' => 'write'], $draft['permissions']);
        self::assertCount(1, $draft['steps']);
    }

    public function testWorkflowShaGuardFailsClosedBeforeCheckout(): void
    {
        $script = self::workflow()['jobs']['verificar']['steps'][0]['run'];
        foreach (['', 'main', '0123', str_repeat('g', 40)] as $bad) {
            $refused = Process::run(['bash', '-euo', 'pipefail', '-c', $script], $this->bench, ['GATE' => $bad]);
            self::assertSame(2, $refused->exit, "Expected refusal for GATE=$bad");
        }
        $accepted = Process::run(['bash', '-euo', 'pipefail', '-c', $script], $this->bench, ['GATE' => ReleaseEvidence::SHA]);
        self::assertSame(0, $accepted->exit, $accepted->out . $accepted->err);
    }

    /** @param array<string, string> $environment */
    private function execute(array $environment = [], bool $draft = false): Outcome
    {
        $evidence = new ReleaseEvidence();
        $sha = ReleaseEvidence::SHA;
        $prefix = "repos/$evidence->repo";
        symlink(self::ROOT . '/tools', "$this->bench/tools");
        foreach ([
            'commit' => "commits/refs/heads/main",
            'caller' => "contents/.github/workflows/release-candidate.yml?ref=$sha",
            'checks' => "commits/$sha/check-runs?per_page=100",
            'runs' => "actions/runs?head_sha=$sha&per_page=100",
        ] as $name => $path) {
            Files::write("$this->bench/$name", json_encode($evidence->read("$prefix/$path"), \JSON_THROW_ON_ERROR));
        }
        Files::write("$this->bench/gh", <<<'BASH'
            #!/bin/bash
            set -eu
            FAULT=${FAULT:-none}
            printf '%s\n' "$*" >> "$FIXTURE/trace"
            if [[ $1 == api && $2 == --method && $3 == GET ]]; then
              case "$4" in
                */commits/refs/*) cat "$FIXTURE/commit" ;;
                */contents/*) cat "$FIXTURE/caller" ;;
                */check-runs*) cat "$FIXTURE/checks" ;;
                */actions/runs*)
                  case "$FAULT" in
                    unavailable) exit 1 ;;
                    partial) echo '{"total_count":6,"workflow_runs":[]}' ;;
                    retry) if [[ ! -f "$FIXTURE/waited" ]]; then exit 1; fi; cat "$FIXTURE/runs" ;;
                    *) cat "$FIXTURE/runs" ;;
                  esac ;;
                *) exit 9 ;;
              esac
            elif [[ $1 == api && $3 == -q ]]; then
              echo "$GITHUB_SHA"
            elif [[ $1 == release && $2 == edit ]]; then
              [[ $FAULT != draft ]]
            elif [[ $1 != issue || $2 != create ]]; then
              exit 8
            fi
            BASH);
        Files::write("$this->bench/sleep", "#!/bin/bash\necho waited >> \"\$FIXTURE/waited\"\n");
        chmod("$this->bench/gh", 0755);
        chmod("$this->bench/sleep", 0755);
        $jobs = self::workflow()['jobs'];
        $script = $draft ? $jobs['draft']['steps'][0]['run'] : $jobs['verificar']['steps'][3]['run'];

        return Process::run(['bash', '-euo', 'pipefail', '-c', $script], $this->bench, $environment + [
            'PATH' => "$this->bench:" . getenv('PATH'), 'FIXTURE' => $this->bench,
            'GITHUB_EVENT_NAME' => 'workflow_dispatch', 'GITHUB_REF' => 'refs/heads/main',
            'GITHUB_SHA' => $sha, 'GITHUB_RUN_ID' => '999', 'GITHUB_SERVER_URL' => 'https://github.com',
            'REPO' => $evidence->repo, 'TAG' => '', 'CANDIDATE' => $sha, 'FAULT' => '', 'GH_TOKEN' => '',
        ]);
    }

    public function testPreflightOnlyReadsExactEvidenceAndCannotDraftOrTag(): void
    {
        $outcome = $this->execute();
        self::assertSame(0, $outcome->exit, $outcome->out . $outcome->err);
        self::assertStringContainsString(ReleaseEvidence::SHA, $outcome->out);
        $trace = file("$this->bench/trace", \FILE_IGNORE_NEW_LINES);
        self::assertCount(5, $trace);
        foreach ($trace as $call) {
            self::assertStringStartsWith('api --method GET repos/getmilpa/devtools/', $call);
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function refusals(): iterable
    {
        yield 'wrong SHA' => [['CANDIDATE' => str_repeat('b', 40)]];
        yield 'short SHA' => [['CANDIDATE' => '0123', 'GITHUB_SHA' => '0123']];
        yield 'wrong branch' => [['GITHUB_REF' => 'refs/heads/other']];
        yield 'wrong event' => [['GITHUB_EVENT_NAME' => 'push']];
        yield 'runs unavailable' => [['FAULT' => 'unavailable']];
        yield 'incomplete page' => [['FAULT' => 'partial']];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('refusals')]
    public function testAPreflightRefusalNeverPublishesOrDrafts(array $environment): void
    {
        $outcome = $this->execute($environment);
        self::assertSame(2, $outcome->exit, $outcome->out . $outcome->err);
        $trace = is_file("$this->bench/trace") ? file_get_contents("$this->bench/trace") : '';
        self::assertStringNotContainsString('release edit', $trace);
        self::assertStringNotContainsString('issue create', $trace);
        self::assertFileDoesNotExist("$this->bench/waited");
    }

    public function testAfterPublicationTheGuardRetriesAnIncompleteRead(): void
    {
        $outcome = $this->execute(['GITHUB_EVENT_NAME' => 'release', 'CANDIDATE' => '', 'TAG' => 'v1.2.3', 'FAULT' => 'retry']);
        self::assertSame(0, $outcome->exit, $outcome->out . $outcome->err);
        self::assertSame(["waited\n"], file("$this->bench/waited"));
        self::assertStringContainsString('/commits/refs/tags/v1.2.3', file_get_contents("$this->bench/trace"));
    }

    /** @return iterable<string, array{string, int}> */
    public static function drafts(): iterable
    {
        yield 'drafted' => ['', 1];
        yield 'could not draft' => ['draft', 3];
    }

    #[DataProvider('drafts')]
    public function testTheDraftIsReversibleAndEvenAFailedDraftIsReported(string $fault, int $attempts): void
    {
        $outcome = $this->execute(['GITHUB_EVENT_NAME' => 'release', 'TAG' => 'v1.2.3', 'FAULT' => $fault], true);
        self::assertSame(1, $outcome->exit, $outcome->out . $outcome->err);
        $trace = file_get_contents("$this->bench/trace");
        self::assertSame($attempts, substr_count($trace, 'release edit v1.2.3 --repo getmilpa/devtools --draft'));
        self::assertStringContainsString('issue create --repo getmilpa/devtools', $trace);
        self::assertStringNotContainsString('release delete', $trace);
    }
}
