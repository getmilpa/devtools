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

use Milpa\DevTools\Make\ConventionDetector;
use Milpa\DevTools\Make\FieldParser;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\PageController;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\Generators\ControllerGenerator;
use Milpa\DevTools\Make\Generators\CrudGenerator;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\Generators\FormGenerator;
use Milpa\DevTools\Make\Generators\JobGenerator;
use Milpa\DevTools\Make\Generators\MigrationGenerator;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Generators\PluginGenerator;
use Milpa\DevTools\Make\Generators\ResourceGenerator;
use Milpa\DevTools\Make\Generators\SchemaCrudGenerator;
use Milpa\DevTools\Make\Generators\ServiceGenerator;
use Milpa\DevTools\Make\Generators\TestGenerator;
use Milpa\DevTools\Make\Generators\ToolGenerator;
use Milpa\DevTools\Make\PostconditionReport;
use Milpa\DevTools\Make\PostconditionVerifier;
use Milpa\DevTools\Make\Surface;
use Milpa\DevTools\Make\VerifyRunner;
use Milpa\DevTools\Make\WriteGuard;
use Milpa\DevTools\Support\ComposerAutoload;
use Milpa\DevTools\Support\RootResolver;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use Milpa\Plugin\Operations\PluginManagementPlugin;

/**
 * Genera artefactos del framework —un controller, una entidad— siguiendo sus convenciones, y
 * verifica de inmediato lo que escribió.
 *
 * Es el PRIMER átomo que muta, y por eso vale la pena decir qué se decidió con su consentimiento.
 *
 * ── POR QUÉ NO EXIGE FIRMA ──────────────────────────────────────────────────────────────────────
 *
 * Se declara `mutating: true` porque escribe archivos y mentir sobre eso sería lo peor que puede
 * hacer una declaración. Pero NO `requiresConfirmation`, y la razón es que su daño ya está acotado
 * por dos mecanismos más finos que una firma:
 *
 * - `WriteGuard` se niega a sobrescribir salvo que alguien pase `--force`. Ese permiso NOMBRA el
 *   archivo, que es más específico de lo que una firma sobre la llamada puede ser.
 * - Un verify que falla borra lo recién creado. Una generación rota no deja basura en el árbol.
 *
 * Pedir firma para andamiar un controller convertiría la compuerta en trámite, y una compuerta que
 * se pide siempre se aprueba sin leer. Se reserva para lo que no se puede deshacer.
 *
 * ── ARTIFACT IDENTIFIERS ───────────────────────────────────────────────────────────────────────
 *
 * Both plugin and name become filesystem path components. Each must match the complete
 * identifier pattern \A[A-Za-z_][A-Za-z0-9_]*\z, including the last byte. No generator
 * sees an invalid identifier, regardless of which surface submitted it.
 *
 * ── WHAT IT WRITES BOOTS FIRST (greenhouse decisions/0527) ──────────────────────────────────────
 *
 * `make` MERGES into a plugin that already exists — its `boot()` gains a service, a controller, routes.
 * When that plugin is declared in `config/plugins.php`, a bad merge is a house that stops booting the
 * moment the file lands: every process dies, the one that would undo it included. So every file a run
 * writes goes through the host's witness (milpa/plugin's `BootWitnessInterface`, the same one
 * `plugins.register` asks): the house is booted in a copy with the files written, and the live tree is
 * written only if it booted. A refusal writes nothing and says why (`unwritten`, `house_boots`,
 * `reason`); a host with no witness writes as it always did.
 *
 * @phpstan-type MakeResult array<string, mixed>&array{ok: bool, files: list<array{path: string, action: string}>, verify: array{ok: bool, output: string}|null, guidance: string|null, postconditions?: array{ok: bool, checks: list<array{name: string, ok: bool, required: bool, detail: string}>, missing: list<string>}, incomplete?: bool, error?: string, generated_test_warning?: array{code: string, file: string, sha256: string, message: string}}
 */
final class MakeHandler
{
    /** The one artifact no generator writes whole: a page is a screen, declared by the house ({@see Surface}). */
    private const PAGE = 'page';

    /** Complete name grammar shared by validation, the contract and its refusal (0624). */
    public const IDENTIFIER = '\A[A-Za-z_][A-Za-z0-9_]*\z';

    /** @var array<string, GeneratorInterface> */
    private array $generadores = [];

    /**
     * TODOS los que el paquete implementa, no dos.
     *
     * Cableaba `controller` y `entity`. Los otros cuatro estaban completos y probados —`CrudGeneratorTest`
     * y `ToolGeneratorTest` pasan de las quinientas líneas cada una— y no se alcanzaban desde ninguna
     * superficie: ni terminal, ni HTTP, ni TUI, ni el agente. Ningún gate lo notaba, porque no faltaba
     * código sino la línea que lo enchufa; y como nunca estuvieron proyectados, un inventario dorado de
     * lo ofrecido tampoco los habría extrañado. Lo encontró alguien preguntándole al agente por un
     * plugin nuevo y viendo que no tenía a dónde ir. El séptimo (`test`, el juez conductual) llegó
     * luego, enchufado aquí mismo el día uno.
     */
    /** @var \Closure(string): ?BootWitnessInterface */
    private readonly \Closure $witnessFor;

    /** @var \Closure(string): array{booted: bool, served?: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool} */
    private readonly \Closure $surface;

    /**
     * @param null|\Closure(string): ?BootWitnessInterface                                                                                                                    $witnessFor The host's witness for the application root.
     * @param null|\Closure(string): array<string, string>                                                                                                                    $mounted    A supplied screen map does not require booting the host.
     * @param null|\Closure(string): array{booted: bool, served?: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool} $surface    One boot answers both route and command questions.
     */
    public function __construct(
        private readonly RootResolver $roots = new RootResolver(),
        ?\Closure $witnessFor = null,
        private readonly ?\Closure $mounted = null,
        ?\Closure $surface = null,
    ) {
        $this->witnessFor = $witnessFor ?? static fn (string $root): ?BootWitnessInterface => PluginManagementPlugin::hostWitness($root);
        $this->surface = $surface ?? ($mounted === null
            ? (new ServedRoutes())->houseSurface(...)
            : static fn (): array => ['booted' => false, 'commands' => [], 'livePluginAvailable' => false]);
        foreach ([
            new ControllerGenerator(),
            new EntityGenerator(),
            new PluginGenerator(),
            new CrudGenerator(),
            new SchemaCrudGenerator(),
            new FormGenerator(),
            new ResourceGenerator(),
            new ServiceGenerator(),
            new ToolGenerator(),
            new OperationGenerator(),
            new MigrationGenerator(),
            new JobGenerator(),
            new TestGenerator(),
        ] as $generador) {
            $this->generadores[$generador->name()] = $generador;
        }
    }

    /**
     * Los artefactos que este host sabe andamiar.
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        return [...array_keys($this->generadores), self::PAGE];
    }

    /**
     * Andamia el artefacto y corre su verificación.
     *
     * `dry_run` planea sin escribir: devuelve los mismos archivos con acción `would-create`, que es
     * la forma de preguntar «¿qué harías?» sin causarlo — y la que una superficie de agente debería
     * usar antes de la de verdad.
     *
     * When the produced class passes its shape verify but a promised CONSEQUENCE is missing — a
     * referenced enum with no file, a repository/controller/routes registration that landed as
     * guidance instead of code — the run is `incomplete`: `ok` is `false`, an `incomplete` flag is
     * set, and the `postconditions` report names what is missing. The written files are NOT rolled
     * back in that case (they are valid, only unwired); rollback stays reserved for a shape-verify
     * failure. See {@see \Milpa\DevTools\Make\PostconditionVerifier}.
     *
     * @param array<string, mixed> $input
     *
     * The witness speaks in the answer too: `house_boots` after a write it let through; with a refusal, `unwritten`
     * (or `rolled_back`), `house_boots` and `reason` — every file's action then says which (decisions/0527).
     *
     * @return MakeResult
     */
    public function handle(array $input): array
    {
        $kind = self::argument($input, 'what');
        $plugin = self::argument($input, 'plugin');
        $name = self::argument($input, 'name');
        $error = $this->inputError($input, $kind, $plugin, $name);
        if ($error !== null) {
            return $this->falla($error);
        }

        // Legacy generators write inside an existing plugin. Runtime generators create a
        // missing plugin as part of the scaffold. Creating the plugin itself needs neither.
        $root = $this->roots->resolve();
        $detector = new ConventionDetector();
        if ($kind !== 'plugin' && $detector->detect($root) === Flavor::Legacy && !is_dir($root . '/plugins/' . $plugin)) {
            return $this->falla("there is no plugin directory «{$plugin}» under plugins/ — create it before scaffolding inside it");
        }
        $runtime = $detector->detect($root, \is_string($input['flavor'] ?? null) ? $input['flavor'] : null) === Flavor::Runtime;
        try {
            $input['method'] = self::method($input, $kind, $runtime);
        } catch (\InvalidArgumentException $e) {
            return $this->falla($e->getMessage());
        }
        if ($kind === self::PAGE || ($runtime && \in_array($kind, ['controller', 'crud', 'schema-crud', 'form'], true))) {
            return $this->routed($input, $kind, $root, $plugin, $name);
        }

        return $this->generate($input, $kind, $this->context($input, $root, $plugin, $name));
    }

    /**
     * The verb of the route this call scaffolds. Only a runtime controller has one to choose (getmilpa/framework#285).
     *
     * @param array<string, mixed> $input
     *
     * @throws \InvalidArgumentException when it is no verb, or nobody here would read it
     */
    private static function method(array $input, string $kind, bool $runtime): string
    {
        $verb = Surface::method($input['method'] ?? null, $input['returns'] ?? null);
        if ($verb !== 'GET' && $kind !== 'controller') {
            throw new \InvalidArgumentException("what={$kind} takes no method={$verb}: it is for what=controller returns=data");
        }
        if ($verb !== 'GET' && !$runtime) {
            throw new \InvalidArgumentException("a legacy controller takes no method={$verb}: its «methods» have each their verb — methods=store answers POST, update PUT, destroy DELETE");
        }

        return $verb;
    }

    /** @param array<string, mixed> $input */
    private static function argument(array $input, string $key): string
    {
        return \is_string($input[$key] ?? null) ? $input[$key] : '';
    }

    /**
     * Keep the diagnostic order. A copied contract example should name the offending
     * field before the filesystem identifier checks run (0594 §5).
     *
     * @param array<string, mixed> $input
     */
    private function inputError(array $input, string $kind, string $plugin, string $name): ?string
    {
        if (!isset($this->generadores[$kind]) && $kind !== self::PAGE) {
            return "unknown artifact «{$kind}» — valid: " . implode(', ', $this->kinds());
        }
        $form = self::placeholder($input);
        if ($form !== null) {
            return $form;
        }
        $identifier = '/' . self::IDENTIFIER . '/';
        if (preg_match($identifier, $plugin) !== 1 || preg_match($identifier, $name) !== 1) {
            return '«plugin» and «name» must match ' . self::IDENTIFIER . ' — no slashes, no dots';
        }

        // Creating a plugin requires both positionals to agree. Repeat the argument the
        // scope gate has already judged so the corrective call stays inside the grant (0496).
        return $kind === 'plugin' && $plugin !== $name
            ? "for 'plugin' both arguments name the same artifact — call: make plugin {$plugin} {$plugin}" : null;
    }

    /** @param array<string, mixed> $input */
    private static function placeholder(array $input): ?string
    {
        foreach (['plugin', 'name', 'entity', 'route', 'path', 'fields', 'columns', 'public_when', 'operation'] as $argument) {
            $given = self::argument($input, $argument);
            if (preg_match('/<[^<>\s]+>/', $given, $form) === 1 || $given === 'domain:verb') {
                $shown = $form[0] ?? $given;

                return "«{$given}» is the form the contract shows for «{$argument}», not a value: write the name itself where «{$shown}» is";
            }
        }

        return null;
    }

    /**
     * Resolve what the route will serve before any generation or write (0567).
     *
     * @param array<string, mixed> $input
     *
     * @return MakeResult
     */
    private function routed(array $input, string $kind, string $root, string $plugin, string $name): array
    {
        $typed = $input['route'] ?? self::argument($input, 'path');
        try {
            $route = \is_string($typed) && trim($typed) !== '' ? Surface::route($typed) : null;
        } catch (\InvalidArgumentException $e) {
            return $this->falla($e->getMessage());
        }
        if ($kind === self::PAGE) {
            return $this->page($input, $root, $plugin, $name, $route);
        }
        if ($kind === 'controller') {
            $screen = strtolower(str_replace('Controller', '', $name));

            return $this->controller($input, $root, $plugin, $name, $screen, $route ?? '/' . $screen);
        }

        $table = self::argument($input, 'table');
        $input['route'] = $route ?? '/' . ($table !== '' ? $table : strtolower($name) . 's');

        return $this->dataRoute($input, $kind, $root, $plugin, $name);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return MakeResult
     */
    private function controller(array $input, string $root, string $plugin, string $name, string $screen, string $route): array
    {
        $returns = $input['returns'] ?? null;
        if ($returns === null || $returns === '') {
            $verb = self::argument($input, 'method');
            $page = 'returns=page for a page a visitor reads — it is declared as a screen, with the house\'s look and no HTML of yours — or ';

            return $this->falla("«{$name}» would serve {$verb} {$route}, and `make` does not know what that route returns. Say it: "
                . ($verb === 'GET' ? $page : '') . 'returns=data for an API.') + ['surface' => Surface::undeclared($route, $verb)];
        }
        if (!\in_array($returns, Surface::RETURNS, true)) {
            return $this->falla('«returns» is page or data');
        }
        if ($returns === 'page') {
            $state = ($this->surface)($root);
            $prerequisite = self::prerequisite($state);

            return $prerequisite === null
                ? $this->page($input, $root, $plugin, $screen, $route, $state)
                : $this->pageController(['route' => $route, 'path' => $route] + $input, $root, $plugin, $name, $screen, $state, $prerequisite);
        }

        $input['route'] = $input['path'] = $route;

        return $this->dataRoute($input, 'controller', $root, $plugin, $name);
    }

    /**
     * A page for a house that booted and offers no `screen:declare`: see {@see PageController}. The surface is still
     * a page nobody declared, and the prerequisite still says how this house gets its screens.
     *
     * @param array<string, mixed>&array{route: string}                                                                                                $input
     * @param array{booted: bool, served?: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool} $state
     * @param array{missing_operation: string, reason: string, plugin: string, config_file: string, action: string}                                    $prerequisite
     *
     * @return MakeResult
     */
    private function pageController(array $input, string $root, string $plugin, string $name, string $screen, array $state, array $prerequisite): array
    {
        $taken = $this->screenMountedAt($root, $input['route'], $state);
        if ($taken !== null) {
            return $this->falla($this->mountedRefusal($input['route'], $taken));
        }
        $made = $this->generate($input, 'controller', $this->context($input, $root, $plugin, $name), Surface::visual($input['route'], $screen, false));

        return $made['ok'] !== true ? $made : [
            'guidance' => PageController::guidance($root, $name, $input['route'], $prerequisite, $input) . "\n" . $made['guidance'],
        ] + $made + ['prerequisite' => $prerequisite];
    }

    /**
     * Screens own their paths. Only a controller gets an explicit data surface descriptor.
     *
     * @param array<string, mixed>&array{route:string} $input
     *
     * @return MakeResult
     */
    private function dataRoute(array $input, string $kind, string $root, string $plugin, string $name): array
    {
        $taken = $this->screenMountedAt($root, $input['route']);

        return $taken !== null
            ? $this->falla($this->mountedRefusal($input['route'], $taken))
            : $this->generate($input, $kind, $this->context($input, $root, $plugin, $name), $kind === 'controller' ? Surface::data($input['route'], self::argument($input, 'method')) : null);
    }

    /** @param array<string, mixed> $input */
    private function context(array $input, string $root, string $plugin, string $name): GenerationContext
    {
        // Forward only declared generator options (0460, 0591). Runtime path falls back
        // to route. Force belongs to WriteGuard alone: forwarding it to a generator
        // could duplicate an existing insertion even when the file may be overwritten.
        $options = ['fields', 'route', 'path', 'methods', 'table', 'public-when', 'flavor', 'provides',
            'requires', 'interface', 'needs', 'tool-name', 'description', 'operation', 'reads', 'entity',
            'dsn', 'public-reads', 'returns', 'method'];
        $values = array_map(
            static fn (string $key): mixed => $input[str_replace('-', '_', $key)] ?? ($key === 'path' ? ($input['route'] ?? null) : null),
            $options
        );

        return new GenerationContext($plugin, $name, array_combine($options, $values), $root);
    }

    /**
     * Validate all writes before touching the first file. A dry run still computes the
     * complete file plan, but performs neither the boot check nor the verification.
     *
     * @param array<string, mixed>            $input
     * @param array<string, bool|string>|null $surface
     *
     * @return MakeResult
     */
    private function generate(array $input, string $kind, GenerationContext $context, ?array $surface = null): array
    {
        $dry = ($input['dry_run'] ?? false) === true;
        $guard = new WriteGuard();

        try {
            $result = $this->generadores[$kind]->generate($context);
            if (!$dry) {
                foreach ($result->files as $file) {
                    // Preserve the generator's promise of an idempotent merge into an existing plugin.
                    $guard->assertWritable($file->path, ($input['force'] ?? false) === true, $file->merge, $file->generated);
                }
            }
        } catch (\Throwable $e) {
            return $this->falla($e->getMessage());
        }

        $files = array_map(static fn (PlannedFile $file): array => [
            'path' => $file->path,
            'action' => self::action($file, $dry),
        ], $result->files);
        $boot = $dry ? ['refused' => null, 'said' => []] : $this->write($context->root, $result->files, $guard);
        if ($boot['refused'] !== null) {
            $action = isset($boot['said']['rolled_back']) ? 'rolled-back' : 'unwritten';

            return array_replace($this->falla($boot['refused']), [
                'files' => array_map(static fn (array $file): array => ['path' => $file['path'], 'action' => $action], $files),
            ]) + $boot['said'];
        }

        return $this->report($kind, $context, $result, $files, $boot['said'], $surface, $dry, ($input['no_verify'] ?? false) === true);
    }

    /** Distinguish merging into an existing file from overwriting it. */
    private static function action(PlannedFile $file, bool $dry): string
    {
        return match (true) {
            $dry => 'would-create',
            !is_file($file->path) => 'created',
            $file->merge => 'merged',
            $file->generated => 'regenerated',
            default => 'overwritten',
        };
    }

    /**
     * The witness sees every byte before committing the plan (0527). Keep the direct
     * writer for hosts without a witness and for files outside the copyable root.
     *
     * @param list<PlannedFile> $files
     *
     * @return array{refused: ?string, said: array<string, mixed>}
     */
    private function write(string $root, array $files, WriteGuard $guard): array
    {
        $commit = static function () use ($files, $guard): void {
            foreach ($files as $file) {
                $guard->write($file->path, $file->contents);
            }
        };
        $bytes = $this->houseRelative($root, $files);
        $witness = $bytes === null ? null : ($this->witnessFor)($root);
        if ($witness !== null) {
            return $witness->writeIfItBoots($bytes, $commit);
        }
        $commit();

        return ['refused' => null, 'said' => []];
    }

    /**
     * Shape verification must use the generator's own flavor. A failed shape check
     * takes back newly created files only. A missing postcondition leaves valid files
     * in place with their guidance, so that the caller can finish the wiring.
     *
     * @param list<array{path: string, action: string}> $files
     * @param array<string, mixed>                      $said
     * @param array<string, bool|string>|null           $surface
     *
     * @return MakeResult
     */
    private function report(
        string $kind,
        GenerationContext $context,
        GenerationResult $result,
        array $files,
        array $said,
        ?array $surface,
        bool $dry,
        bool $skip,
    ): array {
        $check = !$dry && !$skip;
        $verify = $check ? $this->verifyShape($context, $result) : null;
        $ok = $verify['ok'] ?? true;
        $report = $ok && $check ? $this->postconditions($kind, $context, $result) : null;
        $warning = $this->warning($kind, $result, $dry, $ok);

        return array_replace([
            'ok' => $ok && ($report?->ok() ?? true),
            'files' => $ok ? $files : $this->rollback($files),
            'verify' => $verify,
            'guidance' => $ok ? $result->guidance : null,
        ] + $said, $this->details($warning, $surface, $report));
    }

    /** @return array{ok: bool, output: string}|null */
    private function verifyShape(GenerationContext $context, GenerationResult $result): ?array
    {
        return $result->verifyKind !== null && $result->verifyTarget !== null
            ? (new VerifyRunner())->run($result->verifyKind, $result->verifyTarget, $context->root, $result->flavor) : null;
    }

    /** Inspect promised consequences on disk only for generators which declare them. */
    private function postconditions(string $kind, GenerationContext $context, GenerationResult $result): ?PostconditionReport
    {
        return \in_array($kind, ['crud', 'schema-crud', 'entity', 'resource', 'operation', 'migration', 'form'], true)
            ? (new PostconditionVerifier())->verify($kind, $context, $result->flavor ?? Flavor::Runtime) : null;
    }

    /** @return array{code: string, file: string, sha256: string, message: string}|null */
    private function warning(string $kind, GenerationResult $result, bool $dry, bool $ok): ?array
    {
        return !$dry && $ok && $kind === 'test' && isset($result->files[0])
            ? TestGenerator::warning($result->files[0], $result->files[0]->path) : null;
    }

    /**
     * @param array{code: string, file: string, sha256: string, message: string}|null $warning
     * @param array<string, bool|string>|null                                         $surface
     *
     * @return array<string, mixed>
     */
    private function details(?array $warning, ?array $surface, ?PostconditionReport $report): array
    {
        return [
            ...($warning === null ? [] : ['generated_test_warning' => $warning]),
            ...($surface === null ? [] : ['surface' => $surface]),
            ...($report === null ? [] : ['postconditions' => $report->toArray()]),
            ...($report?->ok() === false ? ['incomplete' => true] : []),
        ];
    }

    /**
     * A failed shape check may remove only new files. Report each rollback accurately,
     * even when a path appears in more than one entry of the plan.
     *
     * @param list<array{path: string, action: string}> $files
     *
     * @return list<array{path: string, action: string}>
     */
    private function rollback(array $files): array
    {
        $removed = [];
        foreach ($files as $file) {
            if ($file['action'] === 'created' && is_file($file['path'])) {
                unlink($file['path']);
                $removed[$file['path']] = true;
            }
        }

        return array_map(static fn (array $file): array => isset($removed[$file['path']])
            ? ['path' => $file['path'], 'action' => 'rolled-back'] : $file, $files);
    }

    /**
     * A page a visitor reads (greenhouse decisions/0567 §3, slice BV-2): `make` scaffolds what is its own — the
     * public entity, when `fields` are given — and answers with the surface in fields and the exact next call,
     * `screen:declare … route=…`. It writes no controller and declares no screen: see {@see Surface}.
     *
     * @param array<string, mixed>                                                                                                                          $input
     * @param null|array{booted: bool, served?: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool} $state what the house already answered
     *
     * @return MakeResult
     */
    private function page(array $input, string $root, string $plugin, string $screen, ?string $route, ?array $state = null): array
    {
        $entity = trim(self::argument($input, 'entity'));
        try {
            $route = $this->pageRoute($screen, $route, $entity);
        } catch (\InvalidArgumentException $e) {
            return $this->falla($e->getMessage());
        }
        $state ??= ($this->surface)($root);
        $taken = $this->screenMountedAt($root, $route, $state);
        if ($taken !== null && $taken !== $screen) {
            return $this->falla($this->mountedRefusal($route, $taken));
        }
        $columns = array_values(array_filter(
            array_map('trim', explode(',', self::argument($input, 'columns'))),
            static fn (string $column): bool => $column !== '',
        ));
        $fields = self::argument($input, 'fields');
        if (trim($fields) !== '') {
            try {
                $columns = $this->pageColumns($fields, $entity, trim(self::argument($input, 'public_when')), $columns, $plugin, $screen, $route);
            } catch (\Throwable $e) {
                return $this->falla($e->getMessage());
            }
            $made = $this->handle(['what' => 'entity', 'name' => $entity] + array_intersect_key($input, array_flip(
                ['plugin', 'fields', 'table', 'public_when', 'flavor', 'dry_run', 'no_verify', 'force'],
            )));
            if ($made['ok'] !== true) {
                return $made;
            }
        } else {
            $error = $this->existingEntity($root, $plugin, $entity, $columns, $screen, $route);
            if ($error !== null) {
                return $this->falla($error);
            }
            $made = ['ok' => true, 'files' => [], 'verify' => null];
        }
        $next = Surface::next($screen, $route, $plugin, $entity, $columns);

        $prerequisite = self::prerequisite($state);

        return ['guidance' => Surface::pageGuidance($screen, $route, $next['operation'], $prerequisite, $plugin)]
            + $made
            + ['surface' => Surface::visual($route, $screen, $taken === $screen)]
            + ($prerequisite === null ? [] : ['prerequisite' => $prerequisite])
            + ['next' => $next];
    }

    /**
     * A failed boot says nothing about whether a house offers the declaration command.
     *
     * @param array{booted: bool, commands: list<string>, livePluginAvailable: bool} $state
     *
     * @return array{missing_operation: string, reason: string, plugin: string, config_file: string, action: string}|null
     */
    private static function prerequisite(array $state): ?array
    {
        return $state['booted'] && !\in_array('screen:declare', $state['commands'], true)
            ? Surface::screenPrerequisite($state['livePluginAvailable']) : null;
    }

    /** Check the screen, then the required route and the underlying entity name. */
    private function pageRoute(string $screen, ?string $route, string $entity): string
    {
        return match (true) {
            preg_match('/\A[a-z][a-z0-9]*\z/', $screen) !== 1 => throw new \InvalidArgumentException(
                "a page is named like its screen: lowercase letters and digits, starting with a letter — «{$screen}» is not",
            ),
            $route === null => throw new \InvalidArgumentException('a page needs a route: route=/' . $screen),
            preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $entity) !== 1 => throw new \InvalidArgumentException(
                'a page needs «entity»: the entity whose public rows it lists, e.g. entity=<Entity>',
            ),
            default => $route,
        };
    }

    /**
     * Validate the visibility predicate and columns before asking the entity generator
     * to write anything. Without explicit columns, show every non-boolean field in order.
     *
     * @param list<string> $columns
     *
     * @return list<string>
     */
    private function pageColumns(string $fields, string $entity, string $publicWhen, array $columns, string $plugin, string $screen, string $route): array
    {
        $kinds = array_column((new FieldParser())->parse($fields, false), 'phpType', 'name');
        if ($publicWhen === '') {
            throw new \InvalidArgumentException(
                "a page needs «public_when»: the bool field of {$entity} that decides a row is public — a page shows only those rows. "
                . PageController::withoutPublicWhenGuidance($plugin, $screen, $route),
            );
        }
        if (($kinds[$publicWhen] ?? null) !== 'bool') {
            $boolFields = array_keys($kinds, 'bool', true);
            $fallback = $boolFields === [] ? '. ' . PageController::withoutPublicWhenGuidance($plugin, $screen, $route) : '';

            throw new \InvalidArgumentException(
                "«{$publicWhen}» is not a bool field of {$entity}; its bool fields are: "
                . ($boolFields !== [] ? implode(', ', $boolFields) : 'none')
                . $fallback,
            );
        }
        foreach ($columns as $column) {
            if (!isset($kinds[$column])) {
                throw new \InvalidArgumentException("«{$column}» is not a field of {$entity}; its fields are: " . implode(', ', array_keys($kinds)));
            }
        }

        return $columns ?: (array_keys(array_diff($kinds, ['bool']))
            ?: throw new \InvalidArgumentException("a page needs «columns»: {$entity} has no field to show besides its bools"));
    }

    /** @param list<string> $columns */
    private function existingEntity(string $root, string $plugin, string $entity, array $columns, string $screen, string $route): ?string
    {
        [, $appDir] = ComposerAutoload::primaryNamespace($root) ?? ['App', 'src'];
        $file = $root . '/' . trim($appDir, '/') . '/Plugins/' . $plugin . '/Entities/' . $entity . '.php';
        if (!is_file($file)) {
            return "plugin {$plugin} has no entity «{$entity}»: name one it has, or pass fields=… and public_when=… to scaffold it";
        }
        if ($columns === []) {
            return "a page needs «columns»: the fields of {$entity} it shows, in order, e.g. columns=\"<field>, <field>\"";
        }
        if (!str_contains((string) file_get_contents($file), 'const PUBLIC_WHEN')) {
            return "{$entity} declares no PUBLIC_WHEN, so nothing of it is public and no page can list it: "
                . 'scaffold it with public_when=<its bool field> (make what=entity … force=true), or add that constant. '
                . PageController::withoutPublicWhenGuidance($plugin, $screen, $route);
        }

        return null;
    }

    /** The screen mounted at a route in this house, or null. */
    /** @param array{served?: list<array{method: string, path: string, name: string}>}|null $state */
    private function screenMountedAt(string $root, string $route, ?array $state = null): ?string
    {
        $screens = $this->mounted !== null ? ($this->mounted)($root)
            : ServedRoutes::mountedScreensFrom(($state ?? ($this->surface)($root))['served'] ?? []);
        foreach ($screens as $mounted => $screen) {
            if (Surface::key((string) $mounted) === Surface::key($route)) {
                return $screen;
            }
        }

        return null;
    }

    private function mountedRefusal(string $route, string $screen): string
    {
        return 'GET /' . Surface::key($route) . " is where the screen «{$screen}» is mounted: one route serves one thing. Scaffold at another "
            . "route, or forget that screen first (screen:forget name={$screen}).";
    }

    /**
     * The run's files as the witness reads them — path relative to the app root → bytes — or null when one
     * falls outside the root (a legacy host's `plugins/` may): what cannot be copied cannot be booted.
     *
     * @param list<\Milpa\DevTools\Make\PlannedFile> $files
     *
     * @return null|array<string, string>
     */
    private function houseRelative(string $root, array $files): ?array
    {
        $prefix = rtrim($root, '/') . '/';
        $bytes = [];
        foreach ($files as $file) {
            if (!str_starts_with($file->path, $prefix) || \in_array('..', explode('/', $file->path), true)) {
                return null;
            }
            $bytes[substr($file->path, \strlen($prefix))] = $file->contents;
        }

        return $bytes;
    }

    /**
     * Una falla es un RESULTADO con veredicto, igual que en los átomos de sólo lectura.
     *
     * @return array{ok: bool, files: list<array{path: string, action: string}>, verify: null, guidance: null, error: string}
     */
    private function falla(string $motivo): array
    {
        return ['ok' => false, 'files' => [], 'verify' => null, 'guidance' => null, 'error' => $motivo];
    }
}
