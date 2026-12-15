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

use Milpa\DevTools\Make\ConventionDetector;
use Milpa\DevTools\Make\FieldParser;
use Milpa\DevTools\Make\FieldSpec;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\MarkerInserter;
use Milpa\DevTools\Make\Markers;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\PluginSurgeon;
use Milpa\DevTools\Make\StubLocator;
use Milpa\DevTools\Make\StubRenderer;
use Milpa\DevTools\Make\PluginRegistration;
use Milpa\DevTools\Support\ComposerAutoload;
use Milpa\DevTools\Support\DoctrineAvailability;

/**
 * Generates an entity in one of two conventions — see {@see Flavor} — auto-detected per app root by
 * {@see ConventionDetector} (override with `GenerationContext`'s `flavor` option, e.g.
 * `--flavor=runtime`), mirroring exactly how {@see ControllerGenerator} picks its convention:
 *
 * - **Legacy**: a Doctrine entity from the `--fields` DSL following the framework's conventions
 *   (strict types, id + uuid via {@see \Milpa\Support\UuidGenerator}, typed accessors,
 *   enum-as-string columns, ManyToOne relations). `doctrine/orm` is an optional dependency of
 *   `milpa/devtools` (see `composer.json`'s `suggest`) — this is the only path that needs it, and
 *   {@see generate()} fails fast with {@see DoctrineAvailability::MESSAGE} when it is not installed,
 *   instead of emitting a file the host cannot actually use.
 * - **Runtime**: a plain `final readonly class` implementing `milpa/data`'s
 *   `Milpa\Data\EntityInterface` (`id()`/`toArray()`/`fromArray()`, no Doctrine attributes) — the
 *   `milpa/runtime` + skeleton convention. An orphaned entity class has nothing to persist it, so
 *   this path ALSO wires a booting plugin whose `boot()` builds the entity's repository from the
 *   app's `storage` config via `Milpa\Data\RepositoryFactory` (driver `file|sqlite|mysql|memory` —
 *   the backend is one config line; defaults to a JSON file under `var/` so zero config still
 *   persists) and registers it into the DI container — a minimal `PluginInterface` implementation
 *   is generated alongside the entity when the target plugin area doesn't exist yet, and an
 *   EXISTING plugin gets the registration MATERIALIZED into it — marker anchor first, structural
 *   splice second — see {@see self::wireRepository()}; only a file that cannot be parsed falls
 *   back to guidance, naming the reason.
 */
final class EntityGenerator implements GeneratorInterface
{
    /**
     * How an operation reaches the repository: said beside the container's id, because `run()` has no container
     * to ask and a real resident wrote one against the interface (greenhouse evidence/1154).
     */
    private const REACHED_BY_AN_OPERATION = ' An operation of this plugin does not ask the container for it: its run() receives it — make what=operation hands it. RepositoryInterface::find($id) indexes strictly by $this->id — keep every operation over this entity consistent on the same identifier key.';

    /**
     * Generic scalar field names that commonly duplicate the built-in `$id` key (greenhouse evidence/1287).
     */
    public const CANDIDATE_KEY_FIELDS = ['numero', 'number', 'num', 'codigo', 'code', 'clave', 'key', 'slug', 'sku', 'folio', 'ref', 'referencia', 'identificador', 'identifier'];

    private StubLocator $stubs;

    /**
     * @param bool|null $doctrineAvailable override for testing; `null` (the default) auto-detects via
     *                                     {@see DoctrineAvailability::isAvailable()} — checked LAZILY,
     *                                     only inside {@see generateLegacy()}, so a bare
     *                                     `new EntityGenerator()` used for the RUNTIME path never
     *                                     triggers Doctrine autoloading (mirrors the guarantee
     *                                     {@see ControllerGenerator}'s runtime path already has).
     */
    public function __construct(
        private readonly FieldParser $parser = new FieldParser(),
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly ?bool $doctrineAvailable = null,
        private readonly MarkerInserter $markers = new MarkerInserter(),
        private readonly PluginSurgeon $surgeon = new PluginSurgeon(),
        private readonly StubLocator $locator = new StubLocator(),
    ) {
        $this->stubs = $this->locator;
    }

    /** The `<what>` token this generator answers to: `'entity'`. */
    public function name(): string
    {
        return 'entity';
    }

    /** Renders the entity (+ repository wiring for runtime) per the detected/overridden {@see Flavor}. */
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

    /**
     * Parses `--fields`, renders the Doctrine entity class, and returns it paired with its `entity`
     * verify target.
     *
     * @throws \RuntimeException When `doctrine/orm` is not installed (see {@see DoctrineAvailability}).
     */
    private function generateLegacy(GenerationContext $context): GenerationResult
    {
        if (!($this->doctrineAvailable ?? DoctrineAvailability::isAvailable())) {
            throw new \RuntimeException(DoctrineAvailability::MESSAGE);
        }

        $fields = $this->parser->parse($context->option('fields') ?? '');
        $namespace = 'Milpa\\Plugins\\' . $context->plugin . '\\Entities';
        $table = $context->option('table') ?? strtolower($context->name) . 's';

        $props = [];
        $methods = [];
        $uses = [];
        foreach ($fields as $field) {
            if (\in_array(strtolower($field->name), ['id', 'uuid'], true)) {
                throw new \InvalidArgumentException(
                    "field '{$field->name}' collides with the entity stub's built-in \${$field->name} — choose a different name",
                );
            }
            $props[] = $this->property($field);
            $methods[] = $this->accessors($field);
            $useLine = $this->useLine($field, $context->plugin);
            if ($useLine !== null) {
                $uses[$useLine] = true;
            }
        }

        $contents = $this->renderer->render($this->stubs->path('entity.php.stub'), [
            'namespace' => $namespace,
            'class' => $context->name,
            'table' => $table,
            'uses' => $uses === [] ? '' : implode("\n", array_keys($uses)) . "\n",
            // each block already carries a trailing blank-line separator; collapse the final one so
            // the template's own blank line (before __construct / the class closing brace) is the
            // only one left — otherwise PSR-12 "no double blank line" gets violated.
            'properties' => rtrim(implode('', $props), "\n") . "\n",
            'methods' => rtrim(implode('', $methods), "\n") . "\n",
        ]);

        $path = $context->root . '/plugins/' . $context->plugin . '/Entities/' . $context->name . '.php';

        return new GenerationResult(
            files: [new PlannedFile($path, $contents)],
            verifyKind: 'entity',
            verifyTarget: $namespace . '\\' . $context->name,
            flavor: Flavor::Legacy,
        );
    }

    /**
     * The entity's own declaration of which rows are public — or nothing, when none was declared.
     *
     * ONE DECLARATION, TWO READERS (greenhouse decisions/0462). `--public-when` used to shape only the
     * generated controller. Written on the ENTITY, it is what the controller's read and a live screen
     * bound to this entity both ask — so the visibility cannot be honoured by one and forgotten by the
     * other, and an entity that never declared one cannot be bound to a public page at all.
     *
     * Validated by the crud generator before any file is planned; here it is only written.
     */
    private static function publicWhenDeclaration(?string $field): string
    {
        $field = $field === null ? '' : trim($field);
        if ($field === '') {
            return '';
        }

        return "    /** The bool field that decides a row is public — read by this entity's controller and by any screen bound to it. */\n"
            . "    public const PUBLIC_WHEN = '" . $field . "';\n\n";
    }

    /**
     * Parses `--fields`, renders the plain `Milpa\Data\EntityInterface` entity class (+ repository
     * wiring), and returns it paired with its `entity` verify target.
     *
     * @throws \InvalidArgumentException When a field is named `id` (collides with the stub's
     *                                   built-in `$id`), or is a `belongsTo` relation — the refusal
     *                                   leads with the supported plain scalar id field because
     *                                   `milpa/data` cannot express relations, then names the legacy
     *                                   Doctrine alternative.
     */
    private function generateRuntime(GenerationContext $context): GenerationResult
    {
        $fields = $this->parser->parse($context->option('fields') ?? '', supportsRelations: false);
        [$appNamespace, $appDir] = ComposerAutoload::primaryNamespace($context->root) ?? ['App', 'src'];
        $appDir = trim($appDir, '/');

        $entityNamespace = $appNamespace . '\\Plugins\\' . $context->plugin . '\\Entities';
        $entityPath = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin
            . '/Entities/' . $context->name . '.php';

        // `$id` is always the first constructor param, mirroring milpa/data's own `Post`-shaped
        // fixture (`Milpa\Data\Tests\Fixtures\TestEntity`) — every array is seeded with the `id`
        // line so an empty `--fields` DSL still renders a valid (if minimal) entity, with no
        // dangling blank line to reconcile (see StubRenderer's plain str_replace semantics).
        $ctorLines = ['        public int|string|null $id,'];
        $ctorArrayDocs = [];
        $toArrayLines = ["            'id' => \$this->id,"];
        $fromArrayPrelude = ["        \$rawId = \$row['id'] ?? null;"];
        $fromArrayLines = ['            id: is_int($rawId) || is_string($rawId) ? $rawId : null,'];
        $uses = [];

        foreach ($fields as $field) {
            if (strtolower($field->name) === 'id') {
                throw new \InvalidArgumentException(
                    "field '{$field->name}' collides with the entity stub's built-in \${$field->name} — choose a different name",
                );
            }

            $rawVar = '$raw' . ucfirst($field->name);

            if ($field->kind === 'enum') {
                $enum = (string) $field->target;
                $uses[] = 'use ' . $appNamespace . '\\Plugins\\' . $context->plugin . '\\Enums\\' . $enum . ';';
                $type = ($field->nullable ? '?' : '') . $enum;

                $ctorLines[] = "        public {$type} \${$field->name},";
                $toArrayLines[] = $field->nullable
                    ? "            '{$field->name}' => \$this->{$field->name}?->value,"
                    : "            '{$field->name}' => \$this->{$field->name}->value,";
                $fromArrayPrelude[] = $field->nullable
                    ? "        {$rawVar} = \$row['{$field->name}'] ?? null;"
                    : "        {$rawVar} = \$row['{$field->name}'] ?? '';";
                $fromArrayLines[] = $field->nullable
                    ? "            {$field->name}: is_string({$rawVar}) ? {$enum}::from({$rawVar}) : null,"
                    : "            {$field->name}: {$enum}::from(is_string({$rawVar}) ? {$rawVar} : ''),";

                continue;
            }

            $phpType = $this->phpType($field);
            $type = ($field->nullable ? '?' : '') . $phpType;
            $ctorLines[] = "        public {$type} \${$field->name},";

            if ($phpType === 'array') {
                $ctorArrayDocs[] = '     * @param array<mixed>' . ($field->nullable ? '|null' : '') . ' $' . $field->name;
            }

            if ($phpType === 'DateTime') {
                $uses[] = 'use DateTime;';
                $toArrayLines[] = $field->nullable
                    ? "            '{$field->name}' => \$this->{$field->name}?->format(DATE_ATOM),"
                    : "            '{$field->name}' => \$this->{$field->name}->format(DATE_ATOM),";
                $fromArrayPrelude[] = $field->nullable
                    ? "        {$rawVar} = \$row['{$field->name}'] ?? null;"
                    : "        {$rawVar} = \$row['{$field->name}'] ?? 'now';";
                $fromArrayLines[] = $field->nullable
                    ? "            {$field->name}: is_string({$rawVar}) ? new DateTime({$rawVar}) : null,"
                    : "            {$field->name}: new DateTime(is_string({$rawVar}) ? {$rawVar} : 'now'),";

                continue;
            }

            $toArrayLines[] = "            '{$field->name}' => \$this->{$field->name},";
            [$preludeLine, $argLine] = $this->runtimeFromArrayScalar($field, $phpType, $rawVar);
            $fromArrayPrelude[] = $preludeLine;
            $fromArrayLines[] = $argLine;
        }

        $ctorDoc = $ctorArrayDocs === []
            ? ''
            : "    /**\n" . implode("\n", $ctorArrayDocs) . "\n     */\n";
        $withMethods = $this->runtimeWithMethods($fields);

        $keyWarning = self::duplicateKeyWarning($context->name, $fields);
        $contents = $this->renderer->render($this->stubs->path('entity.runtime.php.stub'), [
            'namespace' => $entityNamespace,
            'class' => $context->name,
            'uses' => $uses === [] ? '' : implode("\n", array_unique($uses)) . "\n",
            'ctorDoc' => $ctorDoc,
            'ctorParams' => implode("\n", $ctorLines),
            'withMethods' => $withMethods,
            'toArrayEntries' => implode("\n", $toArrayLines),
            'fromArrayPrelude' => implode("\n", $fromArrayPrelude),
            'fromArrayArgs' => implode("\n", $fromArrayLines),
            'publicWhen' => self::publicWhenDeclaration($context->option('public-when')),
            'keyWarning' => $keyWarning === null ? '' : "\n *\n * {$keyWarning}",
        ]);

        $files = [new PlannedFile($entityPath, $contents)];

        // Materialise every enum a field DECLARED its cases for, so the entity's reference resolves to
        // a real class with known cases — no dangling reference, no guessing (greenhouse: the house
        // must not leave a reference it can make). Only when absent: an existing enum is the author's.
        foreach ($fields as $field) {
            if ($field->kind !== 'enum' || $field->cases === []) {
                continue;
            }
            $enumFile = EnumGenerator::plannedFile($context->root, $context->plugin, (string) $field->target, $field->cases);
            if (! file_exists($enumFile->path)) {
                $files[] = $enumFile;
            }
        }

        ['file' => $pluginFile, 'guidance' => $guidance] = $this->wireRepository(
            $context,
            $appNamespace,
            $appDir,
            $entityNamespace,
        );
        if ($pluginFile !== null) {
            $files[] = $pluginFile;
        }

        return new GenerationResult(
            files: $files,
            verifyKind: 'entity',
            verifyTarget: $entityNamespace . '\\' . $context->name,
            flavor: Flavor::Runtime,
            guidance: $keyWarning === null ? $guidance : $guidance . ' ' . $keyWarning,
        );
    }

    /**
     * Type-narrowed, backward-compatible `fromArray()` prelude + named argument for a scalar or json field.
     *
     * Every `$row[...]` lookup uses `??` so rows persisted before a schema evolution load cleanly and
     * every expression satisfies PHPStan Level 8 without unsafe mixed casts.
     *
     * @return array{0: string, 1: string}
     */
    private function runtimeFromArrayScalar(FieldSpec $field, string $phpType, string $rawVar): array
    {
        $name = $field->name;
        if ($field->nullable) {
            $prelude = "        {$rawVar} = \$row['{$name}'] ?? null;";
            $expr = match ($phpType) {
                'int' => "is_numeric({$rawVar}) ? (int) {$rawVar} : null",
                'float' => "is_numeric({$rawVar}) ? (float) {$rawVar} : null",
                'bool' => "{$rawVar} === null ? null : (bool) {$rawVar}",
                'array' => "is_array({$rawVar}) ? {$rawVar} : null",
                default => "is_scalar({$rawVar}) ? (string) {$rawVar} : null",
            };

            return [$prelude, "            {$name}: {$expr},"];
        }

        return match ($phpType) {
            'int' => [
                "        {$rawVar} = \$row['{$name}'] ?? 0;",
                "            {$name}: is_numeric({$rawVar}) ? (int) {$rawVar} : 0,",
            ],
            'float' => [
                "        {$rawVar} = \$row['{$name}'] ?? 0.0;",
                "            {$name}: is_numeric({$rawVar}) ? (float) {$rawVar} : 0.0,",
            ],
            'bool' => [
                "        {$rawVar} = \$row['{$name}'] ?? false;",
                "            {$name}: (bool) {$rawVar},",
            ],
            'array' => [
                "        {$rawVar} = \$row['{$name}'] ?? [];",
                "            {$name}: is_array({$rawVar}) ? {$rawVar} : [],",
            ],
            default => [
                "        {$rawVar} = \$row['{$name}'] ?? '';",
                "            {$name}: is_scalar({$rawVar}) ? (string) {$rawVar} : '',",
            ],
        };
    }

    /**
     * Immutable `with<Field>()` wither methods using PHP named arguments so operations never clone
     * entities positionally (OCP-safe when new fields are added later).
     *
     * @param list<FieldSpec> $fields
     */
    private function runtimeWithMethods(array $fields): string
    {
        if ($fields === [] || \count($fields) > 8) {
            return '';
        }

        $blocks = [];
        foreach ($fields as $target) {
            $studly = ucfirst($target->name);
            $paramType = $target->kind === 'enum'
                ? ($target->nullable ? '?' : '') . (string) $target->target
                : ($target->nullable ? '?' : '') . $this->phpType($target);
            $doc = $target->kind !== 'enum' && $this->phpType($target) === 'array'
                ? "    /** @param array<mixed>" . ($target->nullable ? '|null' : '') . " \${$target->name} */\n"
                : '';

            $args = ['            id: $this->id,'];
            foreach ($fields as $field) {
                $args[] = $field->name === $target->name
                    ? "            {$field->name}: \${$field->name},"
                    : "            {$field->name}: \$this->{$field->name},";
            }

            $blocks[] = $doc
                . "    public function with{$studly}({$paramType} \${$target->name}): self\n"
                . "    {\n"
                . "        return new self(\n"
                . implode("\n", $args) . "\n"
                . "        );\n"
                . "    }\n";
        }

        return "\n" . implode("\n", $blocks);
    }

    /**
     * Warn when a runtime entity declares a caller-supplied key field alongside built-in `$id` (greenhouse evidence/1287).
     *
     * @param list<FieldSpec> $fields
     */
    public static function duplicateKeyWarning(string $entityName, array $fields): ?string
    {
        foreach ($fields as $field) {
            if ($field->kind === 'scalar' && \in_array(strtolower($field->name), self::CANDIDATE_KEY_FIELDS, true)) {
                return \sprintf(
                    'WARNING: %s already has built-in $id (indexed by RepositoryInterface::find($id)) alongside $%s. '
                    . 'When callers identify rows by $%s, pass $%s as $id in new %s($%s, ...) (NOT null) so every sibling operation finds rows directly with find($id).',
                    $entityName,
                    $field->name,
                    $field->name,
                    $field->name,
                    $entityName,
                    $field->name,
                );
            }
        }

        return null;
    }

    /**
     * Decides how the generated entity reaches a booting repository — the load-bearing part of the
     * runtime path, since an orphaned entity class has nothing to persist it (see the class
     * docblock). Mirrors {@see ControllerGenerator::wireRoute()} exactly, one concern swapped for
     * the other (route registration -> repository registration):
     *
     * - No `PluginInterface` plugin exists yet at the target area's conventional path
     *   (`{appDir}/Plugins/{plugin}/{plugin}.php`) -> generate a minimal one whose `boot()` reads
     *   the app's `storage` config (the runtime `Config` bag, defaulting to
     *   `['driver' => 'file', 'path' => $root . '/var/<table>.json']` so zero config still
     *   persists) and registers `RepositoryFactory::fromConfig($storage, Entity::class)` into the
     *   DI container under the id `Entity::class . 'Repository'`, plus guidance to register the
     *   new plugin class in `config/plugins.php`.
     * - One already exists -> the registration is MATERIALIZED into it: at the `// {coa:services}`
     *   anchor when the file carries one (see {@see \Milpa\DevTools\Make\MarkerInserter}), otherwise
     *   spliced structurally into `boot()` — or `boot()` is added — via
     *   {@see \Milpa\DevTools\Make\PluginSurgeon}, the planned file marked
     *   {@see \Milpa\DevTools\Make\PlannedFile::$merge}. A registration already present is reported
     *   as already wired. Only a file the surgeon refuses (unparseable, no class) falls back to
     *   guidance NAMING the file and the reason — prose for a wiring this generator knows is a
     *   defect the postcondition layer reports as `incomplete`, not a courtesy.
     *
     * Existence is checked on the FILESYSTEM only (`is_file()`), not via reflection/autoloading —
     * safe to call from a `--dry-run` before anything is installed/autoloadable, and consistent
     * with {@see ControllerGenerator::wireRoute()}.
     *
     * @return array{file: ?PlannedFile, guidance: string}
     */
    private function wireRepository(
        GenerationContext $context,
        string $appNamespace,
        string $appDir,
        string $entityNamespace,
    ): array {
        $table = $context->option('table') ?? strtolower($context->name) . 's';

        $pluginNamespace = $appNamespace . '\\Plugins\\' . $context->plugin;
        $pluginPath = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/' . $context->plugin . '.php';
        $pluginFqcn = $pluginNamespace . '\\' . $context->plugin;
        $repositoryId = "{$context->name}::class . 'Repository'";

        if (is_file($pluginPath)) {
            $existing = (string) file_get_contents($pluginPath);

            // Idempotent by postcondition: the needle is the same one PostconditionVerifier checks,
            // so "already wired" here and "consequence found" there can never disagree.
            if (str_contains($existing, $context->name . "::class . 'Repository'")) {
                $guidance = "Already wired: {$pluginPath} already registers the {$context->name} "
                    . "repository — nothing to add. Resolve it via \$container->get({$repositoryId}).";

                return ['file' => null, 'guidance' => $guidance];
            }

            $snippet = $this->fullyQualifiedBootSnippet($entityNamespace . '\\' . $context->name, $table);

            if ($this->markers->hasMarker($existing, Markers::SERVICES)) {
                $merged = $this->markers->insertBefore($existing, Markers::SERVICES, $snippet, $context->flag('force'));
                $guidance = "Auto-wired into the existing plugin at {$pluginPath} (// {" . Markers::SERVICES
                    . "} marker found). Resolve the repository later via \$container->get({$repositoryId})." . self::REACHED_BY_AN_OPERATION;

                return ['file' => new PlannedFile($pluginPath, $merged, merge: true), 'guidance' => $guidance];
            }

            $reason = $this->surgeon->diagnose($existing);
            if ($reason === null) {
                try {
                    $merged = $this->surgeon->hasMethod($existing, 'boot')
                        ? $this->surgeon->insertIntoMethod($existing, 'boot', $snippet)
                        : $this->surgeon->appendMethod(
                            $existing,
                            $this->surgeon->wrapMethod('public function boot(): void', $snippet),
                        );
                    $guidance = "Auto-wired into the existing plugin at {$pluginPath} (no // {" . Markers::SERVICES
                        . "} marker; the registration was inserted structurally into boot()). Resolve the "
                        . "repository later via \$container->get({$repositoryId}).";

                    return ['file' => new PlannedFile($pluginPath, $merged, merge: true), 'guidance' => $guidance];
                } catch (\RuntimeException $e) {
                    $reason = $e->getMessage();
                }
            }

            // Fail closed, and NAME the file and the reason — the only remaining prose path. The
            // snippet is fully qualified so following it needs no import-block edits.
            $guidance = "A plugin already exists at {$pluginPath} but could not be auto-wired ({$reason}) — "
                . "the file is left untouched. Add this to its boot() (fully qualified, no imports needed):\n\n"
                . "{$snippet}\n\n"
                . "The backend is one config line: set storage.driver in config/app.php to file, sqlite, "
                . "mysql or memory (with its path/dsn); with no storage block the default above persists "
                . "to var/{$table}.json. Resolve the repository later via \$container->get({$repositoryId})." . self::REACHED_BY_AN_OPERATION;

            return ['file' => null, 'guidance' => $guidance];
        }

        $collidesWithPlugin = strcasecmp($context->name, $context->plugin) === 0;
        $entityRef = $collidesWithPlugin ? $context->name . 'Entity' : $context->name;
        $entityImport = $collidesWithPlugin
            ? "{$entityNamespace}\\{$context->name} as {$entityRef}"
            : "{$entityNamespace}\\{$context->name}";

        $pluginContents = $this->renderer->render($this->stubs->path('entity-plugin.runtime.php.stub'), [
            'namespace' => $pluginNamespace,
            'class' => $context->plugin,
            'entityNamespace' => $entityNamespace,
            'entityClass' => $context->name,
            'entityImport' => $entityImport,
            'entityRef' => $entityRef,
            'table' => $table,
        ]);

        $guidance = PluginRegistration::guidance($context->plugin) . " Its boot() builds the {$context->name} repository "
            . "from the app's 'storage' config via RepositoryFactory — set storage.driver in "
            . 'config/app.php to file, sqlite, mysql or memory (with its path/dsn); with no storage '
            . "block it defaults to a JSON file at var/{$table}.json. Resolve it later via "
            . "\$container->get({$repositoryId}).";

        return ['file' => new PlannedFile($pluginPath, $pluginContents), 'guidance' => $guidance];
    }

    /**
     * The repository registration `boot()` snippet with every class reference fully qualified
     * (`\Fqcn::class` inline), so splicing it — at a marker or structurally — never has to touch or
     * even inspect the target file's import block: a second, riskier anchor this deterministic
     * insertion deliberately avoids needing (same rationale as {@see CrudGenerator}'s splice). Built
     * through RepositoryFactory so the backend stays the app's `storage` config decision.
     */
    private function fullyQualifiedBootSnippet(string $entityFqcn, string $table): string
    {
        return "\$storage = \$this->container->get(\\Milpa\\Runtime\\Config::class)->get('storage', [\n"
            . "    'driver' => 'file',\n"
            . "    'path' => (new \\Milpa\\Runtime\\Support\\RootResolver())->resolve() . '/var/{$table}.json',\n"
            . "]);\n"
            . "\\assert(\\is_array(\$storage));\n"
            . "\n"
            . "\$this->container->registerService(\n"
            . "    \\{$entityFqcn}::class . 'Repository',\n"
            . "    \\Milpa\\Data\\RepositoryFactory::fromConfig(\$storage, \\{$entityFqcn}::class),\n"
            . ');';
    }

    private function property(FieldSpec $field): string
    {
        $default = $field->nullable ? ' = null' : '';
        $phpType = ($field->nullable ? '?' : '') . $this->phpType($field);

        if ($field->kind === 'belongsTo') {
            return $this->renderer->render($this->stubs->path('entity-manytoone.stub'), [
                'target' => (string) $field->target,
                'name' => $field->name,
                'nullableBool' => $field->nullable ? 'true' : 'false',
                'phpType' => $phpType,
                'default' => $default,
            ]);
        }

        if ($field->kind === 'enum') {
            // The column/property always stores the enum's scalar backing value (string), not the
            // enum type itself — $field->phpType holds the *enum class name* here (see FieldParser),
            // so the property type is built explicitly rather than reusing the generic $phpType above.
            $lengthArg = isset($field->modifiers['length']) ? ', length: ' . $field->modifiers['length'] : '';
            $nullableArg = $field->nullable ? ', nullable: true' : '';
            $enumPhpType = ($field->nullable ? '?' : '') . 'string';

            return $this->renderer->render($this->stubs->path('entity-enum.stub'), [
                'lengthArg' => $lengthArg,
                'nullableArg' => $nullableArg,
                'phpType' => $enumPhpType,
                'name' => $field->name,
                'default' => $default,
            ]);
        }

        return $this->renderer->render($this->stubs->path('entity-scalar.stub'), [
            'column' => $this->columnArgs($field),
            'phpType' => $phpType,
            'name' => $field->name,
            'default' => $default,
            'varDoc' => $this->varDoc($field),
        ]);
    }

    private function columnArgs(FieldSpec $field): string
    {
        $args = ["type: '{$field->columnType}'"];
        if (isset($field->modifiers['length'])) {
            $args[] = 'length: ' . $field->modifiers['length'];
        }
        if (isset($field->modifiers['precision'])) {
            $args[] = 'precision: ' . $field->modifiers['precision'];
            $args[] = 'scale: ' . $field->modifiers['scale'];
        }
        if ($field->nullable) {
            $args[] = 'nullable: true';
        }

        return implode(', ', $args);
    }

    private function accessors(FieldSpec $field): string
    {
        $studly = ucfirst($field->name);
        $var = '$this->' . $field->name;

        if ($field->kind === 'enum') {
            $enum = (string) $field->target;
            $getterType = ($field->nullable ? '?' : '') . $enum;
            $get = $field->nullable
                ? "{$var} === null ? null : {$enum}::from({$var})"
                : "{$enum}::from({$var})";
            $setValue = $field->nullable ? '$value?->value' : '$value->value';

            return "    public function get{$studly}(): {$getterType}\n"
                . "    {\n"
                . "        return {$get};\n"
                . "    }\n"
                . "\n"
                . "    public function set{$studly}({$getterType} \$value): self\n"
                . "    {\n"
                . "        {$var} = {$setValue};\n"
                . "\n"
                . "        return \$this;\n"
                . "    }\n"
                . "\n";
        }

        $type = ($field->nullable ? '?' : '') . $this->phpType($field);

        // Array-typed accessors need the same `@return`/`@param` docblocks as the property's `@var`
        // (F3): PHPStan L6 flags `missingType.iterableValue` on the getter/setter independently of
        // the property, since the native `array`/`?array` type alone carries no value-type info.
        $getDoc = '';
        $setDoc = '';
        if ($this->phpType($field) === 'array') {
            $arrayType = 'array<string, mixed>' . ($field->nullable ? '|null' : '');
            $getDoc = "    /** @return {$arrayType} */\n";
            $setDoc = "    /** @param {$arrayType} \$value */\n";
        }

        return $getDoc
            . "    public function get{$studly}(): {$type}\n"
            . "    {\n"
            . "        return {$var};\n"
            . "    }\n"
            . "\n"
            . $setDoc
            . "    public function set{$studly}({$type} \$value): self\n"
            . "    {\n"
            . "        {$var} = \$value;\n"
            . "\n"
            . "        return \$this;\n"
            . "    }\n"
            . "\n";
    }

    /** Strips FieldParser's leading `\` (used for `\DateTime`) so it matches the bare `use DateTime;` import. */
    private function phpType(FieldSpec $field): string
    {
        return ltrim($field->phpType, '\\');
    }

    /**
     * Scalar `array` properties (DSL `json`) need an explicit `@var` docblock — plain `private array`
     * has no value-type info, which trips PHPStan level 6's `missingType.iterableValue`. Every other
     * scalar type is unambiguous from its native PHP type, so no docblock is emitted for those.
     */
    private function varDoc(FieldSpec $field): string
    {
        if ($this->phpType($field) !== 'array') {
            return '';
        }

        $nullSuffix = $field->nullable ? '|null' : '';

        return "    /** @var array<string, mixed>{$nullSuffix} */\n";
    }

    private function useLine(FieldSpec $field, string $plugin): ?string
    {
        // belongsTo targets always live in the same plugin's Entities/ namespace as the generated
        // entity itself, so an explicit `use` would be a same-namespace import — cs-fixer's
        // no_unused_imports flags those as dead, and rightly so: PHP resolves them automatically.
        if ($field->kind === 'enum') {
            return 'use Milpa\\Plugins\\' . $plugin . '\\Enums\\' . (string) $field->target . ';';
        }
        if ($field->kind === 'scalar' && ($field->columnType === 'datetime' || $field->columnType === 'date')) {
            return 'use DateTime;';
        }

        return null;
    }
}
