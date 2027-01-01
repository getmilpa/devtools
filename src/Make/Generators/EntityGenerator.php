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
use Milpa\DevTools\Make\PluginRegistration;
use Milpa\DevTools\Make\PluginSurgeon;
use Milpa\DevTools\Make\StubLocator;
use Milpa\DevTools\Make\StubRenderer;
use Milpa\DevTools\Make\Support\GeneratorSupport;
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

    /** Generic scalar field names that commonly duplicate the built-in `$id` key (greenhouse evidence/1287). */
    public const CANDIDATE_KEY_FIELDS = ['numero', 'number', 'num', 'codigo', 'code', 'clave', 'key', 'slug', 'sku', 'folio', 'ref', 'referencia', 'identificador', 'identifier'];

    /** Non-nullable default literals for runtime scalar `fromArray()` hydration. */
    private const SCALAR_DEFAULTS = ['int' => '0', 'float' => '0.0', 'bool' => 'false', 'array' => '[]'];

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
        [$appNamespace, $appDir] = GeneratorSupport::primaryNamespace($context->root);
        $appDir = trim($appDir, '/');

        $entityNamespace = $appNamespace . '\\Plugins\\' . $context->plugin . '\\Entities';
        $pluginDir = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin;
        $entityPath = $pluginDir . '/Entities/' . $context->name . '.php';

        $fragments = $this->runtimeFieldFragments($fields, $appNamespace, $context->plugin, $pluginDir . '/Enums');
        $keyWarning = self::duplicateKeyWarning($context->name, $fields);
        $contents = $this->renderer->render($this->stubs->path('entity.runtime.php.stub'), [
            'namespace' => $entityNamespace,
            'class' => $context->name,
            'uses' => $fragments['uses'] === [] ? '' : implode("\n", array_unique($fragments['uses'])) . "\n",
            'ctorDoc' => $fragments['ctorArrayDocs'] === [] ? '' : "    /**\n" . implode("\n", $fragments['ctorArrayDocs']) . "\n     */\n",
            'ctorParams' => implode("\n", $fragments['ctorLines']),
            'withMethods' => $this->runtimeWithMethods($fields),
            'toArrayEntries' => implode("\n", $fragments['toArrayLines']),
            'fromArrayPrelude' => implode("\n", $fragments['fromArrayPrelude']),
            'fromArrayArgs' => implode("\n", $fragments['fromArrayLines']),
            'publicWhen' => self::publicWhenDeclaration($context->option('public-when')),
            'keyWarning' => $keyWarning === null ? '' : "\n *\n * {$keyWarning}",
        ]);

        $files = [new PlannedFile($entityPath, $contents)];

        // Materialise every enum a field DECLARED its cases for, so the entity's reference resolves to
        // a real class with known cases — no dangling reference, no guessing (greenhouse: the house
        // must not leave a reference it can make). Only when absent: an existing enum is the author's.
        foreach ($fields as $field) {
            if ($field->kind === 'enum' && $field->cases !== []) {
                $enumFile = EnumGenerator::plannedFile($context->root, $context->plugin, (string) $field->target, $field->cases);
                if (!file_exists($enumFile->path)) {
                    $files[] = $enumFile;
                }
            }
        }

        ['file' => $pluginFile, 'guidance' => $guidance] = $this->wireRepository($context, $appNamespace, $appDir, $entityNamespace);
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
     * Collects constructor, serialization, and hydration code fragments for all runtime entity fields.
     *
     * @param list<FieldSpec> $fields
     *
     * @return array{ctorLines: list<string>, ctorArrayDocs: list<string>, toArrayLines: list<string>, fromArrayPrelude: list<string>, fromArrayLines: list<string>, uses: list<string>}
     */
    private function runtimeFieldFragments(array $fields, string $appNamespace, string $plugin, string $enumsDir): array
    {
        // `$id` is always the first constructor param, mirroring milpa/data's own `Post`-shaped
        // fixture (`Milpa\Data\Tests\Fixtures\TestEntity`) — every array is seeded with the `id`
        // line so an empty `--fields` DSL still renders a valid (if minimal) entity.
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
                $uses[] = 'use ' . $appNamespace . '\\Plugins\\' . $plugin . '\\Enums\\' . $enum . ';';
                $ctorLines[] = '        public ' . ($field->nullable ? '?' : '') . "{$enum} \${$field->name},";
                $toArrayLines[] = "            '{$field->name}' => \$this->{$field->name}" . ($field->nullable ? '?' : '') . '->value,';
                [$fromArrayPrelude[], $fromArrayLines[]] = self::runtimeFromArrayEnum($field, $enum, $rawVar, $enumsDir);
                continue;
            }

            $phpType = $this->phpType($field);
            $ctorLines[] = '        public ' . ($field->nullable ? '?' : '') . "{$phpType} \${$field->name},";
            if ($phpType === 'array') {
                $ctorArrayDocs[] = '     * @param array<mixed>' . ($field->nullable ? '|null' : '') . ' $' . $field->name;
            }
            if ($phpType === 'DateTime') {
                $uses[] = 'use DateTime;';
                $toArrayLines[] = "            '{$field->name}' => \$this->{$field->name}" . ($field->nullable ? '?' : '') . '->format(DATE_ATOM),';
                [$fromArrayPrelude[], $fromArrayLines[]] = self::runtimeFromArrayDateTime($field, $rawVar);
                continue;
            }

            $toArrayLines[] = "            '{$field->name}' => \$this->{$field->name},";
            [$fromArrayPrelude[], $fromArrayLines[]] = $this->runtimeFromArrayScalar($field, $phpType, $rawVar);
        }

        return [
            'ctorLines' => $ctorLines,
            'ctorArrayDocs' => $ctorArrayDocs,
            'toArrayLines' => $toArrayLines,
            'fromArrayPrelude' => $fromArrayPrelude,
            'fromArrayLines' => $fromArrayLines,
            'uses' => $uses,
        ];
    }

    /**
     * Option-A `fromArray()` hydration for a backed enum field: non-nullable enums fall back to
     * `cases()[0]` only when the key is absent (`!array_key_exists`); nullable enums fall back to
     * `null` on absent, `null`, or `''`. Any other invalid value fails closed with `\ValueError`.
     *
     * @return array{0: string, 1: string}
     */
    private static function runtimeFromArrayEnum(FieldSpec $field, string $enum, string $rawVar, string $enumsDir): array
    {
        $backing = self::enumBackingType($enumsDir . '/' . $enum . '.php', $enum, $field->cases);
        $default = $field->nullable ? 'null' : "{$enum}::cases()[0]";
        $missing = $field->nullable ? "{$rawVar} === null || {$rawVar} === ''" : "!array_key_exists('{$field->name}', \$row)";
        if ($backing !== null) {
            $parse = $backing === 'string'
                ? "is_string({$rawVar}) ? {$enum}::from({$rawVar}) : throw new \\ValueError('Invalid value for {$enum}')"
                : "is_int({$rawVar}) || (is_string({$rawVar}) && filter_var({$rawVar}, FILTER_VALIDATE_INT) !== false) ? {$enum}::from((int) {$rawVar}) : throw new \\ValueError('Invalid value for {$enum}')";

            return [
                "        {$rawVar} = \$row['{$field->name}'] ?? null;",
                "            {$field->name}: {$missing} ? {$default} : ({$parse}),",
            ];
        }

        $hydratedVar = '$hydrated' . ucfirst($field->name);

        return [
            "        {$rawVar} = \$row['{$field->name}'] ?? null;\n"
                . "        if ({$missing}) {\n"
                . "            {$hydratedVar} = {$default};\n"
                . "        } elseif (is_int({$rawVar}) || is_string({$rawVar})) {\n"
                . "            try {\n"
                . "                {$hydratedVar} = {$enum}::from({$rawVar});\n"
                . "            } catch (\\TypeError \$error) {\n"
                . "                {$hydratedVar} = is_string({$rawVar}) && filter_var({$rawVar}, FILTER_VALIDATE_INT) !== false\n"
                . "                    ? {$enum}::from((int) {$rawVar})\n"
                . "                    : throw new \\ValueError('Invalid value for {$enum}', 0, \$error);\n"
                . "            }\n"
                . "        } else {\n"
                . "            throw new \\ValueError('Invalid value for {$enum}');\n"
                . '        }',
            "            {$field->name}: {$hydratedVar},",
        ];
    }

    /**
     * Validates an existing enum file (refusing unit enums and 0-case enums) and returns `'int'`,
     * `'string'`, or `null` when the enum is not yet on disk and declares no inline cases.
     *
     * @param list<string> $cases
     */
    private static function enumBackingType(string $enumPath, string $enum, array $cases): ?string
    {
        if (is_file($enumPath)) {
            $clean = GeneratorSupport::withoutComments((string) file_get_contents($enumPath));
            if (preg_match('/\benum\s+' . preg_quote($enum, '/') . '(?:\s*:\s*([A-Za-z_][A-Za-z0-9_]*))?\b/i', $clean, $m) === 1) {
                $backing = strtolower($m[1] ?? '');
                if (!\in_array($backing, ['int', 'string'], true)) {
                    throw new \InvalidArgumentException(
                        "enum «{$enum}» is a unit enum without a scalar backing type — persisted entity fields require a backed enum (enum {$enum}: string or enum {$enum}: int)",
                    );
                }
                if (preg_match('/\bcase\s+[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*\s*=/', $clean) !== 1) {
                    throw new \InvalidArgumentException(
                        "enum «{$enum}» declares no cases — add at least one case before using it on a persisted entity field",
                    );
                }

                return $backing;
            }
        }

        return $cases !== [] ? 'string' : null;
    }

    /**
     * Option-A `fromArray()` hydration for a `DateTime` field: absent, `null`, and `''` fall back
     * defensively (`new DateTime('now')` or `null`), while invalid non-empty values fail closed.
     *
     * @return array{0: string, 1: string}
     */
    private static function runtimeFromArrayDateTime(FieldSpec $field, string $rawVar): array
    {
        $fallback = $field->nullable ? 'null' : "new DateTime('now')";

        return [
            "        {$rawVar} = \$row['{$field->name}'] ?? null;",
            "            {$field->name}: {$rawVar} === null || {$rawVar} === '' ? {$fallback} : ({$rawVar} instanceof \\DateTimeInterface ? DateTime::createFromInterface({$rawVar}) : (is_string({$rawVar}) ? new DateTime({$rawVar}) : throw new \\ValueError('Invalid datetime value for {$field->name}'))),",
        ];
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
        $default = $field->nullable ? 'null' : (self::SCALAR_DEFAULTS[$phpType] ?? "''");
        $expr = match ($phpType) {
            'int', 'float' => "is_numeric({$rawVar}) ? ({$phpType}) {$rawVar} : {$default}",
            'bool' => $field->nullable ? "{$rawVar} === null ? null : (bool) {$rawVar}" : "(bool) {$rawVar}",
            'array' => "is_array({$rawVar}) ? {$rawVar} : {$default}",
            default => "is_scalar({$rawVar}) ? (string) {$rawVar} : {$default}",
        };

        return ["        {$rawVar} = \$row['{$field->name}'] ?? {$default};", "            {$field->name}: {$expr},"];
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
        $repositoryId = "{$context->name}::class . 'Repository'";

        if (is_file($pluginPath)) {
            return $this->wireExistingPlugin($context, $pluginPath, $entityNamespace, $table, $repositoryId);
        }

        $collidesWithPlugin = strcasecmp($context->name, $context->plugin) === 0;
        $entityRef = $collidesWithPlugin ? $context->name . 'Entity' : $context->name;
        $pluginContents = $this->renderer->render($this->stubs->path('entity-plugin.runtime.php.stub'), [
            'namespace' => $pluginNamespace,
            'class' => $context->plugin,
            'entityNamespace' => $entityNamespace,
            'entityClass' => $context->name,
            'entityImport' => $collidesWithPlugin ? "{$entityNamespace}\\{$context->name} as {$entityRef}" : "{$entityNamespace}\\{$context->name}",
            'entityRef' => $entityRef,
            'table' => $table,
        ]);

        return [
            'file' => new PlannedFile($pluginPath, $pluginContents),
            'guidance' => PluginRegistration::guidance($context->plugin) . " Its boot() builds the {$context->name} repository "
                . "from the app's 'storage' config via RepositoryFactory — set storage.driver in "
                . 'config/app.php to file, sqlite, mysql or memory (with its path/dsn); with no storage '
                . "block it defaults to a JSON file at var/{$table}.json. Resolve it later via "
                . "\$container->get({$repositoryId}).",
        ];
    }

    /**
     * Splices repository registration into an existing plugin file (marker anchor first, structural splice second).
     *
     * @return array{file: ?PlannedFile, guidance: string}
     */
    private function wireExistingPlugin(
        GenerationContext $context,
        string $pluginPath,
        string $entityNamespace,
        string $table,
        string $repositoryId,
    ): array {
        $existing = (string) file_get_contents($pluginPath);

        if (GeneratorSupport::registersRepository($existing, $context->name)) {
            return [
                'file' => null,
                'guidance' => "Already wired: {$pluginPath} already registers the {$context->name} "
                    . "repository — nothing to add. Resolve it via \$container->get({$repositoryId}).",
            ];
        }

        $snippet = $this->fullyQualifiedBootSnippet($entityNamespace . '\\' . $context->name, $table);
        if ($this->markers->hasMarker($existing, Markers::SERVICES)) {
            return [
                'file' => new PlannedFile($pluginPath, $this->markers->insertBefore($existing, Markers::SERVICES, $snippet, $context->flag('force')), merge: true),
                'guidance' => "Auto-wired into the existing plugin at {$pluginPath} (// {" . Markers::SERVICES
                    . "} marker found). Resolve the repository later via \$container->get({$repositoryId})." . self::REACHED_BY_AN_OPERATION,
            ];
        }

        $reason = $this->surgeon->diagnose($existing);
        if ($reason === null) {
            try {
                $merged = $this->surgeon->hasMethod($existing, 'boot')
                    ? $this->surgeon->insertIntoMethod($existing, 'boot', $snippet)
                    : $this->surgeon->appendMethod($existing, $this->surgeon->wrapMethod('public function boot(): void', $snippet));

                return [
                    'file' => new PlannedFile($pluginPath, $merged, merge: true),
                    'guidance' => "Auto-wired into the existing plugin at {$pluginPath} (no // {" . Markers::SERVICES
                        . "} marker; the registration was inserted structurally into boot()). Resolve the "
                        . "repository later via \$container->get({$repositoryId}).",
                ];
            } catch (\RuntimeException $e) {
                $reason = $e->getMessage();
            }
        }

        return [
            'file' => null,
            'guidance' => "A plugin already exists at {$pluginPath} but could not be auto-wired ({$reason}) — "
                . "the file is left untouched. Add this to its boot() (fully qualified, no imports needed):\n\n"
                . "{$snippet}\n\n"
                . "The backend is one config line: set storage.driver in config/app.php to file, sqlite, "
                . "mysql or memory (with its path/dsn); with no storage block the default above persists "
                . "to var/{$table}.json. Resolve the repository later via \$container->get({$repositoryId})." . self::REACHED_BY_AN_OPERATION,
        ];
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
        return GeneratorSupport::storageLookupSnippet($table) . "\n\n"
            . "\$this->container->registerService(\n"
            . "    \\{$entityFqcn}::class . 'Repository',\n"
            . "    \\Milpa\\Data\\RepositoryFactory::fromConfig(\$storage, \\{$entityFqcn}::class),\n"
            . ');';
    }

    private function property(FieldSpec $field): string
    {
        $default = $field->nullable ? ' = null' : '';
        if ($field->kind === 'enum') {
            return $this->renderer->render($this->stubs->path('entity-enum.stub'), [
                'lengthArg' => isset($field->modifiers['length']) ? ', length: ' . $field->modifiers['length'] : '',
                'nullableArg' => $field->nullable ? ', nullable: true' : '',
                'phpType' => ($field->nullable ? '?' : '') . 'string',
                'name' => $field->name,
                'default' => $default,
            ]);
        }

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
        $isEnum = $field->kind === 'enum';
        $type = ($field->nullable ? '?' : '') . ($isEnum ? (string) $field->target : $this->phpType($field));
        $get = !$isEnum ? $var : ($field->nullable ? "{$var} === null ? null : {$field->target}::from({$var})" : "{$field->target}::from({$var})");
        $setValue = $isEnum ? ($field->nullable ? '$value?->value' : '$value->value') : '$value';

        $arrayType = !$isEnum && $this->phpType($field) === 'array' ? 'array<string, mixed>' . ($field->nullable ? '|null' : '') : null;
        $getDoc = $arrayType !== null ? "    /** @return {$arrayType} */\n" : '';
        $setDoc = $arrayType !== null ? "    /** @param {$arrayType} \$value */\n" : '';

        return "{$getDoc}    public function get{$studly}(): {$type}\n    {\n        return {$get};\n    }\n\n"
            . "{$setDoc}    public function set{$studly}({$type} \$value): self\n    {\n        {$var} = {$setValue};\n\n        return \$this;\n    }\n\n";
    }

    /** Strips FieldParser's leading `\` (used for `\DateTime`) so it matches the bare `use DateTime;` import. */
    private function phpType(FieldSpec $field): string
    {
        return ltrim($field->phpType, '\\');
    }

    /**
     * Scalar `array` properties (DSL `json`) need an explicit `@var` docblock to satisfy PHPStan.
     */
    private function varDoc(FieldSpec $field): string
    {
        return $this->phpType($field) === 'array'
            ? '    /** @var array<string, mixed>' . ($field->nullable ? '|null' : '') . " */\n"
            : '';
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
