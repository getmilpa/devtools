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

/** One application on disk, asked only through its command line, its web entry and its Composer files. */
final readonly class House
{
    /** The package a house is created from. It is not in vendor/. */
    private const TEMPLATE = 'milpa/framework';

    public string $root;

    /**
     * @param array<string, string> $environment
     * @param list<string>          $composer
     */
    public function __construct(string $root, private array $environment = [], private array $composer = ['composer'])
    {
        foreach (['bin/coa', 'composer.json', 'config/http.php', 'config/operations.php'] as $file) {
            if (!is_file("$root/$file")) {
                throw new Incomplete("$root is not a Milpa house: it has no $file.");
            }
        }
        $this->root = (string) realpath($root);
    }

    /**
     * The same house with more in its environment.
     *
     * @param array<string, string> $environment
     */
    public function with(array $environment): self
    {
        return new self($this->root, $environment + $this->environment, $this->composer);
    }

    /** Run `php bin/coa …`. */
    public function coa(string ...$arguments): Outcome
    {
        return Process::run([\PHP_BINARY, 'bin/coa', ...array_values($arguments)], $this->root, $this->environment);
    }

    /** Speak to `php bin/coa mcp`, one message per line. */
    public function mcp(string $messages): Outcome
    {
        return Process::run([\PHP_BINARY, 'bin/coa', 'mcp'], $this->root, $this->environment, 120.0, $messages);
    }

    /** Run Composer in the house. */
    public function composer(string ...$arguments): Outcome
    {
        return Process::run([...$this->composer, ...array_values($arguments)], $this->root, $this->environment, 300.0);
    }

    /**
     * Run a `coa` command that has to succeed, and read its one JSON document.
     *
     * @return array<mixed>
     */
    public function answer(string ...$arguments): array
    {
        $outcome = $this->coa(...[...$arguments, '--json']);
        $command = '`coa ' . implode(' ', $arguments) . '`';
        $answer = json_decode($outcome->out, true);
        if ($outcome->exit !== 0 || !\is_array($answer) || ($answer['ok'] ?? null) !== true) {
            $why = $outcome->exit !== 0 ? "ended in {$outcome->exit}" : 'did not print one JSON document that says ok';
            // Even a failed activation may have printed a one-time invitation.
            $detail = ($arguments[0] ?? null) === 'capabilities:enable' ? '' : ': ' . $outcome->excerpt($outcome->exit !== 0 ? 1200 : 400);

            throw new Regression("$command $why$detail");
        }

        return $answer;
    }

    /**
     * The `result` of such an answer.
     *
     * @return array<mixed>
     */
    public function result(string ...$arguments): array
    {
        $result = $this->answer(...$arguments)['result'] ?? null;

        return \is_array($result) ? $result : throw new Regression('`coa ' . implode(' ', $arguments) . '` answered without a result.');
    }

    /**
     * The commands the house offers.
     *
     * @return list<string>
     */
    public function commands(): array
    {
        $list = $this->answer('list');
        $commands = [];
        foreach (['read', 'change'] as $kind) {
            foreach (\is_array($list[$kind] ?? null) ? $list[$kind] : [] as $entry) {
                $commands[] = \is_array($entry) && \is_string($entry['command'] ?? null) ? $entry['command'] : throw new Regression('`coa list --json` has an entry without a command.');
            }
        }
        if ($commands === []) {
            throw new Regression('`coa list --json` offers no command.');
        }
        sort($commands);

        return $commands;
    }

    /**
     * The packages in `vendor/`, by Composer's own record.
     *
     * @return array<string, string> package => version and reference
     */
    public function installed(): array
    {
        return self::packages("$this->root/vendor/composer/installed.json", static fn (array $package): string => $package['version'] . ' ' . ($package['dist']['reference'] ?? ''));
    }

    /**
     * The packages of the lock.
     *
     * @return array<string, string> package => version without its «v», and «local» when it came from a directory
     */
    public function locked(): array
    {
        return self::packages("$this->root/composer.lock", static fn (array $package): string => ltrim($package['version'], 'v') . (($package['dist']['type'] ?? '') === 'path' ? ' local' : ''));
    }

    /**
     * Prove that this house runs the local candidate, byte by byte, and return its version.
     *
     * A house that runs the published one would pass for the wrong reason, so anything else is a gap.
     */
    public function holds(string $package, ?Candidate $expected = null): string
    {
        [$version, $tree] = $this->offered($package);
        if ($expected !== null && [$package, $version, $tree] !== [$expected->package, $expected->version, $expected->tree]) {
            throw new Incomplete("The repository for $package is not the requested checkout.");
        }
        if ($package === self::TEMPLATE) {
            Template::verify($tree, $this->root);
        } else {
            $this->verifyLibrary($package, $version, $tree);
        }

        return $version;
    }

    private function verifyLibrary(string $package, string $version, string $tree): void
    {
        $locked = $this->locked()[$package] ?? null;
        if ($locked === null) {
            throw new Incomplete("$package is not installed in this house.");
        }
        if ($locked !== "$version local") {
            throw new Incomplete("This house runs $package $locked, and the candidate is $version and local.");
        }
        $paths = self::packages("$this->root/composer.lock", static fn (array $entry): string => $entry['dist']['url'] ?? '');
        if (($paths[$package] ?? '') !== $tree) {
            throw new Incomplete("The lock points to a different archive of $package.");
        }
        if (is_link("$this->root/vendor/$package") || Files::hashes("$this->root/vendor/$package") !== Files::hashes($tree)) {
            throw new Incomplete("$package in vendor/ is not the one of the archive.");
        }
    }

    /**
     * The version and directory a package would come from.
     *
     * @return array{string, string}
     */
    public function offered(string $package): array
    {
        foreach ($this->repositories() as $repository) {
            $version = $repository['options']['versions'][$package] ?? null;
            if (\is_string($version) && \is_string($repository['url'] ?? null)
                && ($repository['type'] ?? null) === 'path' && ($repository['options']['symlink'] ?? null) === false) {
                return [$version, $repository['url']];
            }
        }
        throw new Incomplete("This house was not built with a local $package.");
    }

    /** @return list<array<mixed>> */
    private function repositories(): array
    {
        $repositories = Files::json("$this->root/composer.json")['repositories'] ?? [];

        return \is_array($repositories) ? array_values(array_filter($repositories, 'is_array')) : [];
    }

    /**
     * Give the house one operation that reads and one that writes, declared and exposed as a person would.
     *
     * The two edits are found in the files or the proof stops: a probe that was not sown measures nothing.
     */
    public function sowProbe(): void
    {
        Template::sowProbe($this->root);
    }

    /** Whether the operation that writes ran since the last time this was asked. It leaves a file when it does. */
    public function wrote(): bool
    {
        return file_exists("$this->root/rc-written") && unlink("$this->root/rc-written");
    }

    /**
     * @param \Closure(array<string, mixed>): string $describe
     *
     * @return array<string, string>
     */
    private static function packages(string $file, \Closure $describe): array
    {
        $packages = [];
        $data = Files::json($file);
        foreach ([...($data['packages'] ?? []), ...($data['packages-dev'] ?? [])] as $package) {
            $packages[$package['name']] = $describe($package);
        }
        ksort($packages);

        return $packages;
    }
}
