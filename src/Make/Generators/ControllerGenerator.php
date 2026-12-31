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

namespace Milpa\DevTools\Make\Generators;

use Milpa\DevTools\Make\ControllerDependencies;
use Milpa\DevTools\Make\ConventionDetector;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\MarkerInserter;
use Milpa\DevTools\Make\Markers;
use Milpa\DevTools\Make\PageController;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\PluginSurgeon;
use Milpa\DevTools\Make\StubLocator;
use Milpa\DevTools\Make\StubRenderer;
use Milpa\DevTools\Make\PluginRegistration;
use Milpa\DevTools\Make\Surface;
use Milpa\DevTools\Support\ComposerAutoload;

/**
 * Generates a controller in one of two conventions — see {@see Flavor} — auto-detected per app root
 * by {@see ConventionDetector} (override with `GenerationContext`'s `flavor` option, e.g.
 * `--flavor=runtime`):
 *
 * - **Legacy**: extends {@see \Milpa\app\Providers\BaseController} with one routed method per
 *   `--methods` entry (`#[Route]`, `array $params = []`, `HttpResponse`). Follows the framework's
 *   controller convention exactly so {@see \Milpa\DevTools\Verify\ControllerVerifier} passes on the
 *   output.
 * - **Runtime**: a plain, dependency-free `final class` with a single
 *   `index(ServerRequestInterface $request): ResponseInterface` method — the `milpa/runtime` +
 *   skeleton convention, modelled on the skeleton's `HomeController`. An orphaned controller class
 *   boots nothing on its own, so this path ALSO wires a booting `<method> <path> → Controller::index`
 *   route: a minimal `RouteProviderInterface` plugin is generated alongside the controller when the
 *   target plugin area doesn't exist yet, or the exact route snippet to add by hand is returned via
 *   {@see GenerationResult::$guidance} when it does — see {@see self::wireRoute()}. With the
 *   `returns` option set to `page`, what it writes is a page: see {@see PageController}.
 */
final class ControllerGenerator implements GeneratorInterface
{
    /**
     * RESTful (verb, path-suffix) per conventional method name — LEGACY flavor only (see class
     * docblock). Chosen so every (path, verb) pair generated for a given base route is unique —
     * `index`/`store` share the collection path with different verbs, `show`/`update`/`destroy`
     * share the member path with different verbs. Any other method name gets its own GET sub-path so
     * it can never collide either.
     *
     * @var array<string, array{verb: string, suffix: string}>
     */
    private const ROUTES = [
        'index' => ['verb' => 'GET', 'suffix' => ''],
        'store' => ['verb' => 'POST', 'suffix' => ''],
        'show' => ['verb' => 'GET', 'suffix' => '/{id}'],
        'update' => ['verb' => 'PUT', 'suffix' => '/{id}'],
        'destroy' => ['verb' => 'DELETE', 'suffix' => '/{id}'],
    ];

    private StubLocator $stubs;

    public function __construct(
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly MarkerInserter $markers = new MarkerInserter(),
        private readonly PluginSurgeon $surgeon = new PluginSurgeon(),
        private readonly StubLocator $locator = new StubLocator(),
    ) {
        $this->stubs = $this->locator;
    }

    /** The `<what>` token this generator answers to: `'controller'`. */
    public function name(): string
    {
        return 'controller';
    }

    /** Renders the controller (+ route wiring for runtime) per the detected/overridden {@see Flavor}. */
    public function generate(GenerationContext $context): GenerationResult
    {
        // THE APP'S STUBS FIRST: bound here, once per generation, so every helper below reads the same
        // resolution — a copy under <root>/stubs/ wins for that one name, the package fills the rest.
        $this->stubs = $this->locator->at($context->root);
        $flavor = $this->detector->detect($context->root, $context->option('flavor'));

        return $flavor === Flavor::Runtime
            ? $this->generateRuntime($context)
            : $this->generateLegacy($context);
    }

    private function generateLegacy(GenerationContext $context): GenerationResult
    {
        $namespace = 'Milpa\\Plugins\\' . $context->plugin . '\\Controllers';
        $base = $context->option('route') ?? '/' . strtolower(str_replace('Controller', '', $context->name));
        $slug = trim(str_replace('/', '_', $base), '_') ?: 'index';

        $methodNames = array_filter(array_map('trim', explode(',', $context->option('methods') ?? 'index')));
        $methods = [];
        foreach ($methodNames as $method) {
            $route = self::ROUTES[$method] ?? ['verb' => 'GET', 'suffix' => '/' . $method];
            $methods[] = $this->renderer->render($this->stubs->path('controller-method.stub'), [
                'path' => $base . $route['suffix'],
                'verb' => $route['verb'],
                'routeName' => $slug . '_' . $method,
                'method' => $method,
            ]);
        }

        $contents = $this->renderer->render($this->stubs->path('controller.php.stub'), [
            'namespace' => $namespace,
            'class' => $context->name,
            'methods' => implode('', $methods),
        ]);

        $path = $context->root . '/plugins/' . $context->plugin . '/Controllers/' . $context->name . '.php';

        return new GenerationResult(
            files: [new PlannedFile($path, $contents)],
            verifyKind: 'controller',
            verifyTarget: $namespace . '\\' . $context->name,
            flavor: Flavor::Legacy,
        );
    }

    private function generateRuntime(GenerationContext $context): GenerationResult
    {
        [$appNamespace, $appDir] = ComposerAutoload::primaryNamespace($context->root) ?? ['App', 'src'];
        $appDir = trim($appDir, '/');

        $controllerNamespace = $appNamespace . '\\Plugins\\' . $context->plugin . '\\Controllers';
        $controllerPath = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin
            . '/Controllers/' . $context->name . '.php';

        $stub = $context->option('returns') === 'page' ? PageController::stub($context->root) : 'controller.runtime.php.stub';
        $contents = $this->renderer->render($this->stubs->path($stub), [
            'namespace' => $controllerNamespace,
            'class' => $context->name,
            'plugin' => $context->plugin,
            'app' => $appNamespace,
            'route' => self::path($context),
            'title' => PageController::title($context->name),
        ]);

        $files = [new PlannedFile($controllerPath, $contents)];

        ['file' => $pluginFile, 'guidance' => $guidance] = $this->wireRoute(
            $context,
            $appNamespace,
            $appDir,
            $controllerNamespace,
        );
        if ($pluginFile !== null) {
            $files[] = $pluginFile;
        }

        return new GenerationResult(
            files: $files,
            verifyKind: 'controller',
            verifyTarget: $controllerNamespace . '\\' . $context->name,
            flavor: Flavor::Runtime,
            // Whichever way the route was wired, the answer ends with where a controller with
            // collaborators is registered — the step 1071's resident was never told (0541).
            guidance: $guidance . "\n" . ControllerDependencies::guidance($context->plugin, $context->name),
        );
    }

    /** The route it is given, or the one its name says. */
    private static function path(GenerationContext $context): string
    {
        return $context->option('path') ?? '/' . strtolower(str_replace('Controller', '', $context->name));
    }

    /**
     * Decides how the generated controller reaches a booting route — the load-bearing part of the
     * runtime path, since an orphaned controller class does nothing on its own (see the class
     * docblock):
     *
     * - No `RouteProviderInterface` plugin exists yet at the target area's conventional path
     *   (`{appDir}/Plugins/{plugin}/{plugin}.php`) → generate a minimal one, wired to the new
     *   controller, plus guidance to register it in `config/plugins.php` (a plain PHP array file —
     *   editing it deterministically is out of {@see \Milpa\DevTools\Make\WriteGuard}'s model, so
     *   that registration stays a manual step). It now ALSO carries the
     *   {@see \Milpa\DevTools\Make\Markers::ROUTES} anchor for a later run.
     * - One already exists AND carries the anchor (F1) → the `Route` entry is INSERTED at the marker
     *   via {@see \Milpa\DevTools\Make\MarkerInserter} — `$file` becomes the merged plugin, marked
     *   {@see \Milpa\DevTools\Make\PlannedFile::$merge} so {@see \Milpa\DevTools\Make\WriteGuard} does
     *   not require `--force` to write it.
     * - One already exists but carries no anchor → the route is inserted STRUCTURALLY via
     *   {@see \Milpa\DevTools\Make\PluginSurgeon}: into `routes()`'s literal return array when the
     *   method exists, otherwise the method (and the `RouteProviderInterface` declaration) is
     *   appended. A route already declared is reported as already wired. Only a file the surgeon
     *   refuses (unparseable, no class, no literal return array) falls back to guidance NAMING the
     *   file and the reason — prose for a route this generator knows is a defect, not a courtesy.
     *
     * Existence is checked on the FILESYSTEM only (`is_file()`), not via reflection/autoloading —
     * consistent with the rest of this deterministic generate step, and safe to call from a
     * `--dry-run` before anything is installed/autoloadable.
     *
     * @return array{file: ?PlannedFile, guidance: string}
     */
    private function wireRoute(
        GenerationContext $context,
        string $appNamespace,
        string $appDir,
        string $controllerNamespace,
    ): array {
        $path = self::path($context);
        $slug = trim(str_replace('/', '_', $path), '_') ?: 'index';
        $verb = Surface::method($context->option('method'), $context->option('returns'));
        $routeName = $slug . '_' . ($verb === 'GET' ? 'index' : strtolower($verb));

        $pluginNamespace = $appNamespace . '\\Plugins\\' . $context->plugin;
        $pluginPath = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/' . $context->plugin . '.php';
        $pluginFqcn = $pluginNamespace . '\\' . $context->plugin;
        $controllerFqcn = $controllerNamespace . '\\' . $context->name;

        if (is_file($pluginPath)) {
            $existing = (string) file_get_contents($pluginPath);

            // Idempotent by postcondition: the same route name the plugin would declare.
            if (str_contains($existing, "'{$routeName}'")) {
                self::assertSameRoute($existing, $path, $verb, $routeName, $pluginPath);
                $guidance = "Already wired: {$pluginPath} already declares the '{$routeName}' route — "
                    . 'nothing to add.';

                return ['file' => null, 'guidance' => $guidance];
            }

            $routeSnippet = "new \\Milpa\\Http\\Routing\\Route(\n"
                . "    path: '{$path}',\n"
                . "    methods: \\Milpa\\Http\\HttpMethod::{$verb},\n"
                . "    name: '{$routeName}',\n"
                . "    handler: new \\Milpa\\Http\\Routing\\HandlerReference(\\{$controllerFqcn}::class, 'index'),\n"
                . '),';

            if ($this->markers->hasMarker($existing, Markers::ROUTES)) {
                $merged = $this->markers->insertBefore($existing, Markers::ROUTES, $routeSnippet, $context->flag('force'));

                $guidance = "Auto-wired into the existing plugin at {$pluginPath} (// {" . Markers::ROUTES . '} marker found).';

                return ['file' => new PlannedFile($pluginPath, $merged, merge: true), 'guidance' => $guidance];
            }

            $reason = $this->surgeon->diagnose($existing);
            if ($reason === null) {
                try {
                    $provider = $this->surgeon->ensureImplements($existing, 'Milpa\\Runtime\\Http\\RouteProviderInterface');
                    $merged = $this->surgeon->hasMethod($provider, 'routes')
                        ? $this->surgeon->insertIntoReturnArray($provider, 'routes', $routeSnippet)
                        : $this->surgeon->appendMethod(
                            $provider,
                            $this->surgeon->wrapMethod(
                                '/** @return list<\\Milpa\\Http\\Routing\\Route> */' . "\npublic function routes(): array",
                                "return [\n" . (string) preg_replace('/^(?=.)/m', '    ', $routeSnippet) . "\n    // {" . Markers::ROUTES . "}\n];",
                            ),
                        );

                    $guidance = "Auto-wired into the existing plugin at {$pluginPath} (no // {" . Markers::ROUTES
                        . '} marker; the route was inserted structurally into routes()).';

                    return ['file' => new PlannedFile($pluginPath, $merged, merge: true), 'guidance' => $guidance];
                } catch (\RuntimeException $e) {
                    $reason = $e->getMessage();
                }
            }

            // Fail closed, and NAME the file and the reason — the only remaining prose path. The
            // snippet is fully qualified so following it needs no import-block edits.
            $guidance = "A plugin already exists at {$pluginPath} but could not be auto-wired ({$reason}) — "
                . 'the file is left untouched. Add this entry to its routes() (fully qualified, no '
                . "imports needed):\n\n{$routeSnippet}";

            return ['file' => null, 'guidance' => $guidance];
        }

        $pluginContents = $this->renderer->render($this->stubs->path('plugin.runtime.php.stub'), [
            'namespace' => $pluginNamespace,
            'class' => $context->plugin,
            'controllerNamespace' => $controllerNamespace,
            'controllerClass' => $context->name,
            'path' => $path,
            'routeName' => $routeName,
            'method' => $verb,
        ]);
        // An app may bring its own stub (`<root>/stubs/`), and one that writes its verb by hand would answer another.
        if ($verb !== 'GET' && !str_contains($pluginContents, "HttpMethod::{$verb}")) {
            throw new \RuntimeException("the stub stubs/plugin.runtime.php.stub of this app does not write method={$verb}: put {{method}} where it says the verb of the route");
        }

        $guidance = PluginRegistration::guidance($context->plugin);

        return ['file' => new PlannedFile($pluginPath, $pluginContents), 'guidance' => $guidance];
    }

    /**
     * A name found in the plugin is not the route: the CRUD of a table names its own `<table>_delete`, at `/{id}`.
     *
     * GET keeps the rule it always had, by name alone.
     *
     * @throws \RuntimeException when that name is of a route this generator did not write for this verb and path
     */
    private static function assertSameRoute(string $existing, string $path, string $verb, string $routeName, string $pluginPath): void
    {
        $entry = "~path: '" . preg_quote($path, '~') . "',\s+methods: [\\\\\w]*HttpMethod::{$verb},\s+name: '" . preg_quote($routeName, '~') . "'~";
        if ($verb !== 'GET' && preg_match($entry, $existing) !== 1) {
            throw new \RuntimeException("{$pluginPath} already has another route named '{$routeName}', and it is not {$verb} {$path}: rename that one, or choose another route");
        }
    }
}
