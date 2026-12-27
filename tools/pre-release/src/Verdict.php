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
 * What a run proved, and the exit code that says it.
 *
 * 0: at least one thing was proven and nothing failed. 1: the candidate broke something. 2: something could
 * not be checked. A gap never reads as a pass, and neither does a run that checked nothing.
 */
final class Verdict
{
    public const PASS = 0;

    public const REGRESSION = 1;

    public const INCOMPLETE = 2;

    private int $proven = 0;

    /** @var array<string, true> */
    private array $passed = [];

    /** @var array<string, string> */
    private array $regressions = [];

    /** @var array<string, string> */
    private array $gaps = [];

    /** @param \Closure(string): void $say */
    public function __construct(private readonly \Closure $say)
    {
    }

    /**
     * Run one proof. Whatever it throws that is not a regression is a gap.
     *
     * @param \Closure(): string $proof returns what it saw
     *
     * @return bool whether it passed
     */
    public function check(string $what, \Closure $proof): bool
    {
        try {
            $seen = $proof();
        } catch (Regression $broken) {
            $this->regressions[$what] = $broken->getMessage();
            ($this->say)("FAIL  $what: " . $broken->getMessage());

            return false;
        } catch (\Throwable $gap) {
            $this->gaps[$what] = $gap->getMessage();
            ($this->say)("GAP   $what: " . $gap->getMessage());

            return false;
        }
        ++$this->proven;
        $this->passed[$what] = true;
        ($this->say)("ok    $what: $seen");

        return true;
    }

    /**
     * Run the proof with the candidate and, only if something broke, run it again without it.
     *
     * What also breaks without the candidate, or could not be compared, is a gap: it says nothing about it.
     *
     * @param \Closure(self, bool): void $proof receives the verdict to fill, and whether the candidate is in
     */
    public function compared(\Closure $proof): void
    {
        $proof($this, true);
        if ($this->regressions === []) {
            return;
        }

        ($this->say)('      the same proof, without the candidate:');
        $without = new self(fn (string $line) => ($this->say)('      ' . $line));
        $proof($without, false);
        foreach ($this->regressions as $what => $why) {
            $reason = match (true) {
                isset($without->regressions[$what]) => 'it also breaks without the candidate',
                $without->gaps !== [] || !isset($without->passed[$what]) => 'it could not be compared with a house without the candidate',
                default => null,
            };
            if ($reason !== null) {
                unset($this->regressions[$what]);
                $this->gaps[$what] = "$reason: $why";
                ($this->say)("GAP   $what: $reason");
            }
        }
    }

    /** @return array<string, string> check => reason */
    public function regressions(): array
    {
        return $this->regressions;
    }

    /** @return array<string, string> check => reason */
    public function gaps(): array
    {
        return $this->gaps;
    }

    /** Say the result and return the exit code. */
    public function close(): int
    {
        $regressions = \count($this->regressions);
        $gaps = \count($this->gaps);
        if ($regressions > 0) {
            ($this->say)("REGRESSION: $regressions broken, $gaps not checked, {$this->proven} proven. Do not tag.");

            return self::REGRESSION;
        }
        if ($gaps > 0 || $this->proven === 0) {
            ($this->say)("INCOMPLETE: $gaps not checked, {$this->proven} proven. This is not a pass.");

            return self::INCOMPLETE;
        }
        ($this->say)("PASS: {$this->proven} proven.");

        return self::PASS;
    }
}
