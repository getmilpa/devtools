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

namespace Milpa\DevTools\Tools;

require_once __DIR__ . '/workflow-reader.php';

/**
 * CI fast path: decides, inside a required job, whether its heavy steps would only repeat a proof.
 *
 * The job always runs and always reports under its own name. This tool answers one of three modes,
 * and everything that is not proven is `full`:
 *
 *   release_only     the change is exactly a release (changelog, manifest and, where a repository names
 *                    them, the version of its version files) on top of a commit this same job verified;
 *   reused_pr_tree   a push to main whose tree this same job already verified in the pull request;
 *   full             anything else, including any doubt, any error and any re-run.
 *
 * WHAT COUNTS AS VERIFIED. Never a text a run left behind. GitHub's own record of the job has to say
 * that each step named in `proof-steps` ran and succeeded; a run that took a shortcut has those steps
 * as `skipped`, so a shortcut can never be the proof of another one. The names mean something because
 * this job is read first in the workflow at HEAD: it takes this decision once, unconditionally, from a
 * full commit, and every step with such a name is guarded by it.
 *
 * WHY A PULL REQUEST'S RUN PROVES A TREE. A `pull_request` run checks out the merge of the branch into
 * its base, not the branch. When the parent of HEAD is an ancestor of the branch, merging any earlier
 * main into the branch changes nothing, so the tree that ran is the tree of the branch, and that one is
 * compared with HEAD's. It needs the base to have been this main all along: a rewritten main, a pull
 * request whose base changed, or another one from the same branch open when the run began, refuses the
 * proof. The same commit could have run against another base, with another workflow. A re-run keeps the
 * commit of the first attempt, so the age that counts is the one of the run, not only of its last job.
 *
 * ONE HOP. A release may stand on a commit of main that itself reused its pull request; that pull
 * request is then asked directly. Nothing goes further back.
 *
 * HOW TO FORCE A COMPLETE RUN. Re-run the job: only a first attempt may take a shortcut.
 *
 * The integration, with the permissions and the fetch depth it needs, is in
 * .github/actions/ci-fast-path/README.md; the controls are in
 * tests/Tools/AShortcutIsAProofOrACompleteRunTest.php.
 */
final class CiFastPath
{
    public const FULL = 'full';
    public const RELEASE_ONLY = 'release_only';
    public const REUSED_PR_TREE = 'reused_pr_tree';

    /** What every release changes, and all it may change unless a repository names a version file. */
    public const RELEASE_FILES = [self::CHANGELOG, self::MANIFEST];

    private const CHANGELOG = 'CHANGELOG.md';
    private const MANIFEST = '.github/.release-please-manifest.json';

    /** GitHub Actions, as GitHub names it on the check runs it creates. */
    private const ACTIONS_APP = 15368;
    private const ACTIONS_SLUG = 'github-actions';

    /** A proof expires: dependencies resolve anew on every run. */
    private const FRESH_SECONDS = 86400;
    private const CLOCK_SKEW_SECONDS = 300;
    private const EVENT_DELAY_SECONDS = 3600;

    private const MAIN = 'main';
    private const PAGE = 100;
    private const SHA = '/\A[0-9a-f]{40}\z/';

    /** SemVer 2.0.0, without build metadata: no release of the family carries it. */
    private const SEMVER = '/\A(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2}(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?\z/';

    private string $repository = '';
    private string $workflow = '';
    private string $job = '';

    /** @var list<string> */
    private array $proofSteps = [];

    /** @var list<string> */
    private array $versionFiles = [];

    /**
     * @param array<string, string>          $env       the environment it may read
     * @param string                         $workspace the checkout
     * @param callable(string): array<mixed> $fetch     answers an API path with the decoded JSON, or throws
     * @param int                            $now       the present, in Unix time
     */
    private function __construct(
        private readonly array $env,
        private readonly string $workspace,
        private $fetch,
        private readonly int $now,
    ) {
    }

    /**
     * Decides the mode. It never throws: what cannot be proven is a complete run, with the reason.
     *
     * @param array<string, string>          $env
     * @param callable(string): array<mixed> $fetch
     *
     * @return array{mode: string, reason: string}
     */
    public static function decide(array $env, string $workspace, callable $fetch, int $now): array
    {
        try {
            return (new self($env, $workspace, $fetch, $now))->judge();
        } catch (\RuntimeException $e) {
            return ['mode' => self::FULL, 'reason' => self::plain($e->getMessage())];
        } catch (\Throwable $e) {
            return ['mode' => self::FULL, 'reason' => self::plain('unexpected ' . $e::class)];
        }
    }

    /**
     * The lines a decision leaves in the step's output file.
     *
     * @param array{mode: string, reason: string} $decision
     */
    public static function outputs(array $decision): string
    {
        $fast = \in_array($decision['mode'], [self::RELEASE_ONLY, self::REUSED_PR_TREE], true);

        return sprintf("mode=%s\nfull=%s\nreason=%s\n", $fast ? $decision['mode'] : self::FULL, $fast ? 'false' : 'true', self::plain($decision['reason']));
    }

    /**
     * One printable line: file names and API answers reach the log, where a line can be a command.
     */
    public static function plain(string $text): string
    {
        return substr((string) preg_replace(['/[^\x20-\x7E]+|[%`]/', '/::+/'], ['?', ':'], $text), 0, 400);
    }

    /** @return array{mode: string, reason: string} */
    private function judge(): array
    {
        $event = $this->env('GITHUB_EVENT_NAME', '/\A(?:push|pull_request)\z/', 'only a push or a pull request can take a shortcut');
        $this->env('GITHUB_RUN_ATTEMPT', '/\A1\z/', 'a re-run asks for the complete run');
        $this->repository = $this->env('GITHUB_REPOSITORY', '~\A[\w.-]+/[\w.-]+\z~', 'the repository is not named');
        $this->proofSteps = self::lines($this->env['FAST_PATH_PROOF_STEPS'] ?? '');
        $this->versionFiles = self::lines($this->env['FAST_PATH_VERSION_FILES'] ?? '');

        $ref = $this->env('GITHUB_WORKFLOW_REF', '~\A[^@]+\.ya?ml@.+\z~', 'the workflow is not named');
        [$file] = explode('@', $ref, 2);
        if (!str_starts_with($file, $this->repository . '/.github/workflows/')) {
            throw new \RuntimeException('the workflow does not live in this repository');
        }
        $this->workflow = substr($file, \strlen($this->repository) + 1);

        $head = $this->env('GITHUB_SHA', self::SHA, 'the commit is not named');
        if (trim($this->git(['rev-parse', '--verify', 'HEAD^{commit}'])) !== $head) {
            throw new \RuntimeException('the checkout is not the commit this run is for');
        }

        $payload = $this->payload();
        $commit = $this->commit($head);
        $this->proofStepsAreGuarded($head);

        return $event === 'push' ? $this->push($payload, $head, $commit) : $this->pullRequest($payload, $head, $commit);
    }

    /**
     * A pull request may only be a release, on a base this same job verified.
     *
     * @param array<mixed>                               $payload
     * @param array{tree: string, parents: list<string>} $commit
     *
     * @return array{mode: string, reason: string}
     */
    private function pullRequest(array $payload, string $head, array $commit): array
    {
        $pull = $payload['pull_request'] ?? null;
        if (($pull['base']['ref'] ?? null) !== self::MAIN
            || ($pull['base']['repo']['full_name'] ?? null) !== $this->repository
            || ($pull['head']['repo']['full_name'] ?? null) !== $this->repository
        ) {
            throw new \RuntimeException('the pull request is not from this repository into main');
        }

        // The merge GitHub made for this run: main as it was, then the branch.
        if ($commit['parents'] !== [$pull['base']['sha'] ?? null, $pull['head']['sha'] ?? null]) {
            throw new \RuntimeException("HEAD is not this pull request's merge");
        }

        $base = $commit['parents'][0];
        $version = $this->release($base, $head);
        $this->job = $this->ownJob();
        $proof = $this->mainWasVerified($base);

        return ['mode' => self::RELEASE_ONLY, 'reason' => "only release {$version} changed, and its base was verified: {$proof}"];
    }

    /**
     * A push to main may be a release on a verified commit, or bring a tree its pull request verified.
     *
     * @param array<mixed>                               $payload
     * @param array{tree: string, parents: list<string>} $commit
     *
     * @return array{mode: string, reason: string}
     */
    private function push(array $payload, string $head, array $commit): array
    {
        if (($payload['ref'] ?? null) !== 'refs/heads/' . self::MAIN
            || ($payload['after'] ?? null) !== $head
            || ($payload['created'] ?? null) !== false
            || ($payload['deleted'] ?? null) !== false
            || ($payload['forced'] ?? null) !== false
        ) {
            throw new \RuntimeException('this is not an ordinary push to main');
        }

        if (\count($commit['parents']) !== 1 || $commit['parents'][0] !== ($payload['before'] ?? null)) {
            throw new \RuntimeException('the push is not exactly one commit with one parent');
        }

        $parent = $commit['parents'][0];

        try {
            $version = $this->release($parent, $head);
        } catch (\RuntimeException $e) {
            $version = null;
            $refused = 'not a release (' . $e->getMessage() . ')';
        }

        $this->job = $this->ownJob();

        if ($version !== null) {
            try {
                $proof = $this->mainWasVerified($parent);

                return ['mode' => self::RELEASE_ONLY, 'reason' => "only release {$version} changed, and its parent was verified: {$proof}"];
            } catch (\RuntimeException $e) {
                $refused = "release {$version}, but its parent is not proven (" . $e->getMessage() . ')';
            }
        }

        try {
            return ['mode' => self::REUSED_PR_TREE, 'reason' => 'this tree was verified: ' . $this->pullRequestVerified($head)];
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($refused . '; no pull request proves this tree (' . $e->getMessage() . ')');
        }
    }

    // ── what changed: read from the objects in the checkout ───────────────────────────────────────

    /**
     * Returns the version when the difference between two commits is exactly a release, or refuses.
     */
    private function release(string $from, string $to): string
    {
        $changed = $this->changes($from, $to);
        $versionFiles = $this->admittedVersionFiles();

        foreach ([...self::RELEASE_FILES, ...$versionFiles] as $file) {
            if (!isset($changed[$file])) {
                throw new \RuntimeException("{$file} did not change");
            }
        }

        $before = self::version($this->blob($changed[self::MANIFEST][0]));
        $after = self::version($this->blob($changed[self::MANIFEST][1]));
        if (self::order($before, $after) >= 0) {
            throw new \RuntimeException("the version does not go up from {$before} to {$after}");
        }

        if (preg_match('/^#{1,3} \[?' . preg_quote($after, '/') . '\]?[ (]/m', $this->blob($changed[self::CHANGELOG][1])) !== 1) {
            throw new \RuntimeException("the changelog has no entry for {$after}");
        }

        // The version of the file itself goes from one to the other, and nothing else, byte for byte.
        foreach ($versionFiles as $file) {
            [$old, $new] = array_map($this->blob(...), $changed[$file]);
            $bumped = preg_replace('/("version"\s*:\s*")' . preg_quote($before, '/') . '"/', '${1}' . $after . '"', $old, -1, $count);
            if ($count !== 1 || $bumped !== $new || self::ownVersion($old) !== $before || self::ownVersion($new) !== $after) {
                throw new \RuntimeException("{$file} did not change its version from {$before} to {$after} and nothing else");
            }
        }

        return $after;
    }

    /**
     * The files that changed, all of them admitted and modified in place, each with its two blobs.
     *
     * @return array<string, array{string, string}>
     */
    private function changes(string $from, string $to): array
    {
        $admitted = [...self::RELEASE_FILES, ...$this->admittedVersionFiles()];
        $fields = explode("\0", $this->git(['diff-tree', '-r', '-z', '--raw', '--full-index', '--no-renames', '--ignore-submodules=none', '--no-commit-id', $from, $to]));
        if (array_pop($fields) !== '' || $fields === []) {
            throw new \RuntimeException('the change is empty or could not be read');
        }

        $changed = [];
        foreach (array_chunk($fields, 2) as [$entry, $path]) {
            if (!\in_array($path, $admitted, true)) {
                throw new \RuntimeException("{$path} is not a release file");
            }
            if (preg_match('/\A:100644 100644 ([0-9a-f]{40}) ([0-9a-f]{40}) M\z/', $entry, $blobs) !== 1) {
                throw new \RuntimeException("{$path} is not a regular file modified in place");
            }
            $changed[$path] = [$blobs[1], $blobs[2]];
        }

        return $changed;
    }

    /** @return list<string> */
    private function admittedVersionFiles(): array
    {
        foreach ($this->versionFiles as $file) {
            if (preg_match('~\A(?!.*(?:^|/)\.\.?/)(?!\.github/)[\w.-]+(?:/[\w.-]+)*\.json\z~', $file) !== 1 || basename($file) === 'composer.json') {
                throw new \RuntimeException("{$file} cannot be a version file");
            }
        }

        return $this->versionFiles;
    }

    /**
     * The version in a manifest, which holds the one of the repository and nothing else.
     */
    private static function version(string $manifest): string
    {
        // The pattern finds a repeated key and the validator finds what is not JSON: neither sees both.
        if (!json_validate($manifest) || preg_match('/\A\s*\{\s*"\."\s*:\s*"([^"]*)"\s*\}\s*\z/', $manifest, $version) !== 1) {
            throw new \RuntimeException('the release manifest is not one version for this repository');
        }
        if (preg_match(self::SEMVER, $version[1]) !== 1) {
            throw new \RuntimeException('the release manifest holds something that is not a version');
        }

        return $version[1];
    }

    private static function ownVersion(string $json): mixed
    {
        return json_decode($json, true)['version'] ?? null;
    }

    /**
     * The order of two versions as SemVer 2.0.0 gives it: `version_compare` puts 0.2.0 before 0.2.0-0.
     */
    private static function order(string $a, string $b): int
    {
        $a = explode('-', $a, 2);
        $b = explode('-', $b, 2);

        // Between the two, a version comes after its own previews.
        return self::orderParts($a[0], $b[0]) ?: \count($b) <=> \count($a) ?: self::orderParts($a[1] ?? '', $b[1] ?? '');
    }

    private static function orderParts(string $a, string $b): int
    {
        $a = explode('.', $a);
        $b = explode('.', $b);

        foreach (\array_slice($a, 0, \count($b)) as $i => $part) {
            // Numbers go before words, and compare by length first: they have no leading zeros and no limit.
            $order = ctype_digit($b[$i]) <=> ctype_digit($part)
                ?: (ctype_digit($part) ? \strlen($part) <=> \strlen($b[$i]) : 0)
                ?: strcmp($part, $b[$i]);
            if ($order !== 0) {
                return $order;
            }
        }

        return \count($a) <=> \count($b);
    }

    /**
     * Every step whose name is a proof has to be skipped by this decision, or a shortcut would leave the
     * same record as a complete run. Only this job counts, as the workflow at HEAD writes it: another
     * job may use the same names and the same ids.
     */
    private function proofStepsAreGuarded(string $head): void
    {
        if ($this->proofSteps === []) {
            throw new \RuntimeException('no proof step is named');
        }

        $id = $this->env('GITHUB_JOB', '/\A[A-Za-z_][\w-]*\z/', 'the job is not named');
        $job = WorkflowReader::read($this->git(['cat-file', 'blob', "{$head}:{$this->workflow}"]))['jobs'][$id] ?? null;
        $steps = $job['steps'] ?? null;
        if (!\is_array($steps) || preg_grep('/[A-Z]/', array_keys((array) $job)) !== []) {
            throw new \RuntimeException("the workflow has no steps for the job {$id}");
        }
        if (($job['continue-on-error'] ?? 'false') !== 'false') {
            throw new \RuntimeException("the job {$id} may fail and still pass");
        }

        $decisions = [];
        foreach ($steps as $at => $step) {
            if (!\is_array($step) || preg_grep('/[A-Z]/', array_keys($step)) !== []) {
                throw new \RuntimeException("a step of the job {$id} could not be read");
            }
            if (!\is_string($step['name'] ?? '') || str_contains($step['name'] ?? '', "\n")) {
                throw new \RuntimeException("a step of the job {$id} has a name that cannot be read for certain");
            }
            if (\is_string($step['uses'] ?? null) && stripos($step['uses'], 'ci-fast-path') !== false) {
                $decisions[] = $at;
            }
        }
        if (\count($decisions) !== 1) {
            throw new \RuntimeException("the job {$id} does not take this decision exactly once");
        }

        $guard = $this->guard($steps[$decisions[0]], array_column($steps, 'id'));
        foreach ($this->proofSteps as $name) {
            $named = array_filter($steps, static fn (array $step): bool => ($step['name'] ?? null) === $name);
            if ($named === []) {
                throw new \RuntimeException("the job {$id} has no step \"{$name}\"");
            }
            foreach ($named as $at => $step) {
                if ($at < $decisions[0] || ($step['if'] ?? null) !== $guard || isset($step['continue-on-error'])) {
                    throw new \RuntimeException("the step \"{$name}\" is not guarded by this decision");
                }
            }
        }
    }

    /**
     * The one condition that skips a step on this decision and on nothing else.
     *
     * @param array<mixed> $decision the step that takes it
     * @param list<mixed>  $ids      the ids of every step of the job
     */
    private function guard(array $decision, array $ids): string
    {
        $pinned = preg_match('~\Agetmilpa/devtools/\.github/actions/ci-fast-path@[0-9a-f]{40}\z~', $decision['uses']) === 1;
        $own = $this->repository === 'getmilpa/devtools' && $decision['uses'] === './.github/actions/ci-fast-path';
        if (!$pinned && !$own) {
            throw new \RuntimeException('this decision is not pinned to a full commit of getmilpa/devtools');
        }
        if (isset($decision['if']) || isset($decision['continue-on-error'])) {
            throw new \RuntimeException('this decision is conditional');
        }

        $id = $decision['id'] ?? null;
        if (!\is_string($id) || preg_match('/\A[A-Za-z_][\w-]*\z/', $id) !== 1) {
            throw new \RuntimeException('this decision has no id');
        }
        if (\count(array_filter($ids, static fn (mixed $other): bool => \is_string($other) && strcasecmp($other, $id) === 0)) !== 1) {
            throw new \RuntimeException("another step has the id of this decision, {$id}");
        }

        return "steps.{$id}.outputs.full != 'false'";
    }

    // ── what was verified: read from GitHub's own records ─────────────────────────────────────────

    /**
     * The name this job reports under, from its own record: two jobs of a matrix never share a proof.
     */
    private function ownJob(): string
    {
        $id = $this->env('FAST_PATH_JOB', '/\A[1-9][0-9]*\z/', 'the job does not know its own check run');
        $run = $this->env('GITHUB_RUN_ID', '/\A[1-9][0-9]*\z/', 'the job does not know its own run');
        $job = $this->fetch("/repos/{$this->repository}/actions/jobs/{$id}");

        $name = $job['name'] ?? null;
        if (($job['id'] ?? null) !== (int) $id || ($job['run_id'] ?? null) !== (int) $run || !\is_string($name) || $name === '') {
            throw new \RuntimeException('the record of this job is not its own');
        }

        return $name;
    }

    /**
     * Proves a commit of main: this job ran complete on it, or reused the pull request that did.
     */
    private function mainWasVerified(string $sha): string
    {
        ['job' => $job] = $this->succeeded($sha, 'push', self::MAIN);
        if ($this->ranComplete($job)) {
            return "job {$job['id']} ran complete on " . substr($sha, 0, 9);
        }

        return $this->pullRequestVerified($sha);
    }

    /**
     * Proves a tree of main by the one pull request that brought it.
     */
    private function pullRequestVerified(string $sha): string
    {
        ['tree' => $tree, 'parents' => $parents] = $this->commit($sha);
        if (\count($parents) !== 1) {
            throw new \RuntimeException(substr($sha, 0, 9) . ' does not have one parent');
        }

        $merged = array_values(array_filter(
            $this->listing("/repos/{$this->repository}/commits/{$sha}/pulls?per_page=" . self::PAGE),
            fn (array $pull): bool => \is_string($pull['merged_at'] ?? null)
                && ($pull['merge_commit_sha'] ?? null) === $sha
                && ($pull['base']['ref'] ?? null) === self::MAIN
                && ($pull['base']['repo']['full_name'] ?? null) === $this->repository,
        ));
        if (\count($merged) !== 1) {
            throw new \RuntimeException(\count($merged) . ' merged pull requests claim ' . substr($sha, 0, 9));
        }

        $number = $merged[0]['number'] ?? null;
        $head = $merged[0]['head']['sha'] ?? null;
        $branch = $merged[0]['head']['ref'] ?? null;
        if (!\is_int($number) || !\is_string($head) || preg_match(self::SHA, $head) !== 1 || !\is_string($branch) || $branch === '') {
            throw new \RuntimeException('the merged pull request could not be read');
        }
        if (($merged[0]['head']['repo']['full_name'] ?? null) !== $this->repository) {
            throw new \RuntimeException("pull request #{$number} came from another repository");
        }

        $commit = $this->fetch("/repos/{$this->repository}/git/commits/{$head}");
        if (($commit['sha'] ?? null) !== $head || ($commit['tree']['sha'] ?? null) !== $tree) {
            throw new \RuntimeException("the tree is not the one of pull request #{$number}");
        }

        // The second page: the first one carries the whole diff, and only the ancestor is asked for.
        $compared = $this->fetch("/repos/{$this->repository}/compare/{$parents[0]}...{$head}?per_page=1&page=2");
        if (($compared['merge_base_commit']['sha'] ?? null) !== $parents[0]) {
            throw new \RuntimeException("main moved under pull request #{$number}");
        }

        $history = [];
        foreach ($this->listing("/repos/{$this->repository}/issues/{$number}/events?per_page=" . self::PAGE) as $event) {
            $history[] = \is_string($event['event'] ?? null) ? $event['event'] : '';
        }
        if (!\in_array('merged', $history, true) || \in_array('', $history, true)) {
            throw new \RuntimeException("the history of pull request #{$number} could not be read");
        }
        if (preg_grep('/base/', $history) !== []) {
            throw new \RuntimeException("the base of pull request #{$number} changed");
        }
        $this->mainOnlyMovedForward($sha);

        ['job' => $job, 'run' => $run] = $this->succeeded($head, 'pull_request', $branch);
        if (!$this->ranComplete($job)) {
            throw new \RuntimeException("pull request #{$number} took a shortcut itself");
        }

        $began = self::time($run['created_at'] ?? null);
        if ($began < self::time($merged[0]['created_at'] ?? null) - self::CLOCK_SKEW_SECONDS || $began > self::time($merged[0]['merged_at']) + self::CLOCK_SKEW_SECONDS) {
            throw new \RuntimeException("the run did not begin while pull request #{$number} was open");
        }
        // Usually empty after the merge; when GitHub does say whose run it was, it has to be this one's.
        $owners = $run['pull_requests'] ?? null;
        if (!\is_array($owners) || !array_is_list($owners) || array_filter($owners, fn (mixed $pull): bool => !\is_array($pull)
            || ($pull['number'] ?? null) !== $number
            || ($pull['base']['ref'] ?? null) !== self::MAIN
            || ($pull['head']['ref'] ?? null) !== $branch
            || ($pull['head']['sha'] ?? null) !== $head
            || !$this->isThisRepository($pull['base']['repo']['url'] ?? null)
            || !$this->isThisRepository($pull['head']['repo']['url'] ?? null)) !== []
        ) {
            throw new \RuntimeException("the run says it is not of pull request #{$number}");
        }
        $this->ranOnlyFor($number, $branch, $began);

        return "job {$job['id']} ran complete in pull request #{$number}";
    }

    /**
     * The repositories of the pull requests a run names come without their full name, only with their url.
     */
    private function isThisRepository(mixed $url): bool
    {
        return \is_string($url) && str_ends_with($url, "/repos/{$this->repository}");
    }

    /**
     * Refuses when main was rewritten this week, or when its record does not know the commit yet: a
     * record that says nothing is not one that says nothing happened.
     */
    private function mainOnlyMovedForward(string $sha): void
    {
        $moves = $this->listing("/repos/{$this->repository}/activity?ref=refs/heads/" . self::MAIN . '&time_period=week&per_page=' . self::PAGE);
        if (!\in_array($sha, array_column($moves, 'after'), true)) {
            throw new \RuntimeException('the record of main does not have ' . substr($sha, 0, 9));
        }
        foreach ($moves as $move) {
            if (($move['ref'] ?? null) !== 'refs/heads/' . self::MAIN) {
                throw new \RuntimeException('the record of main is of something else');
            }
            if (!\in_array($move['activity_type'] ?? null, ['pr_merge', 'push'], true)) {
                throw new \RuntimeException('main was rewritten this week');
            }
        }
    }

    /**
     * Refuses when another pull request from the same branch was open when a run began: the run could
     * be that one's, against its base. A run begins some time after the event that asked for it.
     */
    private function ranOnlyFor(int $number, string $branch, int $since): void
    {
        $owner = strstr($this->repository, '/', true);
        $query = http_build_query(['state' => 'all', 'head' => "{$owner}:{$branch}", 'sort' => 'updated', 'direction' => 'desc', 'per_page' => self::PAGE]);
        $listed = false;

        foreach ($this->listing("/repos/{$this->repository}/pulls?{$query}") as $pull) {
            if (($pull['head']['ref'] ?? null) !== $branch || ($pull['head']['repo']['full_name'] ?? null) !== $this->repository) {
                throw new \RuntimeException('the pull requests of the branch could not be read');
            }
            if (($pull['number'] ?? null) === $number) {
                $listed = true;
            } elseif (($pull['closed_at'] ?? null) === null || self::time($pull['closed_at']) > $since - self::EVENT_DELAY_SECONDS) {
                throw new \RuntimeException("another pull request from the branch of #{$number} was open when that run began");
            }
        }

        if (!$listed) {
            throw new \RuntimeException("pull request #{$number} is not listed for its own branch");
        }
    }

    /**
     * The latest run of this job on a commit, when all of them succeeded, every attempt included, and it
     * is recent from its beginning: a re-run is as old as the run it repeats.
     *
     * @return array{job: array<mixed>, run: array<mixed>}
     */
    private function succeeded(string $sha, string $event, string $branch): array
    {
        $at = "\"{$this->job}\" on " . substr($sha, 0, 9);
        $answer = $this->fetch("/repos/{$this->repository}/commits/{$sha}/check-runs?check_name=" . rawurlencode($this->job) . '&filter=all&per_page=' . self::PAGE);
        $checks = $answer['check_runs'] ?? null;
        if (!\is_array($checks) || !array_is_list($checks) || $checks === [] || ($answer['total_count'] ?? null) !== \count($checks)) {
            throw new \RuntimeException("no complete list of runs of {$at}");
        }

        $latest = 0;
        foreach ($checks as $check) {
            if (!\is_int($check['id'] ?? null) || ($check['name'] ?? null) !== $this->job || ($check['head_sha'] ?? null) !== $sha) {
                throw new \RuntimeException("a run of {$at} could not be read");
            }
            if (($check['app']['id'] ?? null) !== self::ACTIONS_APP || ($check['app']['slug'] ?? null) !== self::ACTIONS_SLUG) {
                throw new \RuntimeException("another app reports as {$at}");
            }
            if (($check['status'] ?? null) !== 'completed' || ($check['conclusion'] ?? null) !== 'success') {
                throw new \RuntimeException("a run of {$at} did not succeed");
            }
            $latest = max($latest, $check['id']);
        }

        $job = $this->fetch("/repos/{$this->repository}/actions/jobs/{$latest}");
        if (($job['id'] ?? null) !== $latest
            || ($job['name'] ?? null) !== $this->job
            || ($job['head_sha'] ?? null) !== $sha
            || ($job['status'] ?? null) !== 'completed'
            || ($job['conclusion'] ?? null) !== 'success'
            || !\is_int($job['run_id'] ?? null)
        ) {
            throw new \RuntimeException("the record of {$at} does not match its check run");
        }

        $age = $this->now - self::time($job['completed_at'] ?? null);
        if ($age > self::FRESH_SECONDS || $age < -self::CLOCK_SKEW_SECONDS) {
            throw new \RuntimeException("the run of {$at} is not from the last 24 hours");
        }

        $run = $this->fetch("/repos/{$this->repository}/actions/runs/{$job['run_id']}");
        if (($run['id'] ?? null) !== $job['run_id']
            || ($run['path'] ?? null) !== $this->workflow
            || ($run['event'] ?? null) !== $event
            || ($run['head_sha'] ?? null) !== $sha
            || ($run['head_branch'] ?? null) !== $branch
            || ($run['repository']['full_name'] ?? null) !== $this->repository
            || ($run['head_repository']['full_name'] ?? null) !== $this->repository
        ) {
            throw new \RuntimeException("the run of {$at} is not this workflow's on {$event}");
        }

        $began = self::time($run['created_at'] ?? null);
        if ($this->now - $began > self::FRESH_SECONDS || $began > self::time($job['completed_at']) + self::CLOCK_SKEW_SECONDS) {
            throw new \RuntimeException("the run of {$at} did not begin in the last 24 hours, before it ended");
        }

        return ['job' => $job, 'run' => $run];
    }

    /**
     * Whether GitHub recorded every proof step of a job as run and successful. A step of any other name
     * may be skipped, never failed: a job can succeed over a failure it was told to forgive.
     *
     * @param array<mixed> $job
     */
    private function ranComplete(array $job): bool
    {
        $steps = $job['steps'] ?? null;
        if (!\is_array($steps) || !array_is_list($steps)) {
            throw new \RuntimeException('the steps of a job could not be read');
        }

        $conclusions = [];
        foreach ($steps as $step) {
            $name = $step['name'] ?? null;
            $conclusion = $step['conclusion'] ?? null;
            if (!\is_string($name) || ($step['status'] ?? null) !== 'completed' || !\in_array($conclusion, ['success', 'skipped'], true)) {
                throw new \RuntimeException('a step of a job did not succeed');
            }
            $conclusions[$name][] = $conclusion;
        }

        $complete = true;
        foreach ($this->proofSteps as $name) {
            if (!isset($conclusions[$name])) {
                throw new \RuntimeException("a job has no record of the step \"{$name}\"");
            }
            $complete = $complete && !\in_array('skipped', $conclusions[$name], true);
        }

        return $complete;
    }

    // ── reading ──────────────────────────────────────────────────────────────────────────────────

    private function env(string $name, string $pattern, string $refusal): string
    {
        $value = $this->env[$name] ?? '';
        if (preg_match($pattern, $value) !== 1) {
            throw new \RuntimeException($refusal);
        }

        return $value;
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $text)), static fn (string $line): bool => $line !== ''));
    }

    /** @return array<mixed> */
    private function payload(): array
    {
        $path = $this->env['GITHUB_EVENT_PATH'] ?? '';
        $payload = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return \is_array($payload) ? $payload : throw new \RuntimeException("the event's payload could not be read");
    }

    /** @return array<mixed> */
    private function fetch(string $path): array
    {
        return ($this->fetch)($path);
    }

    /**
     * A listing that fits in one page; a full page could be hiding the next.
     *
     * @return list<array<mixed>>
     */
    private function listing(string $path): array
    {
        $items = $this->fetch($path);
        if (!array_is_list($items) || \count($items) >= self::PAGE || array_filter($items, is_array(...)) !== $items) {
            throw new \RuntimeException('a listing could not be read whole');
        }

        return $items;
    }

    private static function time(mixed $stamp): int
    {
        $time = \is_string($stamp) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sp', $stamp) : false;

        // A day 55 is a date too, with a warning: PHP moves it to the next month.
        return $time instanceof \DateTimeImmutable && \DateTimeImmutable::getLastErrors() === false
            ? $time->getTimestamp()
            : throw new \RuntimeException('a date could not be read');
    }

    /**
     * A commit as it was written. `cat-file` ignores the cut of a shallow clone, which would otherwise
     * show the oldest commit it holds as one without parents.
     *
     * @return array{tree: string, parents: list<string>}
     */
    private function commit(string $sha): array
    {
        [$header] = explode("\n\n", $this->git(['cat-file', 'commit', $sha]), 2);
        if (preg_match('/\Atree ([0-9a-f]{40})\n/', $header, $tree) !== 1) {
            throw new \RuntimeException('a commit could not be read');
        }
        preg_match_all('/^parent ([0-9a-f]{40})$/m', $header, $parents);

        return ['tree' => $tree[1], 'parents' => $parents[1]];
    }

    private function blob(string $sha): string
    {
        return $this->git(['cat-file', 'blob', $sha]);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): string
    {
        // Nothing the caller's environment says about git may move the question to another repository.
        $environment = array_filter(['PATH' => getenv('PATH'), 'HOME' => getenv('HOME')], is_string(...)) + ['LC_ALL' => 'C', 'GIT_NO_REPLACE_OBJECTS' => '1'];

        $process = proc_open(['git', '-C', $this->workspace, ...$arguments], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, null, $environment);
        if (!\is_resource($process)) {
            throw new \RuntimeException('git could not be run');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        if (proc_close($process) !== 0 || !\is_string($output)) {
            throw new \RuntimeException("git {$arguments[0]} could not answer; the checkout needs fetch-depth: 2");
        }

        return $output;
    }
}

// Run only as a script: a test that requires this file gets the class and nothing else.
if (\PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $environment = [];
    foreach (['GITHUB_EVENT_NAME', 'GITHUB_EVENT_PATH', 'GITHUB_JOB', 'GITHUB_REPOSITORY', 'GITHUB_RUN_ATTEMPT', 'GITHUB_RUN_ID', 'GITHUB_SHA', 'GITHUB_WORKFLOW_REF', 'FAST_PATH_JOB', 'FAST_PATH_PROOF_STEPS', 'FAST_PATH_VERSION_FILES'] as $name) {
        $value = getenv($name);
        if (\is_string($value)) {
            $environment[$name] = $value;
        }
    }

    $api = rtrim((string) (getenv('GITHUB_API_URL') ?: 'https://api.github.com'), '/');
    $token = (string) getenv('GITHUB_TOKEN');

    $fetch = static function (string $path) use ($api, $token): array {
        $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: milpa-ci-fast-path'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        // One try, and no redirect: an answer that did not come is a complete run, not a wait.
        $context = stream_context_create(['http' => ['method' => 'GET', 'header' => $headers, 'timeout' => 10, 'follow_location' => 0, 'ignore_errors' => true]]);
        $answer = @fopen($api . $path, 'r', false, $context);
        if ($answer === false) {
            throw new \RuntimeException('the API answered nothing to ' . strtok($path, '?'));
        }
        $headers = stream_get_meta_data($answer)['wrapper_data'] ?? null;
        $status = \is_array($headers) && preg_match('~^HTTP/\S+\s+(\d{3})~', (string) ($headers[0] ?? ''), $m) === 1 ? $m[1] : 'nothing';
        $decoded = $status === '200' ? json_decode((string) stream_get_contents($answer), true) : null;
        fclose($answer);

        return \is_array($decoded) ? $decoded : throw new \RuntimeException("the API answered {$status} to " . strtok($path, '?'));
    };

    $decision = CiFastPath::decide($environment, (string) (getenv('GITHUB_WORKSPACE') ?: getcwd()), $fetch, time());
    $line = CiFastPath::plain("{$decision['mode']}: {$decision['reason']}");
    echo '::notice title=CI fast path::', $line, \PHP_EOL;

    $summary = (string) getenv('GITHUB_STEP_SUMMARY');
    if ($summary !== '') {
        @file_put_contents($summary, "CI fast path: `{$line}`\n", \FILE_APPEND);
    }

    $lines = CiFastPath::outputs($decision);
    $output = (string) getenv('GITHUB_OUTPUT');
    exit($output !== '' && @file_put_contents($output, $lines, \FILE_APPEND) === \strlen($lines) ? 0 : 1);
}
