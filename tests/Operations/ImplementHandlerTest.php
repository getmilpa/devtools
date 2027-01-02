<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Generators\TestGenerator;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/**
 * The atom that lets an agent WRITE the body of what it scaffolded — through a gate, not around it.
 *
 * Measured on three real sessions (long-session-three-arms.tsv): `make` produces the exact structure
 * a task names, and every service lands as an unfilled shell, because no operation fills bodies. The
 * catalogue bounds the achievable, and a task worded beyond the catalogue produces structure that
 * LOOKS like the task. This operation raises that ceiling — with landing as a POSTCONDITION: what
 * does not verify clean does not touch the original. Ever.
 */
final class ImplementHandlerTest extends TestCase
{
    private string $raiz;

    protected function setUp(): void
    {
        $this->raiz = sys_get_temp_dir() . '/milpa-implement-' . bin2hex(random_bytes(4));
        mkdir($this->raiz . '/src/Plugins/Demo/Services', 0o775, true);
        file_put_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php', $this->cascaron());
    }

    /** The scaffold shell exactly as `make` leaves it — tests restore it to reset an arm. */
    private function cascaron(): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Services;\n\n"
            . "final class GreeterService\n{\n    // Fill me.\n}\n";
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->raiz));
    }

    private function handler(): ImplementHandler
    {
        return new ImplementHandler(new RootResolver($this->raiz));
    }

    /** @return array<string, mixed> */
    private function implement(string $content, string $class = 'GreeterService', string $plugin = 'Demo'): array
    {
        return $this->handler()->handle(['plugin' => $plugin, 'class' => $class, 'content' => $content]);
    }

    private function contenidoValido(): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Services;\n\n"
            . "final class GreeterService\n{\n    public function greet(string \$name): string\n"
            . "    {\n        return 'hola ' . \$name;\n    }\n}\n";
    }

    /** The green path: a body that verifies clean replaces the scaffold, and says where it landed. */
    public function testABodyThatVerifiesCleanLands(): void
    {
        $r = $this->implement($this->contenidoValido());

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertSame('src/Plugins/Demo/Services/GreeterService.php', $r['file']);
        self::assertStringContainsString(
            "return 'hola ' . \$name;",
            (string) file_get_contents($this->raiz . '/' . $r['file']),
        );
    }

    /**
     * THE guarantee this operation exists for: broken syntax is refused WITH the diagnostic — the
     * model corrects from it — and the original scaffold survives byte for byte. A landing gate
     * that half-writes on failure would be worse than no gate: it converts a bad generation into a
     * broken app.
     */
    public function testBrokenSyntaxIsRefusedAndTheOriginalSurvivesByteForByte(): void
    {
        $antes = (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php');

        $r = $this->implement("<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Services;\n\nfinal class GreeterService\n{\n    public function broken(\n}\n");

        self::assertFalse($r['ok']);
        self::assertStringContainsString('syntax', mb_strtolower($r['error']));
        self::assertSame(
            $antes,
            (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php'),
        );
    }

    /** The content must implement the class it names — a rename would leave a file that lies. */
    public function testAContentThatRenamesTheClassIsRefused(): void
    {
        $r = $this->implement(str_replace('GreeterService', 'OtherService', $this->contenidoValido()));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('GreeterService', $r['error']);
    }

    /**
     * The namespace is a FACT of the file's location — the system resolves it, the author does not
     * guess it. A foreign namespace in the content lands CORRECTED to the location-dictated one; it is
     * never refused for it. (An agent should never re-guess what the system already knows.)
     */
    public function testAForeignNamespaceIsResolvedToTheExpectedOne(): void
    {
        $r = $this->implement(str_replace(
            'namespace App\\Plugins\\Demo\\Services;',
            'namespace App\\Elsewhere;',
            $this->contenidoValido(),
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        $landed = (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php');
        self::assertStringContainsString('namespace App\\Plugins\\Demo\\Services;', $landed);
        self::assertStringNotContainsString('App\\Elsewhere', $landed);
    }

    /** No namespace at all is not a lie to refuse — the system injects the one the location dictates. */
    public function testAMissingNamespaceIsInjectedFromTheLocation(): void
    {
        $r = $this->implement(str_replace(
            "namespace App\\Plugins\\Demo\\Services;\n\n",
            '',
            $this->contenidoValido(),
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        $landed = (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php');
        self::assertStringContainsString('namespace App\\Plugins\\Demo\\Services;', $landed);
    }

    /** House rule, enforced at the gate: every PHP file declares strict types. */
    public function testMissingStrictTypesIsRefused(): void
    {
        $r = $this->implement(str_replace("declare(strict_types=1);\n\n", '', $this->contenidoValido()));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('strict_types', $r['error']);
    }

    /** Filling is not creating: a class nobody scaffolded belongs to `make`, and the error says so. */
    public function testAClassThatWasNeverScaffoldedIsRefusedTowardMake(): void
    {
        $r = $this->implement($this->contenidoValido(), 'GhostService');

        self::assertFalse($r['ok']);
        self::assertStringContainsString('make', $r['error']);
    }

    /** The class is a bare identifier — anything path-shaped is refused before touching the disk. */
    public function testAPathShapedClassNameIsRefused(): void
    {
        foreach (['../Kernel', 'Services/GreeterService', 'Greeter.Service', ''] as $malo) {
            $r = $this->implement($this->contenidoValido(), $malo);
            self::assertFalse($r['ok'], "aceptó «{$malo}»");
        }
    }

    /** A plugin that does not exist under this app cannot receive code. */
    public function testAPluginThatDoesNotExistIsRefused(): void
    {
        $r = $this->implement($this->contenidoValido(), 'GreeterService', 'Nope');

        self::assertFalse($r['ok']);
        self::assertStringContainsString('Nope', $r['error']);
    }

    // ── The behavioral judge: the class's own test, run INSIDE the landing gate ──────────────────
    //
    // Measured on a real session: a service landed conformant — syntax, interface, namespace all
    // clean — while its solicitar() SIMULATED persistence in a comment. Linkage has a judge and
    // the app suite has a judge; behavior had none. The judge is not a new operation and never an
    // LLM reading code: it is the test that already declares what the class must DO, executed as
    // one more landing postcondition. These tests run a REAL phpunit — a fake judging a fake would
    // prove the seam, not the judgment.

    /** Prepares the class's behavioral test demanding `greet()` actually greets. */
    private function conJuezConductual(): void
    {
        mkdir($this->raiz . '/tests/Plugins/Demo', 0o775, true);
        file_put_contents(
            $this->raiz . '/tests/bootstrap.php',
            "<?php require __DIR__ . '/../src/Plugins/Demo/Services/GreeterService.php';\n",
        );
        file_put_contents(
            $this->raiz . '/tests/Plugins/Demo/GreeterServiceTest.php',
            "<?php\n\ndeclare(strict_types=1);\n\nuse PHPUnit\\Framework\\TestCase;\n\n"
            . "final class GreeterServiceTest extends TestCase\n{\n"
            . "    public function testGreetGreetsForReal(): void\n    {\n"
            . "        \$g = new App\\Plugins\\Demo\\Services\\GreeterService();\n"
            . "        self::assertSame('hola rod', \$g->greet('rod'));\n    }\n}\n",
        );
    }

    /** A handler whose behavior runner is the REAL phpunit over the fixture's bootstrap. */
    private function handlerConJuez(): ImplementHandler
    {
        // The package's OWN vendor first, the monorepo root as fallback: the exported tree has no
        // monorepo above it, and the old single path resolved to /tmp/../vendor there — caught by
        // the release train's exported-suite step, invisible from the monorepo where both exist.
        $phpunit = \dirname(__DIR__, 2) . '/vendor/bin/phpunit';
        if (!is_file($phpunit)) {
            $phpunit = \dirname(__DIR__, 3) . '/../vendor/bin/phpunit';
        }
        $runner = $this->raiz . '/juez.sh';
        file_put_contents($runner, "#!/bin/sh\n" . escapeshellarg($phpunit)
            . ' --bootstrap ' . escapeshellarg($this->raiz . '/tests/bootstrap.php') . " \"\$1\" 2>&1\n");
        chmod($runner, 0o755);

        return new ImplementHandler(new RootResolver($this->raiz), behaviorRunner: $runner);
    }

    /**
     * THE measured case, reconstructed: a body that fakes the behavior lands clean through every
     * prior gate — and the class's own test refuses it, with the original intact and the phpunit
     * verdict travelling back as the diagnostic.
     */
    public function testABodyThatFakesTheBehaviorIsRefusedByTheClassOwnTest(): void
    {
        $this->conJuezConductual();
        $antes = (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php');

        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterService',
            'content' => str_replace("'hola ' . \$name", "'bye ' . \$name", $this->contenidoValido())]);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('behavior', $r['error']);
        self::assertStringContainsString('GreeterServiceTest', $r['error']);
        self::assertStringContainsString(
            "\nIf the contract or a collaborator also changed, update the collaborator or GreeterServiceTest in the same trial workspace first, then re-apply this edit.",
            $r['error'],
        );
        self::assertSame($antes, (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php'));
    }

    /** The same real judge attributes an execution error to the normalized transient body. */
    public function testRejectedExecutionCarriesTheJudgedBodyAndRestoredSubject(): void
    {
        $this->conJuezConductual();
        $before = (string) file_get_contents($this->archivo());
        $content = $this->contenidoValido();
        $content = str_replace("'hola ' . \$name", "missingGreeting(\$name)", $content);
        $content = str_replace('namespace App\\Plugins\\Demo\\Services;', 'namespace Wrong;', $content);
        $handler = $this->handlerConJuez();
        $inline = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $content]);
        $receipt = $inline['diagnostic'];
        self::assertFalse($inline['ok']);
        self::assertSame('milpa.authoring-diagnostic/v1', $receipt['schema']);
        self::assertSame('behavior', $receipt['phase']);
        self::assertSame('src/Plugins/Demo/Services/GreeterService.php', $receipt['subject']);
        self::assertSame(hash('sha256', $content), $receipt['submitted_sha256']);
        self::assertSame(hash('sha256', str_replace('namespace Wrong;', 'namespace App\\Plugins\\Demo\\Services;', $content)), $receipt['judged_sha256']);
        self::assertNotSame($receipt['submitted_sha256'], $receipt['judged_sha256']);
        self::assertSame(hash('sha256', $before), $receipt['restored_sha256']);
        self::assertTrue($receipt['stable_subject']);
        self::assertTrue($receipt['rolled_back']);
        self::assertSame(['exit' => 2, 'tests' => 1, 'assertions' => 0, 'failures' => 0, 'errors' => 1], $receipt['result']);
        self::assertSame($before, file_get_contents($this->archivo()));
        self::assertArrayNotHasKey('verified', $inline);
        $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => $content]);
        $finish = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
        self::assertSame($receipt, $finish['diagnostic'], 'Both doors must judge and identify the same assembly.');
        self::assertSame($content, file_get_contents($this->staging()));
        self::assertSame($before, file_get_contents($this->archivo()));
    }

    /** A runner that never executes PHPUnit cannot invent the missing result counts. */
    public function testInfrastructureFailureKeepsUnknownCountsAndRollback(): void
    {
        $this->conJuezConductual();
        $handler = new ImplementHandler(new RootResolver($this->raiz), behaviorRunner: 'false');
        $result = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $this->contenidoValido()]);
        self::assertFalse($result['ok']);
        self::assertSame(['exit' => 1, 'tests' => null, 'assertions' => null, 'failures' => null, 'errors' => null], $result['diagnostic']['result']);
        self::assertTrue($result['diagnostic']['rolled_back']);
        self::assertSame($this->cascaron(), file_get_contents($this->archivo()));
    }

    /** The honest body passes its judge and the landing SAYS which test went green. */
    public function testABodyThatBehavesLandsNamingItsGreenJudge(): void
    {
        $this->conJuezConductual();

        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterService',
            'content' => $this->contenidoValido()]);

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertStringContainsString('behavior', $r['verified']);
        self::assertStringContainsString('GreeterServiceTest', $r['verified']);
    }

    /**
     * Without a test the landing still lands — Q-P19-R measured that OBLIGATING a criterion made
     * everything worse — but the result SAYS the behavior went unjudged. A silent gap reads as
     * covered, and that is how a simulated persistence ships wearing green.
     */
    public function testWithoutATestTheLandingSaysBehaviorWentUnjudged(): void
    {
        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterService',
            'content' => $this->contenidoValido()]);

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertStringContainsString('behavior unjudged', $r['verified']);
    }

    // ── The judge is a class too: implement reaches tests/, and never judges itself ──────────────

    /**
     * A test class under `tests/Plugins/<plugin>/` is fillable through the SAME gate — with the
     * namespace its location dictates (`App\Tests\…`) — and the behavioral judge does NOT run it
     * against the current shell: a judge that judged itself while landing would make TDD's red
     * unlandable, and the whole flow depends on the test landing BEFORE the body satisfies it.
     */
    public function testAJudgeLandsThroughTheGateWithoutJudgingItself(): void
    {
        mkdir($this->raiz . '/tests/Plugins/Demo', 0o775, true);
        file_put_contents(
            $this->raiz . '/tests/Plugins/Demo/GreeterServiceTest.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Tests\\Plugins\\Demo;\n\n// Fill me.\n"
        );

        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterServiceTest',
            'content' => $this->juezExigente()]);

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertSame('tests/Plugins/Demo/GreeterServiceTest.php', $r['file']);
        self::assertStringContainsString('IS a judge', $r['verified']);
    }

    /**
     * The whole TDD machine flow, with a real phpunit: the judge lands first (red against the
     * shell, landable because it never judges itself) — then a faking body is REFUSED by it — then
     * the honest body lands green. Order as a property of the gates, not as a suggestion.
     */
    public function testTheFullTddFlowLandsJudgeFirstThenRefusesTheFakeThenLandsTheHonest(): void
    {
        mkdir($this->raiz . '/tests/Plugins/Demo', 0o775, true);
        file_put_contents(
            $this->raiz . '/tests/bootstrap.php',
            "<?php require __DIR__ . '/../src/Plugins/Demo/Services/GreeterService.php';\n"
        );
        file_put_contents(
            $this->raiz . '/tests/Plugins/Demo/GreeterServiceTest.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Tests\\Plugins\\Demo;\n\n// Fill me.\n"
        );
        $h = $this->handlerConJuez();

        $juez = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterServiceTest', 'content' => $this->juezExigente()]);
        self::assertTrue($juez['ok'], $juez['error'] ?? '');

        $falso = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService',
            'content' => str_replace("'hola ' . \$name", "'bye ' . \$name", $this->contenidoValido())]);
        self::assertFalse($falso['ok'], 'el cuerpo que finge aterrizó');
        self::assertStringContainsString('behavior', $falso['error']);

        $honesto = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $this->contenidoValido()]);
        self::assertTrue($honesto['ok'], $honesto['error'] ?? '');
        self::assertStringContainsString('GreeterServiceTest green', $honesto['verified']);
    }

    /** A complete judge for GreeterService, in the namespace its location dictates. */
    private function juezExigente(): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Tests\\Plugins\\Demo;\n\n"
            . "use PHPUnit\\Framework\\TestCase;\n\n"
            . "final class GreeterServiceTest extends TestCase\n{\n"
            . "    public function testGreetGreetsForReal(): void\n    {\n"
            . "        \$g = new \\App\\Plugins\\Demo\\Services\\GreeterService();\n"
            . "        self::assertSame('hola rod', \$g->greet('rod'));\n    }\n}\n";
    }

    /** An app without an analyzer still lands — and the result SAYS the analysis did not run. */
    public function testWithoutAnAnalyzerTheLandingSaysSo(): void
    {
        $r = $this->implement($this->contenidoValido());

        self::assertTrue($r['ok']);
        self::assertStringContainsString('static analysis unavailable', $r['verified']);
    }

    /**
     * The analyzer's findings refuse the landing AND restore the original byte for byte — the
     * transactional guarantee holds through the in-place analysis. The analyzer is a seam (a
     * script that always finds a problem): the real PHPStan was measured against the three real
     * failed landings of the first session, ~1s each, both defect classes named surgically.
     */
    public function testAnalyzerFindingsRefuseTheLandingAndRestoreTheOriginal(): void
    {
        $before = (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php');
        $r = $this->conAnalizador('echo "GreeterService.php:7:unknown class Demo\\Missing"; exit 1')
            ->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $this->contenidoValido()]);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('unknown class', $r['error']);
        self::assertSame(
            $before,
            (string) file_get_contents($this->raiz . '/src/Plugins/Demo/Services/GreeterService.php'),
            'the analyzer refused but the bad content stayed on disk',
        );
    }

    /** A clean analysis lands, and the result claims exactly the checks that ran. */
    public function testACleanAnalysisLandsClaimingStaticConformance(): void
    {
        $r = $this->conAnalizador('exit 0')
            ->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $this->contenidoValido()]);

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertStringContainsString('static conformance', $r['verified']);
        self::assertStringContainsString(
            "return 'hola ' . \$name;",
            (string) file_get_contents($this->raiz . '/' . $r['file']),
        );
    }

    /** A handler whose analyzer is a shell seam — `true`/`exit 1` scripts instead of a binary. */
    private function conAnalizador(string $script): ImplementHandler
    {
        $bin = $this->raiz . '/analyzer.sh';
        file_put_contents($bin, "#!/bin/sh\n{$script}\n");
        chmod($bin, 0o755);

        return new ImplementHandler(new RootResolver($this->raiz), $bin);
    }

    // ── The parts door: the inline cap, and start / append / finish ──────────────────────────────
    //
    // The bound applies to decoded bytes in every writing mode. Complete bodies within it
    // reach the original judges; oversized sections leave both live and staged files untouched.

    /** The path of the scaffolded class, relative reads spelled once. */
    private function archivo(): string
    {
        return $this->raiz . '/src/Plugins/Demo/Services/GreeterService.php';
    }

    /** The staging sibling a parts author writes to — never the live scaffold the app boots. */
    private function staging(): string
    {
        return $this->archivo() . ImplementHandler::STAGING_SUFFIX;
    }

    /**
     * Oversized decoded content is refused at the gate: content over the cap never reaches a write — the
     * scaffold survives byte for byte — and the refusal names the constant and all three modes,
     * because the refusal IS the documentation the model corrects from.
     */
    public function testAnOversizedSingleShotIsRefusedBeforeAnyWriteTeachingTheParts(): void
    {
        $antes = (string) file_get_contents($this->archivo());
        $grande = $this->padded($this->contenidoValido(), ImplementHandler::MAX_INLINE_BYTES + 1);

        $r = $this->implement($grande);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('MAX_INLINE_BYTES', $r['error']);
        self::assertStringContainsString('mode=start', $r['error']);
        self::assertStringContainsString('mode=append', $r['error']);
        self::assertStringContainsString('mode=finish', $r['error']);
        self::assertSame($antes, (string) file_get_contents($this->archivo()));
    }

    /** The cap binds the sections too — a part over it defeats the door's whole reason to exist. */
    public function testAnOversizedSectionIsRefusedInStartAndAppendAlike(): void
    {
        $antes = (string) file_get_contents($this->archivo());
        foreach (['start', 'append'] as $mode) {
            $r = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService',
                'mode' => $mode, 'content' => str_repeat('x', ImplementHandler::MAX_INLINE_BYTES + 1)]);

            self::assertFalse($r['ok'], "mode={$mode} accepted an oversized section");
            self::assertStringContainsString('MAX_INLINE_BYTES', $r['error']);
            self::assertSame($antes, (string) file_get_contents($this->archivo()), "mode={$mode} wrote before refusing");
        }
    }

    /** Pad valid PHP with a multibyte comment to an exact byte length. */
    private function padded(string $content, int $bytes = ImplementHandler::MAX_INLINE_BYTES): string
    {
        $content .= "\n// límite á ";

        return $content . str_repeat('x', $bytes - \strlen($content));
    }

    /** Boundary counts bytes, includes the exact cap, and preserves staged work on refusal. */
    public function testInlineByteBoundaryAcrossCompleteAndPartialWrites(): void
    {
        self::assertSame(32768, ImplementHandler::MAX_INLINE_BYTES);
        self::assertSame(ImplementHandler::MAX_INLINE_BYTES, ImplementHandler::MAX_INLINE_CHARS);
        $content = $this->padded($this->contenidoValido());
        self::assertLessThan(ImplementHandler::MAX_INLINE_BYTES, mb_strlen($content, 'UTF-8'));
        $before = (string) file_get_contents($this->archivo());
        foreach ([null, 'start', 'append'] as $mode) {
            file_put_contents($this->archivo(), $before);
            file_put_contents($this->staging(), 'previous stage');
            $input = ['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $content];
            if ($mode !== null) {
                $input['mode'] = $mode;
            } else {
                $input['replace_staging_sha256'] = hash_file('sha256', $this->staging());
            }
            $r = $this->handler()->handle($input);
            self::assertTrue($r['ok'], $r['error'] ?? '');
            self::assertSame($mode === null ? $content : $before, file_get_contents($this->archivo()));
            if ($mode === null) {
                self::assertSame('replaced', $r['staging_cleanup']['action']);
                self::assertFileDoesNotExist($this->staging());
                // Re-arm the same guarded replacement to prove that one byte over the cap preserves both files.
                file_put_contents($this->staging(), 'previous stage');
            }
            $stage = (string) file_get_contents($this->staging());
            self::assertSame(match ($mode) {
                'start' => $content,
                'append' => 'previous stage' . $content,
                default => 'previous stage',
            }, $stage);
            $live = (string) file_get_contents($this->archivo());
            $r = $this->handler()->handle([...$input, 'content' => $content . 'x']);
            self::assertFalse($r['ok']);
            self::assertStringContainsString(ImplementHandler::MAX_INLINE_BYTES + 1 . ' bytes', $r['error']);
            self::assertStringNotContainsString('JSON', $r['error']);
            self::assertSame($live, file_get_contents($this->archivo()));
            self::assertSame($stage, file_get_contents($this->staging()));
        }
    }

    /** A body above the old cap still goes through syntax, linkage and behavioral judges. */
    public function testLargerCompleteBodiesKeepEveryLandingJudgeAndRollback(): void
    {
        $this->conJuezConductual();
        $before = (string) file_get_contents($this->archivo());
        $badSyntax = $this->padded($this->contenidoValido() . "\nfunction broken(\n");
        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $badSyntax]);
        self::assertFalse($r['ok']);
        self::assertStringContainsString('syntax', $r['error']);
        self::assertSame($before, file_get_contents($this->archivo()));

        $good = $this->padded($this->contenidoValido());
        $r = $this->conAnalizador('echo "GreeterService.php:7:unknown class Demo\\Missing"; exit 1')
            ->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $good]);
        self::assertFalse($r['ok']);
        self::assertStringContainsString('unknown class', $r['error']);
        self::assertSame($before, file_get_contents($this->archivo()));

        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterService',
            'content' => str_replace("'hola ' . \$name", "'fake ' . \$name", $good)]);
        self::assertFalse($r['ok']);
        self::assertStringContainsString('behavior', $r['error']);
        self::assertSame($before, file_get_contents($this->archivo()));

        $r = $this->handlerConJuez()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $good]);
        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertStringContainsString('GreeterServiceTest green', $r['verified']);
        self::assertSame($good, file_get_contents($this->archivo()));
    }

    /**
     * THE EQUIVALENCE, green arm: start+append+append+finish over an arbitrary 3-way split of C
     * assembles a file BYTE-IDENTICAL to what single-shot with C lands — including the namespace
     * the system resolves, which is why C carries a foreign one here — and finish's verify claim
     * is single-shot's verify claim. Two doors, one landing.
     */
    public function testThePartsFlowLandsByteIdenticalToSingleShotWithTheSameVerdict(): void
    {
        $c = str_replace(
            'namespace App\\Plugins\\Demo\\Services;',
            'namespace App\\Elsewhere;',
            $this->contenidoValido(),
        );
        $tercio = intdiv(\strlen($c), 3);
        $h = $this->handler();

        foreach ([
            ['mode' => 'start', 'content' => substr($c, 0, $tercio)],
            ['mode' => 'append', 'content' => substr($c, $tercio, $tercio)],
            ['mode' => 'append', 'content' => substr($c, 2 * $tercio)],
        ] as $paso) {
            $r = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService'] + $paso);
            self::assertTrue($r['ok'], $r['error'] ?? '');
        }
        $fin = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
        self::assertTrue($fin['ok'], $fin['error'] ?? '');
        $porPartes = (string) file_get_contents($this->archivo());

        file_put_contents($this->archivo(), $this->cascaron());
        $solo = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $c]);
        self::assertTrue($solo['ok'], $solo['error'] ?? '');

        self::assertSame((string) file_get_contents($this->archivo()), $porPartes);
        self::assertSame($solo['verified'], $fin['verified']);
        self::assertSame($solo['class'], $fin['class']);
    }

    /**
     * THE EQUIVALENCE, red arm: the body that fakes the behavior is refused by the class's own
     * test through finish EXACTLY as it is through single-shot — the door changes how content
     * travels, never what the judge rules.
     */
    public function testFinishJudgesRedExactlyAsSingleShotDoes(): void
    {
        $this->conJuezConductual();
        $h = $this->handlerConJuez();
        $falso = str_replace("'hola ' . \$name", "'bye ' . \$name", $this->contenidoValido());
        $mitad = intdiv(\strlen($falso), 2);

        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => substr($falso, 0, $mitad)]);
        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append', 'content' => substr($falso, $mitad)]);
        $fin = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);

        file_put_contents($this->archivo(), $this->cascaron());
        self::assertSame($falso, file_get_contents($this->staging()));
        $solo = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $falso,
            'replace_staging_sha256' => hash_file('sha256', $this->staging())]);

        self::assertSame($falso, file_get_contents($this->staging()));
        self::assertSame($this->cascaron(), file_get_contents($this->archivo()));
        self::assertFalse($fin['ok']);
        self::assertFalse($solo['ok']);
        self::assertStringContainsString('behavior', $fin['error']);
        self::assertStringContainsString('GreeterServiceTest', $fin['error']);
        self::assertStringContainsString('GreeterServiceTest', $solo['error']);
    }

    /**
     * Partial bytes are explicitly unverified. Only finish judges the whole file.
     */
    public function testStartAndAppendCarryNoVerificationClaims(): void
    {
        $h = $this->handler();

        $r = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start',
            'content' => "<?php\n\ndeclare(strict_types=1);\n"]);
        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertFalse($r['verified']);
        self::assertStringContainsString('nothing verified', $r['partial']);

        $r = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append',
            'content' => "\n// one more section\n"]);
        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertFalse($r['verified']);
        self::assertStringContainsString('nothing verified', $r['partial']);
        self::assertStringContainsString('finish', $r['partial']);
    }

    /**
     * The sections land VERBATIM — the caller owns the bytes; an injected newline would corrupt them.
     *
     * STRENGTHENED for the staging discipline: the concatenation is asserted on the STAGING sibling
     * (that is where partials live now), and the live scaffold is asserted BYTE-IDENTICAL to what
     * `make` left — on origin/main this same append wrote 'ABCD' straight into the live file.
     */
    public function testAppendIsVerbatimByteConcatenation(): void
    {
        $cascaron = (string) file_get_contents($this->archivo());
        $h = $this->handler();
        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => 'AB']);
        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append', 'content' => 'CD']);

        self::assertSame('ABCD', (string) file_get_contents($this->staging()));
        self::assertSame($cascaron, (string) file_get_contents($this->archivo()), 'a partial reached the live scaffold');
    }

    // ── The staging discipline (devtools 0.23): a partial NEVER touches the bootable file ─────────
    //
    // Measured live (greenhouse fixture series, run 12): mode=append wrote each section straight to
    // the live plugin source the app loads at boot; one append left an unclosed brace, that
    // half-written file was loaded at boot, and the whole app — the agent included — died inside a
    // process that would not boot. The discipline: partials live at a `.milpa-part` sibling, invisible
    // to every `*.php` autoloader/glob; the live scaffold stays byte-identical through authoring; only
    // finish, having judged the assembly green, publishes it atomically (temp file + rename).

    /**
     * D-11 CORE: through start and every append — before finish — the live scaffold is BYTE-IDENTICAL
     * to what `make` left, so a mid-authoring boot loads valid PHP; the partial lives only at staging.
     * (Mutate the start/append arms to write the live file directly and this goes red.)
     */
    public function testDuringStartAndAppendTheLiveScaffoldStaysByteIdentical(): void
    {
        $cascaron = (string) file_get_contents($this->archivo());
        $h = $this->handler();

        $start = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start',
            'content' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\X;\n\nfinal class GreeterService\n{\n"]);
        self::assertTrue($start['ok'], $start['error'] ?? '');
        self::assertSame($cascaron, (string) file_get_contents($this->archivo()), 'mode=start touched the live scaffold');

        $append = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append',
            'content' => "    public string \$name = 'x';\n"]);
        self::assertTrue($append['ok'], $append['error'] ?? '');
        self::assertSame($cascaron, (string) file_get_contents($this->archivo()), 'mode=append touched the live scaffold');

        // The partial — deliberately unclosed (no class-closing brace), exactly the run-12 killer —
        // lives at staging, and the staging path does NOT end in .php, so no autoloader keyed on
        // *.php can ever load it, and `php -l` confirms it would not parse if one did.
        self::assertFileExists($this->staging());
        self::assertStringEndsWith('.php' . ImplementHandler::STAGING_SUFFIX, $this->staging());
        self::assertStringNotContainsString('}', (string) file_get_contents($this->staging()));
        exec('php -l ' . escapeshellarg($this->staging()) . ' 2>&1', $out, $code);
        self::assertNotSame(0, $code, 'the deliberately-unclosed partial parsed — the fixture is wrong');
    }

    /** A damaged assembly can return to the known live implementation without retransmitting it. */
    public function testResetReplacesStagingWithAnExactLiveCopyWithoutPublishingOrClaimingGreen(): void
    {
        $live = $this->contenidoValido();
        file_put_contents($this->archivo(), $live);
        chmod($this->archivo(), 0o640);
        file_put_contents($this->staging(), '<?php broken staging');

        $reset = $this->handler()->handle([
            'plugin' => 'Demo',
            'class' => 'GreeterService',
            'mode' => 'reset',
        ]);

        self::assertTrue($reset['ok'], $reset['error'] ?? '');
        self::assertSame($live, file_get_contents($this->archivo()), 'reset changed live PHP');
        self::assertSame($live, file_get_contents($this->staging()));
        self::assertSame(hash('sha256', $live), $reset['sha256']);
        self::assertSame(0o640, fileperms($this->staging()) & 0o777);
        self::assertFalse($reset['verified']);
        self::assertStringContainsString('nothing verified', $reset['partial']);
        self::assertFileExists($this->staging(), 'reset must remain staged until finish');

        $finish = $this->handler()->handle([
            'plugin' => 'Demo',
            'class' => 'GreeterService',
            'mode' => 'finish',
        ]);
        self::assertTrue($finish['ok'], $finish['error'] ?? '');
        self::assertArrayHasKey('verified', $finish);
        self::assertFileDoesNotExist($this->staging());
        self::assertSame($live, file_get_contents($this->archivo()));
    }

    /** Reset has no caller-supplied body or patch: its only source is the current live file. */
    public function testResetRefusesContentAndAmendmentArgumentsWithoutChangingStaging(): void
    {
        file_put_contents($this->staging(), 'keep me');
        foreach ([
            ['content' => ''],
            ['content' => '<?php replacement'],
            ['expected_sha256' => str_repeat('a', 64), 'edits' => [['find' => 'keep', 'replace' => 'drop']]],
        ] as $extra) {
            $reset = $this->handler()->handle([
                'plugin' => 'Demo',
                'class' => 'GreeterService',
                'mode' => 'reset',
                ...$extra,
            ]);
            self::assertFalse($reset['ok']);
            self::assertSame('keep me', file_get_contents($this->staging()));
        }
    }

    /** start -> append -> discard removes the staged draft cleanly while keeping live PHP byte-identical. */
    public function testDiscardAfterStartAndAppendRemovesStagingAndLeavesLivePhpUntouched(): void
    {
        $live = (string) file_get_contents($this->archivo());
        $liveHash = hash('sha256', $live);
        $liveInode = fileinode($this->archivo());
        chmod($this->archivo(), 0o640);
        $h = $this->handler();

        self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => '<?php // part 1'])['ok']);
        self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append', 'content' => "\n// part 2"])['ok']);
        self::assertFileExists($this->staging());

        $discard = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);

        self::assertSame([
            'ok' => true,
            'file' => 'src/Plugins/Demo/Services/GreeterService.php',
            'staging' => 'src/Plugins/Demo/Services/GreeterService.php.milpa-part',
            'staged' => false,
            'discarded' => true,
            'verified' => false,
            'phase' => 'discard',
        ], $discard);
        self::assertFileDoesNotExist($this->staging());
        self::assertSame($live, file_get_contents($this->archivo()));
        self::assertSame($liveHash, hash_file('sha256', $this->archivo()));
        self::assertSame($liveInode, fileinode($this->archivo()));
        self::assertSame(0o640, fileperms($this->archivo()) & 0o777);

        // A second discard fails closed because no staged draft remains.
        $second = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);
        self::assertFalse($second['ok']);
        self::assertSame('nothing to discard: no staged draft exists beside src/Plugins/Demo/Services/GreeterService.php', $second['error']);
    }

    /** start -> reset -> discard removes the reset staging draft without touching live PHP. */
    public function testDiscardAfterStartAndResetRemovesStagingCleanly(): void
    {
        $live = $this->contenidoValido();
        file_put_contents($this->archivo(), $live);
        $h = $this->handler();

        self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => '<?php broken'])['ok']);
        self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'reset'])['ok']);
        self::assertSame($live, file_get_contents($this->staging()));

        $discard = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);

        self::assertTrue($discard['ok'], $discard['error'] ?? '');
        self::assertTrue($discard['discarded']);
        self::assertFalse($discard['staged']);
        self::assertFalse($discard['verified']);
        self::assertSame('discard', $discard['phase']);
        self::assertFileDoesNotExist($this->staging());
        self::assertSame($live, file_get_contents($this->archivo()));
    }

    /** discard fails closed when no staged draft exists or no scaffold declares the class. */
    public function testDiscardWithoutStagingOrScaffoldFailsClosedLeavingLivePhpUntouched(): void
    {
        $live = (string) file_get_contents($this->archivo());
        self::assertFileDoesNotExist($this->staging());

        $missingDraft = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);
        self::assertSame([
            'ok' => false,
            'error' => 'nothing to discard: no staged draft exists beside src/Plugins/Demo/Services/GreeterService.php',
        ], $missingDraft);
        self::assertFileDoesNotExist($this->staging());
        self::assertSame($live, file_get_contents($this->archivo()));

        $missingScaffold = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GhostService', 'mode' => 'discard']);
        self::assertFalse($missingScaffold['ok']);
        self::assertStringContainsString('nothing to discard', $missingScaffold['error']);
        self::assertStringContainsString('GhostService', $missingScaffold['error']);
    }

    /** discard refuses content, edits, and expected_sha256 without removing the staged draft. */
    public function testDiscardRefusesContentEditsAndExpectedSha256WithoutRemovingStaging(): void
    {
        $live = (string) file_get_contents($this->archivo());
        file_put_contents($this->staging(), '<?php // keep staged draft');
        foreach ([
            ['content' => ''],
            ['content' => null],
            ['content' => '<?php unexpected'],
            ['edits' => []],
            ['edits' => null],
            ['edits' => [['find' => 'keep', 'replace' => 'drop']]],
            ['expected_sha256' => ''],
            ['expected_sha256' => null],
            ['expected_sha256' => hash('sha256', '<?php // keep staged draft')],
        ] as $extra) {
            $result = $this->handler()->handle([
                'plugin' => 'Demo',
                'class' => 'GreeterService',
                'mode' => 'discard',
                ...$extra,
            ]);
            self::assertFalse($result['ok']);
            self::assertFileExists($this->staging());
            self::assertSame('<?php // keep staged draft', file_get_contents($this->staging()));
            self::assertSame($live, file_get_contents($this->archivo()));
        }
    }

    /** discard refuses symlink, dangling symlink, and directory staging paths without unlinking targets. */
    public function testDiscardRefusesSymlinkAndDirectoryStagingWithoutModifyingTargetOrLivePhp(): void
    {
        $live = (string) file_get_contents($this->archivo());
        $outside = $this->raiz . '/outside-secret.txt';
        file_put_contents($outside, 'do not delete');

        // Live symlink to an outside file
        symlink($outside, $this->staging());
        $symResult = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);
        self::assertFalse($symResult['ok']);
        self::assertTrue(is_link($this->staging()));
        self::assertSame('do not delete', file_get_contents($outside));
        self::assertSame($live, file_get_contents($this->archivo()));
        unlink($this->staging());

        // Dangling symlink
        symlink($this->raiz . '/does-not-exist', $this->staging());
        $danglingResult = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);
        self::assertFalse($danglingResult['ok']);
        self::assertTrue(is_link($this->staging()));
        self::assertSame($live, file_get_contents($this->archivo()));
        unlink($this->staging());

        // Directory at staging path
        mkdir($this->staging(), 0o700);
        $dirResult = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard']);
        self::assertFalse($dirResult['ok']);
        self::assertDirectoryExists($this->staging());
        self::assertSame($live, file_get_contents($this->archivo()));
        rmdir($this->staging());
    }

    /** After discard, single-shot implement, edit, and a fresh start->append->finish all succeed cleanly. */
    public function testAfterDiscardSingleShotImplementEditAndFreshMultipartAllSucceed(): void
    {
        $trial = getenv('MILPA_TRIAL');
        putenv('MILPA_TRIAL');
        try {
            $h = $this->handler();
            $valid = $this->contenidoValido();

            // 1. Discard then single-shot implement (no replace_staging_sha256 required!)
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => '<?php broken'])['ok']);
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard'])['ok']);
            $single = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $valid]);
            self::assertTrue($single['ok'], $single['error'] ?? '');
            self::assertSame(['ok', 'file', 'class', 'verified'], array_keys($single));
            self::assertFileDoesNotExist($this->staging());

            // 2. Discard then edit
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => '<?php abandoned'])['ok']);
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard'])['ok']);
            $edited = $h->edit([
                'plugin' => 'Demo',
                'class' => 'GreeterService',
                'edits' => [['find' => "'hola ' . \$name", 'replace' => "'hello ' . \$name"]],
            ]);
            self::assertTrue($edited['ok'], $edited['error'] ?? '');
            self::assertStringContainsString("'hello ' . \$name", (string) file_get_contents($this->archivo()));
            self::assertFileDoesNotExist($this->staging());

            // 3. Discard then fresh start -> append -> finish
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => '<?php stale'])['ok']);
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'discard'])['ok']);
            $half = intdiv(\strlen($valid), 2);
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => substr($valid, 0, $half)])['ok']);
            self::assertTrue($h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append', 'content' => substr($valid, $half)])['ok']);
            $finished = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
            self::assertTrue($finished['ok'], $finished['error'] ?? '');
            self::assertFileDoesNotExist($this->staging());
            self::assertStringContainsString("'hola ' . \$name", (string) file_get_contents($this->archivo()));
        } finally {
            putenv($trial === false ? 'MILPA_TRIAL' : 'MILPA_TRIAL=' . $trial);
        }
    }

    /**
     * FINISH PUBLISHES ATOMICALLY ON GREEN: a valid assembly becomes the live file byte-identical to
     * single-shot with the same content, the staging sibling is deleted, and the result says
     * verified. The live file was the untouched scaffold right up until finish published it.
     */
    public function testFinishPublishesTheGreenAssemblyAtomicallyAndDeletesStaging(): void
    {
        $cascaron = (string) file_get_contents($this->archivo());
        $c = $this->contenidoValido();
        $mitad = intdiv(\strlen($c), 2);
        $h = $this->handler();

        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => substr($c, 0, $mitad)]);
        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append', 'content' => substr($c, $mitad)]);
        // Still scaffold, right up to the moment before finish.
        self::assertSame($cascaron, (string) file_get_contents($this->archivo()), 'the live file moved before finish');

        $fin = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
        self::assertTrue($fin['ok'], $fin['error'] ?? '');
        self::assertStringContainsString('syntax', $fin['verified']);

        // The live file now holds the assembly; the staging sibling is spent and gone.
        self::assertStringContainsString("return 'hola ' . \$name;", (string) file_get_contents($this->archivo()));
        self::assertFileDoesNotExist($this->staging());

        // Byte-identical to landing the same content single-shot.
        file_put_contents($this->archivo(), $cascaron);
        $solo = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $c]);
        self::assertTrue($solo['ok'], $solo['error'] ?? '');
        self::assertSame((string) file_get_contents($this->archivo()), file_get_contents($this->raiz . '/' . $fin['file']));
    }

    /**
     * FINISH DISCARDS ON RED: an assembly the class's own test judges red leaves the live file the
     * UNTOUCHED scaffold and the staging file KEPT — the caller can append a fix and finish again.
     * The bootable file never carries the red assembly.
     */
    public function testFinishOnRedKeepsStagingAndLeavesTheLiveFileScaffold(): void
    {
        $this->conJuezConductual();
        $cascaron = (string) file_get_contents($this->archivo());
        $h = $this->handlerConJuez();
        $falso = str_replace("'hola ' . \$name", "'bye ' . \$name", $this->contenidoValido());
        $mitad = intdiv(\strlen($falso), 2);

        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => substr($falso, 0, $mitad)]);
        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'append', 'content' => substr($falso, $mitad)]);
        $fin = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);

        self::assertFalse($fin['ok']);
        self::assertStringContainsString('behavior', $fin['error']);
        self::assertSame($cascaron, (string) file_get_contents($this->archivo()), 'the red assembly reached the bootable file');
        self::assertFileExists($this->staging(), 'the caller work was destroyed on red');
        self::assertStringContainsString("'bye ' . \$name", (string) file_get_contents($this->staging()));

        // And the caller can fix and finish again over the SAME staging.
        $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => $this->contenidoValido()]);
        $ok = $h->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
        self::assertTrue($ok['ok'], $ok['error'] ?? '');
        self::assertFileDoesNotExist($this->staging());
    }

    /** An amendment preserves the behavioral gate: a partial success never certifies the repair. */
    public function testAmendmentStillRequiresTheSameBehavioralJudgeAtFinish(): void
    {
        $this->conJuezConductual();
        $handler = $this->handlerConJuez();
        $bad = str_replace("'hola '", "'bye '", $this->contenidoValido());
        $start = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'start', 'content' => $bad]);
        $amend = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'amend',
            'expected_sha256' => $start['sha256'], 'edits' => [['find' => "'bye '", 'replace' => "'still wrong '"]]]);
        self::assertTrue($amend['ok']);
        self::assertFalse($amend['verified']);
        self::assertSame($this->cascaron(), file_get_contents($this->archivo()));
        $finish = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
        self::assertFalse($finish['ok']);
        self::assertStringContainsString('behavior', $finish['error']);
        self::assertSame($this->cascaron(), file_get_contents($this->archivo()));
        $repair = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'amend',
            'expected_sha256' => $amend['sha256'], 'edits' => [['find' => "'still wrong '", 'replace' => "'hola '"]]]);
        self::assertTrue($repair['ok']);
        $finish = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish']);
        self::assertTrue($finish['ok'], $finish['error'] ?? '');
        self::assertFileDoesNotExist($this->staging());
        self::assertSame($this->contenidoValido(), file_get_contents($this->archivo()));
    }

    /**
     * append and finish need STAGING, not merely a scaffold: even with the scaffold present, without a
     * prior mode=start there is nothing staged, and the refusal teaches mode=start. (On 0.22 the
     * scaffold existing was sufficient; the invariant is stronger now — staging must exist.)
     */
    public function testAppendAndFinishWithoutStagingAreRefusedEvenWhenTheScaffoldExists(): void
    {
        foreach (['append', 'finish'] as $mode) {
            self::assertFileDoesNotExist($this->staging(), "a prior arm left staging before mode={$mode}");
            $input = ['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => $mode];
            if ($mode === 'append') {
                $input['content'] = '// x';
            }
            $r = $this->handler()->handle($input);

            self::assertFalse($r['ok'], "mode={$mode} accepted with a scaffold but no staging");
            self::assertStringContainsString('mode=start', $r['error']);
        }
    }

    /** GOLDEN: a single-shot lands directly — no staging sibling is ever created, live bytes as before. */
    public function testASingleShotLeavesNoStagingSibling(): void
    {
        $r = $this->implement($this->contenidoValido());

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertFileDoesNotExist($this->staging());
        self::assertStringContainsString("return 'hola ' . \$name;", (string) file_get_contents($this->archivo()));
    }

    /**
     * The atomic publish is invisible past the bytes: the temp+rename keeps the scaffold's file mode,
     * never narrowing the published source to tempnam's owner-only 0600. (Durability is a detail; a
     * source silently made unreadable to the group would be an observable regression.)
     */
    public function testTheAtomicPublishPreservesTheFileMode(): void
    {
        chmod($this->archivo(), 0o644);
        $r = $this->implement($this->contenidoValido());

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertSame(0o644, fileperms($this->archivo()) & 0o777);
    }

    /** A part without a scaffold has nowhere to land — and the refusal teaches the order. */
    public function testAppendAndFinishWithoutAScaffoldAreRefused(): void
    {
        $r = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GhostService', 'mode' => 'append', 'content' => '// x']);
        self::assertFalse($r['ok']);
        self::assertStringContainsString('mode=start', $r['error']);

        $r = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GhostService', 'mode' => 'finish']);
        self::assertFalse($r['ok']);
        self::assertStringContainsString('GhostService', $r['error']);
    }

    /** finish carries no content — a section riding on it would be silently half-landed otherwise. */
    public function testFinishWithContentIsRefusedTowardAppend(): void
    {
        $r = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'finish', 'content' => '// x']);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('append', $r['error']);
    }

    /** start and append without content have nothing to land, and the error says so per mode. */
    public function testStartAndAppendWithoutContentAreRefused(): void
    {
        foreach (['start', 'append'] as $mode) {
            $r = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => $mode]);
            self::assertFalse($r['ok'], "mode={$mode} accepted an empty section");
            self::assertStringContainsString($mode, $r['error']);
        }
    }

    /** A mode outside the enum is refused and teaches the available multipart transitions. */
    public function testAnUnknownModeIsRefusedNamingTheAvailableTransitions(): void
    {
        $r = $this->handler()->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'mode' => 'assemble', 'content' => '// x']);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('start', $r['error']);
        self::assertStringContainsString('append', $r['error']);
        self::assertStringContainsString('reset', $r['error']);
        self::assertStringContainsString('discard', $r['error']);
        self::assertStringContainsString('finish', $r['error']);
    }

    /** GOLDEN: a single-shot under the cap keeps exactly the shape it has always had. */
    public function testASingleShotUnderTheCapKeepsItsExactResultShape(): void
    {
        $r = $this->implement($this->contenidoValido());

        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertSame(['ok', 'file', 'class', 'verified'], array_keys($r));
    }

    /**
     * When two files in the same plugin share a short name (e.g. Entities/Status.php and Enums/Status.php),
     * a bare class name must fail closed listing both qualified names, while Enums\Status and the FQCN
     * resolve and edit strictly the enum without touching the entity.
     */
    public function testSameShortNameAcrossSubdirsFailsClosedWhenBareAndResolvesWhenQualified(): void
    {
        $entitiesDir = $this->raiz . '/src/Plugins/Demo/Entities';
        $enumsDir = $this->raiz . '/src/Plugins/Demo/Enums';
        mkdir($entitiesDir, 0777, true);
        mkdir($enumsDir, 0777, true);

        $entityCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Entities;\n\nfinal readonly class Item\n{\n}\n";
        $enumCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Enums;\n\nenum Item: string\n{\n    case Active = 'active';\n}\n";
        file_put_contents($entitiesDir . '/Item.php', $entityCode);
        file_put_contents($enumsDir . '/Item.php', $enumCode);

        $bareImplement = $this->handler()->handle([
            'plugin' => 'Demo',
            'class' => 'Item',
            'content' => $enumCode,
        ]);
        self::assertFalse($bareImplement['ok']);
        self::assertStringContainsString('ambiguous', $bareImplement['error']);
        self::assertStringContainsString('Entities\\Item', $bareImplement['error']);
        self::assertStringContainsString('Enums\\Item', $bareImplement['error']);
        self::assertSame($entityCode, file_get_contents($entitiesDir . '/Item.php'));

        $bareEdit = $this->handler()->edit([
            'plugin' => 'Demo',
            'class' => 'Item',
            'edits' => [['find' => "case Active = 'active';", 'replace' => "case Active = 'active';\n    case Closed = 'closed';"]],
        ]);
        self::assertFalse($bareEdit['ok']);
        self::assertStringContainsString('ambiguous', $bareEdit['error']);
        self::assertNull(ImplementHandler::scaffold($this->raiz, 'Demo', 'Item'));

        $qualifiedEdit = $this->handler()->edit([
            'plugin' => 'Demo',
            'class' => 'Enums\\Item',
            'edits' => [['find' => "case Active = 'active';", 'replace' => "case Active = 'active';\n    case Closed = 'closed';"]],
        ]);
        self::assertTrue($qualifiedEdit['ok'], $qualifiedEdit['error'] ?? '');
        self::assertSame('src/Plugins/Demo/Enums/Item.php', $qualifiedEdit['file']);
        self::assertSame('App\\Plugins\\Demo\\Enums\\Item', $qualifiedEdit['class']);
        self::assertStringContainsString("case Closed = 'closed';", (string) file_get_contents($enumsDir . '/Item.php'));
        self::assertSame($entityCode, file_get_contents($entitiesDir . '/Item.php'));

        $fqcnImplement = $this->handler()->handle([
            'plugin' => 'Demo',
            'class' => 'App\\Plugins\\Demo\\Enums\\Item',
            'content' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Enums;\n\nenum Item: string\n{\n    case Active = 'active';\n    case Closed = 'closed';\n    case Retired = 'retired';\n}\n",
        ]);
        self::assertTrue($fqcnImplement['ok'], $fqcnImplement['error'] ?? '');
        self::assertSame('src/Plugins/Demo/Enums/Item.php', $fqcnImplement['file']);
        self::assertSame('App\\Plugins\\Demo\\Enums\\Item', $fqcnImplement['class']);
        self::assertSame($entityCode, file_get_contents($entitiesDir . '/Item.php'));

        $slashRefused = $this->handler()->handle([
            'plugin' => 'Demo',
            'class' => 'Enums/Item',
            'content' => $enumCode,
        ]);
        self::assertFalse($slashRefused['ok']);
        self::assertStringContainsString('no paths', $slashRefused['error']);
    }

    /**
     * A deep stack trace (such as `TestApp::boot()` failing during plugin boot) must NEVER push the
     * exception message or summary counts out of the refusal excerpt, nor mislabel a replaced judge.
     */
    public function testDeepBehaviorStackTracePreservesTheErrorWithoutMislabelingAReplacedJudge(): void
    {
        $this->conJuezConductual();
        $fakeOutput = implode("\n", [
            'PHPUnit 11.5.58 by Sebastian Bergmann and contributors.',
            '',
            'E 1 / 1 (100%)',
            '',
            'There was 1 error:',
            '',
            '1) App\\Tests\\Plugins\\Demo\\GreeterServiceTest::testDeclareWhatItMustDo',
            'RuntimeException: Service "Milpa\\Jobs\\JobStoreInterface" is not registered in the container.',
            '/app/vendor/a/1.php:10',
            '/app/vendor/a/2.php:20',
            '/app/vendor/a/3.php:30',
            '/app/vendor/a/4.php:40',
            '/app/vendor/a/5.php:50',
            '/app/vendor/a/6.php:60',
            '/app/vendor/a/7.php:70',
            '/app/vendor/a/8.php:80',
            '/app/vendor/a/9.php:90',
            '/app/vendor/a/10.php:100',
            '/app/vendor/a/11.php:110',
            '/app/vendor/a/12.php:120',
            '',
            'ERRORS!',
            'Tests: 1, Assertions: 0, Errors: 1.',
        ]);
        $script = $this->raiz . '/fake-phpunit.php';
        file_put_contents($script, '<?php echo ' . var_export($fakeOutput, true) . '; exit(2);');

        $handler = new ImplementHandler(
            new RootResolver($this->raiz),
            behaviorRunner: 'php ' . escapeshellarg($script) . ' --',
        );
        $result = $handler->handle([
            'plugin' => 'Demo',
            'class' => 'GreeterService',
            'content' => $this->contenidoValido(),
        ]);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Service "Milpa\\Jobs\\JobStoreInterface" is not registered', $result['error']);
        self::assertStringNotContainsString('untouched placeholder', $result['error']);
        self::assertStringContainsString('Tests: 1, Assertions: 0, Errors: 1.', $result['error']);
    }

    /**
     * An untouched byte-identical `make test` placeholder must not deadlock landing the subject
     * first (including Operations whose constructor/run signature changes on landing), while
     * real PHPUnit stays red on the placeholder and ANY single-fault alteration restores the hard
     * gate with byte-for-byte rollback.
     */
    public function testUntouchedPlaceholderStubUnblocksSubjectLandingWhilePreservingHardGateOnAnyEdit(): void
    {
        $this->conJuezConductual();
        $handler = $this->handlerConJuez();
        $subjectPath = $this->raiz . '/src/Plugins/Demo/Services/GreeterService.php';
        $testPath = $this->raiz . '/tests/Plugins/Demo/GreeterServiceTest.php';

        $plan = (new TestGenerator())->generate(new GenerationContext('Demo', 'GreeterServiceTest', [], $this->raiz))->files[0];
        file_put_contents($testPath, $plan->contents);

        // Positive control 1 (generic service): untouched stub lands body with explicit unjudged verdict.
        $unjudged = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $this->contenidoValido()]);
        self::assertTrue($unjudged['ok'], $unjudged['error'] ?? '');
        self::assertStringContainsString('behavior unjudged', (string) ($unjudged['verified'] ?? ''));
        self::assertStringContainsString('untouched placeholder testDeclareWhatItMustDo', (string) ($unjudged['verified'] ?? ''));
        self::assertStringContainsString("return 'hola ' . \$name;", (string) file_get_contents($subjectPath));

        // Real PHPUnit red control: running PHPUnit directly on the untouched stub STILL fails red.
        exec($this->raiz . '/juez.sh ' . escapeshellarg($testPath), $phpunitOut, $phpunitExit);
        self::assertNotSame(0, $phpunitExit, 'untouched placeholder must remain red in real PHPUnit');
        self::assertStringContainsString('testDeclareWhatItMustDo', implode("\n", $phpunitOut));

        // Single-fault negative controls: every alteration restores the hard behavioral gate AND rolls back.
        $prior = $this->cascaron();
        $alteredCandidate = $this->contenidoValido();
        $mutants = [
            '1-byte trailing newline' => $plan->contents . "\n",
            'edited self::fail message' => str_replace('this judge does not judge anything yet', 'edited placeholder', $plan->contents),
            'CRLF line endings' => str_replace("\n", "\r\n", $plan->contents),
            'empty file' => '',
        ];
        foreach ($mutants as $label => $mutatedTest) {
            self::assertNotSame($plan->contents, $mutatedTest, "mutant must differ from untouched stub: {$label}");
            file_put_contents($subjectPath, $prior);
            file_put_contents($testPath, $mutatedTest);
            $refused = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $alteredCandidate]);
            self::assertFalse($refused['ok'], "negative control failed to refuse: {$label}");
            self::assertSame($prior, file_get_contents($subjectPath), "rollback failed on: {$label}");
        }

        // Symlink negative control: symlink pointing to an untouched stub must fail closed and roll back.
        file_put_contents($subjectPath, $prior);
        $externalStub = $this->raiz . '/untouched-copy.php';
        file_put_contents($externalStub, $plan->contents);
        unlink($testPath);
        symlink($externalStub, $testPath);
        $symlinkRefused = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $alteredCandidate]);
        self::assertFalse($symlinkRefused['ok'], 'symlinked test stub must fail closed');
        self::assertSame($prior, file_get_contents($subjectPath), 'rollback failed on symlinked stub');
        unlink($testPath);

        // Post-replacement control: real assertions refuse a fake body (with rollback) and pass an honest body.
        file_put_contents(
            $testPath,
            "<?php\n\ndeclare(strict_types=1);\n\nuse PHPUnit\\Framework\\TestCase;\n\n"
            . "final class GreeterServiceTest extends TestCase\n{\n"
            . "    public function testGreetGreetsForReal(): void\n    {\n"
            . "        \$g = new App\\Plugins\\Demo\\Services\\GreeterService();\n"
            . "        self::assertSame('hola rod', \$g->greet('rod'));\n    }\n}\n",
        );
        file_put_contents($subjectPath, $prior);
        $fakeBody = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Demo\\Services;\n\n"
            . "final class GreeterService\n{\n    public function greet(string \$name): string\n    {\n        return 'fake';\n    }\n}\n";
        $fakeRefused = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $fakeBody]);
        self::assertFalse($fakeRefused['ok'], 'replaced behavioral judge must reject a fake body');
        self::assertSame($prior, file_get_contents($subjectPath));

        $honestLanded = $handler->handle(['plugin' => 'Demo', 'class' => 'GreeterService', 'content' => $this->contenidoValido()]);
        self::assertTrue($honestLanded['ok'], $honestLanded['error'] ?? '');
        self::assertStringContainsString('GreeterServiceTest green', (string) ($honestLanded['verified'] ?? ''));

        // Positive control 2 (Operation whose __construct signature changes on landing): expected stub
        // is captured BEFORE publishing the candidate, so expanding __construct does not re-deadlock.
        $opPlan = (new OperationGenerator())->generate(new GenerationContext('Demo', 'CreateOrder', ['fields' => 'title:string'], $this->raiz))->files[0];
        $opPath = str_starts_with($opPlan->path, '/') ? $opPlan->path : $this->raiz . '/' . $opPlan->path;
        mkdir(\dirname($opPath), 0o775, true);
        file_put_contents($opPath, $opPlan->contents);
        $opTestPlan = (new TestGenerator())->generate(new GenerationContext('Demo', 'CreateOrderTest', [], $this->raiz))->files[0];
        $opTestPath = str_starts_with($opTestPlan->path, '/') ? $opTestPlan->path : $this->raiz . '/' . $opTestPlan->path;
        file_put_contents($opTestPath, $opTestPlan->contents);

        $expandedOp = str_replace(
            'public readonly string $title,',
            "public readonly string \$title,\n        public readonly string \$currency = 'USD',",
            $opPlan->contents,
        );
        self::assertNotSame($opPlan->contents, $expandedOp);
        $opLanded = $handler->handle(['plugin' => 'Demo', 'class' => 'Operations\\CreateOrder', 'content' => $expandedOp]);
        self::assertTrue($opLanded['ok'], $opLanded['error'] ?? '');
        self::assertStringContainsString('behavior unjudged', (string) ($opLanded['verified'] ?? ''));
        self::assertStringContainsString("currency = 'USD'", (string) file_get_contents($opPath));
    }

    /**
     * A judge that executes zero tests judged nothing, so it must not land a body as green. This is
     * the runner the app ships, not an injected one, under a phpunit.xml that relaxes warnings and
     * excludes a group: without --fail-on-empty-test-suite PHPUnit exits 0 in both refused cases.
     */
    public function testTheDefaultRunnerRefusesAJudgeThatExecutesNoTests(): void
    {
        $this->withTheRunnerThisAppShips();
        $asserts = "    {\n        self::assertSame('hola rod', (new App\\Plugins\\Demo\\Services\\GreeterService())->greet('rod'));\n    }\n";
        $red = str_replace('hola rod', 'adios rod', $asserts);

        // Single-fault negative controls: the same honest body and config, only the judge changes.
        $judgesNothing = [
            'no test methods' => '',
            'its only test is red and excluded by group' => "    #[PHPUnit\\Framework\\Attributes\\Group('slow')]\n    public function testGreet(): void\n" . $red,
        ];
        foreach ($judgesNothing as $label => $methods) {
            $refused = $this->landUnderDefaultRunner($methods, $this->contenidoValido());
            self::assertFalse($refused['ok'], $label . ': ' . ($refused['verified'] ?? ''));
            self::assertStringContainsString('No tests executed!', (string) $refused['error'], $label);
            self::assertSame($this->cascaron(), file_get_contents($this->archivo()), "rollback failed: {$label}");
        }

        // Positive control: one test that does run lands the honest body and refuses the fake one.
        $real = "    public function testGreet(): void\n" . $asserts;
        $landed = $this->landUnderDefaultRunner($real, $this->contenidoValido());
        self::assertTrue($landed['ok'], $landed['error'] ?? '');
        self::assertStringContainsString('behavior (GreeterServiceTest green)', (string) $landed['verified']);
        self::assertSame($this->contenidoValido(), file_get_contents($this->archivo()));

        $fake = $this->landUnderDefaultRunner($real, str_replace("'hola ' . \$name", "'fake'", $this->contenidoValido()));
        self::assertFalse($fake['ok'], 'a body that fakes the behavior must be refused');
        self::assertStringContainsString('hola rod', (string) $fake['error']);
        self::assertSame($this->cascaron(), file_get_contents($this->archivo()));
    }

    /** The untouched `make test` placeholder is answered before the runner, so it still lands unjudged. */
    public function testTheDefaultRunnerLeavesTheUntouchedPlaceholderUnjudged(): void
    {
        $this->withTheRunnerThisAppShips();
        $stub = (new TestGenerator())->generate(new GenerationContext('Demo', 'GreeterServiceTest', [], $this->raiz))->files[0];
        file_put_contents($this->raiz . '/tests/Plugins/Demo/GreeterServiceTest.php', $stub->contents);

        $landed = $this->fromTheAppRoot(fn (): array => $this->implement($this->contenidoValido()));
        self::assertTrue($landed['ok'], $landed['error'] ?? '');
        self::assertStringContainsString('behavior unjudged', (string) $landed['verified']);
        self::assertStringContainsString('untouched placeholder testDeclareWhatItMustDo', (string) $landed['verified']);
        self::assertSame($this->contenidoValido(), file_get_contents($this->archivo()));
    }

    /** Ships the REAL phpunit as the app's own binary, under a config that lets an empty run exit 0. */
    private function withTheRunnerThisAppShips(): void
    {
        $this->conJuezConductual();
        $phpunit = \dirname(__DIR__, 2) . '/vendor/bin/phpunit';
        if (!is_file($phpunit)) {
            $phpunit = \dirname(__DIR__, 3) . '/../vendor/bin/phpunit';
        }
        mkdir($this->raiz . '/vendor/bin', 0o775, true);
        symlink($phpunit, $this->raiz . '/vendor/bin/phpunit');
        file_put_contents(
            $this->raiz . '/phpunit.xml',
            '<phpunit bootstrap="tests/bootstrap.php" cacheResult="false" failOnPhpunitWarning="false">'
            . '<testsuites><testsuite name="App"><directory>tests</directory></testsuite></testsuites>'
            . '<groups><exclude><group>slow</group></exclude></groups></phpunit>',
        );
    }

    /** @return array<string, mixed> */
    private function landUnderDefaultRunner(string $testMethods, string $body): array
    {
        file_put_contents($this->archivo(), $this->cascaron());
        file_put_contents(
            $this->raiz . '/tests/Plugins/Demo/GreeterServiceTest.php',
            "<?php\n\ndeclare(strict_types=1);\n\nfinal class GreeterServiceTest extends PHPUnit\\Framework\\TestCase\n{\n{$testMethods}}\n",
        );

        return $this->fromTheAppRoot(fn (): array => $this->implement($body));
    }

    /**
     * PHPUnit reads the phpunit.xml of the working directory, which for `coa` is the app root.
     *
     * @param \Closure(): array<string, mixed> $act
     *
     * @return array<string, mixed>
     */
    private function fromTheAppRoot(\Closure $act): array
    {
        $before = (string) getcwd();
        chdir($this->raiz);
        try {
            return $act();
        } finally {
            chdir($before);
        }
    }
}
