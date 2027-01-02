<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Generators\TestGenerator;
use Milpa\DevTools\Make\PlannedFile;

/** Exercise only the class's own test and preserve the selector identity for a failed judgment.
 *
 * @internal
 */
final class ImplementBehavior
{
    /** Whether `$target` is the plugin entry class (`src/Plugins/<Plugin>/<Plugin>.php`). */
    public static function isPluginEntry(ImplementStaging $target): bool
    {
        return $target->relative === 'src/Plugins/' . $target->plugin . '/' . $target->plugin . '.php';
    }

    /**
     * Captures pre-publish state: the expected untouched test scaffold and, exclusively for plugin entry
     * classes with a non-stub behavioral test, the pre-edit PHPUnit baseline.
     *
     * @return array{stub: ?PlannedFile, baseline: ?PluginBehaviorBaseline}
     */
    public static function preflight(ImplementStaging $target, ?string $runner): array
    {
        $stub = self::expectedStub($target);

        return [
            'stub' => $stub,
            'baseline' => self::capturePluginBaseline($target, $runner, $stub),
        ];
    }

    /** Snapshot the untouched `make test` placeholder before publishing a subject candidate. */
    public static function expectedStub(ImplementStaging $target): ?PlannedFile
    {
        if (str_starts_with($target->relative, 'tests/')) {
            return null;
        }
        $test = self::testFor($target->root, $target->plugin, $target->class);
        if ($test === null) {
            return null;
        }

        return (new TestGenerator())
            ->generate(new GenerationContext($target->plugin, basename($test, '.php'), [], $target->root))
            ->files[0] ?? null;
    }

    /** An unavailable judge is declared explicitly. A failed test retains its own evidence.
     * @return string|array<string,mixed>
     */
    public static function judge(
        ImplementStaging $target,
        ?string $runner,
        string $content,
        ?PlannedFile $expectedStub = null,
        ?PluginBehaviorBaseline $baseline = null,
    ): string|array {
        $test = self::testFor($target->root, $target->plugin, $target->class);
        if ($test === null) {
            return '; behavior unjudged — no test declares what this class must do';
        }
        $judge = basename($test, '.php');
        // An untouched `make test` stub always calls self::fail(testDeclareWhatItMustDo). Blocking
        // the subject behind it while PHPStan blocks implementing the test before the subject's
        // methods exist deadlocks both orders (greenhouse 0648/0661). The stub stays red for `test`
        // and CI; once ANY byte of the test changes, the hard behavioral gate runs as always.
        $plan = $expectedStub ?? self::expectedStub($target);
        if ($plan !== null && TestGenerator::warning($plan, $test) !== null) {
            return '; behavior unjudged — ' . $judge . ' is still the untouched placeholder testDeclareWhatItMustDo; replace it with behavioral assertions and run `test` before delivery';
        }
        $runner ??= self::defaultBehaviorRunner($target->root);
        if ($runner === null) {
            return '; behavior unjudged — a test exists but this app ships no phpunit';
        }
        $judged = hash_file('sha256', $target->file);
        $selector = hash_file('sha256', $test);
        exec($runner . ' ' . escapeshellarg($test) . ' 2>&1', $lines, $exit);
        if ($exit === 0) {
            return ', behavior (' . $judge . ' green)';
        }
        $verdict = implode("\n", $lines);
        if ($baseline !== null && self::isPluginEntry($target) && \is_string($selector) && $selector === hash_file('sha256', $test)) {
            $post = PluginBehaviorBaseline::parse($exit, $verdict, $selector);
            if ($baseline->allowsNonRegressing($post)) {
                $total = $post->totalUnsatisfied();

                return '; behavior unverified — ' . $judge . ' still has ' . $total
                    . ' pre-existing failure(s) remaining from pre-edit baseline; plugin wiring landed after '
                    . 'static analysis and construction passed so dependent classes can be updated — make '
                    . $judge . ' green with `test` before promoting';
            }
        }
        // A red judge can name an unfilled collaborator. Surface the specific scaffolds
        // alongside the verdict, without treating a missing count as diagnostic credit (1156).
        $scaffolds = self::scaffoldsNamedBy($target->root, $target->plugin, $target->class, (string) file_get_contents($test));
        return [
            'phase' => 'behavior',
            'error' => 'refused: the class\'s own test judges this behavior red — ' . $judge . " said:\n"
                . self::behaviorExcerpt($lines)
                . self::overScaffolds($target->plugin, $target->class, $judge, $scaffolds),
            'judged' => $judged,
            'stable' => $judged === hash('sha256', $content) && $selector === hash_file('sha256', $test),
            'selector' => ['selector' => substr($test, strlen($target->root) + 1), 'selector_sha256' => $selector],
            'result' => ['exit' => $exit, ...PhpUnitSummary::counts($verdict)],
            'context' => ['scaffolds' => $scaffolds],
        ];
    }

    /** Captures a pre-edit PHPUnit baseline exclusively for a plugin entry class with an active test. */
    private static function capturePluginBaseline(
        ImplementStaging $target,
        ?string $runner,
        ?PlannedFile $expectedStub,
    ): ?PluginBehaviorBaseline {
        if (!self::isPluginEntry($target)) {
            return null;
        }
        $test = self::testFor($target->root, $target->plugin, $target->class);
        if ($test === null) {
            return null;
        }
        if ($expectedStub !== null && TestGenerator::warning($expectedStub, $test) !== null) {
            return null;
        }
        $runner ??= self::defaultBehaviorRunner($target->root);
        if ($runner === null) {
            return null;
        }
        $selector = hash_file('sha256', $test);
        if ($selector === false) {
            return null;
        }
        exec($runner . ' ' . escapeshellarg($test) . ' 2>&1', $lines, $exit);
        if ($selector !== hash_file('sha256', $test)) {
            return null;
        }

        return PluginBehaviorBaseline::parse($exit, implode("\n", $lines), $selector);
    }

    /**
     * The other operations of the plugin that are still scaffolds and that the judge names — by their class, or by
     * the operation they declare. The class being landed is the proposal, never its own obstacle.
     *
     * @return list<string>
     */
    private static function scaffoldsNamedBy(string $root, string $plugin, string $class, string $judge): array
    {
        $dir = $root . '/src/Plugins/' . $plugin;
        $named = [];
        foreach (OperationGenerator::unfilledIn($dir) as $scaffold) {
            if ($scaffold === $class) {
                continue;
            }
            $declares = preg_match(
                "/#\\[Operation\\(name: '([^']+)'/",
                (string) file_get_contents($dir . '/Operations/' . $scaffold . '.php'),
                $name,
            ) === 1 ? $name[1] : null;
            if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($scaffold, '/') . '(?![A-Za-z0-9_])/', $judge) === 1
                || ($declares !== null && str_contains($judge, $declares))) {
                $named[] = $scaffold;
            }
        }

        return $named;
    }

    /**
     * Guidance appended to a red behavioral verdict: scaffold order when unfilled operations block the judge,
     * or a multi-file hint when the failure may reflect an updated contract or collaborator.
     *
     * @param list<string> $scaffolds
     */
    private static function overScaffolds(string $plugin, string $class, string $judge, array $scaffolds): string
    {
        if ($scaffolds === []) {
            return "\nIf the contract or a collaborator also changed, update the collaborator or {$judge} in the same trial workspace first, then re-apply this edit.";
        }
        $one = \count($scaffolds) === 1;

        return "\n{$judge} names " . implode(', ', $scaffolds) . ', and in this copy of the house '
            . ($one ? 'it is still a scaffold: its run() answers' : 'they are still scaffolds: their run() answers')
            . " «not implemented», and no judge goes green over that. Whatever else this body needs, in this order:\n"
            . "1. implement plugin={$plugin} class={$scaffolds[0]}"
            . ($one ? '.' : '; then the same for ' . implode(', ', \array_slice($scaffolds, 1)) . '.') . "\n"
            . "2. Then send this same implement plugin={$plugin} class={$class} again.";
    }

    /** The class's behavioral test under `tests/Plugins/<plugin>/`, or `null` when none declares it. */
    private static function testFor(string $root, string $plugin, string $class): ?string
    {
        foreach (ImplementStaging::named($root . '/tests/Plugins/' . $plugin, $class . 'Test') as $path => $label) {
            return $path;
        }
        return null;
    }

    /**
     * The runner this app ships, or `null` — and `null` is SAID in the result, never silent.
     * A judge that executes zero tests judged nothing: its run must exit red, as in `PhpUnitRun`.
     */
    private static function defaultBehaviorRunner(string $root): ?string
    {
        $phpunit = $root . '/vendor/bin/phpunit';

        return is_file($phpunit) ? 'timeout 120 ' . escapeshellarg($phpunit) . ' --fail-on-empty-test-suite' : null;
    }

    /**
     * Extracts the diagnostic excerpt from a red behavioral PHPUnit run without discarding the
     * failing test name and exception message under deep stack traces (such as `TestApp::boot()`).
     *
     * @param list<string> $verdictLines
     */
    private static function behaviorExcerpt(array $verdictLines): string
    {
        $nonEmpty = array_values(array_filter(
            $verdictLines,
            static fn (string $l): bool => trim($l) !== '',
        ));
        $start = array_key_first(preg_grep('/^There (?:was|were) \d+ (?:error|errors|failure|failures):/', $nonEmpty) ?: []);
        $slice = array_slice($nonEmpty, is_int($start) ? $start : -24);
        return implode("\n", count($slice) <= 24 ? $slice : [
            ...array_slice($slice, 0, 18), '...', ...array_slice($slice, -4),
        ]);
    }
}
