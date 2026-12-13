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

use Milpa\DevTools\Support\ProcessRunner;
use Milpa\DevTools\Support\SecretFiles;
use Milpa\DevTools\Support\SourcePath;
use Milpa\DevTools\Test\HouseWrites;
use Milpa\DevTools\Test\TemporaryCache;
use Milpa\DevTools\Support\RootResolver;

/**
 * Corre la suite de pruebas de la app anfitriona y devuelve el veredicto como un valor.
 *
 * ── POR QUÉ EXISTE ──────────────────────────────────────────────────────────────────────────────
 *
 * Porque «probar» no puede significar sólo «revisar convenciones». El verificador que corre después
 * de `make` reflexiona la clase recién escrita y comprueba que cumple las reglas del framework: que
 * carga, que implementa lo que dice, que no imprime a la salida. Eso es real y atrapa mucho — y no
 * atrapa nada de lo que el código HACE. Una entidad que satisface `EntityInterface` a la perfección
 * puede devolver el campo equivocado en `toArray()`, y el verificador la aprueba.
 *
 * Quien escribe código tiene que poder ejecutarlo. Para una persona eso es teclear `phpunit`; para
 * un agente, sin este átomo, no era nada: escribía, veía «PASS» de una verificación estructural, y
 * ahí se acababa lo que podía saber de su propio trabajo. Un lazo que se cierra en la forma y no en
 * el comportamiento enseña a confiar en la mitad barata.
 *
 * ── POR QUÉ ESTE SÍ SACA UN SUBPROCESO ──────────────────────────────────────────────────────────
 *
 * El resto del paquete presume de no hacerlo: {@see \Milpa\DevTools\Make\VerifyRunner} dejó de
 * llamar a `php scripts/verify-*.php` justamente para correr en el mismo proceso que acaba de
 * escribir el archivo. Aquí es al revés, y por la misma clase de razón: una suite necesita su propio
 * proceso. Cargar las pruebas dentro de éste heredaría el autoloader ya poblado, las clases ya
 * cargadas y el estado global de quien llamó; un fatal en una prueba se llevaría al agente entero, y
 * el código de salida —que ES el veredicto de PHPUnit— no existiría. Aislar no es un lujo aquí, es
 * lo que hace que el resultado signifique algo.
 *
 * ── LO QUE CUIDA ────────────────────────────────────────────────────────────────────────────────
 *
 * Un `path` que apunte fuera de la raíz se rechaza antes de armar el comando: la entrada ya no viene
 * sólo de una terminal. Hay un plazo (`timeout`) porque una suite colgada colgaría a quien la llamó,
 * y {@see ProcessRunner} la mata diciendo por qué — esperar para siempre no es una respuesta. Y la
 * salida se recorta con una marca que dice que se recortó: un reporte truncado en silencio es peor
 * que uno corto.
 */
final class TestHandler
{
    /** Cuánta salida se devuelve. Lo que importa —el resumen y los fallos— vive al final. */
    private const MAX_OUTPUT = 12000;

    /**
     * @param ProcessRunner $runner costura para las pruebas de ESTE paquete: correr PHPUnit de verdad
     *                              desde dentro de PHPUnit es una recursión que no se quiere depurar.
     *                              Es una CLASE y no un `Closure` porque un contenedor que autoresuelve
     *                              constructores sabe qué hacer con la primera y no con el segundo.
     */
    public function __construct(
        private readonly RootResolver $roots = new RootResolver(),
        private readonly ProcessRunner $runner = new ProcessRunner(),
        private readonly HouseWrites $witness = new HouseWrites(),
    ) {
    }

    /**
     * Corre la suite y contesta cómo le fue.
     *
     * @param array<string, mixed> $input
     *
     * `house_writes` names what the run wrote into the house's tree, by content — `null` when it could not be
     * witnessed ({@see HouseWrites}, greenhouse decisions/0523).
     *
     * @return array{ok: bool, ran: bool, tests: int|null, assertions: int|null, failures: int|null, errors: int|null, output: string, command: string, house_writes?: list<string>|null, error?: string}
     */
    public function handle(array $input): array
    {
        $root = $this->roots->resolve();

        $binario = $root . '/vendor/bin/phpunit';
        if (!is_file($binario)) {
            return $this->falla(
                "phpunit is not installed in {$root} — run: composer require --dev phpunit/phpunit",
            );
        }

        // No result cache, and PHPUnit's cache directory outside the house (it creates it even when told not to
        // cache): a test run leaves nothing behind in the house, which is what lets it declare an `ephemeral`
        // mutation (greenhouse decisions/0523).
        $cache = TemporaryCache::create();
        $comando = [\PHP_BINARY, $binario, '--colors=never', '--do-not-cache-result', '--cache-directory', $cache];

        $filtro = \is_string($input['filter'] ?? null) ? trim($input['filter']) : '';
        if ($filtro !== '') {
            $comando[] = '--filter';
            $comando[] = $filtro;
        }

        $ruta = \is_string($input['path'] ?? null) ? trim($input['path']) : '';
        if ($ruta === '' && \is_string($input['plugin'] ?? null) && trim($input['plugin']) !== '') {
            $plugin = trim($input['plugin']);
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $plugin) !== 1) {
                return $this->falla("«plugin» must be a valid plugin identifier — received: {$plugin}");
            }
            $ruta = 'tests/Plugins/' . $plugin;
        }
        if ($ruta !== '') {
            $absoluta = $this->dentroDe($root, $ruta);
            if ($absoluta === null) {
                return $this->falla("«path» must exist and stay inside {$root} — received: {$ruta}");
            }
            // `test` RUNS ONLY A TEST (greenhouse decisions/0618, D22): a `.php` file or a directory under the
            // house's `tests/` (a copy's tests are refused below, decisions/0632). Any other path is refused, through the same question
            // `source:read` asks ({@see SourcePath}): which house is this path from, and is it that house's test?
            if (!SourcePath::isTest($absoluta, $root)) {
                return $this->falla("«path» must be a test under tests/ — «{$ruta}» is not one");
            }
            // A test only a COPY of the house holds is code nobody applied: it runs in its trial, confined, never here as
            // the house process with the house's environment and files (greenhouse decisions/0632).
            if (SourcePath::inACopy($absoluta, $root)) {
                return $this->falla("«path» is a test only a copy of the house holds — «{$ruta}» runs in its trial, or once it is promoted");
            }
            // A path that is, by identity, one of the house's secret files (an operator hardlink under tests/) is
            // not run: the same rule the readers ask ({@see SecretFiles}, greenhouse decisions/0618, F3).
            if (SecretFiles::holds($absoluta, $root)) {
                return $this->falla("«path» must be a test under tests/ — «{$ruta}» is not one");
            }
            $comando[] = $absoluta;
        }

        $plazo = \is_int($input['timeout'] ?? null) ? $input['timeout'] : 300;
        $plazo = max(1, min(3600, $plazo));

        $antes = $this->witness->digest($root);
        try {
            $resultado = $this->runner->run($comando, $root, $plazo);
        } finally {
            TemporaryCache::remove($cache);
        }
        $escrito = $this->witness->between($antes, $this->witness->digest($root));

        $salida = $this->recortar($resultado['output']);
        $conteos = PhpUnitSummary::counts($resultado['output']);

        return [
            // El veredicto es el CÓDIGO DE SALIDA de PHPUnit, no lo que diga su texto. Es lo que un CI
            // lee, y leer otra cosa aquí produciría un átomo que contesta distinto que el pipeline
            // sobre exactamente la misma corrida.
            'ok' => $resultado['exit'] === 0,
            'ran' => true,
            'tests' => $conteos['tests'],
            'assertions' => $conteos['assertions'],
            'failures' => $conteos['failures'],
            'errors' => $conteos['errors'],
            'output' => $salida,
            'command' => implode(' ', $comando),
            // What the app's own tests wrote into the house — the declaration's witness (decisions/0523).
            'house_writes' => $escrito,
        ];
    }

    /** Se conserva el FINAL: ahí están el resumen y los fallos, que es lo que se fue a buscar. */
    private function recortar(string $salida): string
    {
        if (\strlen($salida) <= self::MAX_OUTPUT) {
            return $salida;
        }

        return "[…output trimmed, keeping the last " . self::MAX_OUTPUT . " characters…]\n"
            . substr($salida, -self::MAX_OUTPUT);
    }

    /** La ruta absoluta si existe y cae dentro de la raíz; `null` si no. */
    private function dentroDe(string $root, string $ruta): ?string
    {
        $candidata = str_starts_with($ruta, '/') ? $ruta : $root . '/' . $ruta;
        $real = realpath($candidata);
        $raizReal = realpath($root);

        if ($real === false || $raizReal === false) {
            return null;
        }

        return str_starts_with($real, $raizReal . '/') || $real === $raizReal ? $real : null;
    }

    /**
     * Una falla es un RESULTADO con veredicto, igual que en los demás átomos de este paquete.
     *
     * `ran: false` la distingue de una suite que corrió y salió en rojo: no poder correr las pruebas y
     * que las pruebas fallen son dos noticias distintas, y quien las confunda arreglará lo que no es.
     *
     * @return array{ok: bool, ran: bool, tests: null, assertions: null, failures: null, errors: null, output: string, command: string, error: string}
     */
    private function falla(string $motivo): array
    {
        return [
            'ok' => false,
            'ran' => false,
            'tests' => null,
            'assertions' => null,
            'failures' => null,
            'errors' => null,
            'output' => '',
            'command' => '',
            'error' => $motivo,
        ];
    }
}
