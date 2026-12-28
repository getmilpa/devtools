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

use Milpa\DevTools\Tools\PreRelease\Outcome;
use Milpa\DevTools\Tools\PreRelease\Process;
use Milpa\DevTools\Tools\WorkflowReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';
require_once \dirname(__DIR__, 3) . '/tools/workflow-reader.php';

/** The YAML is read whole, and its shell is run: a guard that was only read is a guard nobody saw refuse. */
final class TheWorkflowRunsTheGateItWasCalledAsTest extends TestCase
{
    use Workbench;

    private const ROOT = __DIR__ . '/../../..';

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        return WorkflowReader::read((string) file_get_contents(self::ROOT . '/.github/workflows/pre-release-rc.yml'));
    }

    /** @return list<array<string, mixed>> */
    private static function preparation(): array
    {
        return WorkflowReader::read((string) file_get_contents(self::ROOT . '/.github/actions/pre-release-setup/action.yml'))['runs']['steps'];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function jobs(): iterable
    {
        foreach (self::workflow()['jobs'] as $name => $job) {
            yield $name => [$job];
        }
    }

    /** @param array<string, string> $environment */
    private function shell(string $run, array $environment): Outcome
    {
        return Process::run(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $run], $this->bench, $environment);
    }

    public function testItIsCalledWithFourInputsAndReadsNoSecret(): void
    {
        $workflow = self::workflow();
        self::assertSame(['workflow_call'], array_keys($workflow['on']));
        $inputs = $workflow['on']['workflow_call']['inputs'];
        self::assertSame(['package', 'profile', 'php', 'framework_ref'], array_keys($inputs));
        self::assertSame(['true', 'true', 'false', 'false'], array_column($inputs, 'required'));
        self::assertSame(['8.4', 'main'], array_column($inputs, 'default'));
        self::assertSame(['contents' => 'read'], $workflow['permissions']);
        self::assertStringNotContainsString('secrets.', (string) json_encode($workflow));
    }

    public function testACapabilityRunsTwoJobsAndACorePackageAllOfThem(): void
    {
        $jobs = self::workflow()['jobs'];
        self::assertSame(['dist-and-house', 'compose-and-flows', 'surface-and-e2e', 'footprint-and-continuity', 'pre-release-smoke'], array_keys($jobs));
        self::assertSame([
            null,
            null,
            "inputs.profile == 'core'",
            "inputs.profile == 'core'",
            'inputs.package != \'milpa/framework\' && (inputs.profile == \'core\' || contains(fromJSON(\'["milpa/auth","milpa/data","milpa/devtools","milpa/filtered-queries","milpa/forms","milpa/jobs","milpa/mcp-server","milpa/openapi","milpa/request-scope","milpa/sql","milpa/state-machine","milpa/telemetry"]\'), inputs.package))',
        ], array_map(static fn (array $job): ?string => $job['if'] ?? null, array_values($jobs)));
        self::assertSame([], array_filter($jobs, static fn (array $job): bool => isset($job['needs']) || isset($job['continue-on-error'])));
    }

    /** @param array<string, mixed> $job */
    #[DataProvider('jobs')]
    public function testEachJobRunsTheToolsOfTheCommitItWasCalledAs(array $job): void
    {
        [$guard, $gate, $setup] = $job['steps'];
        self::assertSame('${{ job.workflow_sha }}', $guard['env']['GATE']);
        self::assertSame(0, $this->shell($guard['run'], ['GATE' => self::SHA])->exit);
        foreach (['', 'main', substr(self::SHA, 1), self::SHA . "\nmain"] as $other) {
            self::assertSame(2, $this->shell($guard['run'], ['GATE' => $other])->exit, $other);
        }
        self::assertSame(['getmilpa/devtools', '${{ job.workflow_sha }}', 'gate'], [$gate['with']['repository'], $gate['with']['ref'], $gate['with']['path']]);
        self::assertSame('./gate/.github/actions/pre-release-setup', $setup['uses']);
        self::assertSame(['package', 'profile', 'php', 'framework_ref'], array_keys($setup['with']));
    }

    /** @param array<string, mixed> $job */
    #[DataProvider('jobs')]
    public function testEachCommandIsOneTheScriptAccepts(array $job): void
    {
        symlink((string) realpath(self::ROOT), $this->bench . '/gate');
        $ran = 0;
        foreach (\array_slice($job['steps'], 3) as $step) {
            $outcome = $this->shell($step['run'], ['PACKAGE' => 'milpa/forms', 'PROFILE' => 'core', 'STACK' => 'auto', 'RUNNER_TEMP' => $this->bench]);
            // Nothing was checked out here, so it stops, and at the checkout or the house, never at its own arguments.
            self::assertSame(2, $outcome->exit, $outcome->out . $outcome->err);
            self::assertMatchesRegularExpression('/There is no checkout|is not a Milpa house/', $outcome->out);
            ++$ran;
        }
        self::assertGreaterThan(0, $ran);
    }

    public function testEveryScriptOfTheGateHasAJob(): void
    {
        $workflow = (string) json_encode(self::workflow(), \JSON_UNESCAPED_SLASHES);
        foreach (glob(self::ROOT . '/tools/pre-release/*.php') ?: [] as $script) {
            if (basename($script) === 'plan-train.php') {
                // The planner needs the local development dependencies. The called gate runs bare.
                $ci = WorkflowReader::read((string) file_get_contents(self::ROOT . '/.github/workflows/ci.yml'));
                $steps = array_column($ci['jobs']['test']['steps'], 'run');
                self::assertStringContainsString('php tools/pre-release/plan-train.php', implode("\n", $steps));
            } elseif (basename($script) !== 'bootstrap.php') {
                self::assertStringContainsString('gate/tools/pre-release/' . basename($script), $workflow);
            }
        }
    }

    public function testEveryActionIsPinnedAndNoInputIsWrittenIntoAShell(): void
    {
        $steps = self::preparation();
        foreach (self::workflow()['jobs'] as $job) {
            array_push($steps, ...$job['steps']);
        }
        foreach ($steps as $step) {
            if (isset($step['uses'])) {
                self::assertMatchesRegularExpression('~^(\./gate/\.github/actions/pre-release-setup|[\w-]+/[\w-]+@[0-9a-f]{40})$~D', $step['uses']);
            }
            self::assertStringNotContainsString('${{', $step['run'] ?? '');
        }
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function inputs(): iterable
    {
        yield 'a core package' => ['milpa/app-runtime', 'core', 'main', 0];
        yield 'a capability' => ['milpa/forms', 'capability', 'v0.65.0', 0];
        yield 'a profile in capitals, which an expression would accept' => ['milpa/http', 'Core', 'main', 2];
        yield 'no profile' => ['milpa/http', '', 'main', 2];
        yield 'another vendor' => ['other/http', 'core', 'main', 2];
        yield 'a package with a command in it' => ['milpa/http;id', 'core', 'main', 2];
        yield 'no template' => ['milpa/http', 'core', '', 2];
    }

    #[DataProvider('inputs')]
    public function testInputsThatWouldSkipAProofStopTheJob(string $package, string $profile, string $framework, int $exit): void
    {
        $step = self::preparation()[0];
        self::assertSame(['PACKAGE', 'PROFILE', 'FRAMEWORK_REF'], array_keys($step['env']));
        self::assertSame($exit, $this->shell($step['run'], ['PACKAGE' => $package, 'PROFILE' => $profile, 'FRAMEWORK_REF' => $framework])->exit);
    }

    public function testAMachineThatCannotConfineStopsTheJob(): void
    {
        $steps = self::preparation();
        $run = end($steps)['run'];
        $programs = static fn (string $fails): string => implode("\n", array_map(
            static fn (string $program): string => "$program() { " . ($program === $fails ? 'return 1' : 'return 0') . '; }',
            ['sudo', 'bwrap'],
        )) . "\n";
        self::assertSame(0, $this->shell($programs('none') . $run, [])->exit);
        self::assertSame(2, $this->shell($programs('sudo') . $run, [])->exit);
        self::assertSame(2, $this->shell($programs('bwrap') . $run, [])->exit);
    }
}
