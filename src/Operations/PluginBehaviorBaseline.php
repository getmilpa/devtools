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
 * make `<Plugin>Test.php` green. Any ambiguity, unparseable output, dropped test, newly failing test,
 * newly introduced issue counter, or failure-to-error escalation fails closed and refuses landing.
 *
 * @internal
 */
final readonly class PluginBehaviorBaseline
{
    /** Pattern matching a numbered PHPUnit error or failure test header line. */
    private const TEST_HEADER = '/^(\d+)\)\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*(?:\s+with data set\s+.+)?)\s*$/';

    /** Final anchored PHPUnit 11 summary block (optional trailing baseline-ignored notice). */
    private const FINAL_SUMMARY = '/(?:^|\n)(?:ERRORS!|FAILURES!|WARNINGS!|OK[^\n]*)\n(Tests: \d+(?:, [A-Za-z ]+: \d+)*)\.(?:\n+\d+ issues? (?:was|were) ignored by baseline\.)?\s*\z/';

    /** Exact PHPUnit 11 non-pass issue counter keys tracked verbatim from the final summary line. */
    private const ISSUE_KEYS = [
        'PHPUnit Warnings',
        'Warnings',
        'Deprecations',
        'PHPUnit Deprecations',
        'Notices',
        'Skipped',
        'Incomplete',
        'Risky',
    ];

    /** All keys admitted on a PHPUnit 11 summary line. */
    private const ALLOWED_SUMMARY_KEYS = [
        'Tests' => true,
        'Assertions' => true,
        'Errors' => true,
        'Failures' => true,
        'PHPUnit Warnings' => true,
        'Warnings' => true,
        'Deprecations' => true,
        'PHPUnit Deprecations' => true,
        'Notices' => true,
        'Skipped' => true,
        'Incomplete' => true,
        'Risky' => true,
    ];

    /**
     * @param array<string, int> $issues
     * @param list<string>       $errorTests
     * @param list<string>       $failureTests
     * @param list<string>       $failedTests
     */
    private function __construct(
        public int $exit,
        public ?int $tests,
        public ?int $assertions,
        public ?int $failures,
        public ?int $errors,
        public array $issues,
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
     * A snapshot is marked `parseable` ONLY when the run exited non-zero, ends with a valid final-anchored
     * PHPUnit 11 summary block with a positive test count and `failures + errors > 0`, carries unambiguous
     * blank-line-separated numbered section headers, and has exact 1:1 parity between uniquely parsed
     * failing/errored test identifiers and `failures + errors`.
     */
    public static function parse(int $exit, string $output, ?string $selectorSha256 = null): self
    {
        $clean = str_replace(["\r\n", "\r"], "\n", preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $output) ?? $output);
        $summary = self::parseFinalSummary($clean);
        $body = $summary === null ? $clean : substr($clean, 0, $summary['offset']);

        $sections = self::parseSections($body);
        $uniqueErrors = array_values(array_unique($sections['errorTests']));
        $uniqueFailures = array_values(array_unique($sections['failureTests']));
        $failedTests = array_values(array_unique([...$uniqueErrors, ...$uniqueFailures]));

        $tests = $summary['tests'] ?? null;
        $failures = $summary['failures'] ?? null;
        $errors = $summary['errors'] ?? null;

        $parseable = $summary !== null
            && !$sections['ambiguous']
            && self::isStrictlyParseable(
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
            assertions: $summary['assertions'] ?? null,
            failures: $failures,
            errors: $errors,
            issues: $summary['issues'] ?? self::zeroIssues(),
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
     * the test selector file hash did not change mid-landing, test count did not drop, error count
     * and total unsatisfied count did not increase (allowing an Error to de-escalate to a Failure on
     * the exact same test), no PHPUnit 11 issue counter increased, every post-edit failing test was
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
            && $post->totalUnsatisfied() <= $this->totalUnsatisfied()
            && self::issuesNonIncreasing($this->issues, $post->issues)
            && array_diff($post->failedTests, $this->failedTests) === []
            && array_diff($post->errorTests, $this->errorTests) === [];
    }

    /** Total failing and errored tests reported by this snapshot. */
    public function totalUnsatisfied(): int
    {
        return ($this->errors ?? 0) + ($this->failures ?? 0);
    }

    /**
     * Parses ONLY the final anchored PHPUnit 11 summary line at the end of output, splitting on `, `
     * into exact `key => int` pairs so failure bodies and `PHPUnit Warnings` vs `Warnings` never collide.
     *
     * @return array{offset: int, tests: int, assertions: ?int, errors: int, failures: int, issues: array<string, int>}|null
     */
    private static function parseFinalSummary(string $clean): ?array
    {
        if (preg_match(self::FINAL_SUMMARY, $clean, $match, \PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        /** @var array<string, int> $map */
        $map = [];
        foreach (explode(', ', $match[1][0]) as $part) {
            if (preg_match('/^([A-Za-z ]+): (\d+)$/D', $part, $kv) !== 1) {
                return null;
            }
            $key = $kv[1];
            if (!isset(self::ALLOWED_SUMMARY_KEYS[$key]) || isset($map[$key])) {
                return null;
            }
            $map[$key] = (int) $kv[2];
        }
        if (!isset($map['Tests'])) {
            return null;
        }
        $issues = [];
        foreach (self::ISSUE_KEYS as $key) {
            $issues[$key] = $map[$key] ?? 0;
        }

        return [
            'offset' => $match[0][1],
            'tests' => $map['Tests'],
            'assertions' => $map['Assertions'] ?? null,
            'errors' => $map['Errors'] ?? 0,
            'failures' => $map['Failures'] ?? 0,
            'issues' => $issues,
        ];
    }

    /**
     * Walks PHPUnit section headers and numbered items for `errors` and `failures`, requiring a preceding
     * blank line before every numbered test header and flagging out-of-sequence or non-blank-preceded
     * test headers as ambiguous (forcing fail-closed rejection).
     *
     * @return array{errorTests: list<string>, failureTests: list<string>, seenErrors: int, seenFailures: int, expectedErrors: ?int, expectedFailures: ?int, ambiguous: bool}
     */
    private static function parseSections(string $body): array
    {
        $section = null;
        $seenErrors = 0;
        $seenFailures = 0;
        $expectedErrors = null;
        $expectedFailures = null;
        $errorTests = [];
        $failureTests = [];
        $ambiguous = false;
        $previousBlank = false;

        foreach (explode("\n", $body) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                $previousBlank = true;
                continue;
            }
            if (preg_match('/^There (?:was|were) (\d+) errors?:\s*$/', $line, $m) === 1) {
                $seenErrors++;
                $expectedErrors = (int) $m[1];
                $section = 'errors';
                $previousBlank = false;
                continue;
            }
            if (preg_match('/^There (?:was|were) (\d+) failures?:\s*$/', $line, $m) === 1) {
                $seenFailures++;
                $expectedFailures = (int) $m[1];
                $section = 'failures';
                $previousBlank = false;
                continue;
            }
            if (preg_match('/^There (?:was|were) \d+ /', $line) === 1
                || $trimmed === '--'
                || preg_match('/^(?:ERRORS!|FAILURES!|WARNINGS!|OK\b)/', $line) === 1) {
                $section = null;
                $previousBlank = false;
                continue;
            }
            if ($section !== null && preg_match(self::TEST_HEADER, $line, $m) === 1) {
                $index = (int) $m[1];
                $expected = $section === 'errors' ? \count($errorTests) + 1 : \count($failureTests) + 1;
                if (!$previousBlank || $index !== $expected) {
                    $ambiguous = true;
                } elseif ($section === 'errors') {
                    $errorTests[] = trim($m[2]);
                } else {
                    $failureTests[] = trim($m[2]);
                }
            }
            $previousBlank = false;
        }

        return [
            'errorTests' => $errorTests,
            'failureTests' => $failureTests,
            'seenErrors' => $seenErrors,
            'seenFailures' => $seenFailures,
            'expectedErrors' => $expectedErrors,
            'expectedFailures' => $expectedFailures,
            'ambiguous' => $ambiguous,
        ];
    }

    /**
     * Enforces exact 1:1 parity between PHPUnit summary counts, section headers, and uniquely parsed test IDs.
     *
     * @param array{errorTests: list<string>, failureTests: list<string>, seenErrors: int, seenFailures: int, expectedErrors: ?int, expectedFailures: ?int, ambiguous: bool} $sections
     * @param list<string>                                                                                                                                                   $uniqueErrors
     * @param list<string>                                                                                                                                                   $uniqueFailures
     * @param list<string>                                                                                                                                                   $failedTests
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

    /** @return array<string, int> */
    private static function zeroIssues(): array
    {
        return array_fill_keys(self::ISSUE_KEYS, 0);
    }

    /**
     * Verifies that no tracked PHPUnit 11 issue counter increased between baseline and post-edit runs.
     *
     * @param array<string, int> $before
     * @param array<string, int> $after
     */
    private static function issuesNonIncreasing(array $before, array $after): bool
    {
        foreach (self::ISSUE_KEYS as $key) {
            if (($after[$key] ?? 0) > ($before[$key] ?? 0)) {
                return false;
            }
        }

        return true;
    }
}
