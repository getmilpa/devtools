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

/** Require the latest complete run of each named workflow and all its applicable jobs on one commit. */
final readonly class ReleaseChecks
{
    /** GitHub Actions app on github.com. A check name alone cannot identify its producer. */
    private const ACTIONS = 15368;

    /** Bind a report to a repository, exact commit and the guard's own run. */
    public function __construct(private string $repository, private string $sha, private int $currentRun = 0)
    {
    }

    /**
     * Verify the complete REST pages and return the job names actually proved.
     *
     * @param array<mixed> $runs
     * @param array<mixed> $checks
     *
     * @return list<string>
     */
    public function verify(string $profile, array $runs, array $checks): array
    {
        $workflows = $this->workflows(self::page($runs, 'workflow_runs'));
        $jobs = self::page($checks, 'check_runs');
        $this->additionalChecks($jobs);
        $required = $this->required($profile);
        $proven = [];
        foreach ($required as $workflow => $names) {
            $run = $workflows[$workflow] ?? throw new Incomplete("Missing $workflow on main at $this->sha.");
            self::green($run, $workflow);
            foreach ($names as $name) {
                $this->check($run, $jobs, $name);
                $proven[] = $name;
            }
        }

        return $proven;
    }

    /**
     * Retain the existing veto on other technical checks, including downstream quality jobs.
     * Such a check can veto the release but never count towards a required workflow.
     *
     * @param list<array<mixed>> $jobs
     */
    private function additionalChecks(array $jobs): void
    {
        foreach ($jobs as $job) {
            $name = $job['name'] ?? null;
            if (!\is_string($name)) {
                throw new Incomplete('A check has no name.');
            }
            if ($this->currentRun > 0 && str_contains((string) ($job['details_url'] ?? ''), "/actions/runs/$this->currentRun/")) {
                continue;
            }
            if (preg_match('/PHP|Boot proof|quality|^gates$/', $name) === 1) {
                self::green($job, $name);
            }
        }
    }

    /** @return array<string, list<string>> */
    private function required(string $profile): array
    {
        $ci = $this->repository === 'getmilpa/framework'
            ? ['Boot proof (PHP 8.3)', 'Boot proof (PHP 8.4)']
            : ['PHP 8.3', 'PHP 8.4'];
        $stack = match ($profile) {
            'core' => ['rc / Compose and flows (operate)', 'rc / Compose and flows (serve)', 'rc / Surface and e2e', 'rc / Footprint and continuity'],
            'capability' => ['rc / Compose and flows (auto)'],
            default => throw new Incomplete('Unknown release candidate profile.'),
        };

        return [
            'ci.yml' => $ci,
            'gates.yml' => ['gates'],
            'release-candidate.yml' => ['release-candidate', 'rc / Dist and house', ...$stack],
        ];
    }

    /**
     * A gate from the PR, including its successful skip, says nothing about the merged commit.
     * A job may also be created late. Wait for unrelated runs as the post-publication guard does.
     *
     * @param list<array<mixed>> $runs
     *
     * @return array<string, array<mixed>>
     */
    private function workflows(array $runs): array
    {
        $selected = [];
        foreach ($runs as $run) {
            $id = self::id($run['id'] ?? null);
            if ($id === $this->currentRun || ($run['event'] ?? null) === 'release') {
                continue;
            }
            $file = $this->onMain($run);
            if ($file !== null && $id > ($selected[$file]['id'] ?? 0)) {
                $selected[$file] = $run;
            }
        }

        return $selected;
    }

    /** @param array<mixed> $run */
    private function onMain(array $run): ?string
    {
        if (($run['head_sha'] ?? null) !== $this->sha || ($run['status'] ?? null) !== 'completed') {
            throw new Incomplete("Run $run[id] is pending or belongs to another SHA.");
        }
        if (($run['head_branch'] ?? null) !== 'main') {
            return null;
        }

        return match ([$run['path'] ?? null, $run['event'] ?? null]) {
            ['.github/workflows/ci.yml', 'push'] => 'ci.yml',
            ['.github/workflows/gates.yml', 'push'] => 'gates.yml',
            ['.github/workflows/release-candidate.yml', 'workflow_dispatch'] => 'release-candidate.yml',
            default => null,
        };
    }

    /**
     * A job must belong to this run's check suite. A green aggregate cannot replace a skipped job.
     *
     * @param array<mixed>       $run
     * @param list<array<mixed>> $jobs
     */
    private function check(array $run, array $jobs, string $name): void
    {
        $suite = self::id($run['check_suite_id'] ?? null);
        $found = [];
        foreach ($jobs as $job) {
            if (($job['name'] ?? null) === $name && ($job['check_suite']['id'] ?? null) === $suite) {
                $found[] = $job;
            }
        }
        if (\count($found) !== 1) {
            throw new Incomplete("Expected exactly one $name in run $run[id].");
        }
        $this->verifyOrigin($found[0], $run['id'], $name);
        self::green($found[0], $name);
    }

    /** @param array<mixed> $job */
    private function verifyOrigin(array $job, int $run, string $name): void
    {
        $id = self::id($job['id'] ?? null);
        $url = "https://github.com/$this->repository/actions/runs/$run/job/$id";
        if (($job['app']['id'] ?? null) !== self::ACTIONS || ($job['head_sha'] ?? null) !== $this->sha || ($job['details_url'] ?? null) !== $url) {
            throw new Incomplete("Cannot verify the producer, run or SHA of $name.");
        }
    }

    private static function id(mixed $id): int
    {
        return \is_int($id) && $id > 0 ? $id : throw new Incomplete('Missing run, suite or job ID.');
    }

    /** @param array<mixed> $record */
    private static function green(array $record, string $name): void
    {
        if (($record['status'] ?? null) !== 'completed' || !\is_string($record['conclusion'] ?? null)) {
            throw new Incomplete("No final answer for $name.");
        }
        if ($record['conclusion'] !== 'success') {
            throw new Regression("$name did not pass.");
        }
    }

    /**
     * No partial or malformed page is evidence, even with every expected name visible.
     *
     * @param array<mixed> $response
     *
     * @return list<array<mixed>>
     */
    private static function page(array $response, string $key): array
    {
        $rows = $response[$key] ?? null;
        if (!\is_array($rows) || !array_is_list($rows) || ($response['total_count'] ?? null) !== \count($rows)) {
            throw new Incomplete("Incomplete $key page.");
        }
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                throw new Incomplete("Malformed $key page.");
            }
        }

        return $rows;
    }
}
