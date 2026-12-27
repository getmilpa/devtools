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

namespace Milpa\DevTools\Tests\Make;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Milpa\Data\FileRepository;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\Generators\CrudGenerator;
use Milpa\DevTools\Make\PlannedFile;

/**
 * Covers {@see CrudGenerator}: that it COMPOSES {@see \Milpa\DevTools\Make\Generators\EntityGenerator}
 * for the entity (never reimplementing field/property/accessor code), renders a genuinely new 5-method
 * REST controller shape neither `make:controller` nor any prior stub covers, and wires both concerns
 * into ONE combined repository+routes plugin — mirroring
 * {@see EntityGeneratorRuntimeTest}/{@see ControllerGeneratorRuntimeTest}'s real-temp-directory setup.
 *
 * Unlike {@see PluginGeneratorTest}/{@see ServiceGeneratorTest}, the generated PLUGIN file here is
 * never `require`d in these tests, only lint-checked (`php -l`) and asserted on its source text — it
 * `implements Milpa\Runtime\Http\RouteProviderInterface` and its `routes()` constructs
 * `Milpa\Http\Routing\Route`/`HandlerReference`/`HttpMethod`, and neither `milpa/runtime` nor
 * `milpa/http` is a `milpa/devtools` dependency (confirmed: absent from `vendor/`) — `implements`
 * forces immediate interface resolution at class-declaration time, so actually `require`-ing it here
 * would fatal. {@see ControllerGeneratorRuntimeTest} already established this exact same constraint
 * for its own `RouteProviderInterface`-implementing plugin (never `require`d there either, only
 * linted) — this test class mirrors that precedent. See the F1b report's Fricciones.
 */
final class CrudGeneratorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-crud-runtime-' . uniqid();
        mkdir($this->root, 0o775, true);
        file_put_contents(
            $this->root . '/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], JSON_PRETTY_PRINT),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testGeneratesEntityControllerAndPluginAtTheCorrectPaths(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string:200, status:string:20, priority:int'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);

        $this->assertCount(5, $result->files, 'expected entity + controller + write gate + recognised-caller + plugin');

        $entity = $this->fileNamed($result->files, 'Task.php');
        $this->assertStringEndsWith('/src/Plugins/BoardPlugin/Entities/Task.php', $entity->path);

        $controller = $this->fileNamed($result->files, 'TaskController.php');
        $this->assertStringEndsWith('/src/Plugins/BoardPlugin/Controllers/TaskController.php', $controller->path);

        $plugin = $this->fileNamed($result->files, 'BoardPlugin.php');
        $this->assertStringEndsWith('/src/Plugins/BoardPlugin/BoardPlugin.php', $plugin->path);

        // THE WRITE GATE, and that the three mutating routes actually name it. The count alone
        // would pass against a gate nobody declared — which is the state greenhouse
        // decisions/0459 measured as an anonymous POST answering 201.
        $gate = $this->fileNamed($result->files, 'TaskWritesGate.php');
        $this->assertStringEndsWith('/src/Plugins/BoardPlugin/Http/TaskWritesGate.php', $gate->path);
        $this->assertStringContainsString('implements MiddlewareInterface', $gate->contents);

        foreach (['tasks_create', 'tasks_update', 'tasks_delete'] as $write) {
            $at = strpos($plugin->contents, "'{$write}'");
            $this->assertNotFalse($at, "the plugin declares {$write}");
            $this->assertStringContainsString(
                'middleware: [TaskWritesGate::class]',
                substr($plugin->contents, (int) $at - 200, 400),
                "{$write} is declared behind the gate",
            );
        }
        // AND THE CONTROL that says this did not close too much: the reads carry none.
        foreach (['tasks_index', 'tasks_show'] as $read) {
            $at = strpos($plugin->contents, "'{$read}'");
            $this->assertNotFalse($at, "the plugin declares {$read}");
            $this->assertStringNotContainsString(
                'middleware',
                substr($plugin->contents, (int) $at, 200),
                "{$read} stays anonymous — a blog nobody can read is not a blog",
            );
        }
        $this->assertStringContainsString('registerService(TaskWritesGate::class', $plugin->contents);

        $this->assertSame(Flavor::Runtime, $result->flavor);
        $this->assertSame('controller', $result->verifyKind);
        $this->assertSame('App\\Plugins\\BoardPlugin\\Controllers\\TaskController', $result->verifyTarget);
    }

    public function testEntityImplementsEntityInterfaceAndCarriesTheParsedFields(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string, status:string, priority:int'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $entity = $this->fileNamed($result->files, 'Task.php');
        $code = $entity->contents;

        $this->assertStringContainsString('namespace App\\Plugins\\BoardPlugin\\Entities;', $code);
        $this->assertStringContainsString('use Milpa\\Data\\EntityInterface;', $code);
        $this->assertStringContainsString('final readonly class Task implements EntityInterface', $code);
        $this->assertStringContainsString('public string $title,', $code);
        $this->assertStringContainsString('public string $status,', $code);
        $this->assertStringContainsString('public int $priority,', $code);

        $this->assertPhpLints($code);
    }

    public function testControllerHasExactlyTheFiveCrudMethodsWithPsr7Signatures(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $controller = $this->fileNamed($result->files, 'TaskController.php');
        $code = $controller->contents;

        $this->assertStringContainsString('namespace App\\Plugins\\BoardPlugin\\Controllers;', $code);
        $this->assertStringContainsString('use App\\Plugins\\BoardPlugin\\Entities\\Task;', $code);
        $this->assertStringContainsString('use Milpa\\Data\\RepositoryInterface;', $code);
        $this->assertStringContainsString('use Psr\\Http\\Message\\ResponseInterface;', $code);
        $this->assertStringContainsString('use Psr\\Http\\Message\\ServerRequestInterface;', $code);
        $this->assertStringContainsString('final class TaskController', $code);

        foreach (['index', 'show', 'create', 'update', 'delete'] as $method) {
            $this->assertStringContainsString(
                "public function {$method}(ServerRequestInterface \$request): ResponseInterface",
                $code,
                "expected a single-argument PSR-7 {$method}() method",
            );
        }

        $this->assertPhpLints($code);
    }

    public function testNoExistingPluginGeneratesACombinedRepositoryAndRoutesPlugin(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $plugin = $this->fileNamed($result->files, 'BoardPlugin.php');
        $code = $plugin->contents;

        $this->assertStringContainsString('namespace App\\Plugins\\BoardPlugin;', $code);
        $this->assertStringContainsString('use App\\Plugins\\BoardPlugin\\Entities\\Task;', $code);
        $this->assertStringContainsString('use App\\Plugins\\BoardPlugin\\Controllers\\TaskController;', $code);
        // RepositoryFactory, not FileRepository: `milpa/data` ships four backends behind one
        // interface and the factory picks by config. Pinning the generated wiring to JSON files made
        // the choice for the app, and made `make entity` and `make crud` answer the same question two
        // different ways — someone who moved to SQLite got quietly opted out by the second command.
        $this->assertStringContainsString('use Milpa\\Data\\RepositoryFactory;', $code);
        $this->assertStringContainsString('use Milpa\\Runtime\\Config;', $code);
        $this->assertStringNotContainsString('FileRepository', $code);
        $this->assertStringContainsString('use Milpa\\Runtime\\Http\\RouteProviderInterface;', $code);
        $this->assertStringContainsString('use Milpa\\Runtime\\Support\\RootResolver;', $code);
        $this->assertStringContainsString('extends AbstractPlugin implements RouteProviderInterface', $code);

        // boot() registers the repository AND the controller — the controller's constructor needs
        // the repository as a constructor arg, so it cannot rely on ambient DI autowiring for an
        // interface-typed dependency (see the generator's class docblock / the F1b report's Fricciones).
        $this->assertStringContainsString("Task::class . 'Repository'", $code);
        $this->assertStringContainsString("RepositoryFactory::fromConfig(\$storage, Task::class)", $code);
        $this->assertStringContainsString("->get('storage', [", $code, 'el backend sale de la config de la app');
        $this->assertStringContainsString("'path' => (new RootResolver())->resolve() . '/var/tasks.json',", $code, 'y sin config sigue persistiendo');
        $this->assertStringContainsString('TaskController::class,', $code);
        $this->assertStringContainsString('new TaskController($repository));', $code);

        // routes() covers all 5 REST verb/path pairs, each pointing at TaskController.
        $this->assertStringContainsString("path: '/tasks',", $code);
        $this->assertStringContainsString("path: '/tasks/{id}',", $code);
        $this->assertStringContainsString('methods: HttpMethod::GET,', $code);
        $this->assertStringContainsString('methods: HttpMethod::POST,', $code);
        $this->assertStringContainsString('methods: HttpMethod::PUT,', $code);
        $this->assertStringContainsString('methods: HttpMethod::DELETE,', $code);
        foreach (['index', 'show', 'create', 'update', 'delete'] as $method) {
            $this->assertStringContainsString(
                "handler: new HandlerReference(TaskController::class, '{$method}'),",
                $code,
            );
        }

        $this->assertPhpLints($code);

        $this->assertNotNull($result->guidance);
        $this->assertStringContainsString('config/plugins.php', (string) $result->guidance);
        // The house registers by the SHORT name (greenhouse decisions/0514): the guidance never dictates the FQCN.
        $this->assertStringContainsString('`plugins.register` with name=BoardPlugin', (string) $result->guidance);
        $this->assertStringNotContainsString('App\\Plugins\\', (string) $result->guidance);
    }

    /**
     * The round-trip proof at the source-text level: the plugin's routes() handlers reference
     * `TaskController::class` (the SAME class the controller file declares) and its boot() registers
     * the repository under `Task::class . 'Repository'` (the SAME id key
     * `crud-controller.runtime.php.stub`'s constructor expects to receive via that repository) — the
     * three generated pieces genuinely reference each other, not just independently plausible shapes.
     */
    public function testGeneratedPiecesReferenceEachOtherConsistently(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $controllerCode = $this->fileNamed($result->files, 'TaskController.php')->contents;
        $pluginCode = $this->fileNamed($result->files, 'BoardPlugin.php')->contents;

        // the plugin wires the controller with the same repository it registers under the entity's
        // conventional repository id.
        $this->assertStringContainsString("Task::class . 'Repository'", $pluginCode);
        $this->assertStringContainsString('new TaskController($repository)', $pluginCode);

        // the controller's constructor genuinely accepts a RepositoryInterface (what the plugin
        // constructs and passes in).
        $this->assertStringContainsString('RepositoryInterface<Task> $repository', $controllerCode);
        $this->assertStringContainsString('private readonly RepositoryInterface $repository', $controllerCode);
    }

    public function testCustomTableOptionDrivesBothTheRepositoryFileAndTheRouteSlug(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string', 'table' => 'board_tasks'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $plugin = $this->fileNamed($result->files, 'BoardPlugin.php');

        $this->assertStringContainsString("/var/board_tasks.json'", $plugin->contents);
        $this->assertStringContainsString("path: '/board_tasks',", $plugin->contents);
        $this->assertStringContainsString("path: '/board_tasks/{id}',", $plugin->contents);
    }

    /**
     * F1: an EXISTING plugin carrying BOTH the `// {coa:services}` and `// {coa:routes}` anchors gets
     * the repository+controller registration AND all 5 REST routes INSERTED at their respective
     * markers — the exact "make:plugin-first" greenhouse scenario ({@see PluginGenerator}'s standalone
     * stub carries `// {coa:services}` from `make:plugin` onward; a plugin scaffolded by
     * {@see ControllerGenerator}/{@see CrudGenerator} itself also carries `// {coa:routes}`).
     */
    public function testExistingPluginWithBothMarkersAutoWiresServicesAndRoutes(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BoardPlugin';
        mkdir($pluginDir, 0o775, true);
        $marked = "<?php\n\nfinal class BoardPlugin\n{\n    public function boot(): void\n    {\n        // {coa:services}\n    }\n\n"
            . "    public function routes(): array\n    {\n        return [\n            // {coa:routes}\n        ];\n    }\n}\n";
        file_put_contents($pluginDir . '/BoardPlugin.php', $marked);

        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);

        $this->assertCount(5, $result->files, 'entity + controller + write gate + caller + the MERGED plugin');
        $mergedPlugin = $this->fileNamed($result->files, 'BoardPlugin.php');
        $this->assertTrue($mergedPlugin->merge);

        $code = $mergedPlugin->contents;
        $this->assertStringContainsString("Task::class . 'Repository'", $code);
        $this->assertStringContainsString('new \\App\\Plugins\\BoardPlugin\\Controllers\\TaskController($repository)', $code);
        $this->assertStringContainsString("path: '/tasks',", $code);
        $this->assertStringContainsString("path: '/tasks/{id}',", $code);
        foreach (['index', 'show', 'create', 'update', 'delete'] as $method) {
            $this->assertStringContainsString(
                "new \\Milpa\\Http\\Routing\\HandlerReference(\\App\\Plugins\\BoardPlugin\\Controllers\\TaskController::class, '{$method}')",
                $code,
            );
        }
        $this->assertSame(1, substr_count($code, '// {coa:services}'));
        $this->assertSame(1, substr_count($code, '// {coa:routes}'));
        $this->assertPhpLints($code);

        $this->assertNotNull($result->guidance);
        $guidance = (string) $result->guidance;
        $this->assertStringContainsString('Auto-wired', $guidance);
        // EntityGenerator's own "add this to its boot() by hand" advice would now be STALE (the
        // registration was just auto-wired) and read as self-contradictory next to "Auto-wired" —
        // it must be suppressed, not merely present alongside a conflicting claim.
        $this->assertStringNotContainsString('add this to its boot()', $guidance);

        // Idempotent re-run: with the merge landed, the same make adds nothing and re-plans nothing
        // (both semantic needles short-circuit to "already wired" before any splice).
        file_put_contents($pluginDir . '/BoardPlugin.php', $code);
        $result2 = (new CrudGenerator())->generate($ctx);
        $this->assertCount(4, $result2->files, 'entity + controller + write gate + caller — the wired plugin is not re-planned');
        $this->assertStringContainsString('Already wired', (string) $result2->guidance);
        $this->assertSame($code, file_get_contents($pluginDir . '/BoardPlugin.php'), 'the file on disk is untouched');
    }

    /**
     * A plugin carrying ONLY the services marker (e.g. hand-upgraded from a plain `make:service`
     * wiring plugin, which never implements RouteProviderInterface): the repository+controller
     * registration goes in at the anchor, and the routes half — which used to fall back to prose —
     * is now MATERIALIZED structurally too: routes() and the RouteProviderInterface declaration are
     * added, so neither concern lands as guidance.
     */
    public function testExistingPluginWithOnlyTheServicesMarkerWiresBothConcerns(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BoardPlugin';
        mkdir($pluginDir, 0o775, true);
        $marked = "<?php\n\nfinal class BoardPlugin\n{\n    public function boot(): void\n    {\n        // {coa:services}\n    }\n}\n";
        file_put_contents($pluginDir . '/BoardPlugin.php', $marked);

        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $mergedPlugin = $this->fileNamed($result->files, 'BoardPlugin.php');

        $this->assertTrue($mergedPlugin->merge);
        $this->assertStringContainsString("Task::class . 'Repository'", $mergedPlugin->contents);
        $this->assertStringContainsString('implements \\Milpa\\Runtime\\Http\\RouteProviderInterface', $mergedPlugin->contents);
        $this->assertStringContainsString('public function routes(): array', $mergedPlugin->contents);
        foreach (['index', 'show', 'create', 'update', 'delete'] as $method) {
            $this->assertStringContainsString("'tasks_{$method}'", $mergedPlugin->contents);
        }
        $this->assertPhpLints($mergedPlugin->contents);

        $guidance = (string) $result->guidance;
        $this->assertStringContainsString('Auto-wired', $guidance);
        $this->assertStringNotContainsString('by hand', $guidance, 'no concern may land as prose when the file is wirable');
    }

    /**
     * P0.2 CLOSURE with NO markers at all: an existing plugin with plain boot() and routes() gets
     * BOTH concerns spliced structurally — and a second run adds nothing, because both halves
     * report already-wired instead of duplicating.
     */
    public function testExistingUnmarkedPluginGetsBothConcernsSplicedStructurallyAndIdempotently(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BoardPlugin';
        mkdir($pluginDir, 0o775, true);
        $unmarked = "<?php\n\nfinal class BoardPlugin\n{\n    public function boot(): void\n    {\n    }\n\n"
            . "    public function routes(): array\n    {\n        return [\n        ];\n    }\n}\n";
        file_put_contents($pluginDir . '/BoardPlugin.php', $unmarked);

        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);
        $mergedPlugin = $this->fileNamed($result->files, 'BoardPlugin.php');

        $this->assertTrue($mergedPlugin->merge);
        $code = $mergedPlugin->contents;
        $this->assertStringContainsString("Task::class . 'Repository'", $code);
        $this->assertStringContainsString('new \\App\\Plugins\\BoardPlugin\\Controllers\\TaskController($repository)', $code);
        foreach (['index', 'show', 'create', 'update', 'delete'] as $method) {
            $this->assertStringContainsString("'tasks_{$method}'", $code);
        }
        $this->assertPhpLints($code);

        $guidance = (string) $result->guidance;
        $this->assertStringContainsString('Auto-wired', $guidance);
        $this->assertStringContainsString('structurally', $guidance);
        // EntityGenerator's own separate advice is stale once the boot half is handled here.
        $this->assertStringNotContainsString('add this to its boot()', $guidance);

        // Land the merge, run the same make:crud again: nothing to add, nothing duplicated.
        file_put_contents($pluginDir . '/BoardPlugin.php', $code);
        $again = (new CrudGenerator())->generate($ctx);
        $this->assertCount(4, $again->files, 'entity + controller + write gate + caller — the wired plugin is not re-planned');
        $this->assertStringContainsString('Already wired', (string) $again->guidance);
        $this->assertSame(1, substr_count((string) file_get_contents($pluginDir . '/BoardPlugin.php'), "Task::class . 'Repository'"));
    }

    /**
     * The fail-closed control (P0.2): a plugin file the surgeon REFUSES — no class declaration — is
     * the only case left where the wiring lands as guidance, and the guidance NAMES the file and the
     * reason, carrying both fully-qualified snippets.
     */
    public function testAnUnwirablePluginFallsBackToCombinedGuidanceNamingTheFileAndReason(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BoardPlugin';
        mkdir($pluginDir, 0o775, true);
        $existing = "<?php\n// hand-written file with no class — nothing to wire into\n";
        file_put_contents($pluginDir . '/BoardPlugin.php', $existing);

        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);

        $this->assertCount(4, $result->files, 'entity + controller + write gate + caller — the unwirable plugin file must not be (re)written');
        $this->assertSame('Task.php', basename($result->files[0]->path));
        $this->assertSame('TaskController.php', basename($result->files[1]->path));
        // The gate is still written: the routes fell back to guidance, and that guidance NAMES it,
        // so the file the pasted snippet refers to has to exist.
        $this->assertSame('TaskWritesGate.php', basename($result->files[2]->path));
        $this->assertSame($existing, file_get_contents($pluginDir . '/BoardPlugin.php'), 'unwirable plugin file must be untouched on disk');

        $guidance = (string) $result->guidance;
        $this->assertStringContainsString('already exists', $guidance);
        $this->assertStringContainsString('could not be auto-wired', $guidance);
        $this->assertStringContainsString('no class declaration found', $guidance, 'the REASON is named, not implied');
        $this->assertStringContainsString($pluginDir . '/BoardPlugin.php', $guidance, 'the FILE is named');
        $this->assertStringContainsString("Task::class . 'Repository'", $guidance);
        $this->assertStringContainsString("'tasks_index'", $guidance);
        $this->assertStringContainsString('Controller/route wiring:', $guidance);
    }

    public function testLegacyFlavorThrowsAClearError(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'legacy'],
            root: $this->root,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('--flavor=runtime');
        (new CrudGenerator())->generate($ctx);
    }

    /**
     * The load-bearing proof, scoped to what this test process can actually load (see the class
     * docblock — `milpa/runtime`/`milpa/http`/`nyholm/psr7` are not `milpa/devtools` dependencies, so
     * the ROUTE-WIRING plugin stays a source-text/lint proof only, same as
     * {@see ControllerGeneratorRuntimeTest}):
     *
     * - The entity genuinely round-trips (construct -> toArray() -> fromArray()) AND persists through
     *   a real `Milpa\Data\FileRepository` — mirrors
     *   {@see EntityGeneratorRuntimeTest::testGeneratedEntityRoundTripsAndPersistsThroughAFileRepository()}
     *   exactly, proving the composed entity is exactly as usable as one `make:entity` alone produces.
     * - The controller's public API is reflected on the ACTUALLY LOADED class (not asserted from
     *   source text): its constructor takes exactly one `Milpa\Data\RepositoryInterface` parameter,
     *   and each of the 5 CRUD methods takes exactly one `Psr\Http\Message\ServerRequestInterface`
     *   parameter and returns `Psr\Http\Message\ResponseInterface` — both PSR interfaces genuinely
     *   load in this process (`psr/http-message` is a devtools require-dev dependency), unlike
     *   `Nyholm\Psr7\Response`/`Milpa\Http\Routing\RouteResult`, which the method BODIES reference but
     *   are never triggered here since none of the 5 methods is actually INVOKED — only reflected.
     *
     * Run in a separate process: `require`s real, fixed-FQCN classes — isolating it avoids any "class
     * already declared" risk, mirroring {@see ControllerGeneratorRuntimeTest}/{@see EntityGeneratorRuntimeTest}.
     */
    #[RunInSeparateProcess]
    public function testGeneratedEntityAndControllerAreGenuinelyLoadableAndConsistent(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string, status:string, priority:int'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);

        $entityFile = $this->fileNamed($result->files, 'Task.php');
        $controllerFile = $this->fileNamed($result->files, 'TaskController.php');

        foreach ([$entityFile, $controllerFile] as $file) {
            if (!is_dir(\dirname($file->path))) {
                mkdir(\dirname($file->path), 0o775, true);
            }
            file_put_contents($file->path, $file->contents);
        }
        require $entityFile->path;
        require $controllerFile->path;

        $entityFqcn = 'App\\Plugins\\BoardPlugin\\Entities\\Task';
        $this->assertTrue(class_exists($entityFqcn, false));

        $task = new $entityFqcn(id: null, title: 'Ship it', status: 'todo', priority: 1);
        $row = $task->toArray();
        $this->assertSame(['id' => null, 'title' => 'Ship it', 'status' => 'todo', 'priority' => 1], $row);

        $dataFile = $this->root . '/var/tasks.json';
        $repo = new FileRepository($dataFile, $entityFqcn);
        $id = $repo->save($entityFqcn::fromArray($row));

        $this->assertFileExists($dataFile);
        $found = $repo->find($id);
        $this->assertInstanceOf($entityFqcn, $found);
        $this->assertSame('Ship it', $found->title);

        $controllerFqcn = 'App\\Plugins\\BoardPlugin\\Controllers\\TaskController';
        $this->assertTrue(class_exists($controllerFqcn, false));

        $reflection = new \ReflectionClass($controllerFqcn);
        $ctorParams = $reflection->getConstructor()?->getParameters() ?? [];
        $this->assertCount(1, $ctorParams);
        $this->assertSame('Milpa\\Data\\RepositoryInterface', $ctorParams[0]->getType()?->getName());

        foreach (['index', 'show', 'create', 'update', 'delete'] as $methodName) {
            $method = $reflection->getMethod($methodName);
            $this->assertTrue($method->isPublic());

            $params = $method->getParameters();
            $this->assertCount(
                1,
                $params,
                "{$methodName}() must take exactly the request — path params arrive via a request "
                . 'attribute (see the stub docblock), never an extra method argument',
            );
            $this->assertSame('Psr\\Http\\Message\\ServerRequestInterface', $params[0]->getType()?->getName());
            $this->assertSame('Psr\\Http\\Message\\ResponseInterface', $method->getReturnType()?->getName());
        }
    }

    /** @param list<PlannedFile> $files */
    private function fileNamed(array $files, string $basename): PlannedFile
    {
        foreach ($files as $file) {
            if (basename($file->path) === $basename) {
                return $file;
            }
        }

        $this->fail("no planned file named {$basename} among: " . implode(', ', array_map(
            static fn (PlannedFile $f): string => basename($f->path),
            $files,
        )));
    }

    private function assertPhpLints(string $code): void
    {
        $tmp = $this->root . '/lint-' . uniqid() . '.php';
        file_put_contents($tmp, $code);
        exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $output, $exitCode);
        unlink($tmp);

        $this->assertSame(0, $exitCode, "php -l failed:\n" . implode("\n", $output));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testTheGeneratedListingIsBoundedRatherThanTheWholeTable(): void
    {
        // The scaffold is what every app inherits, so an unbounded listing here is an unbounded listing
        // in every app this framework generates. It worked on the first hundred rows and fell over on the
        // hundred thousandth — the worst moment to find out (greenhouse decisions/0215, F2).
        $controller = $this->generatedController();

        // Not the presence of `all()` — the fallback slices it — but the UNBOUNDED shape it had.
        self::assertStringNotContainsString(
            "\$this->repository->all(),\n        );",
            $controller,
            'the listing must not map over the whole table',
        );
        // The fallback is bounded AND filtered now: it slices the rows this caller may see, not
        // all() (greenhouse decisions/0460). Slicing all() unfiltered would hand a stranger every
        // row the criteria exist to withhold, on any backend that cannot page.
        self::assertStringContainsString('$offset,', $controller, 'even the fallback is bounded');
        self::assertStringContainsString('$limit,', $controller);
        self::assertStringContainsString('$this->admits($entity, $criteria)', $controller, 'and the fallback applies the same criteria');
        self::assertStringContainsString('PagesResults', $controller, 'it asks the repository whether it can page');
        self::assertStringContainsString('->page($criteria, $limit, $offset)', $controller);
        self::assertStringContainsString("'limit' => \$limit", $controller, 'and it answers WHICH page it gave');
        self::assertStringContainsString("'offset' => \$offset", $controller);
    }

    public function testTheGeneratedListingCapsWhatACallerCanAskFor(): void
    {
        // A cap is the difference between paging and letting the caller choose to read the whole table.
        $controller = $this->generatedController();

        self::assertStringContainsString('MAX_PAGE', $controller);
        self::assertStringContainsString('min(self::MAX_PAGE', $controller);
        self::assertStringContainsString('max(0, (int) ($query[\'limit\']', $controller, 'a negative limit is floored, never passed down');
    }

    public function testWireExistingPluginReportsEmptyAndCommentedWriteMiddlewareAsUngated(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        // Start from a genuinely generated plugin so boot() and routes() are both present.
        $initial = (new CrudGenerator())->generate($ctx);
        $plugin = $this->fileNamed($initial->files, 'BoardPlugin.php');
        mkdir(\dirname($plugin->path), 0o775, true);

        // Negative control 1: `middleware: []` on create/update/delete MUST be reported as ungated.
        file_put_contents($plugin->path, str_replace('middleware: [TaskWritesGate::class]', 'middleware: []', $plugin->contents));
        $emptyResult = (new CrudGenerator())->generate($ctx);
        self::assertStringNotContainsString('Already wired', (string) $emptyResult->guidance);
        self::assertStringContainsString(
            'Its write routes (tasks_create, tasks_update, tasks_delete) declare no middleware',
            (string) $emptyResult->guidance,
        );

        // Negative control 2: commented `// middleware: [TaskWritesGate::class]` MUST be reported as ungated.
        file_put_contents($plugin->path, str_replace('middleware: [TaskWritesGate::class],', '// middleware: [TaskWritesGate::class],', $plugin->contents));
        $commentedResult = (new CrudGenerator())->generate($ctx);
        self::assertStringNotContainsString('Already wired', (string) $commentedResult->guidance);
        self::assertStringContainsString(
            'Its write routes (tasks_create, tasks_update, tasks_delete) declare no middleware',
            (string) $commentedResult->guidance,
        );

        // Positive control: `middleware: [TaskWritesGate::class]` BEFORE `name:` is recognised as gated.
        $reordered = (string) preg_replace(
            "/name: '(tasks_(?:create|update|delete))',\n(\s*)middleware: \[TaskWritesGate::class\],/",
            "middleware: [TaskWritesGate::class],\n$2name: '$1',",
            $plugin->contents,
        );
        self::assertNotSame($plugin->contents, $reordered);
        file_put_contents($plugin->path, $reordered);
        $validResult = (new CrudGenerator())->generate($ctx);
        self::assertStringContainsString('Already wired', (string) $validResult->guidance);
        self::assertStringNotContainsString('declare no middleware', (string) $validResult->guidance);
    }

    /** The controller `make:crud` writes, as source. */
    private function generatedController(): string
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Task',
            options: ['flavor' => 'runtime', 'fields' => 'title:string:200, status:string:20'],
            root: $this->root,
        );

        $result = (new CrudGenerator())->generate($ctx);

        return $this->fileNamed($result->files, 'TaskController.php')->contents;
    }
}
