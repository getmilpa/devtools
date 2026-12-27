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

/**
 * The package about to be tagged, as Composer would receive it: the `git archive` of the commit, at the version
 * release-please wrote for it.
 */
final readonly class Candidate
{
    private function __construct(public string $package, public string $version, public string $commit, public string $type, public string $checkout, public string $tree)
    {
    }

    /**
     * Read a checkout and unpack the archive of its commit.
     *
     * @param string $dists where it is unpacked; it has to outlive every house built from it
     */
    public static function fromCheckout(string $package, string $checkout, string $dists): self
    {
        if (preg_match('~^milpa/[a-z0-9]+(?:-[a-z0-9]+)*$~D', $package) !== 1) {
            throw new Incomplete('A candidate must be named milpa/<name>.');
        }
        if (!is_dir($checkout)) {
            throw new Incomplete("There is no checkout of $package at $checkout.");
        }
        $checkout = (string) realpath($checkout);
        $commit = trim(self::git($checkout, ['rev-parse', 'HEAD']));
        $manifest = Files::json("$checkout/composer.json");
        $name = \is_string($manifest['name'] ?? null) ? $manifest['name'] : '(none)';
        if ($name !== $package) {
            throw new Incomplete("The checkout is $name, and the candidate is $package.");
        }
        $version = self::versionAt($package, $checkout);
        if (self::git($checkout, ['status', '--porcelain', '--untracked-files=no']) !== '') {
            throw new Incomplete("$package has changes that are not committed, and the archive would leave them out.");
        }

        $tree = self::archive($package, $checkout, $commit, $dists);

        return new self($package, $version, $commit, \is_string($manifest['type'] ?? null) ? $manifest['type'] : 'library', $checkout, $tree);
    }

    private static function archive(string $package, string $checkout, string $commit, string $dists): string
    {
        $tree = $dists . '/' . basename($package) . '-' . bin2hex(random_bytes(3));
        if (!mkdir($tree, 0777, true)) {
            throw new Incomplete("$tree cannot be created.");
        }
        $tree = (string) realpath($tree);
        self::git($checkout, ['archive', '--format=tar', "--output=$tree.tar", $commit]);
        $unpacked = Process::run(['tar', '-xf', "$tree.tar", '-C', $tree], $dists);
        unlink("$tree.tar");
        if ($unpacked->exit !== 0) {
            throw new Incomplete("The archive of $package could not be unpacked: " . $unpacked->excerpt());
        }

        if ($commit !== trim(self::git($checkout, ['rev-parse', 'HEAD'])) || (Files::json("$tree/composer.json")['name'] ?? null) !== $package) {
            throw new Incomplete("The archive of $package does not match the selected checkout.");
        }

        return $tree;
    }

    /** The release version declared at the root of the checkout. */
    public static function versionAt(string $package, string $checkout): string
    {
        $version = Files::json("$checkout/.github/.release-please-manifest.json")['.'] ?? null;
        if (!\is_string($version) || preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D', $version) !== 1) {
            throw new Incomplete("The release-please manifest of $package names no version for the package at its root.");
        }

        return $version;
    }

    /** Whether it is a tree an application is created from, and not a dependency. */
    public function isTemplate(): bool
    {
        return $this->type === 'project';
    }

    /** The Composer repository that serves this version from the disk, copied and never linked. */
    public function repository(): string
    {
        return json_encode(
            ['type' => 'path', 'url' => $this->tree, 'options' => ['symlink' => false, 'versions' => [$this->package => $this->version]]],
            \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
        );
    }

    /** @param list<string> $arguments */
    private static function git(string $checkout, array $arguments): string
    {
        $outcome = Process::run(['git', ...$arguments], $checkout);
        if ($outcome->exit !== 0) {
            throw new Incomplete("git {$arguments[0]} failed in $checkout: " . $outcome->excerpt());
        }

        return $outcome->out;
    }
}
