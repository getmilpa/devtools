<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

/**
 * Fail-closed snapshot of a PHPUnit behavioral run over a plugin entry class (`<Plugin>Test.php`).
 *
 * Used exclusively by {@see ImplementBehavior} to break the two-file deadlock where wiring a collaborator
 * or repository resolver in `src/Plugins/<Plugin>/<Plugin>.php` must land before dependent operations can
 * make `<Plugin>Test.php` green. Any ambiguity, unparseable output, dropped test, newly failing test, or
 * failure-to-error escalation fails closed and refuses landing.
 *
 * @internal
 */
final readonly class PluginBehaviorBaseline
{
    /** Pattern matching a numbered PHPUnit error or failure test header line. */
    private const TEST_HEADER = '/^(\d+)\)\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*(?:\s+with data set\s+.+)?)\s*$/';

    /**
     * @param list<string> $errorTests
     * @param list<string> $failureTests
     * @param list<string> $failedTests
     */
    private function __construct(
        public int $exit,
        public ?int $tests,
        public ?int $assertions,
        public ?int $failures,
        public ?int $errors,
        public int $warnings,
        public int $risky,
        public int $skipped,
        public int $incomplete,
        public array $errorTests,
        public array $failureTests,
        public array $failedTests,
        public bool $parseable,
        public ?string $selectorSha256,
    ) {
    }

    /**
     * Parses raw PHPUnit runner output into a strictly validated baseline or post-edit snapshot.
     *
     * A snapshot is marked `parseable` ONLY when the run exited non-zero with a positive test count,
     * non-null failure/error counts summing to at least one, matching section headers, and exact 1:1
     * parity between uniquely parsed failing/errored test identifiers and `failures + errors`.
     */
    public static function parse(int $exit, string $output, ?string $selectorSha256 = null): self
    {
        $clean = str_replace(["\r\n", "\r"], "\n", preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $output) ?? $output);
        $counts = PhpUnitSummary::counts($clean);
        $tests = $counts['tests'];
        $failures = $counts['failures'];
        $errors = $counts['errors'];

        $sections = self::parseSections($clean);
        $uniqueErrors = array_values(array_unique($sections['errorTests']));
        $uniqueFailures = array_values(array_unique($sections['failureTests']));
        $failedTests = array_values(array_unique([...$uniqueErrors, ...$uniqueFailures]));

        $parseable = self::isStrictlyParseable(
            $exit,
            $tests,
            $failures,
            $errors,
            $sections,
            $uniqueErrors,
            $uniqueFailures,
            $failedTests,
        );

        return new self(
            exit: $exit,
            tests: $tests,
            assertions: $counts['assertions'],
            failures: $failures,
            errors: $errors,
            warnings: $tests === null ? 0 : self::auxiliaryCount($clean, 'Warnings'),
            risky: $tests === null ? 0 : self::auxiliaryCount($clean, 'Risky'),
            skipped: $tests === null ? 0 : self::auxiliaryCount($clean, 'Skipped'),
            incomplete: $tests === null ? 0 : self::auxiliaryCount($clean, 'Incomplete'),
            errorTests: $uniqueErrors,
            failureTests: $uniqueFailures,
            failedTests: $failedTests,
            parseable: $parseable,
            selectorSha256: $selectorSha256,
        );
    }

    /**
     * Whether `$post` proves strictly non-regressing behavior relative to this pre-edit red baseline.
     *
     * Every check must hold: both runs exited non-zero and parsed strictly with 1:1 header parity,
     * the test selector file hash did not change mid-landing, test count did not drop, neither errors
     * nor failures increased (nor warnings/risky/skipped/incomplete), every post-edit failing test was
     * already failing pre-edit, and no test escalated from a failure into an error.
     */
    public function allowsNonRegressing(self $post): bool
    {
        return $this->exit !== 0
            && $post->exit !== 0
            && $this->parseable
            && $post->parseable
            && $this->selectorSha256 !== null
            && $this->selectorSha256 === $post->selectorSha256
            && $this->tests !== null
            && $post->tests !== null
            && $post->tests >= $this->tests
            && $this->errors !== null
            && $post->errors !== null
            && $post->errors <= $this->errors
            && $this->failures !== null
            && $post->failures !== null
            && $post->failures <= $this->failures
            && $post->warnings <= $this->warnings
            && $post->risky <= $this->risky
            && $post->skipped <= $this->skipped
            && $post->incomplete <= $this->incomplete
            && array_diff($post->failedTests, $this->failedTests) === []
            && array_diff($post->errorTests, $this->errorTests) === [];
    }

    /** Total failing and errored tests reported by this snapshot. */
    public function totalUnsatisfied(): int
    {
        return ($this->errors ?? 0) + ($this->failures ?? 0);
    }

    /**
     * Walks PHPUnit section headers and numbered items for `errors` and `failures`, ignoring unrelated
     * sections (warnings, risky, skipped, incomplete, deprecations) cleanly on section transitions.
     *
     * @return array{errorTests: list<string>, failureTests: list<string>, seenErrors: int, seenFailures: int, expectedErrors: ?int, expectedFailures: ?int}
     */
    private static function parseSections(string $clean): array
    {
        $section = null;
        $seenErrors = 0;
        $seenFailures = 0;
        $expectedErrors = null;
        $expectedFailures = null;
        $errorTests = [];
        $failureTests = [];

        foreach (explode("\n", $clean) as $line) {
            if (preg_match('/^There (?:was|were) (\d+) errors?:\s*$/', $line, $m) === 1) {
                $seenErrors++;
                $expectedErrors = (int) $m[1];
                $section = 'errors';
                continue;
            }
            if (preg_match('/^There (?:was|were) (\d+) failures?:\s*$/', $line, $m) === 1) {
                $seenFailures++;
                $expectedFailures = (int) $m[1];
                $section = 'failures';
                continue;
            }
            if (preg_match('/^There (?:was|were) \d+ /', $line) === 1
                || trim($line) === '--'
                || preg_match('/^(?:ERRORS!|FAILURES!|WARNINGS!|OK\b)/', $line) === 1) {
                $section = null;
                continue;
            }
            if ($section === null || preg_match(self::TEST_HEADER, $line, $m) !== 1) {
                continue;
            }
            $index = (int) $m[1];
            $testId = trim($m[2]);
            if ($section === 'errors' && $index === \count($errorTests) + 1) {
                $errorTests[] = $testId;
            } elseif ($section === 'failures' && $index === \count($failureTests) + 1) {
                $failureTests[] = $testId;
            }
        }

        return [
            'errorTests' => $errorTests,
            'failureTests' => $failureTests,
            'seenErrors' => $seenErrors,
            'seenFailures' => $seenFailures,
            'expectedErrors' => $expectedErrors,
            'expectedFailures' => $expectedFailures,
        ];
    }

    /**
     * Enforces exact 1:1 parity between PHPUnit summary counts, section headers, and uniquely parsed test IDs.
     *
     * @param array{errorTests: list<string>, failureTests: list<string>, seenErrors: int, seenFailures: int, expectedErrors: ?int, expectedFailures: ?int} $sections
     * @param list<string>                                                                                                                                  $uniqueErrors
     * @param list<string>                                                                                                                                  $uniqueFailures
     * @param list<string>                                                                                                                                  $failedTests
     */
    private static function isStrictlyParseable(
        int $exit,
        ?int $tests,
        ?int $failures,
        ?int $errors,
        array $sections,
        array $uniqueErrors,
        array $uniqueFailures,
        array $failedTests,
    ): bool {
        if ($exit === 0 || $tests === null || $tests <= 0 || $failures === null || $errors === null) {
            return false;
        }
        $total = $failures + $errors;
        if ($total <= 0) {
            return false;
        }
        $errorsSectionOk = $errors === 0
            ? $sections['seenErrors'] === 0
            : ($sections['seenErrors'] === 1 && $sections['expectedErrors'] === $errors);
        $failuresSectionOk = $failures === 0
            ? $sections['seenFailures'] === 0
            : ($sections['seenFailures'] === 1 && $sections['expectedFailures'] === $failures);

        return $errorsSectionOk
            && $failuresSectionOk
            && \count($sections['errorTests']) === $errors
            && \count($uniqueErrors) === $errors
            && \count($sections['failureTests']) === $failures
            && \count($uniqueFailures) === $failures
            && \count($failedTests) === $total;
    }

    /** Reads an auxiliary PHPUnit summary counter (Warnings, Risky, Skipped, Incomplete), defaulting to zero. */
    private static function auxiliaryCount(string $clean, string $label): int
    {
        return preg_match('/\b' . $label . ': (\d+)/', $clean, $m) === 1 ? (int) $m[1] : 0;
    }
}
