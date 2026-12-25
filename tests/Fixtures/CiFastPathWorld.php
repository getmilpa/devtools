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

namespace Milpa\DevTools\Tests\Fixtures;

use Milpa\DevTools\Tools\CiFastPath;

/**
 * A real git repository and the answers GitHub would give about it, for the controls of the CI fast path.
 *
 * The history has one shape. `base` is a commit of main brought by pull request #7; the change under
 * test sits on top of it, brought by pull request #8:
 *
 *     root ── base ── HEAD             HEAD is the squash on a push, or the merge GitHub makes for a
 *       └─ seven   └── eight           pull request (parents: base, eight)
 *
 * Each scenario starts proven. A control breaks one thing and expects a complete run. The answers copy
 * the shape of the ones recorded from the API, cut to the fields the tool reads.
 */
final class CiFastPathWorld
{
    public const REPOSITORY = 'getmilpa/example';
    public const JOB = 'PHP 8.4';
    public const NOW = 1_798_200_000;
    public const PROOFS = ['PHPStan', 'PHPUnit (parallel) + coverage floor'];
    public const WORKFLOW = '.github/workflows/ci.yml';
    public const MANIFEST = '.github/.release-please-manifest.json';

    public const CI = <<<'YAML'
        on:
          push:
            branches: [main]
          pull_request:

        jobs:
          test:
            name: PHP ${{ matrix.php }}
            steps:
              - uses: actions/checkout@v4

              - name: CI fast path
                id: path
                uses: getmilpa/devtools/.github/actions/ci-fast-path@0123456789abcdef0123456789abcdef01234567 # main
                with:
                  proof-steps: |
                    PHPStan
                    PHPUnit (parallel) + coverage floor

              - name: PHPStan
                if: steps.path.outputs.full != 'false'
                run: vendor/bin/phpstan analyse

              - name: PHPUnit (parallel) + coverage floor
                if: steps.path.outputs.full != 'false'
                run: |
                  vendor/bin/paratest

              - name: Attribution gate
                run: php tools/verify-attribution.php

        YAML;

    /** @var array<string, string> */
    public array $env;

    /** @var array<mixed> */
    public array $payload;

    /** @var array<string, mixed> What the API answers, by path; a path that is not here is a 404. */
    public array $api = [];

    /** @var array<string, string> The commits, by the names of the drawing above. */
    public array $sha = [];

    /** @var array<string, string> Their trees. */
    public array $tree = [];

    /** @var list<string> */
    public array $asked = [];

    private function __construct(public readonly string $directory)
    {
    }

    /** A pull request that is only a release, on a base that ran complete. */
    public static function releasePullRequest(string $directory, ?string $change = null, string $workflow = self::CI, string $released = '0.1.0'): self
    {
        $world = self::build($directory, $change ?? self::release(), $workflow, released: $released);
        $world->head($world->sha['merge'], 'pull_request');
        $world->payload = ['action' => 'opened', 'number' => 8, 'pull_request' => [
            'number' => 8,
            'base' => ['ref' => 'main', 'sha' => $world->sha['base'], 'repo' => ['full_name' => self::REPOSITORY]],
            'head' => ['ref' => 'release', 'sha' => $world->sha['eight'], 'repo' => ['full_name' => self::REPOSITORY]],
        ]];

        return $world;
    }

    /** The same release, already squashed on main; its own pull request took the shortcut. */
    public static function releasePush(string $directory, ?string $change = null, string $workflow = self::CI, bool $onAMerge = false): self
    {
        $world = self::codePush($directory, $change ?? self::release(), $workflow, $onAMerge);
        $world->tookAShortcut('eight');

        return $world;
    }

    /** A push to main that brings the tree pull request #8 verified. */
    public static function codePush(string $directory, ?string $change = null, string $workflow = self::CI, bool $onAMerge = false): self
    {
        $world = self::build($directory, $change ?? self::file('src/Code.php', "<?php // eight\n"), $workflow, $onAMerge);
        $world->head($world->sha['squash'], 'push');
        $world->payload = [
            'ref' => 'refs/heads/main', 'before' => $world->sha['base'], 'after' => $world->sha['squash'],
            'created' => false, 'deleted' => false, 'forced' => false,
        ];

        return $world;
    }

    /** What release-please writes. */
    public static function release(string $version = '0.2.0'): string
    {
        return self::file('CHANGELOG.md', "# Changelog\n\n## [{$version}](https://example.invalid) (2026-12-25)\n\n* more\n\n## 0.1.0 (2026-12-01)\n")
            . self::file(self::MANIFEST, "{\n  \".\": \"{$version}\"\n}\n");
    }

    /** One file of a commit, as `git fast-import` reads it. */
    public static function file(string $path, string $content, string $mode = '100644'): string
    {
        return "M {$mode} inline {$path}\ndata " . \strlen($content) . "\n{$content}\n";
    }

    /** @return array{mode: string, reason: string} */
    public function decide(): array
    {
        file_put_contents($this->env['GITHUB_EVENT_PATH'], json_encode($this->payload, \JSON_THROW_ON_ERROR));
        $this->asked = [];

        return CiFastPath::decide($this->env, $this->directory, function (string $path): array {
            $this->asked[] = $path;
            $answer = $this->api[$path] ?? null;

            return \is_array($answer) ? $answer : throw new \RuntimeException('the API answered 404 to ' . strtok($path, '?'));
        }, self::NOW);
    }

    /** Leaves the record a shortcut leaves: the job succeeded and its proof steps were skipped. */
    public function tookAShortcut(string $commit): void
    {
        foreach ($this->job($commit)['steps'] as &$step) {
            if (\in_array($step['name'], self::PROOFS, true)) {
                $step['conclusion'] = 'skipped';
            }
        }
    }

    /** @return array<mixed> The job on a commit: 'base' on main, 'seven' and 'eight' in their pull requests, 'own' for this one. */
    public function &job(string $commit): array
    {
        return $this->api['/repos/' . self::REPOSITORY . '/actions/jobs/' . self::id($commit)];
    }

    /** @return array<mixed> */
    public function &run(string $commit): array
    {
        return $this->api['/repos/' . self::REPOSITORY . '/actions/runs/' . self::id($commit) * 10];
    }

    /** @return array<mixed> */
    public function &checks(string $commit): array
    {
        return $this->api['/repos/' . self::REPOSITORY . "/commits/{$this->sha[$commit]}/check-runs?check_name=PHP%208.4&filter=all&per_page=100"];
    }

    /** @return array<mixed> The pull requests GitHub associates with a commit of main: 'base' or 'squash'. */
    public function &pulls(string $commit): array
    {
        return $this->api['/repos/' . self::REPOSITORY . "/commits/{$this->sha[$commit]}/pulls?per_page=100"];
    }

    /** @return array<mixed> */
    public function &events(int $number): array
    {
        return $this->api['/repos/' . self::REPOSITORY . "/issues/{$number}/events?per_page=100"];
    }

    /**
     * Pull request 8 as a run names it: GitHub sends the repositories there with their url and no full name.
     *
     * @return array<string, mixed>
     */
    public function owner(): array
    {
        $repository = ['id' => 1, 'name' => 'example', 'url' => 'https://api.github.com/repos/' . self::REPOSITORY];

        return [
            'number' => 8,
            'base' => ['ref' => 'main', 'sha' => $this->sha['base'], 'repo' => $repository],
            'head' => ['ref' => 'branch/8', 'sha' => $this->sha['eight'], 'repo' => $repository],
        ];
    }

    /** @return array<mixed> The pull requests opened from the branch of #7 or #8. */
    public function &fromBranch(int $number): array
    {
        return $this->api['/repos/' . self::REPOSITORY . "/pulls?state=all&head=getmilpa%3Abranch%2F{$number}&sort=updated&direction=desc&per_page=100"];
    }

    /** @return array<mixed> What moved main this week, the latest first. */
    public function &moves(): array
    {
        return $this->api['/repos/' . self::REPOSITORY . '/activity?ref=refs/heads/main&time_period=week&per_page=100'];
    }

    /**
     * Puts another answer in the place of one of the above.
     *
     * @param array<mixed> $answer
     * @param array<mixed> $other
     */
    public static function replace(array &$answer, array $other): void
    {
        $answer = $other;
    }

    public static function at(int $secondsAgo): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', self::NOW - $secondsAgo);
    }

    /** Moves HEAD, and the commit the run says it is for. */
    public function head(string $sha, string $event): void
    {
        self::git($this->directory, ['update-ref', '--no-deref', 'HEAD', $sha]);
        $this->env['GITHUB_SHA'] = $sha;
        $this->env['GITHUB_EVENT_NAME'] = $event;
        $this->env['GITHUB_WORKFLOW_REF'] = self::REPOSITORY . '/' . self::WORKFLOW . ($event === 'push' ? '@refs/heads/main' : '@refs/pull/8/merge');
    }

    /** @param list<string> $arguments */
    public static function git(string $directory, array $arguments, string $input = ''): string
    {
        $process = proc_open(['git', '-C', $directory, ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, null, [
            'PATH' => (string) getenv('PATH'), 'HOME' => $directory, 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null',
        ]);
        if (!\is_resource($process)) {
            throw new \RuntimeException('git could not be run');
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? $output : throw new \RuntimeException('git ' . implode(' ', $arguments) . ' failed');
    }

    private static function build(string $directory, string $change, string $workflow, bool $onAMerge = false, string $released = '0.1.0'): self
    {
        $world = new self($directory);
        $world->history($change, $workflow, $onAMerge, $released);

        $world->env = [
            'GITHUB_REPOSITORY' => self::REPOSITORY,
            'GITHUB_JOB' => 'test',
            'GITHUB_RUN_ID' => (string) (self::id('own') * 10),
            'GITHUB_RUN_ATTEMPT' => '1',
            'GITHUB_EVENT_PATH' => $directory . '/.git/event.json',
            'FAST_PATH_JOB' => (string) self::id('own'),
            'FAST_PATH_PROOF_STEPS' => implode("\n", self::PROOFS) . "\n",
        ];

        $world->api['/repos/' . self::REPOSITORY . '/actions/jobs/' . self::id('own')] = [
            'id' => self::id('own'), 'run_id' => self::id('own') * 10, 'name' => self::JOB, 'status' => 'in_progress', 'conclusion' => null,
        ];
        $world->api['/repos/' . self::REPOSITORY . '/activity?ref=refs/heads/main&time_period=week&per_page=100'] = [
            ['activity_type' => 'pr_merge', 'ref' => 'refs/heads/main', 'after' => $world->sha['squash']],
            ['activity_type' => 'pr_merge', 'ref' => 'refs/heads/main', 'after' => $world->sha['base']],
        ];
        $world->recordRun('base', 'push', 'main');
        $world->recordPullRequest(7, 'seven', 'base', 'root');
        $world->recordPullRequest(8, 'eight', 'squash', 'base');

        return $world;
    }

    private function history(string $change, string $workflow, bool $onAMerge, string $released): void
    {
        self::git(\dirname($this->directory), ['init', '-q', '-b', 'main', $this->directory]);

        $root = self::file(self::WORKFLOW, $workflow)
            . self::file('src/Code.php', "<?php // root\n")
            . self::file('src/Other.php', "<?php // other\n")
            . self::file('composer.json', "{\n  \"version\": \"0.1.0\"\n}\n")
            . self::file('CHANGELOG.md', "# Changelog\n\n## 0.1.0 (2026-12-01)\n")
            . self::file(self::MANIFEST, "{\n  \".\": \"{$released}\"\n}\n")
            . self::file('.milpa/example.json', "{\n  \"\$comment\": \"0.1.0\",\n  \"version\": \"0.1.0\"\n}\n")
            . self::file('.milpa/twice.json', '{"version": "0.1.0", "requires": {"version": "0.1.0"}}')
            . self::file('.milpa/nested.json', '{"requires": {"version": "0.1.0"}, "version": "0.0.9"}')
            . self::file('.milpa/escaped.json', '{"\u0076ersion": "0.1.0", "requires": {"version": "0.1.0"}}')
            . self::file('.milpa/ahead.json', '{"requires": {"version": "0.1.0"}, "version": "0.2.0"}')
            . self::file('.milpa/framework.json', '{"version": "0.1.0"}')
            . self::file('.gitmodules', "[submodule \"library\"]\n\tpath = library\n\turl = ../library\n\tignore = all\n")
            . 'M 160000 ' . str_repeat('a', 40) . " library\n";
        $seven = self::file('src/Code.php', "<?php // seven\n");

        $stream = '';
        foreach ([
            ['root', [], $root],
            ['seven', ['root'], $seven],
            ['base', $onAMerge ? ['root', 'seven'] : ['root'], $seven],
            ['eight', ['base'], $change],
            ['squash', ['base'], $change],
            ['merge', ['base', 'eight'], $change],
            ['octopus', ['base', 'eight', 'seven'], $change],
        ] as [$name, $parents, $files]) {
            $stream .= "commit refs/heads/{$name}\ncommitter Example <example@example.invalid> 1798100000 +0000\ndata " . \strlen($name) . "\n{$name}\n";
            foreach ($parents as $index => $parent) {
                $stream .= ($index === 0 ? 'from' : 'merge') . " refs/heads/{$parent}\n";
            }
            $stream .= $files . "\n";
        }
        self::git($this->directory, ['fast-import', '--quiet', '--date-format=raw'], $stream);

        $names = ['root', 'seven', 'base', 'eight', 'squash', 'merge', 'octopus'];
        $commits = explode("\n", trim(self::git($this->directory, ['rev-parse', ...$names])));
        $trees = explode("\n", trim(self::git($this->directory, ['rev-parse', ...array_map(static fn (string $name): string => "{$name}^{tree}", $names)])));
        $this->sha = array_combine($names, $commits);
        $this->tree = array_combine($names, $trees);
    }

    private function recordPullRequest(int $number, string $head, string $merged, string $parent): void
    {
        $repository = ['full_name' => self::REPOSITORY];
        $pull = [
            'number' => $number, 'state' => 'closed', 'created_at' => self::at(1500), 'merged_at' => self::at(600), 'closed_at' => self::at(600), 'merge_commit_sha' => $this->sha[$merged],
            'base' => ['ref' => 'main', 'repo' => $repository],
            'head' => ['ref' => "branch/{$number}", 'sha' => $this->sha[$head], 'repo' => $repository],
        ];
        $at = '/repos/' . self::REPOSITORY;

        $this->api["{$at}/commits/{$this->sha[$merged]}/pulls?per_page=100"] = [$pull];
        $this->api["{$at}/git/commits/{$this->sha[$head]}"] = ['sha' => $this->sha[$head], 'tree' => ['sha' => $this->tree[$head]]];
        $this->api["{$at}/compare/{$this->sha[$parent]}...{$this->sha[$head]}?per_page=1&page=2"] = ['status' => 'ahead', 'behind_by' => 0, 'merge_base_commit' => ['sha' => $this->sha[$parent]]];
        $this->api["{$at}/issues/{$number}/events?per_page=100"] = [['event' => 'merged'], ['event' => 'closed'], ['event' => 'head_ref_deleted']];
        $this->api["{$at}/pulls?state=all&head=getmilpa%3Abranch%2F{$number}&sort=updated&direction=desc&per_page=100"] = [$pull];
        $this->recordRun($head, 'pull_request', "branch/{$number}");
    }

    private function recordRun(string $commit, string $event, string $branch): void
    {
        $id = self::id($commit);
        $at = '/repos/' . self::REPOSITORY;
        $done = ['status' => 'completed', 'conclusion' => 'success'];
        $identity = ['id' => $id, 'name' => self::JOB, 'head_sha' => $this->sha[$commit]];

        $this->api["{$at}/commits/{$this->sha[$commit]}/check-runs?check_name=PHP%208.4&filter=all&per_page=100"] = [
            'total_count' => 1,
            'check_runs' => [$identity + $done + ['app' => ['id' => 15368, 'slug' => 'github-actions']]],
        ];
        $this->api["{$at}/actions/jobs/{$id}"] = $identity + $done + [
            'run_id' => $id * 10, 'completed_at' => self::at(900),
            'steps' => array_map(static fn (string $name): array => ['name' => $name] + $done, ['Set up job', 'CI fast path', ...self::PROOFS, 'Attribution gate']),
        ];
        $this->api["{$at}/actions/runs/" . $id * 10] = [
            'id' => $id * 10, 'path' => self::WORKFLOW, 'event' => $event, 'head_sha' => $this->sha[$commit], 'head_branch' => $branch,
            'created_at' => self::at(1200), 'pull_requests' => [],
            'repository' => ['full_name' => self::REPOSITORY], 'head_repository' => ['full_name' => self::REPOSITORY],
        ];
    }

    private static function id(string $commit): int
    {
        return ['own' => 900, 'base' => 100, 'seven' => 107, 'eight' => 108][$commit];
    }
}
