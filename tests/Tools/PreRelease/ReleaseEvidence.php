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

/** A complete read of the three workflows, with one mutable fact per negative test. */
final class ReleaseEvidence
{
    public const SHA = '0123456789abcdef0123456789abcdef01234567';

    /** @var list<array<string, mixed>> */
    public array $runs = [];

    /** @var list<array<string, mixed>> */
    public array $jobs = [];

    /** @var list<string> */
    public array $reads = [];

    public int $moreRuns = 0;

    public int $moreChecks = 0;

    public string $tip = self::SHA;

    public string $end = self::SHA;

    public string $caller;

    public function __construct(public string $repo = 'getmilpa/devtools', string $profile = 'capability')
    {
        $this->caller = str_replace(
            ['milpa/devtools' . "\n", 'profile: capability'],
            ['milpa/' . basename($repo) . "\n", "profile: $profile"],
            (string) file_get_contents(\dirname(__DIR__, 3) . '/.github/workflows/release-candidate.yml'),
        );
        $this->workflow('ci', 'push', $repo === 'getmilpa/framework'
            ? ['Boot proof (PHP 8.3)', 'Boot proof (PHP 8.4)']
            : ['PHP 8.3', 'PHP 8.4']);
        $this->workflow('gates', 'push', ['gates']);
        $stack = $profile === 'capability' ? ['auto'] : ['serve', 'operate'];
        $names = ['release-candidate', 'rc / Dist and house'];
        foreach ($stack as $mode) {
            $names[] = "rc / Compose and flows ($mode)";
        }
        $this->workflow('release-candidate', 'workflow_dispatch', [...$names, 'rc / Surface and e2e', 'rc / Footprint and continuity']);
        if ($profile === 'capability') {
            $this->jobs[6]['conclusion'] = $this->jobs[7]['conclusion'] = 'skipped';
        }
    }

    /** @param list<string> $names */
    private function workflow(string $file, string $event, array $names): void
    {
        $id = 100 + \count($this->runs);
        $base = ['status' => 'completed', 'conclusion' => 'success', 'head_sha' => self::SHA];
        $this->runs[] = $base + [
            'id' => $id, 'event' => $event, 'head_branch' => 'main',
            'path' => ".github/workflows/$file.yml", 'check_suite_id' => $id + 200,
        ];
        foreach ($names as $name) {
            $job = 500 + \count($this->jobs);
            $this->jobs[] = $base + [
                'id' => $job, 'name' => $name, 'check_suite' => ['id' => $id + 200],
                'app' => ['id' => 15368],
                'details_url' => "https://github.com/$this->repo/actions/runs/$id/job/$job",
            ];
        }
    }

    /** @return array<string, mixed> */
    public function read(string $endpoint): array
    {
        $this->reads[] = $endpoint;
        $prefix = "repos/$this->repo";
        $sha = self::SHA;

        return match ($endpoint) {
            "$prefix/commits/refs/heads/main", "$prefix/commits/refs/tags/v1.2.3" => ['sha' => \count($this->reads) === 1 ? $this->tip : $this->end],
            "$prefix/contents/.github/workflows/release-candidate.yml?ref=$sha" => ['content' => base64_encode($this->caller), 'encoding' => 'base64'],
            "$prefix/actions/runs?head_sha=$sha&per_page=100" => ['total_count' => \count($this->runs) + $this->moreRuns, 'workflow_runs' => $this->runs],
            "$prefix/commits/$sha/check-runs?per_page=100" => ['total_count' => \count($this->jobs) + $this->moreChecks, 'check_runs' => array_values($this->jobs)],
            default => throw new \LogicException("Unexpected endpoint $endpoint"),
        };
    }
}
