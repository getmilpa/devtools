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

namespace Milpa\DevTools\Doctor;

use Milpa\Attributes\PluginMetadata;
use Milpa\DevTools\Support\ComposerAutoload;
use Milpa\Plugin\Runtime\MetadataGraphResolver;
use Milpa\Resolver\Report\ResolutionStatus;

/**
 * Explica el estado arquitectónico de una app SIN arrancarla.
 *
 * ── POR QUÉ SIN ARRANCARLA ──────────────────────────────────────────────────────────────────────
 *
 * Porque el caso que más falta hace es justo aquel en el que la app no arranca. Medido en una app de
 * ejemplo con una capacidad sin proveedor: `plugins:list`, `validate` y `test` caídas —las quince
 * herramientas del agente— y una sola línea de error como todo el dato disponible. La herramienta que
 * explica por qué algo no arranca no puede necesitar que arranque; si la necesita, la diagnosis muere
 * con el paciente.
 *
 * ── NO CALCULA NADA NUEVO ───────────────────────────────────────────────────────────────────────
 *
 * El resolver ya produce un reporte completo —qué falta, qué choca, qué se degrada, a qué lección
 * lleva cada error, y qué acciones lo arreglarían— y el arranque conserva de todo eso la primera
 * línea, como mensaje de una excepción. Esto es el mismo cálculo con el reporte entero puesto en las
 * manos de quien pregunta. La mayor parte de lo que a un agente le falta para operar un framework no
 * es capacidad nueva: es que lo que el sistema ya sabe le llegue.
 */
final readonly class AppDoctor
{
    /**
     * Diagnostica la app formada por estas clases de plugin.
     *
     * Recibe las clases y no la ruta de un `config/plugins.php` porque de dónde salen es convención
     * del host: este paquete no puede decidir cómo se declara una app sin volverse su dueño.
     *
     * @param list<string> $pluginClasses tal como el host las declara
     * @param null|string  $raiz          la raíz de la app, si se quiere diagnosticar TAMBIÉN su
     *                                    `hostProfile` y lo que sus paquetes instalados proveen. Sin
     *                                    ella se diagnostica sólo el grafo de plugins contra un perfil
     *                                    permisivo — que es lo que hacía siempre, y por eso una app
     *                                    tumbada por una `requiredCapabilities` sin proveedor salía
     *                                    con «nada que recomendar»
     */
    public function diagnose(array $pluginClasses, ?string $raiz = null): DoctorReport
    {
        $registros = [];
        $ilegibles = [];

        foreach ($pluginClasses as $clase) {
            if (!class_exists($clase)) {
                // El fallo más común de todos, y el que un mensaje de arranque nunca alcanza a
                // nombrar: la clase está declarada y no se puede cargar.
                $ilegibles[] = "{$clase} — declared and cannot be loaded (autoload? namespace?)";

                continue;
            }

            $atributos = (new \ReflectionClass($clase))->getAttributes(PluginMetadata::class);
            if ($atributos === []) {
                $ilegibles[] = "{$clase} — no #[PluginMetadata], so the kernel cannot boot it";

                continue;
            }

            $meta = $atributos[0]->newInstance();
            $registros[] = [
                'name' => $meta->name,
                'version' => $meta->version,
                'type' => $meta->type,
                'provides' => array_values($meta->provides),
                'requires' => array_values($meta->requires),
                'suggests' => array_values($meta->suggests),
            ];
        }

        try {
            $reporte = (new MetadataGraphResolver())->diagnose($registros, $raiz);
        } catch (\InvalidArgumentException $e) {
            // Un registro que el resolver no puede ingerir NO es un grafo que no cierra: es una
            // entrada ilegible. Confundirlos mandaría a alguien a buscar un proveedor que no era el
            // problema.
            return new DoctorReport(
                plugins: $this->resumen($registros),
                unreadable: [...$ilegibles, 'a manifest is malformed: ' . $e->getMessage()],
                graphCloses: false,
            );
        }

        $errores = [];
        foreach ($reporte->errors as $error) {
            $errores[] = $error->toArray();
        }

        $entries = $raiz !== null ? $this->ambiguousHostIssues(rtrim($raiz, '/')) : [];
        $warnings = $raiz !== null ? $this->houseWarnings($raiz, $pluginClasses) : [];
        foreach ($entries as $issue) {
            $warnings[] = "{$issue['message']}. {$issue['action']}";
        }

        return new DoctorReport(
            plugins: $this->resumen($registros),
            unreadable: $ilegibles,
            missing: $reporte->missing,
            errors: $errores,
            graphCloses: $reporte->status !== ResolutionStatus::Blocked,
            warnings: $warnings,
            serviceIssues: array_values(array_filter(
                $entries,
                static fn (array $issue): bool => self::leavesTheHostAsItFalls((string) file_get_contents(rtrim((string) $raiz, '/') . '/' . $issue['file'])),
            )),
        );
    }

    /**
     * Checks modern runtime artifacts on disk without booting the kernel (greenhouse decisions/0650):
     * JSON config syntax (`config/screens.json`, `config/components.json`), installed dev tooling
     * (`milpa/phpstan-rules`, `milpa/testing`) wired into their configs, and unregistered plugins under
     * `src/Plugins/`.
     *
     * @param list<string> $declaredPlugins
     *
     * @return list<string>
     */
    private function houseWarnings(string $root, array $declaredPlugins): array
    {
        $root = rtrim($root, '/');
        $warnings = [];

        foreach (['config/screens.json', 'config/components.json'] as $jsonConfig) {
            $path = $root . '/' . $jsonConfig;
            if (!is_file($path)) {
                continue;
            }
            $decoded = json_decode((string) file_get_contents($path), true);
            if (json_last_error() !== JSON_ERROR_NONE || !\is_array($decoded)) {
                $warnings[] = "{$jsonConfig} is not valid JSON: " . json_last_error_msg();
            }
        }

        if (InstalledPackages::has($root, 'milpa/phpstan-rules')) {
            $neon = is_file($root . '/phpstan.neon')
                ? (string) file_get_contents($root . '/phpstan.neon')
                : (is_file($root . '/phpstan.neon.dist') ? (string) file_get_contents($root . '/phpstan.neon.dist') : null);
            if ($neon === null) {
                $warnings[] = 'milpa/phpstan-rules is installed, but no phpstan.neon or phpstan.neon.dist exists';
            } elseif (!str_contains($neon, 'milpa/phpstan-rules')) {
                $warnings[] = 'milpa/phpstan-rules is installed, but phpstan.neon does not include vendor/milpa/phpstan-rules/extension.neon';
            }
        }

        if (InstalledPackages::has($root, 'milpa/testing')
            && !is_file($root . '/phpunit.xml')
            && !is_file($root . '/phpunit.xml.dist')) {
            $warnings[] = 'milpa/testing is installed, but no phpunit.xml or phpunit.xml.dist exists';
        }

        [, $appDir] = ComposerAutoload::primaryNamespace($root) ?? ['App', 'src'];
        $pluginFiles = glob($root . '/' . $appDir . '/Plugins/*/*Plugin.php') ?: [];
        foreach ($pluginFiles as $file) {
            $src = (string) @file_get_contents($file);
            if (preg_match('/^namespace\s+([^;]+);/m', $src, $ns) !== 1) {
                continue;
            }
            if (preg_match('/^\s*(?:final\s+|readonly\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $cls) !== 1) {
                continue;
            }
            $fqcn = trim($ns[1]) . '\\' . trim($cls[1]);
            if (!\in_array($fqcn, $declaredPlugins, true)) {
                $warnings[] = "Plugin {$fqcn} exists on disk but is not registered in config/plugins.php";
            }
        }

        return $warnings;
    }

    /**
     * Entry points whose every request the installed router refuses (greenhouse decisions/0663).
     *
     * Since 0.7, milpa/http answers 404 to a request that carries more than one `Host`, because it cannot tell
     * which site was asked for. Nyholm's creator, used alone, puts two on each request it builds from the globals:
     * the one of the URI and the one of the client. An app that shipped with that line answers 404 on every route
     * after `composer update`, and the 404 does not say why.
     *
     * A version that is not a number is a branch, and a branch is taken for a current one.
     *
     * @return list<array{code: string, severity: 'unavailable', file: string, message: string, action: string}>
     */
    private function ambiguousHostIssues(string $root): array
    {
        $version = InstalledPackages::versions($root)['milpa/http'] ?? null;
        if ($version === null
            || (preg_match('/\Av?(\d+\.\d+)/', $version, $line) === 1 && version_compare($line[1], '0.7', '<'))) {
            return [];
        }

        $issues = [];
        foreach (['public/index.php', 'public/worker.php'] as $entry) {
            if (is_file($root . '/' . $entry) && self::buildsARawRequest((string) file_get_contents($root . '/' . $entry))) {
                $issues[] = [
                    'code' => 'http_entry_mismatch',
                    'severity' => 'unavailable',
                    'file' => $entry,
                    'message' => "{$entry} builds its request with ServerRequestCreator alone, which leaves two Host values on it, "
                        . "and the installed milpa/http {$version} refuses an ambiguous Host: every route answers 404",
                    'action' => 'Take the current entry point with `php bin/coa framework:apply --sign`. If you customized the file, '
                        . 'that leaves it as it is: build the request there with '
                        . '`App\Http\IncomingRequestFactory::creator($psr17)->fromGlobals()` instead (greenhouse decisions/0663)',
                ];
            }
        }

        return $issues;
    }

    /**
     * Whether the code builds the request as every template before milpa/framework 0.60 did: one Nyholm factory as the
     * four of the creator, and no Host taken off or written over. Any other entry is worth a warning, but it may well answer.
     */
    private static function leavesTheHostAsItFalls(string $source): bool
    {
        $code = ' ';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->isIgnorable() ? '' : $token->text . ' ';
        }

        return preg_match('/[ \\\\]ServerRequestCreator \( (\$\w+) , \1 , \1 , \1 (?:, )?\) /', $code, $built) === 1
            && preg_match('/ ' . preg_quote($built[1], '/') . ' = new (?:[\w\\\\]*\\\\)?Psr17Factory /', $code) === 1
            && !str_contains($code, ' withoutHeader ')
            && !str_contains($code, ' withHeader ');
    }

    /** Whether the CODE names the raw creator and not the factory that replaces it. Comments and strings do not count. */
    private static function buildsARawRequest(string $source): bool
    {
        $names = [];
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[basename(str_replace('\\', '/', $token->text))] = true;
            }
        }

        return isset($names['ServerRequestCreator']) && !isset($names['IncomingRequestFactory']);
    }

    /**
     * @param list<array<string, mixed>> $registros
     *
     * @return list<array{name: string, version: string, provides: list<string>, requires: list<string>}>
     */
    private function resumen(array $registros): array
    {
        $filas = [];
        foreach ($registros as $registro) {
            /** @var list<string> $provee */
            $provee = \is_array($registro['provides'] ?? null) ? array_values($registro['provides']) : [];
            /** @var list<string> $pide */
            $pide = \is_array($registro['requires'] ?? null) ? array_values($registro['requires']) : [];

            $filas[] = [
                'name' => \is_string($registro['name'] ?? null) ? $registro['name'] : '',
                'version' => \is_string($registro['version'] ?? null) ? $registro['version'] : '',
                'provides' => $provee,
                'requires' => $pide,
            ];
        }

        return $filas;
    }
}
