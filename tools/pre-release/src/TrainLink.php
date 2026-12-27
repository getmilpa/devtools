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

use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Intervals;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;

/** One constraint between changed siblings. Composer parses both ranges and exact versions. */
final readonly class TrainLink
{
    private ConstraintInterface $range;

    /** Keep the declaring package and original text for diagnostics. */
    public function __construct(
        public string $owner,
        public string $kind,
        public string $target,
        public string $constraint,
    ) {
        $this->range = (new VersionParser())->parseConstraints($constraint);
    }

    /** The target must satisfy a requirement and stay outside a conflict. */
    public function accepts(string $version): bool
    {
        return Semver::satisfies($version, $this->constraint) !== ($this->kind === 'conflict');
    }

    /** Whether an earlier version could fit this range. Existence still needs a published witness. */
    public function intersectsEarlier(?string $version): bool
    {
        return $version !== null && Intervals::haveIntersections(
            (new VersionParser())->parseConstraints('<' . $version),
            $this->range,
        );
    }

    /** Describe the exact link for an operator preparing the next prefix. */
    public function describe(): string
    {
        return "$this->owner $this->kind $this->target $this->constraint";
    }

    /**
     * Publish the target before the package declaring the constraint.
     *
     * @return array{before:string, after:string, kind:string, constraint:string}
     */
    public function edge(): array
    {
        return ['before' => $this->target, 'after' => $this->owner, 'kind' => $this->kind, 'constraint' => $this->constraint];
    }
}
