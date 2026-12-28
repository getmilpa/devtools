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

use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\Process;
use Milpa\DevTools\Tools\PreRelease\ReleaseSmoke;
use Milpa\DevTools\Tools\PreRelease\Verdict;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** Exercise ReleaseSmoke against a real shell double to prove 0/1/2 exit semantics and exact arguments. */
final class AReleaseSmokeCoversSiblingCandidatesTest extends TestCase
{
    use Workbench;

    private const ROOT = __DIR__ . '/../../..';

    /** @return array{int, string} */
    private function runProof(string $package, string $checkout, string $framework): array
    {
        $lines = [];
        $verdict = new Verdict(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        ReleaseSmoke::prove($package, $checkout, $framework, $verdict, seconds: 10.0);

        return [$verdict->close(), implode("\n", $lines)];
    }

    private function prepareDirs(?string $scriptBody): array
    {
        $candidate = $this->bench . '/candidate';
        $framework = $this->bench . '/framework';
        mkdir($candidate, 0777, true);
        mkdir($framework . '/scripts/ci', 0777, true);
        if ($scriptBody !== null) {
            Files::write($framework . '/' . ReleaseSmoke::SCRIPT, $scriptBody);
            chmod($framework . '/' . ReleaseSmoke::SCRIPT, 0755);
        }

        return [$candidate, $framework];
    }

    public function testItPassesExactPathsAndRequiresThePassMarker(): void
    {
        $trace = $this->bench . '/args.txt';
        [$candidate, $framework] = $this->prepareDirs(
            "#!/usr/bin/env bash\nprintf '%s\\n' \"\$@\" > '$trace'\necho PRE_RELEASE_SMOKE_PASSED\n",
        );

        [$exit, $out] = $this->runProof('milpa/forms', $candidate, $framework);
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('milpa/forms passed base house', $out);
        self::assertSame([
            '--framework-dir=' . realpath($framework),
            '--candidate-package=milpa/forms',
            '--candidate-dir=' . realpath($candidate),
        ], file($trace, \FILE_IGNORE_NEW_LINES));
    }

    public function testItFailsClosedWithoutPassMarkerOrOnErrorExitCodes(): void
    {
        [$candidate, $framework] = $this->prepareDirs("#!/usr/bin/env bash\necho ok\nexit 0\n");
        [$exit, $out] = $this->runProof('milpa/forms', $candidate, $framework);
        self::assertSame(2, $exit, $out);
        self::assertStringContainsString('PRE_RELEASE_SMOKE_PASSED', $out);

        Files::write($framework . '/' . ReleaseSmoke::SCRIPT, "#!/usr/bin/env bash\necho broken >&2\nexit 1\n");
        [$exit1, $out1] = $this->runProof('milpa/forms', $candidate, $framework);
        self::assertSame(1, $exit1, $out1);
        self::assertStringContainsString('broken', $out1);

        Files::write($framework . '/' . ReleaseSmoke::SCRIPT, "#!/usr/bin/env bash\necho env-missing >&2\nexit 2\n");
        [$exit2, $out2] = $this->runProof('milpa/forms', $candidate, $framework);
        self::assertSame(2, $exit2, $out2);
        self::assertStringContainsString('env-missing', $out2);
    }

    public function testItRefusesInvalidPackageMissingCheckoutsOrOldFramework(): void
    {
        [$candidate, $framework] = $this->prepareDirs(null);

        [$badPkg, $msgPkg] = $this->runProof('other/forms', $candidate, $framework);
        self::assertSame(2, $badPkg, $msgPkg);

        [$noCand, $msgCand] = $this->runProof('milpa/forms', $this->bench . '/absent', $framework);
        self::assertSame(2, $noCand, $msgCand);
        self::assertStringContainsString('There is no checkout', $msgCand);

        [$noFw, $msgFw] = $this->runProof('milpa/forms', $candidate, $this->bench . '/absent-fw');
        self::assertSame(2, $noFw, $msgFw);

        [$noScript, $msgScript] = $this->runProof('milpa/forms', $candidate, $framework);
        self::assertSame(2, $noScript, $msgScript);
        self::assertStringContainsString(ReleaseSmoke::SCRIPT, $msgScript);
    }

    public function testTheCliEntryPointExitsWithTheProofVerdict(): void
    {
        [$candidate, $framework] = $this->prepareDirs("#!/usr/bin/env bash\necho PRE_RELEASE_SMOKE_PASSED\n");
        $outcome = Process::run([
            \PHP_BINARY,
            self::ROOT . '/tools/pre-release/release-smoke.php',
            '--package=milpa/forms',
            "--checkout=$candidate",
            "--framework=$framework",
        ], $this->bench);
        self::assertSame(0, $outcome->exit, $outcome->out . $outcome->err);
    }
}
