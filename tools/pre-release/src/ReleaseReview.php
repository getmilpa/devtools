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

use Milpa\DevTools\Tools\WorkflowReader;

require_once \dirname(__DIR__, 2) . '/workflow-reader.php';

/** A read-only pre-tag proof, also used after publication for the exact target of a tag. */
final readonly class ReleaseReview
{
    /** @param \Closure(string): array<mixed> $read */
    private function __construct(private string $repository, private \Closure $read)
    {
    }

    /**
     * Resolve main or the published tag before and after reading evidence.
     *
     * @param list<string>                   $argv
     * @param \Closure(string): array<mixed> $read
     * @param null|(\Closure(string): void)  $say
     */
    public static function main(array $argv, \Closure $read, int $currentRun = 0, ?\Closure $say = null): int
    {
        return Gate::main($argv, ['repository'], ['sha', 'tag'], [], static function (Options $options, Verdict $verdict) use ($read, $currentRun): void {
            $repository = $options->value('repository');
            if (preg_match('~^getmilpa/[a-z0-9]+(?:-[a-z0-9]+)*$~D', $repository) !== 1) {
                throw new Incomplete('Expected --repository=getmilpa/name.');
            }
            if ($options->flag('sha') === $options->flag('tag')) {
                throw new Incomplete('Supply exactly one of --sha or --tag.');
            }
            $review = new self($repository, $read);
            $tag = $options->flag('tag') ? $options->value('tag') : null;
            $sha = $tag === null ? $options->value('sha') : null;
            $verdict->check('CI, Family Gates and Release candidate', static fn (): string => $review->prove($sha, $tag, $currentRun));
        }, $say);
    }

    private function prove(?string $candidate, ?string $tag, int $currentRun): string
    {
        $ref = $tag === null ? 'refs/heads/main' : 'refs/tags/' . rawurlencode($tag);
        $sha = $this->resolve($ref);
        if ($candidate !== null && $sha !== $candidate) {
            throw new Incomplete("The requested commit is not the tip of main ($sha).");
        }
        $profile = $this->profile($sha);
        $checks = ($this->read)("repos/$this->repository/commits/$sha/check-runs?per_page=100");
        $runs = ($this->read)("repos/$this->repository/actions/runs?head_sha=$sha&per_page=100");
        $names = (new ReleaseChecks($this->repository, $sha, $currentRun))->verify($profile, $runs, $checks);
        if ($this->resolve($ref) !== $sha) {
            throw new Incomplete("$ref moved during verification.");
        }

        return "$this->repository $sha ($profile) — " . implode(', ', $names);
    }

    private function resolve(string $ref): string
    {
        $sha = ($this->read)("repos/$this->repository/commits/$ref")['sha'] ?? null;

        return \is_string($sha) && preg_match('/^[0-9a-f]{40}$/D', $sha) === 1 ? $sha : throw new Incomplete("Cannot resolve $ref.");
    }

    /** The package, profile and pinned gate come from the exact commit, never from a CLI override. */
    private function profile(string $sha): string
    {
        $job = WorkflowReader::read($this->caller($sha))['jobs']['rc'] ?? [];
        $uses = $job['uses'] ?? null;
        $package = $job['with']['package'] ?? null;
        $profile = $job['with']['profile'] ?? null;
        if (!\is_string($uses) || preg_match('~^getmilpa/devtools/\.github/workflows/pre-release-rc\.yml@[0-9a-f]{40}$~D', $uses) !== 1) {
            throw new Incomplete('The caller must pin the pre-release RC workflow by SHA.');
        }
        if ($package !== 'milpa/' . basename($this->repository) || !\is_string($profile)) {
            throw new Incomplete('The caller does not identify this package and its profile.');
        }

        return $profile;
    }

    private function caller(string $sha): string
    {
        $file = ($this->read)("repos/$this->repository/contents/.github/workflows/release-candidate.yml?ref=$sha");
        $encoded = $file['content'] ?? null;
        $yaml = \is_string($encoded) ? base64_decode($encoded, true) : false;
        if (($file['encoding'] ?? null) !== 'base64' || $yaml === false) {
            throw new Incomplete('Cannot read the release candidate caller.');
        }

        return $yaml;
    }
}
