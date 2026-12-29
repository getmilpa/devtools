<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\TestHandler;
use Milpa\DevTools\Support\ProcessRunner;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/**
 * El átomo que deja al agente EJECUTAR lo que escribió.
 *
 * El verificador que corre después de `make` comprueba la forma: que la clase carga, que implementa
 * lo que dice, que no imprime a la salida. Es real y no toca el comportamiento — una entidad puede
 * satisfacer `EntityInterface` a la perfección y devolver el campo equivocado en `toArray()`. Sin
 * este átomo, todo lo que un agente podía saber de su propio trabajo era la mitad barata.
 *
 * El proceso se sustituye por una costura: correr PHPUnit de verdad desde dentro de PHPUnit es una
 * recursión que no se quiere depurar, y lo que estas pruebas miden —cómo se arma el comando, cómo se
 * lee el resumen, qué se contesta cuando no se pudo correr— no necesita el proceso real.
 */
final class TestHandlerTest extends TestCase
{
    private string $raiz;

    protected function setUp(): void
    {
        $this->raiz = sys_get_temp_dir() . '/milpa-devtools-test-' . bin2hex(random_bytes(4));
        mkdir($this->raiz . '/vendor/bin', 0777, true);
        mkdir($this->raiz . '/tests', 0777, true);
        file_put_contents($this->raiz . '/vendor/bin/phpunit', "#!/bin/sh\n");
        file_put_contents($this->raiz . '/tests/UnaPrueba.php', '<?php');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->raiz, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->raiz);
    }

    /**
     * Un doble que APUNTA lo que le pidieron y contesta lo que la prueba dijo.
     *
     * Guarda en propiedades públicas en vez de por referencia: `readonly` y promoción no se llevan con
     * `&$x`, y una prueba que pelea con el lenguaje para observar una llamada suele estar observando
     * de más.
     *
     * @param array{exit: int, output: string} $respuesta
     */
    private function doble(array $respuesta): ProcessRunner
    {
        return new class ($respuesta) extends ProcessRunner {
            /** @var list<string>|null */
            public ?array $comando = null;
            public ?string $cwd = null;
            public ?int $plazo = null;

            /** @param array{exit: int, output: string} $respuesta */
            public function __construct(private readonly array $respuesta)
            {
            }

            public function run(array $command, string $cwd, int $timeoutSeconds): array
            {
                $this->comando = $command;
                $this->cwd = $cwd;
                $this->plazo = $timeoutSeconds;

                return $this->respuesta;
            }
        };
    }

    /** @param array{exit: int, output: string} $respuesta */
    private function handler(array $respuesta): TestHandler
    {
        return new TestHandler($this->roots(), $this->doble($respuesta));
    }

    private function roots(?string $root = null): RootResolver
    {
        return new RootResolver($root ?? $this->raiz);
    }

    /** Una suite verde: el veredicto es el código de salida, y los conteos salen del resumen. */
    public function testAGreenSuiteReportsItsCounts(): void
    {
        $r = $this->handler(['exit' => 0, 'output' => "....\n\nOK (12 tests, 34 assertions)\n"])->handle([]);

        self::assertTrue($r['ok']);
        self::assertTrue($r['ran']);
        self::assertSame(12, $r['tests']);
        self::assertSame(34, $r['assertions']);
        self::assertSame(0, $r['failures']);
        self::assertSame(0, $r['errors']);
    }

    /**
     * Una suite roja: el veredicto lo da el código de salida, NO el texto.
     *
     * Es lo que lee un CI sobre la misma corrida. Leer otra cosa aquí produciría un átomo que
     * contesta distinto que el pipeline, y entonces uno de los dos sobra.
     */
    public function testARedSuiteIsRedAndItsCountsAreRead(): void
    {
        $salida = "FAILURES!\nTests: 12, Assertions: 30, Failures: 2, Errors: 1.\n";
        $r = $this->handler(['exit' => 1, 'output' => $salida])->handle([]);

        self::assertFalse($r['ok']);
        self::assertTrue($r['ran'], 'corrió: falló, que no es lo mismo que no haber podido');
        self::assertSame(12, $r['tests']);
        self::assertSame(2, $r['failures']);
        self::assertSame(1, $r['errors']);
        self::assertStringContainsString('FAILURES!', $r['output'], 'el texto del fallo llega a quien tiene que arreglarlo');
    }

    /**
     * Conteos que no se pueden leer van en `null`, no en cero.
     *
     * Cero pruebas y no-pude-contar son respuestas distintas; decir `0` a la segunda sería inventar un
     * dato, y quien lo lea concluirá que la suite está vacía cuando lo que pasó es que ni arrancó.
     */
    public function testUnreadableCountsAreNullAndNotZero(): void
    {
        $r = $this->handler(['exit' => 2, 'output' => "PHP Fatal error: algo\n"])->handle([]);

        self::assertFalse($r['ok']);
        self::assertNull($r['tests']);
        self::assertNull($r['assertions']);
        self::assertNull($r['failures']);
    }

    /** Sin phpunit instalado se contesta con el motivo y la línea que lo arregla — y `ran: false`. */
    public function testWithoutPhpunitItSaysSoAndDistinguishesItFromAFailingSuite(): void
    {
        unlink($this->raiz . '/vendor/bin/phpunit');

        $r = (new TestHandler($this->roots()))->handle([]);

        self::assertFalse($r['ok']);
        self::assertFalse($r['ran'], 'no poder correr las pruebas y que fallen son dos noticias distintas');
        self::assertStringContainsString('composer require --dev phpunit/phpunit', (string) $r['error']);
    }

    /** `filter` y `path` llegan al comando, y la suite corre desde la raíz del proyecto. */
    public function testTheFilterAndPathReachTheCommandFromTheProjectRoot(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots(), $doble))
            ->handle(['filter' => 'testAlgo', 'path' => 'tests/UnaPrueba.php']);

        self::assertTrue($r['ok']);
        self::assertContains('--filter', (array) $doble->comando);
        self::assertContains('testAlgo', (array) $doble->comando);
        self::assertContains($this->raiz . '/tests/UnaPrueba.php', (array) $doble->comando);
        self::assertSame($this->raiz, $doble->cwd, 'phpunit se resuelve contra la raíz, no contra donde se llamó');
        self::assertStringContainsString('--filter', $r['command'], 'el comando corrido se reporta tal cual');
    }

    /** decisions/0523: what the app's own tests wrote into the house is reported, by content, beside the verdict. */
    public function testWhatTheTestsWroteIntoTheHouseIsReported(): void
    {
        $raiz = $this->raiz;
        $escribe = new class ($raiz) extends ProcessRunner {
            public function __construct(private readonly string $raiz)
            {
            }

            public function run(array $command, string $cwd, int $timeoutSeconds): array
            {
                file_put_contents($this->raiz . '/tests/UnaPrueba.php', '<?php');
                file_put_contents($this->raiz . '/fixture.db', 'rows');

                return ['exit' => 0, 'output' => 'OK (1 test, 1 assertion)'];
            }
        };

        $r = (new TestHandler($this->roots(), $escribe))->handle([]);

        self::assertSame(['fixture.db'], $r['house_writes'], 'a same-bytes rewrite is not a write; a new file is');
        self::assertSame([], $this->handler(['exit' => 0, 'output' => 'OK'])->handle([])['house_writes'] ?? null);
    }

    /** PHPUnit's cache directory is a temp directory outside the house, gone after the run. */
    public function testTheCacheDirectoryLivesOutsideTheHouseAndIsRemoved(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        (new TestHandler($this->roots(), $doble))->handle([]);

        $i = array_search('--cache-directory', (array) $doble->comando, true);
        self::assertIsInt($i);
        $cache = (string) ((array) $doble->comando)[$i + 1];
        self::assertStringStartsWith(sys_get_temp_dir() . '/milpa-phpunit-cache-', $cache);
        self::assertDirectoryDoesNotExist($cache);
    }

    /** decisions/0523: the run tells PHPUnit not to cache its results, so it leaves nothing in the house. */
    public function testTheSuiteRunsWithoutAResultCache(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        (new TestHandler($this->roots(), $doble))->handle([]);

        self::assertContains('--do-not-cache-result', (array) $doble->comando);
    }

    /**
     * Un `path` que se sale de la raíz se rechaza ANTES de armar el comando.
     *
     * La entrada ya no viene sólo de una terminal: este átomo se proyecta también a MCP, así que
     * quien lo llama puede ser un agente al que alguien le dictó la ruta.
     */
    public function testAPathThatEscapesTheRootIsRefused(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots(), $doble))->handle(['path' => '../../../etc']);

        self::assertFalse($r['ok']);
        self::assertFalse($r['ran']);
        self::assertNull($doble->comando, 'nunca se corrió ningún comando');
        self::assertStringContainsString('stay inside', (string) $r['error']);
    }

    /** Una ruta que no existe se rechaza igual: apuntar a la nada no es apuntar dentro. */
    public function testAPathThatDoesNotExistIsRefused(): void
    {
        $r = $this->handler(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)'])
            ->handle(['path' => 'tests/NoExiste.php']);

        self::assertFalse($r['ok']);
        self::assertFalse($r['ran']);
    }

    /**
     * A HARDLINK UNDER tests/ TO A SECRET IS NOT RUN (greenhouse decisions/0618, F3). `test` includes the path
     * through PHPUnit, which would echo a non-PHP secret; it asks the same identity question the readers ask
     * ({@see SecretFiles}), so a `.php`-named hardlink to the house's `.env` is refused and never handed to PHPUnit.
     */
    public function testAHardlinkUnderTestsToASecretIsNotRun(): void
    {
        file_put_contents($this->raiz . '/.env', "SECRET=canary\n");
        if (!@link($this->raiz . '/.env', $this->raiz . '/tests/Sneaky.php')) {
            self::markTestSkipped('the filesystem does not support hardlinks');
        }
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);

        $r = (new TestHandler($this->roots(), $doble))->handle(['path' => 'tests/Sneaky.php']);

        self::assertFalse($r['ok']);
        self::assertFalse($r['ran']);
        self::assertNull($doble->comando, 'the secret is never handed to PHPUnit');
        self::assertStringNotContainsString('canary', (string) $r['error']);
    }

    /**
     * La salida se recorta conservando el FINAL, y se dice que se recortó.
     *
     * El resumen y los fallos viven al final. Y un reporte truncado en silencio es peor que uno
     * corto: quien lo lee no sabe que le falta algo.
     */
    public function testLongOutputIsTruncatedFromTheStartAndSaysSo(): void
    {
        $ruido = str_repeat('x', 20000);
        $r = $this->handler(['exit' => 0, 'output' => $ruido . "\nOK (1 test, 1 assertion)"])->handle([]);

        self::assertStringContainsString('output trimmed', $r['output']);
        self::assertStringContainsString('OK (1 test, 1 assertion)', $r['output'], 'el resumen sobrevive al recorte');
        self::assertLessThan(20000, \strlen($r['output']));
    }

    /** El plazo se acota a un rango con sentido: cero segundos no es un plazo y un día no es un plazo. */
    public function testTheTimeoutIsClampedToSomethingMeaningful(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $handler = new TestHandler($this->roots(), $doble);

        $handler->handle(['timeout' => 0]);
        self::assertSame(1, $doble->plazo);

        $handler->handle(['timeout' => 99999]);
        self::assertSame(3600, $doble->plazo);

        $handler->handle([]);
        self::assertSame(300, $doble->plazo, 'sin decir nada, cinco minutos');
    }

    /**
     * `test` RUNS TESTS, AND RETURNS NOTHING THAT IS NOT ONE (greenhouse decisions/0618, D22).
     *
     * PHPUnit includes the path, so a non-PHP file would be echoed and its bytes handed back. A path that is not
     * a test — the env file, the envelope, a store under `var/`/`storage/`, any other source — is refused BEFORE
     * the command is armed; a real test (the house's, or a trial copy's) still runs.
     *
     * @param string $path a path that is not a test
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonTestPaths')]
    public function testANonTestPathIsRefusedBeforeTheCommand(string $path): void
    {
        $full = $this->raiz . '/' . $path;
        @mkdir(\dirname($full), 0o777, true);
        file_put_contents($full, "SECRET=canary\n");

        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots(), $doble))->handle(['path' => $path]);

        self::assertFalse($r['ok'], $path);
        self::assertFalse($r['ran'], $path);
        self::assertNull($doble->comando, 'nothing was ever run, so nothing was echoed');
        self::assertStringContainsString('must be a test under tests/', (string) $r['error']);
        self::assertStringNotContainsString('canary', (string) $r['error'], 'the refusal never carries the value');
    }

    /** @return iterable<string, array{string}> */
    public static function nonTestPaths(): iterable
    {
        yield 'the env file'        => ['.env'];
        yield 'the envelope'        => ['.milpa/secrets.json'];
        yield 'the confirm tokens'  => ['storage/confirm-tokens.json'];
        yield 'the session store'   => ['var/passkey/sessions.json'];
        yield 'ordinary source'     => ['src/Http/Thing.php'];
        yield 'a trial copy env'    => ['var/trials/w1/copy/.env'];
        yield 'a trial copy source' => ['var/trials/w1/copy/src/Sample.php'];
        // D22/F2: a non-.php file left under tests/ is not a test — PHPUnit must not be handed it to include.
        yield 'a non-php file under tests' => ['tests/notphp.txt'];
    }

    /** A real test of the house runs (greenhouse decisions/0618, D20/D22). */
    public function testARealTestOfTheHouseRuns(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots(), $doble))->handle(['path' => 'tests/UnaPrueba.php']);

        self::assertTrue($r['ran']);
        self::assertContains($this->raiz . '/tests/UnaPrueba.php', (array) $doble->comando);
    }

    /**
     * A TEST ONLY A COPY OF THE HOUSE HOLDS IS NOT RUN AS THE HOUSE (greenhouse decisions/0632): a trial's, an
     * exercise's or a boot candidate's test is code nobody applied, and this door runs it as the house process. It is
     * refused before the command is armed; asked from inside the copy (its own root), the same test runs.
     *
     * @param string $path a test that only a copy holds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('whatOnlyACopyHolds')]
    public function testATestOnlyACopyHoldsIsNotRunAsTheHouse(string $path): void
    {
        if (str_ends_with($path, '.php')) {
            @mkdir(\dirname($this->raiz . '/' . $path), 0o777, true);
            file_put_contents($this->raiz . '/' . $path, '<?php');
        } else {
            @mkdir($this->raiz . '/' . $path, 0o777, true);
        }

        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots(), $doble))->handle(['path' => $path]);

        self::assertFalse($r['ok'], $path);
        self::assertFalse($r['ran'], $path);
        self::assertNull($doble->comando, 'nothing was run');
        self::assertStringContainsString('a test only a copy of the house holds', (string) $r['error']);
    }

    /** @return iterable<string, array{string}> */
    public static function whatOnlyACopyHolds(): iterable
    {
        yield 'a trial copy'         => ['var/trials/w1/copy/tests/Plugins/Hello/CopyTest.php'];
        yield 'a trial copy, folder' => ['var/trials/w1/copy/tests'];
        yield 'an exercise copy'     => ['var/exercises/e1/copy/tests/CopyTest.php'];
        yield 'a boot candidate'     => ['var/boot-candidates/abc123/tests/CopyTest.php'];
        yield 'another case'         => ['VAR/Trials/w1/copy/tests/CopyTest.php'];
    }

    public function testTheSameTestAskedFromInsideItsCopyRuns(): void
    {
        $copy = $this->raiz . '/var/trials/w1/copy';
        @mkdir($copy . '/tests', 0o777, true);
        file_put_contents($copy . '/tests/CopyTest.php', '<?php');
        @mkdir($copy . '/vendor/bin', 0o777, true);
        file_put_contents($copy . '/vendor/bin/phpunit', '<?php');

        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots($copy), $doble))->handle(['path' => 'tests/CopyTest.php']);

        self::assertTrue($r['ran'], (string) ($r['error'] ?? ''));
    }

    public function testPluginOptionScopesToTestsPluginsDirectoryWhenPathIsOmitted(): void
    {
        mkdir($this->raiz . '/tests/Plugins/Demo', 0o777, true);
        file_put_contents($this->raiz . '/tests/Plugins/Demo/DemoTest.php', '<?php');

        $doble = $this->doble(['exit' => 0, 'output' => 'OK (2 tests, 4 assertions)']);
        $r = (new TestHandler($this->roots(), $doble))->handle(['plugin' => 'Demo', 'filter' => 'DemoTest']);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertTrue($r['ran']);
        self::assertNotNull($doble->comando);
        self::assertContains(realpath($this->raiz . '/tests/Plugins/Demo'), $doble->comando);
    }

    public function testInvalidPluginOptionIsRefusedBeforeRunning(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $r = (new TestHandler($this->roots(), $doble))->handle(['plugin' => '../Escape']);

        self::assertFalse($r['ok']);
        self::assertFalse($r['ran']);
        self::assertNull($doble->comando);
        self::assertStringContainsString('valid plugin identifier', (string) $r['error']);
    }

    /**
     * An empty test run (e.g. `--filter` matching zero tests) must never return a false-green `ok: true`.
     * Exercised against real PHPUnit with both a zero-match filter (red) and a matching test (green).
     */
    public function testEmptySuiteOrUnmatchedFilterFailsClosedUnderRealPhpUnit(): void
    {
        $doble = $this->doble(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        (new TestHandler($this->roots(), $doble))->handle([]);
        self::assertContains('--fail-on-empty-test-suite', (array) $doble->comando);

        $phpunit = \dirname(__DIR__, 2) . '/vendor/bin/phpunit';
        if (!is_file($phpunit)) {
            $phpunit = \dirname(__DIR__, 3) . '/../vendor/bin/phpunit';
        }
        unlink($this->raiz . '/vendor/bin/phpunit');
        symlink($phpunit, $this->raiz . '/vendor/bin/phpunit');
        file_put_contents(
            $this->raiz . '/tests/UnaPrueba.php',
            "<?php\ndeclare(strict_types=1);\nuse PHPUnit\\Framework\\TestCase;\n"
            . "final class UnaPrueba extends TestCase { public function testRealCase(): void { self::assertTrue(true); } }\n",
        );

        $real = new TestHandler($this->roots());

        // Single-fault negative control: filter matching zero tests fails closed instead of reporting ok=true.
        $empty = $real->handle(['path' => 'tests/UnaPrueba.php', 'filter' => 'NonExistentFilterName']);
        self::assertFalse($empty['ok'], 'a filter matching zero tests must never report ok=true');
        self::assertTrue($empty['ran']);
        self::assertStringContainsString('No tests executed!', $empty['output']);

        // Positive control: filter matching the actual test passes with ok=true and real counts.
        $matched = $real->handle(['path' => 'tests/UnaPrueba.php', 'filter' => 'testRealCase']);
        self::assertTrue($matched['ok'], $matched['output']);
        self::assertSame(1, $matched['tests']);
        self::assertSame(1, $matched['assertions']);
    }
}
