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

namespace Milpa\DevTools\Make;

use Milpa\DevTools\Make\Generators\ResourceGenerator;
use Milpa\DevTools\Make\Support\GeneratorSupport;
use Milpa\DevTools\Support\ComposerAutoload;

/**
 * Checks that the CONSEQUENCES a `make:entity` / `make:crud` / `make:resource` run promised
 * actually exist on disk,
 * so `ok:true` cannot mean "the class is shaped right" while a referenced enum, the repository
 * registration, the controller or the declared routes dangle unwired.
 *
 * This is the strong-postcondition layer over the shape-only {@see \Milpa\DevTools\Verify\VerifyRunner}:
 * that one reflects the produced class against its convention; this one asks the filesystem whether
 * every OTHER artifact the run said it would leave behind is really there. Where the shape verifier
 * needs the class autoloaded, this verifier reads files and source text only — a freshly scaffolded
 * tree is checkable before anything is installed or autoloadable.
 *
 * A REQUIRED consequence that is missing is a dangling reference and makes the run `incomplete`
 * (see {@see \Milpa\DevTools\Operations\MakeHandler}); the one ADVISORY consequence — activating the
 * plugin in `config/plugins.php` — is reported but never fails the run, because booting a plugin is
 * an authority decision `make` deliberately hands to a human (see the `make` effect profile in
 * {@see \Milpa\DevTools\Operations\DevToolsOperations}).
 *
 * Only the RUNTIME {@see Flavor} carries the repository/route/enum wiring these checks describe; a
 * LEGACY entity (a Doctrine class with no wiring plugin of its own) is checked for its file alone.
 */
final class PostconditionVerifier
{
    /** The entity class file the run promised exists on disk (entity, crud, resource). */
    public const ENTITY_FILE = 'entity_file';

    /** The REST controller file the run promised exists on disk (crud, resource). */
    public const CONTROLLER_FILE = 'controller_file';

    /** The controller reached a registration in the wiring plugin (crud, resource). */
    public const CONTROLLER_REGISTERED = 'controller_registered';

    /** The entity's repository reached a registration in the wiring plugin (entity, crud, resource). */
    public const REPOSITORY_REGISTERED = 'repository_registered';

    /** All five REST routes the run promised were declared in the wiring plugin (crud, resource). */
    public const ROUTES_DECLARED = 'routes_declared';

    /** The service class file the resource run promised exists on disk (resource). */
    public const SERVICE_FILE = 'service_file';

    /** The service reached a registration in the wiring plugin (resource). */
    public const SERVICE_REGISTERED = 'service_registered';

    /** The behavioral judge the resource run promised was scaffolded under tests/ (resource). */
    public const TEST_FILE = 'test_file';

    /** The declared operation class `make:operation` promised, checked on disk. */
    public const OPERATION_FILE = 'operation_file';

    /** The plugin lists the operation in what its `operations()` returns — unlisted, no catalogue shows it. */
    public const OPERATION_REGISTERED = 'operation_registered';

    /** The 3 mutating routes are declared behind a middleware that exists (crud). */
    public const WRITES_GATED = 'writes_gated';

    /** Both read actions ask the one visibility seam, and it honours what was declared (crud). */
    public const READS_BOUNDED = 'reads_bounded';

    /** ADVISORY: the plugin is listed in config/plugins.php — reported, never failing the run. */
    public const PLUGIN_REGISTERED = 'plugin_registered';

    /** The rules a person owns, which `schema-crud` writes once. */
    public const RULES_FILE = 'rules_file';

    /** The migration class file `make:migration` promised, checked on disk. */
    public const MIGRATION_FILE = 'migration_file';

    /** The plugin provides the migration, which is where `db:status` and `db:migrate` read it from. */
    public const MIGRATION_REGISTERED = 'migration_registered';

    /** Dynamic prefix: one check per enum a --fields entry referenced, named `enum:<Class>`. */
    public const PREFIX_ENUM = 'enum:';

    /** Dynamic ADVISORY prefix: one check per belongsTo relation, named `relation:<Entity>`. */
    public const PREFIX_RELATION = 'relation:';

    /**
     * Every STATIC name this verifier can emit — THE one authority on postcondition names.
     *
     * The `make` operation's DECLARED postconditions ({@see \Milpa\DevTools\Operations\DevToolsOperations})
     * are built from these same constants, so the declaration and the report cannot drift apart:
     * renaming an emission here renames the declaration in the same keystroke, and a name added
     * here without being declared (or declared without existing here) turns the contract test red.
     * Dynamic names are covered by the two documented prefixes above.
     */
    public const STATIC_NAMES = [
        self::ENTITY_FILE,
        self::CONTROLLER_FILE,
        self::CONTROLLER_REGISTERED,
        self::REPOSITORY_REGISTERED,
        self::ROUTES_DECLARED,
        self::WRITES_GATED,
        self::READS_BOUNDED,
        self::SERVICE_FILE,
        self::SERVICE_REGISTERED,
        self::TEST_FILE,
        self::OPERATION_FILE,
        self::OPERATION_REGISTERED,
        self::PLUGIN_REGISTERED,
        self::RULES_FILE,
        self::MIGRATION_FILE,
        self::MIGRATION_REGISTERED,
    ];

    public function __construct(
        private readonly FieldParser $parser = new FieldParser(),
        private readonly PluginSurgeon $surgeon = new PluginSurgeon(),
    ) {
    }

    /**
     * Builds the {@see PostconditionReport} for a completed `$kind` generation, checking each
     * consequence that `$kind` promised against the tree under `$context->root`.
     *
     * Kinds other than `entity`/`crud`/`schema-crud`/`resource`/`operation`/`migration`/`form` have no filesystem
     * consequences beyond the class the shape verifier already covers, so they get an empty (always-ok) report.
     */
    public function verify(string $kind, GenerationContext $context, Flavor $flavor): PostconditionReport
    {
        return match (true) {
            $kind === 'operation' => $this->verifyOperation($context),
            $kind === 'schema-crud' => $this->verifySchemaCrud($context),
            $kind === 'migration' => $this->verifyMigration($context),
            $kind === 'form' => $this->verifyForm($context),
            !\in_array($kind, ['entity', 'crud', 'resource'], true) => new PostconditionReport([]),
            $flavor === Flavor::Legacy => new PostconditionReport([$this->legacyEntityFile($context)]),
            default => $this->verifyRuntime($kind, $context),
        };
    }

    /**
     * Runtime scaffolds build on the same entity. Keep the report in dependency order.
     * The generated files come first, then field declarations, container registrations,
     * the five CRUD routes with their access checks and finally plugin activation.
     *
     * A resource also generates a service and a behavioral judge. Each relation which became
     * a scalar id needs its own advisory check in the same order as the field declaration.
     */
    private function verifyRuntime(string $kind, GenerationContext $context): PostconditionReport
    {
        [$namespace, $dir] = $this->appLayout($context->root);
        $routed = $kind !== 'entity';
        $resource = $kind === 'resource';
        $fields = $this->fields($context);
        $plugin = $this->pluginDir($context, $dir);

        return new PostconditionReport([
            self::classFile(self::ENTITY_FILE, 'entity', "{$plugin}/Entities/{$context->name}.php"),
            ...($routed ? [self::classFile(self::CONTROLLER_FILE, 'controller', "{$plugin}/Controllers/{$context->name}Controller.php")] : []),
            ...($resource ? [self::classFile(self::SERVICE_FILE, 'service', "{$plugin}/Services/{$context->name}Service.php"), $this->testFile($context)] : []),
            ...$this->enumChecks($context, $dir, $fields),
            ...($resource ? $this->relationChecks($fields) : []),
            $this->registration($context, $dir, self::REPOSITORY_REGISTERED),
            ...($routed ? [$this->registration($context, $dir, self::CONTROLLER_REGISTERED)] : []),
            ...($resource ? [$this->registration($context, $dir, self::SERVICE_REGISTERED)] : []),
            ...($routed ? [
                $this->routesDeclared($context, $dir),
                $this->writesAreGated($context, $dir),
                $this->readsAreBounded($context, $dir),
            ] : []),
            $this->pluginRegistered($context, $namespace, $dir),
        ]);
    }

    /** Checks a `make:schema-crud`: its screens are wired behind their gate, and the file of a person's rules is there. */
    private function verifySchemaCrud(GenerationContext $context): PostconditionReport
    {
        [$namespace, $dir] = $this->appLayout($context->root);
        $plugin = $this->pluginDir($context, $dir);

        return new PostconditionReport([
            self::classFile(self::CONTROLLER_FILE, 'controller', "{$plugin}/Controllers/{$context->name}Controller.php"),
            self::classFile(self::RULES_FILE, 'rules', "{$plugin}/Rules/{$context->name}Rules.php"),
            $this->registration($context, $dir, self::CONTROLLER_REGISTERED),
            $this->routesDeclared($context, $dir),
            $this->writesAreGated($context, $dir, 'Gate'),
            $this->pluginRegistered($context, $namespace, $dir),
        ]);
    }

    /**
     * Checks a `make:operation`: the declared class, and that its plugin lists it. The second is the one that
     * matters — a declared operation nobody lists is in no catalogue, so a registration that came back as prose
     * is an incomplete run (greenhouse decisions/0591).
     */
    private function verifyOperation(GenerationContext $context): PostconditionReport
    {
        [, $appDir] = $this->appLayout($context->root);
        $path = $this->pluginDir($context, $appDir) . '/Operations/' . $context->name . '.php';
        $source = $this->pluginSource($context, $appDir);
        $listed = $source !== null && Generators\OperationGenerator::lists($source, $context->name);
        $pluginPath = $this->pluginPath($context, $appDir);

        return new PostconditionReport([
            new PostconditionCheck(
                self::OPERATION_FILE,
                is_file($path),
                is_file($path) ? "operation declared at {$path}" : "operation file missing: {$path}",
            ),
            new PostconditionCheck(
                self::OPERATION_REGISTERED,
                $listed,
                $listed
                    ? "{$context->name} listed by operations() in {$pluginPath}"
                    : "{$context->name} is NOT listed — the plugin's operations() must return it"
                        . $this->autoWireObstacle($context, $appDir),
            ),
        ]);
    }

    /** Checks a `make:form`: what it keeps, and that its plugin serves the page behind CSRF and lists the operation it runs. */
    private function verifyForm(GenerationContext $context): PostconditionReport
    {
        [$namespace, $dir] = $this->appLayout($context->root);
        $plugin = $this->pluginDir($context, $dir);
        $path = $this->pluginPath($context, $dir);
        $wired = Generators\FormGenerator::wiredIn($this->pluginSource($context, $dir) ?? '', $context);
        $check = fn (string $name, bool $ok, string $done, string $missing): PostconditionCheck => new PostconditionCheck(
            $name,
            $ok,
            $ok ? "{$done} {$path}" : "{$missing} {$path}" . $this->autoWireObstacle($context, $dir),
        );

        return new PostconditionReport([
            self::classFile(self::ENTITY_FILE, 'entity', "{$plugin}/Entities/{$context->name}.php"),
            self::classFile(self::CONTROLLER_FILE, 'controller', "{$plugin}/Controllers/{$context->name}FormController.php"),
            ...$this->enumChecks($context, $dir, $this->fields($context)),
            $this->registration($context, $dir, self::REPOSITORY_REGISTERED),
            $check(self::CONTROLLER_REGISTERED, $wired['controller'], 'form controller registered in', 'the form controller is NOT registered by the boot() of'),
            $check(self::OPERATION_REGISTERED, $wired['operation'], 'the operation of the form is listed by', 'the operation of the form is NOT listed by the operations() of'),
            $check(self::ROUTES_DECLARED, $wired['route'], 'the form is served behind CSRF by', 'the route of the form, behind FormMiddlewareStack, is NOT declared by the routes() of'),
            $this->pluginRegistered($context, $namespace, $dir),
        ]);
    }

    /** Checks a `make:migration`: the class, and that its plugin provides it — unlisted, `db:status` answers that there is none. */
    private function verifyMigration(GenerationContext $context): PostconditionReport
    {
        [$namespace, $dir] = $this->appLayout($context->root);
        $source = $this->pluginSource($context, $dir);
        $provided = $source !== null && Generators\MigrationGenerator::registeredIn($source, "{$namespace}\\Plugins\\{$context->plugin}\\Migrations\\{$context->name}");
        $path = $this->pluginPath($context, $dir);

        return new PostconditionReport([
            self::classFile(self::MIGRATION_FILE, 'migration', $this->pluginDir($context, $dir) . "/Migrations/{$context->name}.php"),
            new PostconditionCheck(
                self::MIGRATION_REGISTERED,
                $provided,
                $provided
                    ? "{$context->name} provided by migrations() in {$path}"
                    : "{$context->name} is NOT provided — {$path} must implement Milpa\\Sql\\MigrationProviderInterface and list it in migrations()"
                        . $this->autoWireObstacle($context, $dir),
            ),
            $this->pluginRegistered($context, $namespace, $dir),
        ]);
    }

    /** The behavioral judge the resource run promised — `tests/Plugins/<Plugin>/<Name>Test.php` under the app root. */
    private function testFile(GenerationContext $context): PostconditionCheck
    {
        $path = $context->root . '/tests/Plugins/' . $context->plugin . '/' . $context->name . 'Test.php';

        return new PostconditionCheck(
            self::TEST_FILE,
            is_file($path),
            is_file($path)
                ? "behavioral judge scaffolded at {$path} (red on purpose until it judges something)"
                : "test scaffold missing: {$path}",
        );
    }

    /**
     * Read the generator's field declarations once for both enum and relation checks.
     * Generation already rejected malformed input. A later check on its own cannot infer
     * an enum or a relation from an unparseable field list.
     *
     * @return list<FieldSpec>
     */
    private function fields(GenerationContext $context): array
    {
        try {
            return $this->parser->parse($context->option('fields') ?? '');
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    /**
     * One ADVISORY (never-failing) check per `belongsTo` field the `--fields` DSL declared, naming
     * the scalar column the relation was degraded to — the column name comes from the same authority
     * the generator used ({@see ResourceGenerator::relationColumn()}), so report and emission cannot
     * drift apart.
     *
     * @param list<FieldSpec> $fields
     *
     * @return list<PostconditionCheck>
     */
    private function relationChecks(array $fields): array
    {
        $checks = [];
        foreach ($fields as $field) {
            if ($field->kind !== 'belongsTo') {
                continue;
            }
            $target = (string) $field->target;
            $column = ResourceGenerator::relationColumn($target);
            $checks[] = new PostconditionCheck(
                self::PREFIX_RELATION . $target,
                true,
                "field '{$field->name}' belongsTo {$target} was degraded to scalar {$column}:int — "
                    . 'milpa/data has no relation concept, so the related id is stored as a plain int',
                required: false,
            );
        }

        return $checks;
    }

    /**
     * Names WHY a wiring consequence is missing when the plugin file itself is the obstacle — one
     * the structural inserter refuses (see {@see PluginSurgeon::diagnose()}). Empty when there is no
     * plugin file or it is parseable: then the absence is a plain unwired registration, not a
     * refusal, and the check's own message already says what to do.
     */
    private function autoWireObstacle(GenerationContext $context, string $appDir): string
    {
        $source = $this->pluginSource($context, $appDir);
        if ($source === null) {
            return '';
        }
        $reason = $this->surgeon->diagnose($source);

        return $reason === null
            ? ''
            : '; ' . $this->pluginPath($context, $appDir) . ' could not be auto-wired: ' . $reason;
    }



    /**
     * A check per enum a `--fields` entry referenced: the enum class must resolve to a file on disk,
     * whether `make` materialised it from declared cases (`enum:Status(a,b,c)`) or it references one
     * made elsewhere (`enum:Status`). A referenced enum with no file is the dangling reference this
     * whole layer exists to catch.
     *
     * @param list<FieldSpec> $fields
     *
     * @return list<PostconditionCheck>
     */
    private function enumChecks(GenerationContext $context, string $appDir, array $fields): array
    {
        $checks = [];
        foreach ($fields as $field) {
            if ($field->kind !== 'enum') {
                continue;
            }
            $enum = (string) $field->target;
            $path = $this->pluginDir($context, $appDir) . '/Enums/' . $enum . '.php';
            $detail = is_file($path)
                ? "enum {$enum} resolves ({$path})"
                : "field '{$field->name}' references enum {$enum} but no file exists at {$path} — "
                    . "declare its cases (enum:{$enum}(case1,case2,…)) so make creates it, or add the enum";

            $checks[] = new PostconditionCheck(self::PREFIX_ENUM . $enum, is_file($path), $detail);
        }

        return $checks;
    }

    /**
     * All three registrations live in the same plugin. The repository key is composed
     * from the entity class, while services and controllers use the class directly.
     * Keep the specific guidance and any structural obstacle attached to each failure.
     *
     * @param self::REPOSITORY_REGISTERED|self::CONTROLLER_REGISTERED|self::SERVICE_REGISTERED $check
     */
    private function registration(GenerationContext $context, string $appDir, string $check): PostconditionCheck
    {
        $repository = $check === self::REPOSITORY_REGISTERED;
        $class = $context->name . match ($check) {
            self::REPOSITORY_REGISTERED => '',
            self::CONTROLLER_REGISTERED => 'Controller',
            self::SERVICE_REGISTERED => 'Service',
        };
        $source = $this->pluginSource($context, $appDir) ?? '';
        $ok = $repository ? GeneratorSupport::registersRepository($source, $class) : GeneratorSupport::registers($source, $class);
        $name = $class . ($repository ? ' repository' : '');

        return new PostconditionCheck(
            $check,
            $ok,
            $ok
                ? "{$name} registered in " . $this->pluginPath($context, $appDir)
                : "{$name} is NOT registered — "
                    . ($repository ? "the wiring landed as guidance, not code; " : '')
                    . "register it in the plugin's boot() (or add a // {coa:services} marker so make can wire it)"
                    . $this->autoWireObstacle($context, $appDir),
        );
    }

    /** Whether all five REST routes the CRUD promised were declared in the wiring plugin. */
    private function routesDeclared(GenerationContext $context, string $appDir): PostconditionCheck
    {
        $source = $this->pluginSource($context, $appDir);
        $table = $context->option('table') ?? strtolower($context->name) . 's';
        $missing = array_filter(
            array_map(static fn (string $verb): string => "{$table}_{$verb}", ['index', 'show', 'create', 'update', 'delete']),
            static fn (string $name): bool => preg_match('/\b' . preg_quote($name, '/') . '\b/', $source ?? '') !== 1,
        );
        $pluginPath = $this->pluginPath($context, $appDir);

        return new PostconditionCheck(
            self::ROUTES_DECLARED,
            $missing === [],
            $missing === []
                ? "all 5 REST routes declared in {$pluginPath}"
                : 'missing route(s) ' . implode(', ', $missing) . " — the routes landed as guidance, not code; "
                    . "declare them in the plugin's routes() (or add a // {coa:routes} marker so make can wire them)"
                    . $this->autoWireObstacle($context, $appDir),
        );
    }

    /**
     * The three mutating routes are declared behind a middleware, and the gate they name exists.
     *
     * REQUIRED, and it is the guard on the defect of greenhouse `decisions/0459`: this scaffold used
     * to publish `POST`, `PUT` and `DELETE` with `middleware: []`, and on a served app an anonymous
     * `POST` answered **201** with the row persisted. Checked on the DECLARATION rather than by
     * calling the route, because that is what this verifier can see — and a declared middleware the
     * container cannot produce already fails the dispatch closed, so a named-but-absent gate is the
     * one remaining way to end up open. Both halves, therefore: named, and on disk.
     */
    private function writesAreGated(GenerationContext $context, string $appDir, string $suffix = 'WritesGate'): PostconditionCheck
    {
        $source = $this->pluginSource($context, $appDir);
        $table = $context->option('table') ?? strtolower($context->name) . 's';
        $gate = $context->name . $suffix;

        // The generator writes a short, named entry per route. Only inspect the window
        // following that route's quoted name, never a middleware elsewhere in the file.
        $ungated = array_filter(
            ["{$table}_create", "{$table}_update", "{$table}_delete"],
            static function (string $name) use ($source): bool {
                $at = strpos($source ?? '', "'{$name}'");

                return $at === false || !str_contains(substr((string) $source, $at, 400), 'middleware');
            },
        );

        $gateFile = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/Http/' . $gate . '.php';
        $gateOnDisk = is_file($gateFile);

        $ok = $ungated === [] && $gateOnDisk;
        $detail = $ok
            ? "the 3 write routes are declared behind {$gate}, which exists at {$gateFile}"
            : ($ungated !== []
                ? 'write route(s) ' . implode(', ', $ungated) . ' declare no middleware, so anyone can '
                    . "call them — declare {$gate}::class on each (greenhouse decisions/0459)"
                : "the write routes name {$gate} and it is not at {$gateFile}: a middleware the "
                    . 'container cannot produce fails the dispatch closed, so those routes would 500');

        return new PostconditionCheck(self::WRITES_GATED, $ok, $detail);
    }

    /**
     * Both read actions ask the ONE visibility seam, and when a visibility was declared the seam
     * honours it.
     *
     * The acta promises this guard, so it exists: a visibility honoured by the index and forgotten
     * by the detail route is the same leak with less noise, and a declared field the seam does not
     * name is a boundary that is only a word (greenhouse decisions/0460). Checked on the generated
     * controller, which is where both halves are written.
     */
    private function readsAreBounded(GenerationContext $context, string $appDir): PostconditionCheck
    {
        $source = $this->source($this->pluginDir($context, $appDir) . '/Controllers/' . $context->name . 'Controller.php');
        $declared = trim($context->option('public-when') ?? '');

        if ($source === null) {
            return new PostconditionCheck(self::READS_BOUNDED, false, 'the controller could not be read');
        }

        $missing = [];
        // Both actions, by the seam they must ask — not by their own bodies, which is what let the
        // two drift in the first place.
        if (substr_count($source, '$this->visibleTo($request)') < 2) {
            $missing[] = 'one of the two read actions does not ask visibleTo()';
        }
        if ($declared !== '') {
            // BOTH HALVES of one declaration (greenhouse decisions/0462): the entity says which field
            // decides, and the seam reads it from there instead of repeating it.
            if (! str_contains($source, '::PUBLIC_WHEN => true')) {
                $missing[] = 'the seam does not read the entity\'s PUBLIC_WHEN';
            }
            $entity = $this->source($this->pluginDir($context, $appDir) . '/Entities/' . $context->name . '.php');
            if ($entity === null || ! str_contains($entity, "public const PUBLIC_WHEN = '{$declared}';")) {
                $missing[] = "the entity does not declare PUBLIC_WHEN = «{$declared}»";
            }
        }

        return new PostconditionCheck(
            self::READS_BOUNDED,
            $missing === [],
            $missing === []
                ? ($declared === ''
                    ? 'both reads ask one visibility seam; nothing was declared, so nothing is withheld'
                    : "both reads ask one visibility seam, bounded by «{$declared}» for a stranger")
                : implode('; ', $missing) . ' (greenhouse decisions/0460)',
        );
    }

    /**
     * ADVISORY: whether the plugin is listed in `config/plugins.php` so the kernel boots it. Never
     * fails the run — activating a plugin is the authority decision `make` hands to a human — but it
     * is reported so the caller sees the one step that is genuinely theirs, not left to guess at.
     */
    private function pluginRegistered(GenerationContext $context, string $appNamespace, string $appDir): PostconditionCheck
    {
        $configPath = $context->root . '/config/plugins.php';
        $fqcn = $appNamespace . '\\Plugins\\' . $context->plugin . '\\' . $context->plugin;
        $source = $this->source($configPath);
        $ok = $source !== null
            && (str_contains($source, $fqcn) || str_contains($source, $context->plugin . '::class'));

        return new PostconditionCheck(
            self::PLUGIN_REGISTERED,
            $ok,
            $ok
                ? "plugin listed in {$configPath}"
                : PluginRegistration::notListed($context->plugin),
            required: false,
        );
    }

    /** The same on-disk read serves the entity, controller and wiring plugin. */
    private function source(string $path): ?string
    {
        $source = is_file($path) ? file_get_contents($path) : false;

        return $source === false ? null : $source;
    }

    /** The source of the wiring plugin, or null when its file is absent or unreadable. */
    private function pluginSource(GenerationContext $context, string $appDir): ?string
    {
        return $this->source($this->pluginPath($context, $appDir));
    }

    /** The class registered as this plugin's entry point. */
    private function pluginPath(GenerationContext $context, string $appDir): string
    {
        return $this->pluginDir($context, $appDir) . '/' . $context->plugin . '.php';
    }

    /** The conventional directory of the target plugin under the app's source tree. */
    private function pluginDir(GenerationContext $context, string $appDir): string
    {
        return $context->root . '/' . $appDir . '/Plugins/' . $context->plugin;
    }

    /**
     * The app's primary namespace and source directory, defaulting to `['App', 'src']` exactly as the
     * runtime generators do, so the paths checked here match the paths written.
     *
     * @return array{0: string, 1: string}
     */
    private function appLayout(string $root): array
    {
        [$appNamespace, $appDir] = ComposerAutoload::primaryNamespace($root) ?? ['App', 'src'];

        return [$appNamespace, trim($appDir, '/')];
    }

    /** Generated entity, controller and service classes all have the same on-disk check. */
    private static function classFile(string $check, string $kind, string $path): PostconditionCheck
    {
        $exists = is_file($path);

        return new PostconditionCheck($check, $exists, $exists ? "{$kind} written at {$path}" : "{$kind} file missing: {$path}");
    }

    /** The entity file check for the LEGACY convention, whose entities live under `plugins/`. */
    private function legacyEntityFile(GenerationContext $context): PostconditionCheck
    {
        $path = $context->root . '/plugins/' . $context->plugin . '/Entities/' . $context->name . '.php';

        return self::classFile(self::ENTITY_FILE, 'entity', $path);
    }
}
