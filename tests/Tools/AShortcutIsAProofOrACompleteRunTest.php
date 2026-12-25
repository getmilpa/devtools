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

namespace Milpa\DevTools\Tests\Tools;

use Milpa\DevTools\Tests\Fixtures\CiFastPathWorld as World;
use Milpa\DevTools\Tools\CiFastPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/tools/ci-fast-path.php';

/**
 * The controls of the CI fast path: a shortcut is a proof, or it is a complete run.
 *
 * Four scenarios are proven first. Every other control starts from one of them, breaks one thing, and
 * expects a complete run for that reason: a refusal for another reason would say nothing about the
 * guard it was written for. The git history is real; the API is a table, except in the last tests,
 * where the script runs as the action runs it, against a local server.
 */
final class AShortcutIsAProofOrACompleteRunTest extends TestCase
{
    private string $directory = '';

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ci-fast-path-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    // ── what is proven ───────────────────────────────────────────────────────────────────────────

    public function testAPullRequestThatIsOnlyAReleaseOnAVerifiedBase(): void
    {
        $this->assertDecision(CiFastPath::RELEASE_ONLY, 'only release 0.2.0 changed, and its base was verified: job 100 ran complete on', $this->releasePullRequest()->decide());
    }

    public function testAPushThatIsOnlyAReleaseOnAVerifiedParent(): void
    {
        $this->assertDecision(CiFastPath::RELEASE_ONLY, 'only release 0.2.0 changed, and its parent was verified: job 100 ran complete on', $this->releasePush()->decide());
    }

    public function testAReleaseOnACommitThatReusedItsPullRequestAsksThatPullRequest(): void
    {
        foreach (['push', 'pull_request'] as $event) {
            $world = $event === 'push' ? $this->releasePush() : $this->releasePullRequest();
            $world->tookAShortcut('base');

            $this->assertDecision(CiFastPath::RELEASE_ONLY, 'job 107 ran complete in pull request #7', $world->decide());
        }
    }

    public function testAPushThatBringsTheTreeItsPullRequestVerified(): void
    {
        $world = $this->codePush();

        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'this tree was verified: job 108 ran complete in pull request #8', $world->decide());
        self::assertLessThanOrEqual(10, \count($world->asked), 'the proof has to cost seconds');
    }

    public function testAReleaseWhosePullRequestRanCompleteDoesNotNeedItsParent(): void
    {
        $world = $this->codePush(World::release());
        $world->checks('base')['check_runs'][0]['conclusion'] = 'failure';

        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'job 108 ran complete in pull request #8', $world->decide());
    }

    public function testAVersionFileARepositoryNamesMayChangeItsVersion(): void
    {
        $world = $this->releasePullRequest(World::release() . self::versionFile('0.2.0'));
        $world->env['FAST_PATH_VERSION_FILES'] = ".milpa/example.json\n";

        $this->assertDecision(CiFastPath::RELEASE_ONLY, 'only release 0.2.0 changed', $world->decide());
    }

    public function testThePullRequestsOfAReusedBranchDoNotCountOnceClosed(): void
    {
        $world = $this->codePush();
        $older = $world->fromBranch(8)[0];
        $older['number'] = 5;
        $older['closed_at'] = World::at(90_000);
        $world->fromBranch(8)[] = $older;

        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'pull request #8', $world->decide());
    }

    public function testASecondSuccessfulRunOfTheSameCommitIsReadToo(): void
    {
        $world = $this->codePush();
        $again = $world->checks('eight')['check_runs'][0];
        $again['id'] = 50;
        $world->checks('eight')['check_runs'][] = $again;
        $world->checks('eight')['total_count'] = 2;

        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'job 108', $world->decide());
    }

    // ── what is not: the run itself ──────────────────────────────────────────────────────────────

    /** @return iterable<string, array{\Closure(World): mixed, string}> */
    public static function runsThatCannotTakeAShortcut(): iterable
    {
        foreach (['workflow_dispatch', 'schedule', 'pull_request_target', 'merge_group', 'release', ''] as $event) {
            yield "event {$event}" => [static fn (World $w) => $w->env['GITHUB_EVENT_NAME'] = $event, 'only a push or a pull request'];
        }
        yield 'a re-run' => [static fn (World $w) => $w->env['GITHUB_RUN_ATTEMPT'] = '2', 'a re-run asks for the complete run'];
        yield 'no attempt' => [static function (World $w): void {
            unset($w->env['GITHUB_RUN_ATTEMPT']);
        }, 'a re-run asks for the complete run'];
        yield 'a repository that is not one' => [static fn (World $w) => $w->env['GITHUB_REPOSITORY'] = 'getmilpa/example/../other', 'the repository is not named'];
        yield 'a workflow called from another repository' => [static fn (World $w) => $w->env['GITHUB_WORKFLOW_REF'] = 'someone/else/.github/workflows/ci.yml@refs/heads/main', 'does not live in this repository'];
        yield 'no workflow' => [static fn (World $w) => $w->env['GITHUB_WORKFLOW_REF'] = '', 'the workflow is not named'];
        yield 'no commit' => [static fn (World $w) => $w->env['GITHUB_SHA'] = 'HEAD', 'the commit is not named'];
        yield 'another commit checked out' => [static fn (World $w) => $w->env['GITHUB_SHA'] = $w->sha['base'], 'the checkout is not the commit'];
        yield 'no proof steps' => [static fn (World $w) => $w->env['FAST_PATH_PROOF_STEPS'] = " \n", 'no proof step is named'];
        yield 'a proof step the job does not have' => [static fn (World $w) => $w->env['FAST_PATH_PROOF_STEPS'] = 'PHPUnit', 'the job test has no step "PHPUnit"'];
        yield 'a job without a name in the workflow' => [static fn (World $w) => $w->env['GITHUB_JOB'] = '', 'the job is not named'];
        yield 'a job the workflow does not have' => [static fn (World $w) => $w->env['GITHUB_JOB'] = 'other', 'the workflow has no steps for the job other'];
        yield 'a proof step that always runs' => [static fn (World $w) => $w->env['FAST_PATH_PROOF_STEPS'] .= 'Attribution gate', 'the step "Attribution gate" is not guarded'];
        yield 'a job that does not know itself' => [static fn (World $w) => $w->env['FAST_PATH_JOB'] = '', 'does not know its own check run'];
        yield 'a run that does not know itself' => [static function (World $w): void {
            unset($w->env['GITHUB_RUN_ID'], $w->job('own')['run_id']);
        }, 'does not know its own run'];
        yield 'a job of another run' => [static fn (World $w) => $w->env['GITHUB_RUN_ID'] = '1', 'the record of this job is not its own'];
        yield 'the record of another job' => [static fn (World $w) => $w->job('own')['id'] = 1, 'the record of this job is not its own'];
        yield 'a job without a name' => [static fn (World $w) => $w->job('own')['name'] = null, 'the record of this job is not its own'];
        yield 'a job with an empty name' => [static fn (World $w) => $w->job('own')['name'] = '', 'the record of this job is not its own'];
        yield 'a job the API does not have' => [static fn (World $w) => $w->env['FAST_PATH_JOB'] = '901', 'the API answered 404 to /repos/getmilpa/example/actions/jobs/901'];
        yield 'a workspace that is not a repository' => [static fn (World $w) => rename($w->directory . '/.git/HEAD', $w->directory . '/.git/HEAD.gone'), 'git rev-parse could not answer'];
    }

    /** @param \Closure(World): mixed $break */
    #[DataProvider('runsThatCannotTakeAShortcut')]
    public function testARunThatCannotTakeAShortcut(\Closure $break, string $reason): void
    {
        foreach (['code', 'release'] as $kind) {
            $world = $kind === 'code' ? $this->codePush() : $this->releasePullRequest();
            $break($world);
            $this->assertComplete($reason, $world->decide());
        }
    }

    public function testAnEventThatCannotBeReadIsACompleteRun(): void
    {
        $world = $this->codePush();
        $world->env['GITHUB_EVENT_PATH'] = $this->directory . '/nothing.json';
        foreach (['', '{"ref":"refs/heads/ma', '"text"'] as $payload) {
            file_put_contents($world->env['GITHUB_EVENT_PATH'], $payload);
            $decision = CiFastPath::decide($world->env, $world->directory, static fn (): array => [], World::NOW);
            $this->assertComplete("the event's payload could not be read", $decision);
        }
    }

    public function testWhatTheToolDidNotExpectIsACompleteRun(): void
    {
        $world = $this->codePush();
        $world->decide();
        $decision = CiFastPath::decide($world->env, $world->directory, static fn () => throw new \LogicException('details'), World::NOW);

        $this->assertComplete('unexpected LogicException', $decision);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function workflowsWithoutTheGuard(): iterable
    {
        $guard = "        if: steps.path.outputs.full != 'false'\n        run: vendor/bin/phpstan analyse";
        $run = '        run: vendor/bin/phpstan analyse';
        $unguarded = 'the step "PHPStan" is not guarded by this decision';
        yield 'no condition' => [$guard, $run, $unguarded];
        yield 'a condition that skips on doubt' => [$guard, "        if: steps.path.outputs.full == 'true'\n{$run}", $unguarded];
        yield 'a condition with an alternative' => [$guard, "        if: steps.path.outputs.full != 'false' || github.event_name == 'push'\n{$run}", $unguarded];
        yield 'the condition of another step' => [$guard, "        if: steps.other.outputs.full != 'false'\n{$run}", $unguarded];
        yield 'the condition commented out' => [$guard, "        # if: steps.path.outputs.full != 'false'\n{$run}", $unguarded];
        yield 'the condition inside the script' => [$guard, "        run: |\n          if: steps.path.outputs.full != 'false'\n          vendor/bin/phpstan analyse", $unguarded];
        yield 'the condition inside a value' => [$guard, "        env:\n          if: steps.path.outputs.full != 'false'\n{$run}", $unguarded];
        yield 'a failure that is forgiven' => [$guard, "        if: steps.path.outputs.full != 'false'\n        continue-on-error: true\n{$run}", $unguarded];
        yield 'a failure that is forgiven after a script with a list' => [$guard, "        if: steps.path.outputs.full != 'false'\n        run: |\n          cat <<'X'\n        - text\n          X\n        continue-on-error: true", 'cannot be read for certain'];
        yield 'a failure that is forgiven after a script with an indented list' => [$guard, "        if: steps.path.outputs.full != 'false'\n        run: |\n          echo '\n          - text\n          '\n        continue-on-error: true", $unguarded];
        yield 'a second step with the same name' => ["      - name: Attribution gate\n", "      - name: 'PHPStan'\n", $unguarded];
        yield 'a second step with the same name after another key' => ["      - name: Attribution gate\n", "      - id: x\n        name: PHPStan # again\n", $unguarded];
        yield 'a second step with the same name in a block' => ["      - name: Attribution gate\n", "      - name: |-\n          PHPStan\n", $unguarded];
        yield 'a second step with the same name, folded' => ["      - name: Attribution gate\n", "      - name: >-\n          PHPUnit (parallel)\n          + coverage floor\n", 'cannot be read for certain'];
        yield 'a step with a name of two lines' => ["      - name: Attribution gate\n", "      - name: |-\n          PHPUnit (parallel)\n          + coverage floor\n", 'a step of the job test has a name that cannot be read for certain'];
        yield 'a step with a list as its name' => ["      - name: Attribution gate\n", "      - name: [PHPStan]\n", 'a step of the job test has a name that cannot be read for certain'];
        yield 'a second step with the same name in escapes' => ["      - name: Attribution gate\n", "      - name: \"\\x50HPStan\"\n", 'cannot be read for certain'];
        yield 'a key in capitals' => [$guard, "        if: steps.path.outputs.full != 'false'\n        Continue-On-Error: true\n{$run}", 'a step of the job test could not be read'];
        yield 'a step that is only a text' => ["      - name: Attribution gate\n        run: php tools/verify-attribution.php\n", "      - text\n", 'a step of the job test could not be read'];
        yield 'a condition written inside a quoted text' => [$guard, "        env:\n          NOTE: \"\n        if: steps.path.outputs.full != 'false'\n          \"\n{$run}", 'cannot be read for certain'];
        yield 'a condition written twice' => [$guard, "        if: steps.path.outputs.full != 'false'\n        if: always()\n{$run}", 'cannot be read for certain'];
        yield 'a condition brought by an alias' => [$guard, "        <<: *guard\n{$run}", 'cannot be read for certain'];

        yield 'a job that is forgiven' => ["    steps:\n", "    continue-on-error: true\n    steps:\n", 'the job test may fail and still pass'];
        yield 'a job that is sometimes forgiven' => ["    steps:\n", "    continue-on-error: \${{ matrix.php == '8.4' }}\n    steps:\n", 'the job test may fail and still pass'];
        yield 'a job with a key in capitals' => ["    steps:\n", "    Continue-On-Error: true\n    steps:\n", 'the workflow has no steps for the job test'];
        yield 'a job that calls another workflow' => ["    steps:\n", "    uses: getmilpa/x/.github/workflows/y.yml\n    other:\n", 'the workflow has no steps for the job test'];

        $id = "        id: path\n";
        $uses = 'uses: getmilpa/devtools/.github/actions/ci-fast-path@0123456789abcdef0123456789abcdef01234567 # main';
        $pin = 'this decision is not pinned to a full commit of getmilpa/devtools';
        $once = 'the job test does not take this decision exactly once';
        yield 'a decision without an id' => [$id, '', 'this decision has no id'];
        yield 'a decision whose id is an expression' => [$id, "        id: \${{ matrix.php }}\n", 'this decision has no id'];
        yield 'a decision with two ids' => [$id, "        id: [path]\n", 'this decision has no id'];
        yield 'a decision that shares its id' => ["      - name: Attribution gate\n", "      - name: Attribution gate\n        id: PATH\n", 'another step has the id of this decision, path'];
        yield 'a decision that may not be taken' => [$id, $id . "        if: 'false'\n", 'this decision is conditional'];
        yield 'a decision with an empty condition' => [$id, $id . "        if:\n", 'this decision is conditional'];
        yield 'a decision that may fail' => [$id, $id . "        continue-on-error: true\n", 'this decision is conditional'];
        yield 'a decision on a branch' => [$uses, 'uses: getmilpa/devtools/.github/actions/ci-fast-path@main', $pin];
        yield 'a decision on a short commit' => [$uses, 'uses: getmilpa/devtools/.github/actions/ci-fast-path@0123456', $pin];
        yield 'a decision of the same name from someone else' => ['uses: getmilpa/devtools/.github', 'uses: someone/devtools/.github', $pin];
        yield 'a decision from the repository under test' => [$uses, 'uses: ./.github/actions/ci-fast-path', $pin];
        yield 'a decision taken by something else' => [$uses, 'uses: someone/skip-everything@0123456789abcdef0123456789abcdef01234567', $once];
        yield 'two decisions' => ["      - name: Attribution gate\n", "      - {$uses}\n\n      - name: Attribution gate\n", $once];
        yield 'a decision that is only written in a script' => [$uses, "run: |\n          cat <<'X'\n          {$uses}\n          X", $once];
        yield 'a decision taken after the proof' => ["        run: php tools/verify-attribution.php\n", "        run: php tools/verify-attribution.php\n\n      - name: PHPStan\n        if: steps.path.outputs.full != 'false'\n        continue-on-error: false\n        run: x\n", $unguarded];
    }

    #[DataProvider('workflowsWithoutTheGuard')]
    public function testAProofStepTheDecisionDoesNotGuardIsNotAProof(string $guard, string $broken, string $reason): void
    {
        self::assertSame(1, substr_count(World::CI, $guard), 'the control has to change the workflow');
        $world = $this->codePush(workflow: str_replace($guard, $broken, World::CI));

        $this->assertComplete($reason, $world->decide());
    }

    public function testTheDecisionOfAnotherJobGuardsNothing(): void
    {
        $other = <<<'YAML'
              - name: Paths
                id: path
                run: echo full=true >> "$GITHUB_OUTPUT"

              - name: CI fast path
                id: fast
        YAML;
        $here = "      - name: CI fast path\n        id: path\n";
        self::assertSame(1, substr_count(World::CI, $here));
        $world = $this->codePush(workflow: str_replace($here, "{$other}\n", World::CI) . str_replace('  test:', '  second:', (string) strstr(World::CI, '  test:')));
        $this->assertComplete('the step "PHPStan" is not guarded by this decision', $world->decide());

        $world->env['GITHUB_JOB'] = 'second';
        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'job 108', $world->decide());
    }

    public function testAProofBeforeTheDecisionIsNotGuardedByIt(): void
    {
        $step = "      - name: PHPStan\n        if: steps.path.outputs.full != 'false'\n        run: vendor/bin/phpstan analyse\n\n";
        self::assertSame(1, substr_count(World::CI, $step));
        $world = $this->codePush(workflow: str_replace("      - name: CI fast path\n", "{$step}      - name: CI fast path\n", str_replace($step, '', World::CI)));

        $this->assertComplete('the step "PHPStan" is not guarded by this decision', $world->decide());
    }

    /** @return iterable<string, array{string, string}> */
    public static function workflowsWrittenAnotherWay(): iterable
    {
        yield 'a quoted name' => ['      - name: PHPStan', '      - name: "PHPStan" # level 8'];
        yield 'a name with a colon' => ['      - name: CI fast path', "      - name: 'CI: fast path'"];
        yield 'a script with a list' => ["          vendor/bin/paratest\n", "          vendor/bin/paratest\n          - name: PHPStan\n"];
        yield 'a job that is not forgiven' => ["    steps:\n", "    continue-on-error: false\n    steps:\n"];
        yield 'items at the column of their key' => ["    branches: [main]\n", "    branches:\n    - main\n"];
    }

    #[DataProvider('workflowsWrittenAnotherWay')]
    public function testAGuardMayBeWrittenAnotherWay(string $as, string $other): void
    {
        self::assertSame(1, substr_count(World::CI, $as));
        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'job 108', $this->codePush(workflow: str_replace($as, $other, World::CI))->decide());
    }

    public function testOnlyDevtoolsMayTakeItsOwnDecision(): void
    {
        $workflow = str_replace('getmilpa/devtools/.github/actions/ci-fast-path@0123456789abcdef0123456789abcdef01234567', './.github/actions/ci-fast-path', World::CI);
        foreach (['getmilpa/devtools' => 'the pull request is not from this repository', World::REPOSITORY => 'this decision is not pinned'] as $repository => $reason) {
            $world = $this->releasePullRequest(workflow: $workflow);
            $world->env['GITHUB_REPOSITORY'] = $repository;
            $world->env['GITHUB_WORKFLOW_REF'] = "{$repository}/.github/workflows/ci.yml@refs/pull/8/merge";
            // Past the guard, the recorded world is of another repository.
            $this->assertComplete($reason, $world->decide());
        }

        $world = $this->releasePullRequest(workflow: str_replace('@0123456789abcdef0123456789abcdef01234567', '@main', World::CI));
        $world->env['GITHUB_REPOSITORY'] = 'getmilpa/devtools';
        $world->env['GITHUB_WORKFLOW_REF'] = 'getmilpa/devtools/.github/workflows/ci.yml@refs/pull/8/merge';
        $this->assertComplete('this decision is not pinned', $world->decide());
    }

    // ── what is not: the change ──────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{string, string}> */
    public static function changesThatAreNotARelease(): iterable
    {
        $release = World::release();
        yield 'a third file' => [$release . World::file('src/Code.php', "<?php // more\n"), 'src/Code.php is not a release file'];
        yield 'a new file' => [$release . World::file('src/New.php', "<?php\n"), 'src/New.php is not a release file'];
        yield 'the manifest of Composer' => [$release . World::file('composer.json', "{\n  \"version\": \"0.2.0\"\n}\n"), 'composer.json is not a release file'];
        yield 'the workflow' => [$release . World::file(World::WORKFLOW, World::CI . "# more\n"), '.github/workflows/ci.yml is not a release file'];
        yield 'a version file nobody named' => [$release . self::versionFile('0.2.0'), '.milpa/example.json is not a release file'];
        yield 'a release manifest somewhere else' => [$release . World::file('.release-please-manifest.json', '{}'), '.release-please-manifest.json is not a release file'];
        yield 'a changelog in another case' => [$release . World::file('changelog.md', 'x'), 'changelog.md is not a release file'];
        yield 'a deleted file' => [$release . "D src/Other.php\n", 'src/Other.php is not a release file'];
        yield 'a renamed file' => [$release . "R src/Other.php src/Renamed.php\n", 'src/Other.php is not a release file'];
        yield 'a file name that writes a command' => [$release . "M 100644 inline \"src/\\n::error::x\"\ndata 1\nx\n", 'src/?:error:x is not a release file'];
        yield 'an executable changelog' => [str_replace('100644 inline CHANGELOG', '100755 inline CHANGELOG', $release), 'CHANGELOG.md is not a regular file'];
        yield 'a changelog that is a link' => [$release . World::file('CHANGELOG.md', 'src/Code.php', '120000'), 'CHANGELOG.md is not a regular file'];
        yield 'a manifest that is a link' => [$release . World::file(World::MANIFEST, '../src/Code.php', '120000'), 'manifest.json is not a regular file'];
        yield 'a changelog that is a submodule' => [$release . 'M 160000 ' . str_repeat('a', 40) . " CHANGELOG.md\n", 'CHANGELOG.md is not a regular file'];
        yield 'a submodule that asks not to be compared' => [$release . 'M 160000 ' . str_repeat('b', 40) . " library\n", 'library is not a release file'];
        yield 'a deleted changelog' => [$release . "D CHANGELOG.md\n", 'CHANGELOG.md is not a regular file'];
        yield 'only the changelog' => [World::file('CHANGELOG.md', "## 0.2.0 (x)\n"), 'manifest.json did not change'];
        yield 'only the manifest' => [World::file(World::MANIFEST, '{".": "0.2.0"}'), 'CHANGELOG.md did not change'];
        yield 'nothing' => ['', 'the change is empty'];
        yield 'a changelog without the version' => [$release . World::file('CHANGELOG.md', "## 0.1.0 (x)\n\nsoon 0.2.0\n"), 'the changelog has no entry for 0.2.0'];
        yield 'the same version' => [World::release('0.1.0') . World::file(World::MANIFEST, '{".":"0.1.0"}'), 'the version does not go up from 0.1.0 to 0.1.0'];
        yield 'an older version' => [World::release('0.0.9'), 'the version does not go up from 0.1.0 to 0.0.9'];
        $one = 'is not one version for this repository';
        foreach ([
            'cut' => ['{".": "0.2.', $one], 'a list' => ['["0.2.0"]', $one], 'a text' => ['"0.2.0"', $one], 'empty' => ['', $one],
            'without the repository' => ['{"other": "0.2.0"}', $one], 'without anything' => ['{}', $one],
            'with a vertical tab' => ["{\x0B\".\": \"0.2.0\"}", $one], 'with a form feed' => ["{\".\":\x0C\"0.2.0\"}", $one],
            'with the version twice' => ['{".": "9.9.9", ".": "0.2.0"}', $one], 'with a second package' => ['{".": "0.2.0", "b": "0.2.0"}', $one],
            'with leading zeros' => ['{".": "0.02.0"}', 'is not a version'], 'with an empty preview' => ['{".": "0.2.0-.."}', 'is not a version'], 'with a preview with leading zeros' => ['{".": "0.2.0-01"}', 'is not a version'], 'with build metadata' => ['{".": "0.2.0+1"}', 'is not a version'],
            'with two numbers' => ['{".": "0.2"}', 'is not a version'], 'with a prefix' => ['{".": "v0.2.0"}', 'is not a version'], 'with a line break' => ['{".": "0.2.0\n"}', 'is not a version'],
            'with a number' => ['{".": 2}', $one],
        ] as $name => [$manifest, $reason]) {
            yield "a manifest {$name}" => [$release . World::file(World::MANIFEST, $manifest), $reason];
        }
    }

    #[DataProvider('changesThatAreNotARelease')]
    public function testAChangeThatIsNotExactlyARelease(string $change, string $reason): void
    {
        $this->assertComplete($reason, $this->releasePullRequest($change)->decide());
        $this->assertComplete($reason, $this->releasePush($change)->decide());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function versionFilesThatChangedMore(): iterable
    {
        $file = '.milpa/example.json';
        yield 'another key' => [$file, World::file($file, "{\n  \"\$comment\": \"0.1.0\",\n  \"version\": \"0.2.0\",\n  \"born\": true\n}\n"), 'did not change its version from 0.1.0 to 0.2.0 and nothing else'];
        yield 'another value' => [$file, World::file($file, "{\n  \"\$comment\": \"0.2.0\",\n  \"version\": \"0.2.0\"\n}\n"), 'did not change its version from 0.1.0 to 0.2.0 and nothing else'];
        yield 'another version than the manifest' => [$file, self::versionFile('0.3.0'), 'did not change its version from 0.1.0 to 0.2.0 and nothing else'];
        yield 'a second version key' => [$file, World::file($file, "{\n  \"\$comment\": \"0.1.0\",\n  \"version\": \"0.2.0\", \"version\": \"0.2.0\"\n}\n"), 'did not change its version from 0.1.0 to 0.2.0 and nothing else'];
        yield 'two versions at once' => ['.milpa/twice.json', World::file('.milpa/twice.json', '{"version": "0.2.0", "requires": {"version": "0.2.0"}}'), 'did not change its version from 0.1.0 to 0.2.0 and nothing else'];
        yield 'a version that is not its own' => ['.milpa/nested.json', World::file('.milpa/nested.json', '{"requires": {"version": "0.2.0"}, "version": "0.0.9"}'), 'did not change its version'];
        yield 'a version that is its own under another spelling' => ['.milpa/escaped.json', World::file('.milpa/escaped.json', '{"\u0076ersion": "0.1.0", "requires": {"version": "0.2.0"}}'), 'did not change its version'];
        yield 'a version that was already there' => ['.milpa/ahead.json', World::file('.milpa/ahead.json', '{"requires": {"version": "0.2.0"}, "version": "0.2.0"}'), 'did not change its version'];
        yield 'a version left behind' => [$file, '', '.milpa/example.json did not change'];
        yield 'one of two left behind' => ["{$file}\n.milpa/twice.json", self::versionFile('0.2.0'), '.milpa/twice.json did not change'];
        yield 'an executable one' => [$file, str_replace('100644', '100755', self::versionFile('0.2.0')), 'is not a regular file'];
        yield 'code named as a version file' => ['src/Code.php', World::file('src/Code.php', "<?php // more\n"), 'src/Code.php cannot be a version file'];
        yield 'the manifest of Composer named as one' => ['composer.json', World::file('composer.json', "{\n  \"version\": \"0.2.0\"\n}\n"), 'composer.json cannot be a version file'];
        yield 'a nested manifest of Composer named as one' => ['a/composer.json', '', 'a/composer.json cannot be a version file'];
        yield 'configuration of GitHub named as one' => ['.github/x.json', World::file('.github/x.json', '{}'), '.github/x.json cannot be a version file'];
        yield 'configuration of GitHub behind a dot' => ['./.github/x.json', '', './.github/x.json cannot be a version file'];
        yield 'configuration of GitHub behind two dots' => ['a/../.github/x.json', '', 'a/../.github/x.json cannot be a version file'];
        yield 'a file above the repository' => ['../x.json', '', '../x.json cannot be a version file'];
        yield 'a pattern' => ['*.json', '', '*.json cannot be a version file'];
    }

    #[DataProvider('versionFilesThatChangedMore')]
    public function testAVersionFileMayOnlyChangeItsVersion(string $named, string $change, string $reason): void
    {
        foreach ([$this->releasePullRequest(World::release() . $change), $this->releasePush(World::release() . $change)] as $world) {
            $world->env['FAST_PATH_VERSION_FILES'] = $named;
            $this->assertComplete($reason, $world->decide());
        }
    }

    /** @return iterable<string, array{string, string}> each version and the next one, as SemVer 2.0.0 orders them */
    public static function versionsInOrder(): iterable
    {
        $order = ['0.0.9', '0.1.0-0', '0.1.0-2', '0.1.0-10', '0.1.0--', '0.1.0-alpha', '0.1.0-alpha.1', '0.1.0-alpha.beta', '0.1.0-beta', '0.1.0-beta.2', '0.1.0-beta.11', '0.1.0-pl.1', '0.1.0-rc.1', '0.1.0', '0.1.9', '0.1.10', '0.2.0', '0.10.0', '9.0.0', '10.0.0', '99999999999999999999.0.0', '100000000000000000000.0.0'];
        foreach (\array_slice($order, 1) as $i => $after) {
            yield "{$order[$i]} before {$after}" => [$order[$i], $after];
        }
    }

    #[DataProvider('versionsInOrder')]
    public function testAReleaseGoesUpAsVersionsAreOrdered(string $before, string $after): void
    {
        $world = $this->releasePullRequest(World::release($after), released: $before);
        $this->assertDecision(CiFastPath::RELEASE_ONLY, "only release {$after} changed", $world->decide());

        $this->assertComplete("the version does not go up from {$after} to {$before}", $this->releasePullRequest(World::release($before), released: $after)->decide());
    }

    // ── what is not: the pull request and the push ───────────────────────────────────────────────

    /** @return iterable<string, array{\Closure(World): mixed, string}> */
    public static function pullRequestsThatAreNotOurs(): iterable
    {
        $ours = 'the pull request is not from this repository into main';
        yield 'a fork' => [static fn (World $w) => $w->payload['pull_request']['head']['repo']['full_name'] = 'someone/example', $ours];
        yield 'a fork that is gone' => [static fn (World $w) => $w->payload['pull_request']['head']['repo'] = null, $ours];
        yield 'another base' => [static fn (World $w) => $w->payload['pull_request']['base']['ref'] = 'next', $ours];
        yield 'another repository' => [static fn (World $w) => $w->payload['pull_request']['base']['repo']['full_name'] = 'someone/example', $ours];
        yield 'another base commit' => [static fn (World $w) => $w->payload['pull_request']['base']['sha'] = $w->sha['root'], "HEAD is not this pull request's merge"];
        yield 'a base without its commit' => [static function (World $w): void {
            unset($w->payload['pull_request']['base']['sha']);
        }, "HEAD is not this pull request's merge"];
        yield 'no pull request' => [static function (World $w): void {
            unset($w->payload['pull_request']);
        }, $ours];
        yield 'the branch checked out instead of the merge' => [static fn (World $w) => $w->head($w->sha['eight'], 'pull_request'), "HEAD is not this pull request's merge"];
        yield 'a merge of three' => [static fn (World $w) => $w->head($w->sha['octopus'], 'pull_request'), "HEAD is not this pull request's merge"];
        yield 'the merge of another commit' => [static fn (World $w) => $w->payload['pull_request']['head']['sha'] = $w->sha['seven'], "HEAD is not this pull request's merge"];
    }

    /** @param \Closure(World): mixed $break */
    #[DataProvider('pullRequestsThatAreNotOurs')]
    public function testAPullRequestThatIsNotOurs(\Closure $break, string $reason): void
    {
        $world = $this->releasePullRequest();
        $break($world);
        $this->assertComplete($reason, $world->decide());
    }

    public function testAPullRequestNeverReusesAnotherRun(): void
    {
        $world = $this->codePush();
        $payload = $this->releasePullRequest()->payload;
        $payload['pull_request']['head']['sha'] = $world->sha['eight'];
        $world->payload = $payload;
        $world->head($world->sha['merge'], 'pull_request');

        $this->assertComplete('src/Code.php is not a release file', $world->decide());
        self::assertSame([], $world->asked);
    }

    /** @return iterable<string, array{\Closure(World): mixed, string}> */
    public static function pushesThatAreNotOrdinary(): iterable
    {
        $ordinary = 'this is not an ordinary push to main';
        yield 'a tag' => [static fn (World $w) => $w->payload['ref'] = 'refs/tags/main', $ordinary];
        yield 'another branch' => [static fn (World $w) => $w->payload['ref'] = 'refs/heads/next', $ordinary];
        yield 'a rewrite' => [static fn (World $w) => $w->payload['forced'] = true, $ordinary];
        yield 'a new branch' => [static fn (World $w) => $w->payload['created'] = true, $ordinary];
        yield 'a deleted branch' => [static fn (World $w) => $w->payload['deleted'] = true, $ordinary];
        yield 'an event that does not say' => [static function (World $w): void {
            unset($w->payload['forced']);
        }, $ordinary];
        yield 'another commit' => [static fn (World $w) => $w->payload['after'] = $w->sha['base'], $ordinary];
        yield 'several commits' => [static fn (World $w) => $w->payload['before'] = $w->sha['root'], 'not exactly one commit with one parent'];
        yield 'a merge commit' => [static function (World $w): void {
            $w->head($w->sha['merge'], 'push');
            $w->payload['after'] = $w->sha['merge'];
        }, 'not exactly one commit with one parent'];
    }

    /** @param \Closure(World): mixed $break */
    #[DataProvider('pushesThatAreNotOrdinary')]
    public function testAPushThatIsNotOneOrdinaryCommit(\Closure $break, string $reason): void
    {
        foreach ([$this->codePush(), $this->releasePush()] as $world) {
            $break($world);
            $this->assertComplete($reason, $world->decide());
        }
    }

    // ── what is not: the proof ───────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{\Closure(World, string): mixed, string}> */
    public static function runsThatProveNothing(): iterable
    {
        yield 'no run' => [static fn (World $w, string $c) => World::replace($w->checks($c), ['total_count' => 0, 'check_runs' => []]), 'no complete list of runs'];
        yield 'more runs than listed' => [static fn (World $w, string $c) => $w->checks($c)['total_count'] = 2, 'no complete list of runs'];
        yield 'an answer without runs' => [static fn (World $w, string $c) => World::replace($w->checks($c), ['message' => 'Bad credentials']), 'no complete list of runs'];
        yield 'a failed run' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['conclusion'] = 'failure', 'did not succeed'];
        yield 'a skipped run' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['conclusion'] = 'skipped', 'did not succeed'];
        yield 'a neutral run' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['conclusion'] = 'neutral', 'did not succeed'];
        yield 'a run that has not finished' => [static function (World $w, string $c): void {
            $w->checks($c)['check_runs'][0]['status'] = 'in_progress';
        }, 'did not succeed'];
        yield 'an older run that failed' => [static function (World $w, string $c): void {
            $w->checks($c)['check_runs'][] = ['id' => 1, 'conclusion' => 'failure'] + $w->checks($c)['check_runs'][0];
            $w->checks($c)['total_count'] = 2;
        }, 'did not succeed'];
        yield 'another app with the same name' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['app']['id'] = 1, 'another app reports as'];
        yield 'another app with another name' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['app']['slug'] = 'github-action', 'another app reports as'];
        yield 'another app beside ours' => [static function (World $w, string $c): void {
            $w->checks($c)['check_runs'][] = ['id' => 1, 'app' => ['id' => 1, 'slug' => 'other']] + $w->checks($c)['check_runs'][0];
            $w->checks($c)['total_count'] = 2;
        }, 'another app reports as'];
        yield 'the run of the other PHP' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['name'] = 'PHP 8.3', 'could not be read'];
        yield 'the run of another commit' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['head_sha'] = $w->sha['root'], 'could not be read'];
        yield 'a run without a number' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'][0]['id'] = '100', 'could not be read'];

        foreach (['id' => 1, 'name' => 'PHP 8.3', 'head_sha' => 'x', 'status' => 'queued', 'conclusion' => 'failure', 'run_id' => null] as $field => $value) {
            yield "a job with another {$field}" => [static fn (World $w, string $c) => $w->job($c)[$field] = $value, 'does not match its check run'];
        }
        yield 'a day that does not exist' => [static fn (World $w, string $c) => $w->run($c)['created_at'] = '2026-11-55T11:40:00Z', 'a date could not be read'];
        yield 'checks that are not a list' => [static fn (World $w, string $c) => $w->checks($c)['check_runs'] = ['one' => $w->checks($c)['check_runs'][0]], 'no complete list of runs'];
        yield 'steps that are not a list' => [static fn (World $w, string $c) => $w->job($c)['steps'] = ['one' => $w->job($c)['steps'][0]] + $w->job($c)['steps'], 'the steps of a job could not be read'];
        yield 'a run of yesterday' => [static fn (World $w, string $c) => $w->job($c)['completed_at'] = World::at(86_401), 'is not from the last 24 hours'];
        yield 'a run of tomorrow' => [static fn (World $w, string $c) => $w->job($c)['completed_at'] = World::at(-301), 'is not from the last 24 hours'];
        yield 'a run without a date' => [static fn (World $w, string $c) => $w->job($c)['completed_at'] = null, 'a date could not be read'];
        yield 'a run with a relative date' => [static fn (World $w, string $c) => $w->job($c)['completed_at'] = 'now', 'a date could not be read'];
        yield 'a run that repeats an old one' => [static fn (World $w, string $c) => $w->run($c)['created_at'] = World::at(10 * 86_400), 'did not begin in the last 24 hours'];
        yield 'a run that began yesterday' => [static fn (World $w, string $c) => $w->run($c)['created_at'] = World::at(86_401), 'did not begin in the last 24 hours'];
        yield 'a run that began after it ended' => [static fn (World $w, string $c) => $w->run($c)['created_at'] = World::at(599), 'did not begin in the last 24 hours, before it ended'];
        yield 'a run without a beginning' => [static fn (World $w, string $c) => $w->run($c)['created_at'] = null, 'a date could not be read'];
        foreach (['failure', 'cancelled', 'timed_out', null] as $conclusion) {
            yield 'a step that is no proof and ended in ' . ($conclusion ?? 'nothing') => [static fn (World $w, string $c) => $w->job($c)['steps'][4]['conclusion'] = $conclusion, 'a step of a job did not succeed'];
        }
        yield 'a step that did not finish' => [static fn (World $w, string $c) => $w->job($c)['steps'][3]['status'] = 'in_progress', 'a step of a job did not succeed'];
        yield 'a step without a name' => [static fn (World $w, string $c) => $w->job($c)['steps'][4]['name'] = null, 'a step of a job did not succeed'];
        yield 'a step that is not one' => [static fn (World $w, string $c) => $w->job($c)['steps'][] = 'x', 'a step of a job did not succeed'];
        yield 'a job without steps' => [static function (World $w, string $c): void {
            unset($w->job($c)['steps']);
        }, 'the steps of a job could not be read'];
        yield 'a job without a proof step' => [static function (World $w, string $c): void {
            array_splice($w->job($c)['steps'], 2, 1);
        }, 'a job has no record of the step "PHPStan"'];

        foreach (['id' => 1, 'path' => '.github/workflows/other.yml', 'event' => 'workflow_dispatch', 'head_sha' => 'x', 'head_branch' => 'other', 'repository' => ['full_name' => 'someone/example'], 'head_repository' => ['full_name' => 'someone/example']] as $field => $value) {
            yield "a run with another {$field}" => [static fn (World $w, string $c) => $w->run($c)[$field] = $value, "is not this workflow's on"];
        }
    }

    /** @param \Closure(World, string): mixed $break */
    #[DataProvider('runsThatProveNothing')]
    public function testARunThatProvesNothing(\Closure $break, string $reason): void
    {
        foreach ([[$this->codePush(), 'eight'], [$this->releasePush(), 'base'], [$this->releasePullRequest(), 'base']] as [$world, $commit]) {
            $break($world, $commit);
            $this->assertComplete($reason, $world->decide());
        }
    }

    /** @return iterable<string, array{\Closure(World): mixed, string}> */
    public static function pullRequestsThatProveNothing(): iterable
    {
        $none = '0 merged pull requests claim';
        yield 'no pull request: a direct push' => [static fn (World $w) => World::replace($w->pulls('squash'), []), $none];
        yield 'one that is not merged' => [static fn (World $w) => $w->pulls('squash')[0]['merged_at'] = null, $none];
        yield 'one merged as another commit' => [static fn (World $w) => $w->pulls('squash')[0]['merge_commit_sha'] = $w->sha['base'], $none];
        yield 'one merged into another branch' => [static fn (World $w) => $w->pulls('squash')[0]['base']['ref'] = 'next', $none];
        yield 'one of another repository' => [static fn (World $w) => $w->pulls('squash')[0]['base']['repo']['full_name'] = 'someone/example', $none];
        yield 'two pull requests' => [static fn (World $w) => $w->pulls('squash')[] = $w->pulls('squash')[0], '2 merged pull requests claim'];
        yield 'more than fit in a page' => [static fn (World $w) => World::replace($w->pulls('squash'), array_fill(0, 100, $w->pulls('squash')[0])), 'a listing could not be read whole'];
        yield 'an error instead of a list' => [static fn (World $w) => World::replace($w->pulls('squash'), ['message' => 'Not Found']), 'a listing could not be read whole'];
        yield 'a fork' => [static fn (World $w) => $w->pulls('squash')[0]['head']['repo']['full_name'] = 'someone/example', 'pull request #8 came from another repository'];
        yield 'a fork that is gone' => [static fn (World $w) => $w->pulls('squash')[0]['head']['repo'] = null, 'pull request #8 came from another repository'];
        yield 'entries that are not pull requests' => [static fn (World $w) => World::replace($w->pulls('squash'), ['x']), 'a listing could not be read whole'];
        yield 'pull requests that are not a list' => [static fn (World $w) => World::replace($w->pulls('squash'), ['first' => $w->pulls('squash')[0]]), 'a listing could not be read whole'];
        yield 'one without a number' => [static fn (World $w) => $w->pulls('squash')[0]['number'] = null, 'the merged pull request could not be read'];
        yield 'one without a commit' => [static fn (World $w) => $w->pulls('squash')[0]['head']['sha'] = null, 'the merged pull request could not be read'];
        yield 'one whose branch is gone' => [static fn (World $w) => $w->pulls('squash')[0]['head']['ref'] = null, 'the merged pull request could not be read'];
        yield 'the record of another commit' => [static fn (World $w) => $w->api["/repos/getmilpa/example/git/commits/{$w->sha['eight']}"]['sha'] = $w->sha['seven'], 'the tree is not the one of pull request #8'];
        yield 'one without a branch' => [static fn (World $w) => $w->pulls('squash')[0]['head']['ref'] = '', 'the merged pull request could not be read'];
        yield 'one whose commit is a path' => [static fn (World $w) => $w->pulls('squash')[0]['head']['sha'] = '../../x', 'the merged pull request could not be read'];
        yield 'another tree: the base moved before the merge' => [static fn (World $w) => $w->api["/repos/getmilpa/example/git/commits/{$w->sha['eight']}"]['tree']['sha'] = $w->tree['seven'], 'the tree is not the one of pull request #8'];
        yield 'main moved and came back' => [static fn (World $w) => $w->api["/repos/getmilpa/example/compare/{$w->sha['base']}...{$w->sha['eight']}?per_page=1&page=2"]['merge_base_commit']['sha'] = $w->sha['root'], 'main moved under pull request #8'];
        foreach (['base_ref_changed', 'base_ref_force_pushed', 'automatic_base_change_succeeded'] as $event) {
            yield "its history says {$event}" => [static fn (World $w) => $w->events(8)[] = ['event' => $event], 'the base of pull request #8 changed'];
        }
        yield 'a history that does not fit in a page' => [static fn (World $w) => World::replace($w->events(8), array_fill(0, 100, ['event' => 'labeled'])), 'a listing could not be read whole'];
        yield 'a history with an entry that says nothing' => [static fn (World $w) => $w->events(8)[] = ['id' => 1], 'the history of pull request #8 could not be read'];
        yield 'a history with an empty entry' => [static fn (World $w) => $w->events(8)[] = ['event' => ''], 'the history of pull request #8 could not be read'];
        yield 'a history that says nothing' => [static fn (World $w) => World::replace($w->events(8), []), 'the history of pull request #8 could not be read'];
        yield 'main was rewritten' => [static fn (World $w) => $w->moves()[] = ['activity_type' => 'force_push', 'ref' => 'refs/heads/main', 'after' => $w->sha['root']], 'main was rewritten this week'];
        yield 'main was deleted and made again' => [static fn (World $w) => $w->moves()[] = ['activity_type' => 'branch_creation', 'ref' => 'refs/heads/main', 'after' => $w->sha['root']], 'main was rewritten this week'];
        yield 'a record of another branch' => [static fn (World $w) => $w->moves()[1]['ref'] = 'refs/heads/next', 'the record of main is of something else'];
        yield 'a record of main that is behind' => [static fn (World $w) => array_shift($w->moves()), 'the record of main does not have'];
        yield 'a record of main that does not fit in a page' => [static fn (World $w) => World::replace($w->moves(), array_fill(0, 100, $w->moves()[0])), 'a listing could not be read whole'];
        yield 'another pull request is open from its branch' => [static fn (World $w) => $w->fromBranch(8)[] = ['number' => 9, 'closed_at' => null] + $w->fromBranch(8)[0], 'another pull request from the branch of #8 was open'];
        yield 'another one closed after the run began' => [static fn (World $w) => $w->fromBranch(8)[] = ['number' => 6, 'closed_at' => World::at(1100)] + $w->fromBranch(8)[0], 'another pull request from the branch of #8 was open'];
        yield 'another one closed just before the run began' => [static fn (World $w) => $w->fromBranch(8)[] = ['number' => 6, 'closed_at' => World::at(1230)] + $w->fromBranch(8)[0], 'another pull request from the branch of #8 was open'];
        yield 'more pull requests than fit in a page' => [static function (World $w): void {
            $older = ['number' => 6, 'closed_at' => World::at(90_000)] + $w->fromBranch(8)[0];
            World::replace($w->fromBranch(8), [$w->fromBranch(8)[0], ...array_fill(0, 99, $older)]);
        }, 'a listing could not be read whole'];
        yield 'a listing that is not a list' => [static fn (World $w) => World::replace($w->fromBranch(8), ['first' => $w->fromBranch(8)[0]]), 'a listing could not be read whole'];
        yield 'a listing with the branch of a fork' => [static fn (World $w) => $w->fromBranch(8)[0]['head']['repo']['full_name'] = 'someone/example', 'the pull requests of the branch could not be read'];
        $elsewhere = ['repo' => ['url' => 'https://api.github.com/repos/someone/example']];
        foreach ([
            'another number' => ['number' => 9], 'another base' => ['base' => ['ref' => 'next']], 'another branch' => ['head' => ['ref' => 'branch/9']],
            'another commit' => ['head' => ['sha' => str_repeat('0', 40)]], 'the base of another repository' => ['base' => $elsewhere], 'the branch of a fork' => ['head' => $elsewhere],
            'a base without its repository' => ['base' => ['repo' => null]], 'a branch without its repository' => ['head' => ['repo' => null]],
        ] as $name => $other) {
            yield "a run that names {$name}" => [static fn (World $w) => $w->run('eight')['pull_requests'] = [array_replace_recursive($w->owner(), $other)], 'the run says it is not of pull request #8'];
        }
        yield 'a run of two pull requests' => [static fn (World $w) => $w->run('eight')['pull_requests'] = [$w->owner(), ['number' => 9] + $w->owner()], 'the run says it is not of pull request #8'];
        yield 'a run whose pull requests are not a list' => [static fn (World $w) => $w->run('eight')['pull_requests'] = ['one' => $w->owner()], 'the run says it is not of pull request #8'];
        yield 'a run whose pull request is only a text' => [static fn (World $w) => $w->run('eight')['pull_requests'] = ['8'], 'the run says it is not of pull request #8'];
        yield 'a run that does not say whose it is' => [static function (World $w): void {
            unset($w->run('eight')['pull_requests']);
        }, 'the run says it is not of pull request #8'];
        yield 'a run older than the pull request' => [static fn (World $w) => $w->pulls('squash')[0]['created_at'] = World::at(899), 'did not begin while pull request #8 was open'];
        yield 'a run begun after the merge' => [static fn (World $w) => $w->pulls('squash')[0]['merged_at'] = World::at(1501), 'did not begin while pull request #8 was open'];
        yield 'a pull request without a beginning' => [static fn (World $w) => $w->pulls('squash')[0]['created_at'] = null, 'a date could not be read'];
        yield 'a listing without it' => [static fn (World $w) => World::replace($w->fromBranch(8), []), 'pull request #8 is not listed for its own branch'];
        yield 'a listing of another branch' => [static fn (World $w) => $w->fromBranch(8)[0]['head']['ref'] = 'other', 'the pull requests of the branch could not be read'];
        yield 'one that took a shortcut itself' => [static fn (World $w) => $w->tookAShortcut('eight'), 'pull request #8 took a shortcut itself'];
        yield 'one that skipped a single proof' => [static fn (World $w) => $w->job('eight')['steps'][3]['conclusion'] = 'skipped', 'pull request #8 took a shortcut itself'];
        yield 'one with a second step of the same name, skipped' => [static fn (World $w) => $w->job('eight')['steps'][] = ['name' => 'PHPStan', 'status' => 'completed', 'conclusion' => 'skipped'], 'pull request #8 took a shortcut itself'];
    }

    /** @param \Closure(World): mixed $break */
    #[DataProvider('pullRequestsThatProveNothing')]
    public function testAPullRequestThatProvesNothing(\Closure $break, string $reason): void
    {
        $world = $this->codePush();
        $break($world);
        $this->assertComplete($reason, $world->decide());
    }

    public function testAMergeCommitIsNotProvenByItsPullRequest(): void
    {
        $world = World::releasePush($this->place(), onAMerge: true);
        $this->assertDecision(CiFastPath::RELEASE_ONLY, 'job 100 ran complete on', $world->decide());

        $world->tookAShortcut('base');
        $this->assertComplete('does not have one parent', $world->decide());
    }

    public function testTheLimitsAreInside(): void
    {
        foreach ([
            'the oldest' => ['created' => 90_000, 'began' => 86_400, 'ended' => 86_400, 'merged' => 600],
            'a clock ahead' => ['created' => 1500, 'began' => 1200, 'ended' => -300, 'merged' => 600],
            'a run that ends before it begins, by the clock' => ['created' => 1500, 'began' => 1200, 'ended' => 1500, 'merged' => 600],
            'a run before its pull request, by the clock' => ['created' => 900, 'began' => 1200, 'ended' => 900, 'merged' => 600],
            'a run after the merge, by the clock' => ['created' => 1500, 'began' => 1200, 'ended' => 900, 'merged' => 1500],
        ] as $name => $ago) {
            $world = $this->codePush();
            $world->pulls('squash')[0]['created_at'] = World::at($ago['created']);
            $world->pulls('squash')[0]['merged_at'] = World::at($ago['merged']);
            $world->run('eight')['created_at'] = World::at($ago['began']);
            $world->job('eight')['completed_at'] = World::at($ago['ended']);
            $decision = $world->decide();
            self::assertSame(CiFastPath::REUSED_PR_TREE, $decision['mode'], "{$name}: {$decision['reason']}");
        }

        $world = $this->codePush();
        $world->run('eight')['pull_requests'] = [$world->owner()];
        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'job 108', $world->decide());

        $world = $this->codePush();
        $world->fromBranch(8)[] = ['number' => 6, 'closed_at' => World::at(1200 + 3600)] + $world->fromBranch(8)[0];
        $this->assertDecision(CiFastPath::REUSED_PR_TREE, 'job 108', $world->decide());
    }

    public function testShortcutsDoNotChain(): void
    {
        foreach ([$this->releasePush(), $this->releasePullRequest()] as $world) {
            $world->tookAShortcut('base');
            $world->tookAShortcut('seven');

            $this->assertComplete('pull request #7 took a shortcut itself', $world->decide());
        }
    }

    public function testNoAnswerOfTheApiIsOptional(): void
    {
        $scenarios = [
            'code' => fn (): World => $this->codePush(),
            'release' => fn (): World => $this->releasePush(),
            'release on a reused commit' => function (): World {
                $world = $this->releasePush();
                $world->tookAShortcut('base');

                return $world;
            },
            'release pull request' => fn (): World => $this->releasePullRequest(),
        ];

        foreach ($scenarios as $name => $scenario) {
            $world = $scenario();
            self::assertNotSame(CiFastPath::FULL, $world->decide()['mode'], $name);
            $asked = array_unique($world->asked);
            $proven = $world->api;

            foreach ($asked as $path) {
                foreach (['an error' => null, 'nothing' => [], 'a message' => ['message' => 'Server Error']] as $kind => $answer) {
                    if ($answer === $proven[$path]) {
                        continue;
                    }
                    $world->api = [$path => $answer] + $proven;
                    self::assertSame(CiFastPath::FULL, $world->decide()['mode'], "{$name}: {$kind} from {$path}");
                }
            }
        }
    }

    // ── the checkout ─────────────────────────────────────────────────────────────────────────────

    public function testAShallowCheckoutNeedsTheParent(): void
    {
        foreach (['release' => $this->releasePush(), 'code' => $this->codePush()] as $name => $world) {
            World::git($world->directory, ['update-ref', 'refs/heads/main', $world->sha['squash']]);
            foreach ([1 => CiFastPath::FULL, 2 => $name === 'release' ? CiFastPath::RELEASE_ONLY : CiFastPath::REUSED_PR_TREE] as $depth => $mode) {
                $clone = "{$this->directory}/{$name}-{$depth}";
                World::git($this->directory, ['clone', '-q', '--bare', '--single-branch', '--branch', 'main', '--depth', (string) $depth, 'file://' . $world->directory, $clone]);
                $world->decide();
                $decision = CiFastPath::decide($world->env, $clone, static fn (string $path): array => $world->api[$path] ?? throw new \RuntimeException($path), World::NOW);

                $name === 'code' && $depth === 1
                    ? self::assertSame(CiFastPath::REUSED_PR_TREE, $decision['mode'], 'a reused tree is proven by HEAD alone')
                    : self::assertSame($mode, $decision['mode'], "{$name} with depth {$depth}: {$decision['reason']}");
                if ($name === 'release' && $depth === 1) {
                    self::assertStringContainsString('fetch-depth: 2', $decision['reason']);
                }
            }
        }
    }

    public function testAReplacedCommitDoesNotRewriteTheHistory(): void
    {
        $world = $this->releasePush(World::release() . World::file('src/Code.php', "<?php // more\n"));
        $clean = $this->releasePush();
        World::git($clean->directory, ['push', '-q', $world->directory, "{$clean->sha['squash']}:refs/heads/clean"]);
        World::git($world->directory, ['replace', $world->sha['squash'], $clean->sha['squash']]);

        $this->assertComplete('src/Code.php is not a release file', $world->decide());
    }

    // ── the documents, and the script as the action runs it ──────────────────────────────────────

    public function testEveryIntegrationInTheReadmeIsGuarded(): void
    {
        $readme = (string) file_get_contents(\dirname(__DIR__, 2) . '/.github/actions/ci-fast-path/README.md');
        self::assertSame(3, preg_match_all('/```yaml\n(.*?)```/s', $readme, $blocks));

        foreach ($blocks[1] as $i => $workflow) {
            self::assertSame(1, preg_match('/proof-steps: \|\n((?: {12}.+\n)+)/', $workflow, $list));
            self::assertStringContainsString('ci-fast-path@<commit>', $workflow);
            $workflow = str_replace('<commit>', str_repeat('0', 40), $i === 0 ? $workflow : "jobs:\n  verify:\n    steps:\n{$workflow}");
            $change = str_contains($workflow, 'version-files: .milpa/framework.json') ? World::file('.milpa/framework.json', '{"version": "0.2.0"}') : '';
            $world = $this->releasePullRequest(World::release() . $change, $workflow);
            $world->env['GITHUB_JOB'] = 'verify';
            $world->env['FAST_PATH_VERSION_FILES'] = $change === '' ? '' : '.milpa/framework.json';
            $world->env['FAST_PATH_PROOF_STEPS'] = $list[1];
            foreach (preg_split('/\n/', $list[1], -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
                $world->job('base')['steps'][] = ['name' => trim($name), 'status' => 'completed', 'conclusion' => 'success'];
            }

            $this->assertDecision(CiFastPath::RELEASE_ONLY, 'only release 0.2.0 changed', $world->decide());
        }
    }

    public function testTheReadmeAsksForWhatTheToolReads(): void
    {
        $readme = (string) file_get_contents(\dirname(__DIR__, 2) . '/.github/actions/ci-fast-path/README.md');
        foreach (['actions', 'checks', 'contents', 'issues', 'pull-requests'] as $permission) {
            self::assertStringContainsString("\n  {$permission}: read\n", $readme);
        }
    }

    public function testTheActionReadsAndWritesWhatItPromises(): void
    {
        $world = $this->codePush();
        [$exit, $output, $said] = $this->action($world, 'proven');

        self::assertSame(0, $exit);
        self::assertSame("mode=reused_pr_tree\nfull=false\nreason=this tree was verified: job 108 ran complete in pull request #8\n", $output);
        self::assertStringStartsWith('::notice title=CI fast path::reused_pr_tree: ', $said);
        self::assertStringNotContainsString('TEST_TOKEN_PLACEHOLDER', $output . $said);
    }

    /** @return iterable<string, array{string, string}> */
    public static function serversThatDoNotAnswer(): iterable
    {
        yield 'a server that fails' => ['500', 'the API answered 500 to'];
        yield 'a token that is refused' => ['401', 'the API answered 401 to'];
        yield 'a redirect' => ['302', 'the API answered 302 to'];
        yield 'an answer cut short' => ['cut', 'the API answered 200 to'];
        yield 'no server' => ['none', 'the API answered nothing to'];
    }

    #[DataProvider('serversThatDoNotAnswer')]
    public function testAnApiThatDoesNotAnswerIsACompleteRun(string $behaviour, string $reason): void
    {
        [$exit, $output, $said] = $this->action($this->codePush(), $behaviour);

        self::assertSame(0, $exit);
        self::assertStringStartsWith("mode=full\nfull=true\nreason=", $output);
        self::assertStringContainsString($reason, $output);
        self::assertStringNotContainsString('TEST_TOKEN_PLACEHOLDER', $output . $said);
    }

    public function testADecisionThatDiesIsACompleteRun(): void
    {
        $bin = $this->directory . '/bin';
        mkdir($bin);
        file_put_contents("{$bin}/php", "#!/bin/sh\nprintf 'mode=release_only\\nfull=false\\n' >> \"\$GITHUB_OUTPUT\"\nexit 255\n");
        chmod("{$bin}/php", 0o755);
        [$exit, $output] = $this->action($this->codePush(), 'none', "{$bin}:" . getenv('PATH'));

        self::assertSame(0, $exit);
        self::assertStringEndsWith("mode=full\nfull=true\nreason=the decision itself failed\n", $output);
    }

    public function testOnlyTheTwoShortcutsSkipAnything(): void
    {
        self::assertSame("mode=full\nfull=true\nreason=x\n", CiFastPath::outputs(['mode' => 'anything', 'reason' => 'x']));
        self::assertSame("mode=full\nfull=true\nreason=a?full=false\n", CiFastPath::outputs(['mode' => 'full', 'reason' => "a\nfull=false"]));
        foreach (['::error::x' => ':error:x', ':::error:::x' => ':error:x', ':::::' => ':', "a%0A`b`\x1b" => 'a?0A?b??'] as $said => $plain) {
            self::assertSame($plain, CiFastPath::plain($said));
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────

    private static function versionFile(string $version): string
    {
        return World::file('.milpa/example.json', "{\n  \"\$comment\": \"0.1.0\",\n  \"version\": \"{$version}\"\n}\n");
    }

    private function releasePullRequest(?string $change = null, string $workflow = World::CI, string $released = '0.1.0'): World
    {
        return World::releasePullRequest($this->place(), $change, $workflow, $released);
    }

    private function releasePush(?string $change = null, string $workflow = World::CI): World
    {
        return World::releasePush($this->place(), $change, $workflow);
    }

    private function codePush(?string $change = null, string $workflow = World::CI): World
    {
        return World::codePush($this->place(), $change, $workflow);
    }

    private function place(): string
    {
        return $this->directory . '/' . bin2hex(random_bytes(4));
    }

    /** @param array{mode: string, reason: string} $decision */
    private function assertDecision(string $mode, string $reason, array $decision): void
    {
        self::assertSame($mode, $decision['mode'], $decision['reason']);
        self::assertStringContainsString($reason, $decision['reason']);
    }

    /** @param array{mode: string, reason: string} $decision */
    private function assertComplete(string $reason, array $decision): void
    {
        $this->assertDecision(CiFastPath::FULL, $reason, $decision);
    }

    /**
     * Runs the script of action.yml in bash, as a composite action does, against a local API.
     *
     * @return array{int, string, string} the exit code, the step's output file and what it printed
     */
    private function action(World $world, string $behaviour, ?string $path = null): array
    {
        $world->decide();
        $root = \dirname(__DIR__, 2);
        self::assertSame(1, preg_match('/^      run: \|\n((?: {8}.*\n)+)/m', (string) file_get_contents("{$root}/.github/actions/ci-fast-path/action.yml"), $script));

        $port = $this->serve($world, $behaviour);
        $output = $this->directory . '/output';
        touch($output);
        $process = proc_open(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $script[1]], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $this->directory . '/errors', 'w']], $pipes, null, $world->env + [
            'PATH' => $path ?? (string) getenv('PATH'),
            'GITHUB_ACTION_PATH' => "{$root}/.github/actions/ci-fast-path",
            'GITHUB_WORKSPACE' => $world->directory,
            'GITHUB_OUTPUT' => $output,
            'GITHUB_TOKEN' => 'TEST_TOKEN_PLACEHOLDER',
            'GITHUB_API_URL' => "http://127.0.0.1:{$port}",
        ]);
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string) file_get_contents($output), $said . file_get_contents($this->directory . '/errors')];
    }

    /** Starts the local API and returns its port; dates are moved to the present, which the script reads itself. */
    private function serve(World $world, string $behaviour): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        if ($behaviour === 'none') {
            return $port;
        }

        $shift = time() - World::NOW;
        array_walk_recursive($world->api, static function (mixed &$value, int|string $key) use ($shift): void {
            if (\is_string($value) && str_ends_with((string) $key, '_at')) {
                $value = gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($value) + $shift);
            }
        });
        $router = $this->directory . '/router.php';
        file_put_contents($router, '<?php $api = ' . var_export($world->api, true) . '; $behaviour = ' . var_export($behaviour, true) . ';' . <<<'ROUTER'

            $path = $_SERVER['REQUEST_URI'];
            if ($path === '/ready') { echo 'ready'; return; }
            if (str_starts_with($path, '/elsewhere')) { echo json_encode($api[substr($path, 10)] ?? null); return; }
            if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer TEST_TOKEN_PLACEHOLDER') { http_response_code(401); echo '{}'; return; }
            if ($behaviour === '302') { header('Location: /elsewhere' . $path, true, 302); return; }
            if ($behaviour === 'cut') { echo substr((string) json_encode($api[$path] ?? null), 0, -1); return; }
            http_response_code($behaviour === 'proven' ? (isset($api[$path]) ? 200 : 404) : (int) $behaviour);
            echo json_encode($api[$path] ?? ['message' => 'Not Found']);
            ROUTER);

        $server = proc_open([\PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100 && @file_get_contents("http://127.0.0.1:{$port}/ready") !== 'ready'; ++$i) {
            usleep(50_000);
        }

        return $port;
    }
}
