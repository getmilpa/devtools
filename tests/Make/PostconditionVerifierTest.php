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

use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\Generators\CrudGenerator;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\PostconditionVerifier;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see PostconditionVerifier}: that a runtime `make:entity`/`make:crud` is reported COMPLETE
 * only when every promised consequence — the entity/controller files, each referenced enum, the
 * repository/controller registrations, the declared routes — is actually on disk, and `incomplete`
 * (naming what is missing) the moment one dangles. The generators write into a real temp tree
 * (mirroring {@see CrudGeneratorTest}), then only the files a scenario keeps are materialised, so an
 * absent enum or an unwired plugin is exactly what the caller of a half-finished scaffold would face.
 */
final class PostconditionVerifierTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-postcond-' . uniqid();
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

    public function testACompleteEntityRunPassesEveryRequiredConsequence(): void
    {
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string, priority:enum:Priority(low,high)');
        $this->writeFiles((new EntityGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);

        self::assertTrue($report->ok(), 'a fully scaffolded entity has no dangling consequence: ' . implode(', ', $report->missing()));
        self::assertSame([], $report->missing());
        self::assertTrue($this->check($report, 'entity_file'));
        self::assertTrue($this->check($report, 'enum:Priority'), 'a declared-cases enum is materialised, so it resolves');
        self::assertTrue($this->check($report, 'repository_registered'));
    }

    /**
     * The one step make leaves to its caller is named by the plugin's SHORT name — the name
     * `plugins.register` takes (greenhouse decisions/0514; evidence/1036 read the FQCN here).
     */
    public function testAnUnlistedPluginIsToldToRegisterByItsShortName(): void
    {
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new EntityGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);
        $detail = $this->detail($report, 'plugin_registered');

        self::assertStringContainsString('`plugins.register` name=BoardPlugin', $detail);
        self::assertStringNotContainsString('App\\Plugins\\', $detail);
    }

    public function testADanglingReferencedEnumMakesTheRunIncomplete(): void
    {
        // `enum:Priority` (no cases) REFERENCES an enum made elsewhere — make does not create it, so
        // if it is not already on disk the entity carries a dangling reference. This is the exact
        // defect the layer exists to catch.
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string, priority:enum:Priority');
        $this->writeFiles((new EntityGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);

        self::assertFalse($report->ok());
        self::assertContains('enum:Priority', $report->missing());
        self::assertFalse($this->check($report, 'enum:Priority'));
        self::assertTrue($this->check($report, 'entity_file'), 'the entity itself was still written');
    }

    /**
     * The closure control, positive side: a hand-written plugin with NO markers but a parseable
     * boot() is no longer a guidance case — EntityGenerator splices the registration structurally,
     * so the postcondition layer finds the consequence and the run is COMPLETE.
     */
    public function testAnUnmarkedButParseablePluginIsAutoWiredAndTheRunIsComplete(): void
    {
        $this->preexistingPluginWithoutMarkers('BoardPlugin');
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new EntityGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);

        self::assertTrue($report->ok(), 'structural wiring closed the gap: ' . implode(', ', $report->missing()));
        self::assertTrue($this->check($report, 'repository_registered'));
        self::assertTrue($this->check($report, 'entity_file'));
    }

    /**
     * The fail-closed control (P0.2): ONLY a plugin file the surgeon refuses — here, hand-mangled to
     * carry no class declaration — may still leave the wiring unlanded, and then the report NAMES
     * the file and the reason instead of a generic "landed as guidance".
     */
    public function testAnUnwirablePluginReportsTheMissingRepositoryNamingFileAndReason(): void
    {
        $this->preexistingUnwirablePlugin('BoardPlugin');
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new EntityGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);

        self::assertFalse($report->ok());
        self::assertContains('repository_registered', $report->missing());
        self::assertTrue($this->check($report, 'entity_file'));

        $detail = $this->detail($report, 'repository_registered');
        self::assertStringContainsString('could not be auto-wired', $detail);
        self::assertStringContainsString('no class declaration found', $detail, 'the REASON is named');
        self::assertStringContainsString($this->root . '/src/Plugins/BoardPlugin/BoardPlugin.php', $detail, 'the FILE is named');
    }

    public function testACompleteCrudRunPassesEveryRequiredConsequence(): void
    {
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new CrudGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);

        self::assertTrue($report->ok(), 'complete crud missing: ' . implode(', ', $report->missing()));
        self::assertTrue($this->check($report, 'entity_file'));
        self::assertTrue($this->check($report, 'controller_file'));
        self::assertTrue($this->check($report, 'repository_registered'));
        self::assertTrue($this->check($report, 'controller_registered'));
        self::assertTrue($this->check($report, 'routes_declared'));
    }

    public function testAnUnwirableCrudPluginReportsEveryUnwiredConsequenceWithTheReason(): void
    {
        $this->preexistingUnwirablePlugin('BoardPlugin');
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new CrudGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);

        self::assertFalse($report->ok());
        self::assertContains('repository_registered', $report->missing());
        self::assertContains('controller_registered', $report->missing());
        self::assertContains('routes_declared', $report->missing());
        // The files themselves were still produced — only the wiring dangles, with the reason named.
        self::assertTrue($this->check($report, 'entity_file'));
        self::assertTrue($this->check($report, 'controller_file'));
        self::assertStringContainsString('no class declaration found', $this->detail($report, 'routes_declared'));
    }

    /**
     * A declared visibility is ONE declaration with two readers (greenhouse decisions/0462): the
     * entity names the field, the controller's seam reads it from there. Each half is mutated away
     * on the written files, so the check is shown to see both — a guard that sees one form of the
     * defect would certify the other.
     */
    public function testADeclaredVisibilityNeedsBothTheEntityDeclarationAndTheSeamThatReadsIt(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BoardPlugin',
            name: 'Post',
            options: ['flavor' => 'runtime', 'fields' => 'title:string, published:bool', 'public-when' => 'published'],
            root: $this->root,
        );
        $this->writeFiles((new CrudGenerator())->generate($ctx));
        $entity = $this->root . '/src/Plugins/BoardPlugin/Entities/Post.php';
        $controller = $this->root . '/src/Plugins/BoardPlugin/Controllers/PostController.php';

        self::assertTrue($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'reads_bounded'));

        $declared = (string) file_get_contents($entity);
        file_put_contents($entity, str_replace("public const PUBLIC_WHEN = 'published';", '', $declared));
        $report = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);
        self::assertContains('reads_bounded', $report->missing(), 'an entity that does not declare it is caught');
        self::assertStringContainsString('the entity does not declare PUBLIC_WHEN', $this->detail($report, 'reads_bounded'));
        file_put_contents($entity, $declared);

        $seam = (string) file_get_contents($controller);
        self::assertSame(1, substr_count($seam, 'Post::PUBLIC_WHEN => true'), 'the seam reads the entity');
        file_put_contents($controller, str_replace('Post::PUBLIC_WHEN => true', "'published' => true", $seam));
        $report = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);
        self::assertContains('reads_bounded', $report->missing(), 'a seam that repeats the field instead of reading it is caught');
        self::assertStringContainsString("the seam does not read the entity's PUBLIC_WHEN", $this->detail($report, 'reads_bounded'));
    }

    /**
     * And the same crud on an unmarked-but-parseable plugin is COMPLETE — the structural splice
     * closes all three wiring consequences at once.
     */
    public function testACrudOnAnUnmarkedButParseablePluginIsComplete(): void
    {
        $this->preexistingPluginWithoutMarkers('BoardPlugin');
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new CrudGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);

        self::assertTrue($report->ok(), 'structural wiring closed the gaps: ' . implode(', ', $report->missing()));
        self::assertTrue($this->check($report, 'repository_registered'));
        self::assertTrue($this->check($report, 'controller_registered'));
        self::assertTrue($this->check($report, 'routes_declared'));
    }

    public function testPluginRegistrationIsAdvisoryAndNeverFailsTheRun(): void
    {
        $ctx = $this->context('BoardPlugin', 'Task', 'title:string');
        $this->writeFiles((new EntityGenerator())->generate($ctx));

        $report = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);

        // No config/plugins.php exists, so the plugin is not activated — but that is a handoff, not a
        // dangling reference: the check is present and failing, yet the run is still complete.
        self::assertFalse($this->check($report, 'plugin_registered'));
        self::assertNotContains('plugin_registered', $report->missing());
        self::assertTrue($report->ok());

        // Once it IS listed, the advisory check flips.
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\n\nreturn [\n    App\\Plugins\\BoardPlugin\\BoardPlugin::class,\n];\n",
        );
        $after = (new PostconditionVerifier())->verify('entity', $ctx, Flavor::Runtime);
        self::assertTrue($this->check($after, 'plugin_registered'));
    }

    public function testAKindWithNoFilesystemConsequencesGetsAnEmptyReport(): void
    {
        $ctx = $this->context('BoardPlugin', 'Whatever', '');
        $report = (new PostconditionVerifier())->verify('controller', $ctx, Flavor::Runtime);

        self::assertSame([], $report->toArray()['checks']);
        self::assertTrue($report->ok());
    }

    private function context(string $plugin, string $name, string $fields): GenerationContext
    {
        return new GenerationContext(
            plugin: $plugin,
            name: $name,
            options: ['flavor' => 'runtime', 'fields' => $fields],
            root: $this->root,
        );
    }

    private function writeFiles(GenerationResult $result): void
    {
        foreach ($result->files as $file) {
            $dir = \dirname($file->path);
            if (!is_dir($dir)) {
                mkdir($dir, 0o775, true);
            }
            file_put_contents($file->path, $file->contents);
        }
    }

    private function preexistingPluginWithoutMarkers(string $plugin): void
    {
        $dir = $this->root . '/src/Plugins/' . $plugin;
        mkdir($dir, 0o775, true);
        file_put_contents(
            $dir . '/' . $plugin . '.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$plugin};\n\n"
                . "final class {$plugin}\n{\n    public function boot(): void\n    {\n    }\n}\n",
        );
    }

    /** An entity named like its plugin is imported as `<Name>Entity`, and its repository is registered under that name. */
    public function testAnEntityNamedLikeItsPluginIsRegisteredUnderItsAlias(): void
    {
        $dir = $this->root . '/src/Plugins/Blog';
        mkdir($dir, 0o775, true);
        $registered = function (string $source) use ($dir): bool {
            file_put_contents($dir . '/Blog.php', "<?php\n" . $source);

            return $this->check((new PostconditionVerifier())->verify('entity', new GenerationContext('Blog', 'Blog', [], $this->root), Flavor::Runtime), 'repository_registered');
        };

        $import = "use App\\Plugins\\Blog\\Entities\\Blog as BlogEntity;\n";
        self::assertTrue($registered($import . "\$c->registerService(BlogEntity::class . 'Repository', 1);"));
        self::assertTrue($registered("\$c->registerService(Blog::class . 'Repository', 1);"));
        self::assertTrue($registered("\$all = [Blog::class.'Repository' => 1];"));
        self::assertFalse($registered("\$c->registerService(BlogEntity::class . 'Repository', 1);"), 'with no import that says so, it is another entity');
        self::assertFalse($registered($import . "\$c->registerService(BlogEntry::class . 'Repository', 1);"));
        self::assertFalse($registered($import . "\$c->registerService(WeBlogEntity::class . 'Repository', 1);"));
        self::assertFalse($registered($import . "\$c->get(BlogEntity::class . 'Repository');"), 'who asks for it does not register it');
    }

    /** What SparePart has says nothing about Part, and a route that names a controller does not register it. */
    public function testANameThatEndsLikeThisOneDoesNotAnswerForIt(): void
    {
        $dir = $this->root . '/src/Plugins/Shop';
        mkdir($dir, 0o775, true);
        $report = function (string $source) use ($dir): \Milpa\DevTools\Make\PostconditionReport {
            file_put_contents($dir . '/Shop.php', "<?php\n" . $source);

            return (new PostconditionVerifier())->verify('schema-crud', new GenerationContext('Shop', 'Part', ['table' => 'parts'], $this->root), Flavor::Runtime);
        };
        $routes = static fn (string $table): string => implode("\n", array_map(static fn (string $verb): string => "'{$table}_{$verb}'", ['index', 'show', 'create', 'update', 'delete']));

        $other = $report("\$c->registerService(SparePartController::class, 1);\n" . $routes('spare_parts'));
        self::assertFalse($this->check($other, 'controller_registered'));
        self::assertFalse($this->check($other, 'routes_declared'));

        $routed = $report("new HandlerReference(PartController::class, 'index');\n" . $routes('parts'));
        self::assertFalse($this->check($routed, 'controller_registered'));
        self::assertTrue($this->check($routed, 'routes_declared'));

        self::assertTrue($this->check($report('$c->registerService(\\App\\PartController::class, 1);'), 'controller_registered'));
    }

    /**
     * Negative and positive controls for `writes_gated`: empty `middleware: []`, commented middleware,
     * and middleware on a neighbouring route MUST fail, while non-empty middleware (before or after
     * `name:`, positional 4th argument, or expression/variable) MUST pass.
     */
    public function testWritesGatedRejectsEmptyMiddlewareAndCommentsAndAcceptsValidDeclarations(): void
    {
        $ctx = $this->context('NotesPlugin', 'Note', 'title:string');
        $this->writeFiles((new CrudGenerator())->generate($ctx));
        $pluginPath = $this->root . '/src/Plugins/NotesPlugin/NotesPlugin.php';
        $original = (string) file_get_contents($pluginPath);

        // Baseline: valid `middleware: [NoteWritesGate::class]` passes.
        $baseline = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);
        self::assertTrue($this->check($baseline, 'writes_gated'));

        // Negative control 1: `middleware: []` on create/update/delete MUST fail.
        file_put_contents($pluginPath, str_replace('middleware: [NoteWritesGate::class]', 'middleware: []', $original));
        $emptyArray = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);
        self::assertFalse($emptyArray->ok());
        self::assertFalse($this->check($emptyArray, 'writes_gated'));
        self::assertContains('writes_gated', $emptyArray->missing());
        foreach (['notes_create', 'notes_update', 'notes_delete'] as $route) {
            self::assertStringContainsString($route, $this->detail($emptyArray, 'writes_gated'));
        }

        // Negative control 1b: `middleware: array()` and `middleware: [/* NoteWritesGate::class */]` MUST fail.
        file_put_contents($pluginPath, str_replace('middleware: [NoteWritesGate::class]', 'middleware: array()', $original));
        self::assertFalse($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));

        file_put_contents($pluginPath, str_replace('middleware: [NoteWritesGate::class]', 'middleware: [/* NoteWritesGate::class */]', $original));
        self::assertFalse($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));

        // Negative control 2: commented `// middleware: [NoteWritesGate::class]` MUST fail.
        file_put_contents($pluginPath, str_replace('middleware: [NoteWritesGate::class],', '// middleware: [NoteWritesGate::class],', $original));
        $commented = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);
        self::assertFalse($commented->ok());
        self::assertFalse($this->check($commented, 'writes_gated'));
        self::assertContains('writes_gated', $commented->missing());

        // Negative control 3: ungated create followed by gated update MUST fail (no bleed across Route calls).
        $onlyCreateUngated = (string) preg_replace('/middleware:\s*\[NoteWritesGate::class\],\s*/', '', $original, 1);
        file_put_contents($pluginPath, $onlyCreateUngated);
        $partial = (new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime);
        self::assertFalse($this->check($partial, 'writes_gated'));
        self::assertStringContainsString('notes_create', $this->detail($partial, 'writes_gated'));
        self::assertStringNotContainsString('notes_update', $this->detail($partial, 'writes_gated'));

        // Positive control 1: `middleware: [Gate::class]` BEFORE `name:` MUST pass.
        $middlewareBeforeName = (string) preg_replace(
            "/name: '(notes_(?:create|update|delete))',\n(\s*)middleware: \[NoteWritesGate::class\],/",
            "middleware: [Gate::class],\n$2name: '$1',",
            $original,
        );
        self::assertNotSame($original, $middlewareBeforeName);
        file_put_contents($pluginPath, $middlewareBeforeName);
        self::assertTrue($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));

        // Positive control 2: variable/expression middleware (`$middleware`, `FormMiddlewareStack::forPath(...)`) MUST pass.
        file_put_contents($pluginPath, str_replace('middleware: [NoteWritesGate::class]', 'middleware: $middleware', $original));
        self::assertTrue($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));

        file_put_contents($pluginPath, str_replace('middleware: [NoteWritesGate::class]', "middleware: FormMiddlewareStack::forPath('/notes', '/tmp', \$f)", $original));
        self::assertTrue($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));

        // Positional 4th argument control: non-empty passes, empty `[]` fails.
        $positionalRoutes = static fn (string $mw): string => "<?php\nreturn [\n"
            . "    new \\Milpa\\Http\\Routing\\Route('/notes', \\Milpa\\Http\\HttpMethod::POST, 'notes_create', {$mw}),\n"
            . "    new \\Milpa\\Http\\Routing\\Route('/notes/{id}', \\Milpa\\Http\\HttpMethod::PUT, 'notes_update', {$mw}),\n"
            . "    new \\Milpa\\Http\\Routing\\Route('/notes/{id}', \\Milpa\\Http\\HttpMethod::DELETE, 'notes_delete', {$mw}),\n"
            . "];\n";
        file_put_contents($pluginPath, $positionalRoutes('[NoteWritesGate::class]'));
        self::assertTrue($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));

        file_put_contents($pluginPath, $positionalRoutes('[]'));
        self::assertFalse($this->check((new PostconditionVerifier())->verify('crud', $ctx, Flavor::Runtime), 'writes_gated'));
    }

    /** A hand-mangled plugin file (no class declaration) — the one shape the structural inserter refuses. */
    private function preexistingUnwirablePlugin(string $plugin): void
    {
        $dir = $this->root . '/src/Plugins/' . $plugin;
        mkdir($dir, 0o775, true);
        file_put_contents(
            $dir . '/' . $plugin . '.php',
            "<?php\n// hand-mangled: no class declaration in here\n",
        );
    }

    /** The detail text of the named check — the report's own explanation of what it found. */
    private function detail(\Milpa\DevTools\Make\PostconditionReport $report, string $name): string
    {
        foreach ($report->checks as $c) {
            if ($c->name === $name) {
                return $c->detail;
            }
        }
        self::fail("no postcondition check named '{$name}'");
    }

    private function check(\Milpa\DevTools\Make\PostconditionReport $report, string $name): bool
    {
        foreach ($report->checks as $c) {
            if ($c->name === $name) {
                return $c->ok;
            }
        }
        self::fail("no postcondition check named '{$name}'");
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
