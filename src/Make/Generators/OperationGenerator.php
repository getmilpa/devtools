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
use Milpa\DevTools\Make\Support\OperationInputs;
use Milpa\DevTools\Support\ComposerAutoload;

/**
 * Generates an OPERATION: something an agent, the terminal and MCP work with (greenhouse decisions/0591).
 *
 * Nothing else `make` scaffolds enters the agent's catalogue as something to work with: a controller serves a
 * route, an entity stores, and a `#[Tool]` shows up and is refused as unjudgeable, because no producer states its
 * effect. A real resident decided on its own to write `#[Operation]` classes, and the house had no door for it:
 * `implement` fills a class, it does not create one (greenhouse evidence/1127).
 *
 * WHAT IT LEAVES is the declared form of `milpa/command` (greenhouse decisions/0212), one class per operation:
 *
 * - its NAME, `domain:verb` — given (`--operation`), or derived from the plugin and the class and said back;
 * - WHAT IT DOES AT WORST — `#[Mutates]` with the write profile of a domain operation (persistent, no third party,
 *   manual recovery, as the caller, over data), or `#[Reads]` when asked (`--reads`). Said nothing, it mutates:
 *   silence never lowers a control;
 * - THE AUTHORITY IT SPENDS — `#[Needs(scopes: ['<domain>:write'])]`, or `:read`. The domain is what stands before
 *   the separator of its name, so nobody invents a word of authority. It is what a person grants to admit it;
 * - ITS INPUT — the `--fields`, as the constructor;
 * - WHERE ITS STATE LIVES — `run()` receives the repository of an entity of its plugin, the one `make entity`
 *   registered: the one `--entity` names, or the plugin's ONLY entity when none is named. Nothing is invented: it
 *   is the same store, reached by the same key. With several entities and none named, none is guessed — and the
 *   result says so, because a `run()` written against a repository nobody hands it lands and fails at its first
 *   call (greenhouse evidence/1154);
 * - what else `run()` WORKS THROUGH — the `--needs`, resolved by whoever registers it.
 *
 * AND IT IS REGISTERED, never left as prose to paste: `operations()` of the plugin lists it through
 * `DeclaredOperation::from()`, at the anchor when the plugin carries one, structurally through
 * {@see PluginSurgeon} when it does not — the same ladder {@see ServiceGenerator} and {@see ControllerGenerator}
 * follow. A plugin `make plugin` or `make entity` scaffolded becomes a `CommandProvider` this way.
 *
 * THE BODY IS NOT WRITTEN, AND IT SAYS SO: `run()` answers `ok: false` naming itself a scaffold. A scaffold that
 * answered `ok: true` would be a write that did not happen (greenhouse decisions/0587).
 *
 * `milpa/command` is a dependency of the TARGET app, as every runtime stub's framework classes are.
 */
final class OperationGenerator implements GeneratorInterface
{
    /** What a domain operation is named like: a domain, a separator, a verb. */
    private const NAME = '/^[a-z][a-z0-9_-]*[:.][a-z][a-z0-9_.:-]*$/';

    /** How the sentence an unfilled scaffold answers with ends, after its class name: what «unfilled» is read by. */
    public const UNFILLED = '::run() is a scaffold — fill it with implement';

    private const COMMAND_PROVIDER = 'Milpa\\Command\\CommandProvider';

    /** Valid bare PHP identifier (used for plugin names, entity names, and FQCN segments). */
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /** Valid PHP class or interface FQCN without leading backslash. */
    private const FQCN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    /** Built-in PHP scalar and special type keywords that are never container service classes. */
    private const RESERVED_TYPES = [
        'array', 'bool', 'callable', 'false', 'float', 'int', 'iterable',
        'mixed', 'never', 'null', 'object', 'parent', 'self', 'static', 'string', 'true', 'void',
    ];

    private StubLocator $stubs;

    public function __construct(
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly MarkerInserter $markers = new MarkerInserter(),
        private readonly StubLocator $locator = new StubLocator(),
        private readonly PluginSurgeon $surgeon = new PluginSurgeon(),
    ) {
        $this->stubs = $this->locator;
    }

    /** The `<what>` token this generator answers to: `'operation'`. */
    public function name(): string
    {
        return 'operation';
    }

    /**
     * Renders the operation and its registration.
     *
     * @throws \RuntimeException         when the flavor is {@see Flavor::Legacy}: a declared operation is a runtime concept
     * @throws \InvalidArgumentException when a name or a field is not one this scaffold can declare without guessing
     */
    public function generate(GenerationContext $context): GenerationResult
    {
        $this->stubs = $this->locator->at($context->root);
        if ($this->detector->detect($context->root, $context->option('flavor')) !== Flavor::Runtime) {
            throw new \RuntimeException(
                'make:operation has no legacy convention to scaffold — a declared operation (milpa/command) is a '
                . 'runtime-only concept in this engine; use --flavor=runtime (the default outside a legacy host).',
            );
        }

        [$appNamespace, $appDir] = ComposerAutoload::primaryNamespace($context->root) ?? ['App', 'src'];
        $appDir = trim($appDir, '/');
        $namespace = $appNamespace . '\\Plugins\\' . $context->plugin . '\\Operations';
        $path = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/Operations/' . $context->name . '.php';

        $reads = $context->flag('reads');
        $named = self::entitiesNamed($context, $appNamespace, $appDir);
        // WHERE ITS STATE LIVES IS NOT SOMETHING TO REMEMBER TO SAY (greenhouse evidence/1154): a plugin's only
        // entity is the one its operations work over. Which of several is a decision, and nobody made it.
        $has = $named === [] ? self::entitiesOf($context, $appDir) : [];
        $entities = $named !== [] ? $named : (\count($has) === 1 ? [self::localEntity($context, $appNamespace, $appDir, $has[0])] : []);
        $entityFqcns = array_map(static fn (array $entity): string => $entity['fqcn'], $entities);
        $name = self::operationName($context);
        $httpPath = self::httpPathOf($context);
        $scope = self::domainOf($name) . ($reads ? ':read' : ':write');
        $description = self::describe($context);

        $pluginDir = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin;
        $contextLines = self::contextLines($pluginDir, $entities, $context->name, $reads);
        $entityContextDoc = $contextLines === []
            ? ''
            : " *\n" . implode("\n", array_map(static fn (string $line): string => ' * ' . str_replace('*/', '* /', $line), $contextLines)) . "\n";

        $contents = $this->renderer->render($this->stubs->path('operation.runtime.php.stub'), [
            'namespace' => $namespace,
            'class' => $context->name,
            'uses' => self::uses($reads, $entityFqcns),
            'docDescription' => str_replace('*/', '* /', $description),
            'entityContext' => $entityContextDoc,
            'description' => GeneratorSupport::singleQuoted($description),
            'operationName' => $name,
            'httpPathArg' => $httpPath === null ? '' : ", path: '" . GeneratorSupport::singleQuoted($httpPath) . "'",
            'effect' => $reads
                ? '#[Reads]'
                : '#[Mutates(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data)]',
            'scope' => $scope,
            'constructor' => OperationInputs::constructor($context->option('fields')),
            'runDoc' => self::runDoc($entities),
            'collaborators' => self::collaborators(
                array_map(static fn (array $entity): string => self::repositoryParameter($entity['name']), $entities),
                $context->option('needs'),
                $context,
                $appNamespace,
                $appDir,
            ),
        ]);

        $files = [new PlannedFile($path, $contents)];
        ['file' => $plugin, 'guidance' => $wiring] = $this->register($context, $appNamespace, $appDir, $namespace, $entityFqcns);
        if ($plugin !== null) {
            $files[] = $plugin;
        }

        return new GenerationResult(
            files: $files,
            verifyKind: null,
            verifyTarget: $namespace . '\\' . $context->name,
            flavor: Flavor::Runtime,
            guidance: \sprintf(
                'Operation «%s» is scaffolded: an agent calls it as %s, and it spends the scope «%s». %s%s%s%s%s '
                . 'Its body is NOT written: run() answers ok: false until it is filled. When a precondition or domain '
                . 'rule refuses the action, leave state unchanged and return ok: false with an error message (never ok: true). '
                . 'Once this scaffold is visible (in the house or the same open trial workspace), write it with: implement plugin=%s class=%s',
                $name,
                self::toolName($name),
                $scope,
                $httpPath === null
                    ? ''
                    : "HTTP path «{$httpPath}» is declared on #[Operation]; it is NOT auto-exposed — list «{$name}» in config/http.php (with an OperationHttpPolicy for scoped or mutating calls) to serve it over HTTP. ",
                self::receives($named, $has),
                OperationInputs::unheldIn($context->option('fields')),
                $contextLines === [] ? '' : implode(' ', $contextLines) . ' ',
                $wiring,
                $context->plugin,
                $context->name,
            ),
        );
    }

    /**
     * Collects entity contract lines, sibling operation signatures, and read-operation advisories for the docblock and guidance.
     *
     * @param list<array{plugin: string, name: string, fqcn: string, file: string, label: string}> $entities
     *
     * @return list<string>
     */
    private static function contextLines(string $pluginDir, array $entities, string $className, bool $reads): array
    {
        $contracts = [];
        foreach ($entities as $entity) {
            $name = $entity['name'];
            $contracts[] = self::entityContractLine($entity['file'], $name);
            $contracts[] = "RepositoryInterface<{$name}>::find() returns {$name}|null and all() returns list<{$name}> directly (no redundant instanceof checks). Prefer {$name}'s immutable with*() or domain methods over positional new {$name}(...) clones when updating rows.";
        }
        if ($entities !== []) {
            $contracts[] = '`RepositoryInterface::save($entity)` returns the id it stored; the readonly entity is not changed, so one built with `id: null` still has none.';
        }
        $siblings = self::siblingOperationsLine($pluginDir, $className);
        $readContract = $reads
            ? 'Filtered listing contract: when listing rows matching a state or filter, return ONLY the matching rows in one list key — never include non-matching rows with a status flag and never add a parallel unfiltered list key. Optional query, filter, pagination, or version constructor parameters MUST carry default values (e.g. ?string $category = null, int $page = 1, string $order = \'asc\') so callers omitting optional inputs pass schema validation.'
            : null;

        return array_values(array_filter([...$contracts, $siblings, $readContract]));
    }

    /**
     * Renders the PHPDoc block above `run()`, declaring generic repository parameters when present.
     *
     * @param list<array{plugin: string, name: string, fqcn: string, file: string, label: string}> $entities
     */
    private static function runDoc(array $entities): string
    {
        if ($entities === []) {
            return '    /** @return array<string, mixed> */';
        }

        return "    /**\n"
            . implode('', array_map(static fn (array $entity): string => "     * @param RepositoryInterface<{$entity['name']}> \$" . self::repositoryParameter($entity['name']) . "\n", $entities))
            . "     *\n     * @return array<string, mixed>\n     */";
    }

    /**
     * The name the operation declares: the one given, or `<plugin>:<class>` in kebab case.
     *
     * @throws \InvalidArgumentException when the given name is not `domain:verb`
     */
    public static function operationName(GenerationContext $context): string
    {
        $given = $context->option('operation');
        if ($given === null || trim($given) === '') {
            return GeneratorSupport::kebab($context->plugin) . ':' . GeneratorSupport::kebab($context->name);
        }
        $given = trim($given);
        if (preg_match(self::NAME, $given) !== 1) {
            throw new \InvalidArgumentException(
                "«{$given}» is not an operation name — it is a domain, a separator and a verb, in lower case: domain:verb",
            );
        }

        return $given;
    }

    /**
     * Explicit HTTP path from `--path`, or null when omitted.
     *
     * Declaring a path on `#[Operation]` never auto-exposes the operation over HTTP (greenhouse decisions/0278,
     * decisions/0649 Ola 0d): `config/http.php` stays the single explicit opt-in door.
     *
     * @throws \InvalidArgumentException when the supplied path does not start with `/` or contains invalid characters
     */
    private static function httpPathOf(GenerationContext $context): ?string
    {
        $given = $context->option('path');
        if ($given === null || trim($given) === '') {
            return null;
        }
        $path = trim($given);
        if (preg_match('/^\/[a-zA-Z0-9_\/{}.-]*$/', $path) !== 1) {
            throw new \InvalidArgumentException(
                "«{$path}» is not a valid HTTP path — start with '/' and use only path segments and {param} placeholders",
            );
        }

        return $path;
    }

    /** The domain of an operation name: what stands before its first separator. */
    public static function domainOf(string $name): string
    {
        return substr($name, 0, strcspn($name, ':.'));
    }

    /** The name an agent's catalogue shows for an operation — the rule of `Milpa\Console\McpProjector::toolName()`. */
    public static function toolName(string $name): string
    {
        return mb_substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $name), 0, 64);
    }

    /**
     * The registration entry `operations()` lists, fully qualified so it splices into any plugin file.
     *
     * The closure is how `run()` finds what it works through: every collaborator by its class, from the plugin's
     * container — and, for an operation over an entity, that entity's repository by the id `make entity` registered
     * it under (`Entity::class . 'Repository'`). A repository has no class of its own to be found by.
     *
     * Over several entities one interface is several repositories, and the name of each parameter says which: the
     * closure takes it as its second argument (milpa/command 0.32.3). A name it does not know is asked for by its
     * type, which nobody registers, so a parameter that was renamed is refused and never handed another's rows.
     *
     * @param string|list<string>|null $entityFqcn the entity `run()` works over, or each of them
     */
    public static function entry(string $operationFqcn, string|array|null $entityFqcn = null): string
    {
        $fqcns = $entityFqcn === null ? [] : (\is_array($entityFqcn) ? $entityFqcn : [$entityFqcn]);

        return '\\Milpa\\Command\\Declaration\\DeclaredOperation::from(\\' . ltrim($operationFqcn, '\\')
            . '::class, ' . self::resolverExpression($fqcns) . '),';
    }

    /**
     * Renders the collaborator resolver closure passed as the second argument of `DeclaredOperation::from()`.
     *
     * @param list<string> $entityFqcns
     */
    private static function resolverExpression(array $entityFqcns): string
    {
        $ids = [];
        foreach ($entityFqcns as $fqcn) {
            $ids[self::repositoryParameter(self::shortName($fqcn))] = '\\' . ltrim($fqcn, '\\') . "::class . 'Repository'";
        }
        $byName = \count($ids) > 1;
        $id = $byName
            ? 'match ($name) { ' . implode(', ', array_map(static fn (string $name, string $id): string => "'{$name}' => {$id}", array_keys($ids), $ids)) . ', default => $type }'
            : implode('', $ids);

        return 'fn (string $type' . ($byName ? ', string $name' : '') . '): object => '
            . ($ids === [] ? '' : '$type === \\Milpa\\Data\\RepositoryInterface::class ? $this->container->get(' . $id . ') : ')
            . '$this->container->get($type)';
    }

    /**
     * The entities `--entity` names, separated by commas (`<Entity>` or `<Plugin>/<Entity>`), verified canonically
     * on disk — or none when none was named.
     *
     * @return list<array{plugin: string, name: string, fqcn: string, file: string, label: string}>
     *
     * @throws \InvalidArgumentException when a token is malformed, escapes the plugin tree, is not an EntityInterface,
     *                                   is repeated, or collides on short name with an entity from another plugin
     */
    private static function entitiesNamed(GenerationContext $context, string $appNamespace, string $appDir): array
    {
        $given = trim($context->option('entity') ?? '');
        if ($given === '') {
            return [];
        }
        $named = [];
        foreach (array_map(trim(...), explode(',', $given)) as $token) {
            if ($token === '') {
                throw new \InvalidArgumentException("entity «{$given}» has a comma with no name beside it — write entity=<Entity>, or entity=<Entity>,<Entity>");
            }
            $parts = explode('/', $token);
            if (\count($parts) > 2) {
                throw new \InvalidArgumentException(
                    "«{$token}» is not an entity of plugin «{$context->plugin}» — use <Entity> or <Plugin>/<Entity>",
                );
            }
            [$targetPlugin, $entityName] = \count($parts) === 2 ? $parts : [$context->plugin, $parts[0]];
            if (preg_match(self::IDENTIFIER, $targetPlugin) !== 1 || preg_match(self::IDENTIFIER, $entityName) !== 1) {
                throw new \InvalidArgumentException(
                    "«{$token}» is not an entity of plugin «{$context->plugin}» — use <Entity> or <Plugin>/<Entity>",
                );
            }
            $realFile = self::canonicalEntityFile($context->root, $appDir, $targetPlugin, $entityName);
            if ($realFile === null) {
                throw new \InvalidArgumentException(
                    "«{$entityName}» is not an entity of plugin «{$targetPlugin}» — scaffold it first: make entity {$targetPlugin} {$entityName}",
                );
            }
            $label = $targetPlugin === $context->plugin ? $entityName : "{$targetPlugin}/{$entityName}";
            // PHP does not tell one case from another, and both would collide in imports and parameter names.
            $key = strtolower($entityName);
            if (isset($named[$key])) {
                if ($named[$key]['plugin'] === $targetPlugin) {
                    throw new \InvalidArgumentException("«{$token}» is named twice in entity «{$given}» — name each entity once");
                }
                $param = self::repositoryParameter($entityName);

                throw new \InvalidArgumentException(
                    "entity short-name collision in «{$given}»: both «{$named[$key]['label']}» and «{$label}» resolve to short name «{$entityName}» "
                    . "(\${$param}) and would collide in imports and repository parameters — pass entities with distinct class names",
                );
            }
            $named[$key] = [
                'plugin' => $targetPlugin,
                'name' => $entityName,
                'fqcn' => "{$appNamespace}\\Plugins\\{$targetPlugin}\\Entities\\{$entityName}",
                'file' => $realFile,
                'label' => $label,
            ];
        }

        return array_values($named);
    }

    /**
     * Resolves `<root>/<appDir>/Plugins/<plugin>/Entities/<entity>.php` canonically, rejecting symlinks that redirect
     * or escape the plugin tree and rejecting non-entity classes (enums, value objects) that do not declare
     * `EntityInterface`.
     */
    private static function canonicalEntityFile(string $root, string $appDir, string $plugin, string $entity): ?string
    {
        if (preg_match(self::IDENTIFIER, $plugin) !== 1 || preg_match(self::IDENTIFIER, $entity) !== 1) {
            return null;
        }
        $pluginsRoot = realpath($root . '/' . $appDir . '/Plugins');
        if ($pluginsRoot === false || !is_dir($pluginsRoot)) {
            return null;
        }
        $pluginDir = realpath($pluginsRoot . '/' . $plugin);
        if ($pluginDir === false || !is_dir($pluginDir) || $pluginDir !== $pluginsRoot . '/' . $plugin) {
            return null;
        }
        $entitiesDir = realpath($pluginDir . '/Entities');
        if ($entitiesDir === false || !is_dir($entitiesDir) || $entitiesDir !== $pluginDir . '/Entities') {
            return null;
        }
        $candidate = $entitiesDir . '/' . $entity . '.php';
        if (is_link($candidate) || !is_file($candidate)) {
            return null;
        }
        $realFile = realpath($candidate);
        if ($realFile === false || $realFile !== $candidate) {
            return null;
        }
        $source = file_get_contents($realFile);
        if ($source === false || !str_contains(GeneratorSupport::withoutComments($source), 'EntityInterface')) {
            return null;
        }

        return $realFile;
    }

    /**
     * Builds a resolved entity record for an entity owned by the current plugin.
     *
     * @return array{plugin: string, name: string, fqcn: string, file: string, label: string}
     */
    private static function localEntity(GenerationContext $context, string $appNamespace, string $appDir, string $entity): array
    {
        return [
            'plugin' => $context->plugin,
            'name' => $entity,
            'fqcn' => "{$appNamespace}\\Plugins\\{$context->plugin}\\Entities\\{$entity}",
            'file' => $context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/Entities/' . $entity . '.php',
            'label' => $entity,
        ];
    }

    /**
     * What the guidance says of the repositories `run()` receives.
     *
     * @param list<array{plugin: string, name: string, fqcn: string, file: string, label: string}> $named the entities the caller named
     * @param list<string>                                                                         $has   those the plugin has, when none was named
     */
    private static function receives(array $named, array $has): string
    {
        if (\count($named) > 1) {
            $last = array_pop($named);
            $each = static fn (array $entity): string => $entity['label'] . ' ($' . self::repositoryParameter($entity['name']) . ')';

            return 'Its run() receives the repositories of ' . implode(', ', array_map($each, $named)) . ' and ' . $each($last) . '. '
                . 'Its entry in operations() tells them apart by the name of the parameter — fn (string $type, string $name): object — so rename one in both places. ';
        }

        return match (true) {
            $named !== [] => "Its run() receives the repository of {$named[0]['label']}. ",
            \count($has) === 1 => "Its run() receives the repository of {$has[0]} — the only entity of this plugin. ",
            $has !== [] => 'Its run() receives NO repository: this plugin has several entities (' . implode(', ', $has)
                . ') and none was named — if it stores or reads rows, scaffold it with entity=<Entity>. If it works over several, name them all: entity=<Entity>,<Entity>. Cross-plugin entities use <Plugin>/<Entity>. ',
            default => '',
        };
    }

    /**
     * The entities a plugin has, by name and in order: the classes under its `Entities/` that are entities.
     *
     * @return list<string>
     */
    private static function entitiesOf(GenerationContext $context, string $appDir): array
    {
        return self::entitiesIn($context->root . '/' . $appDir . '/Plugins/' . $context->plugin);
    }

    /**
     * The entities under a plugin's source directory, by name and in order.
     *
     * @return list<string>
     */
    public static function entitiesIn(string $pluginDir): array
    {
        $found = [];
        foreach (glob(rtrim($pluginDir, '/') . '/Entities/*.php') ?: [] as $file) {
            // An entity says it is one; an enum or a value object that lives beside them is not counted.
            if (str_contains((string) file_get_contents($file), 'EntityInterface')) {
                $found[] = basename($file, '.php');
            }
        }
        sort($found);

        return $found;
    }

    /** How `run()` names the repository it receives: `Widget` → `widgets`. */
    private static function repositoryParameter(string $entity): string
    {
        return lcfirst($entity) . 's';
    }

    /** The name of a class without its namespace. */
    private static function shortName(string $fqcn): string
    {
        return substr((string) strrchr('\\' . $fqcn, '\\'), 1);
    }

    /**
     * One-line constructor and key contract of the target entity, read from its source file without autoloading.
     *
     * Measured (greenhouse evidence/1285): three of five builds failed external domain checks because sibling
     * operations disagreed on whether rows were looked up by auto-assigned `$id` or a separate domain field.
     */
    public static function entityContractLine(string $entityFile, string $entityName): ?string
    {
        if (!is_file($entityFile)) {
            return null;
        }
        $source = (string) file_get_contents($entityFile);
        if (preg_match('/function\s+__construct\s*\((.*?)\)\s*\{/s', $source, $match) !== 1) {
            return null;
        }
        $params = preg_replace('/\s+/', ' ', trim($match[1])) ?? '';
        $params = trim(str_replace(['public readonly ', 'public ', 'private readonly ', 'private '], '', $params), ", \t\n\r");
        if ($params === '') {
            return null;
        }

        $extra = '';
        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)/', $params, $vars) > 0) {
            foreach ($vars[1] as $var) {
                if (\in_array(strtolower($var), EntityGenerator::CANDIDATE_KEY_FIELDS, true)) {
                    $extra = " Since {$entityName} also declares \${$var} beside \$id, pass \${$var} as \$id in new {$entityName}(\${$var}, ...) (NOT null) when saving caller-identified rows.";
                    break;
                }
            }
        }

        return "Entity contract: new {$entityName}({$params}). RepositoryInterface::find(\$id) indexes strictly by \$id — keep one consistent identifier key across every operation.{$extra}";
    }

    /**
     * One-line summary of sibling operations already declared in the same plugin and their required input fields.
     *
     * Read from `Operations/*.php` without autoloading so every new verb sees the exact parameter names and
     * types its siblings already accept.
     */
    public static function siblingOperationsLine(string $pluginDir, string $excludeClass): ?string
    {
        $entries = [];
        $files = glob(rtrim($pluginDir, '/') . '/Operations/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $class = basename($file, '.php');
            if ($class === $excludeClass) {
                continue;
            }
            $source = (string) file_get_contents($file);
            if (preg_match("/#\\[Operation\\([^\\]]*name:\\s*'([^']+)'/", $source, $opMatch) !== 1) {
                continue;
            }
            $params = '';
            if (preg_match('/function\s+__construct\s*\((.*?)\)\s*\{/s', $source, $ctorMatch) === 1) {
                $clean = preg_replace('/\s+/', ' ', trim($ctorMatch[1])) ?? '';
                $params = trim(str_replace(['public readonly ', 'public ', 'private readonly ', 'private '], '', $clean), ", \t\n\r");
            }
            $entries[] = $opMatch[1] . '(' . $params . ')';
        }
        if ($entries === []) {
            return null;
        }

        return 'Sibling operations in this plugin: ' . implode(', ', $entries) . '.';
    }

    /**
     * The operations of a plugin whose body is still the scaffold's, by class name.
     *
     * Read from the sentence the scaffold itself answers with: the house wrote it, so the house can tell an unfilled
     * operation from a filled one without calling either (greenhouse evidence/1156).
     *
     * @return list<string>
     */
    public static function unfilledIn(string $pluginDir): array
    {
        $unfilled = [];
        foreach (glob($pluginDir . '/Operations/*.php') ?: [] as $file) {
            $class = basename($file, '.php');
            if (str_contains((string) file_get_contents($file), $class . self::UNFILLED)) {
                $unfilled[] = $class;
            }
        }

        return $unfilled;
    }

    /**
     * The entities whose repositories a plugin hands the operation's `run()`, read back from the entry {@see entry()}
     * wrote: each under the name of its parameter or, handed by its type alone, one under the empty name. None when the
     * entry finds everything by its class, or hands several and does not say by name which is whose.
     *
     * @return array<string, string>
     */
    public static function entitiesHandedTo(string $pluginSource, string $class): array
    {
        $entry = GeneratorSupport::entryOf($pluginSource, $class);
        $entity = '\\\\?((?:[A-Za-z_][A-Za-z0-9_]*\\\\)+[A-Za-z_][A-Za-z0-9_]*)' . "::class \\. 'Repository'/";
        if (preg_match_all("/'(\\w+)'\\s*=>[^,]*?" . $entity, $entry, $arms) > 0) {
            return array_combine($arms[1], $arms[2]);
        }
        preg_match_all('/' . $entity, $entry, $found);

        return \count(array_unique($found[1])) === 1 ? ['' => $found[1][0]] : [];
    }

    /**
     * The entity whose repository a plugin hands the operation's `run()` — in `$parameter`, when its entry hands
     * several — or `null` when it hands none there.
     */
    public static function entityHandedTo(string $pluginSource, string $class, ?string $parameter = null): ?string
    {
        $handed = self::entitiesHandedTo($pluginSource, $class);

        return $handed[''] ?? $handed[$parameter ?? ''] ?? null;
    }

    /**
     * Whether a plugin's source already lists the operation class, by its short or its qualified name. A comment does not.
     */
    public static function lists(string $pluginSource, string $class): bool
    {
        return preg_match('/(?<![A-Za-z0-9_])' . preg_quote($class, '/') . '::class\b/', GeneratorSupport::withoutComments($pluginSource)) === 1;
    }

    /**
     * How the operation reaches the plugin's `operations()` — the load-bearing part: a declared class nobody lists
     * is in no catalogue.
     *
     * - no plugin yet: a fresh one, a `CommandProvider` that lists it and carries the anchor for the next;
     * - a plugin that already lists the class: nothing to add — or, when its entry hands other repositories than the
     *   ones `run()` receives now, the entry that does;
     * - a plugin with the anchor: inserted there;
     * - a plugin without it: spliced structurally — into the literal list `operations()` returns, or as a new
     *   `operations()` with the anchor in it — and the class is made a `CommandProvider`;
     * - a plugin the surgeon refuses: left untouched, the reason named and the entry handed over. The run is then
     *   incomplete, and the postcondition report says so.
     *
     * @param list<string> $entityFqcns
     *
     * @return array{file: ?PlannedFile, guidance: string}
     */
    private function register(GenerationContext $context, string $appNamespace, string $appDir, string $operationNamespace, array $entityFqcns): array
    {
        $pluginNamespace = $appNamespace . '\\Plugins\\' . $context->plugin;
        $pluginPath = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/' . $context->plugin . '.php';
        $entry = self::entry($operationNamespace . '\\' . $context->name, $entityFqcns);

        if (!is_file($pluginPath)) {
            $contents = $this->renderer->render($this->stubs->path('operation-plugin.runtime.php.stub'), [
                'namespace' => $pluginNamespace,
                'class' => $context->plugin,
                'operationNamespace' => $operationNamespace,
                'operationClass' => $context->name,
            ]);
            if ($entityFqcns !== []) {
                $contents = str_replace(
                    'fn (string $type): object => $this->container->get($type)',
                    self::resolverExpression($entityFqcns),
                    $contents,
                );
            }

            return [
                'file' => new PlannedFile($pluginPath, $contents),
                'guidance' => PluginRegistration::guidance($context->plugin) . ' Its operations() lists ' . $context->name . '.',
            ];
        }

        $existing = (string) file_get_contents($pluginPath);
        if (self::lists($existing, $context->name)) {
            // Compared as they are read back, by name: the order of the parameters is no difference.
            if ($entityFqcns !== [] && self::entitiesHandedTo($existing, $context->name) != self::entitiesHandedTo($entry, $context->name)) {
                return ['file' => null, 'guidance' => "Already registered: {$pluginPath} already lists {$context->name}, but its entry does not hand what this run() receives. Replace that entry with:\n\n{$entry}\n"];
            }

            return ['file' => null, 'guidance' => "Already registered: {$pluginPath} already lists {$context->name} — nothing to add."];
        }

        if ($this->markers->hasMarker($existing, Markers::OPERATIONS)) {
            return [
                'file' => new PlannedFile($pluginPath, $this->markers->insertBefore($existing, Markers::OPERATIONS, $entry), merge: true),
                'guidance' => "Registered in the existing plugin at {$pluginPath} (// {" . Markers::OPERATIONS . '} anchor found).',
            ];
        }

        $reason = $this->surgeon->diagnose($existing);
        if ($reason === null) {
            try {
                $provider = $this->surgeon->ensureImplements($existing, self::COMMAND_PROVIDER);
                $merged = $this->surgeon->hasMethod($provider, 'operations')
                    ? $this->surgeon->insertIntoReturnArray($provider, 'operations', $entry)
                    : $this->surgeon->appendMethod($provider, $this->surgeon->wrapMethod(
                        "/**\n * The operations this plugin contributes — what an agent, the terminal and MCP can call.\n *\n"
                        . " * @return list<\\Milpa\\Command\\Operation>\n */\npublic function operations(): array",
                        "return [\n    {$entry}\n    // {" . Markers::OPERATIONS . "}\n];",
                    ));

                return [
                    'file' => new PlannedFile($pluginPath, $merged, merge: true),
                    'guidance' => "Registered in the existing plugin at {$pluginPath} (operations(), structurally): it is a CommandProvider now.",
                ];
            } catch (\RuntimeException $e) {
                $reason = $e->getMessage();
            }
        }

        return [
            'file' => null,
            'guidance' => "The operation could not be registered in {$pluginPath} ({$reason}) — the file is left untouched, and "
                . 'until it lists the operation no catalogue shows it. Make the plugin implement \\' . self::COMMAND_PROVIDER
                . " and list this in the array its operations() returns:\n\n{$entry}\n",
        ];
    }

    /**
     * The imports of the operation class: for a read or for a mutation, and for the entities whose repositories it receives.
     *
     * @param list<string> $entityFqcns
     */
    private static function uses(bool $reads, array $entityFqcns): string
    {
        $uses = $reads
            ? ['Milpa\\Command\\Declaration\\Needs', 'Milpa\\Command\\Declaration\\Operation', 'Milpa\\Command\\Declaration\\Reads']
            : [
                'Milpa\\Command\\Declaration\\Mutates', 'Milpa\\Command\\Declaration\\Needs', 'Milpa\\Command\\Declaration\\Operation',
                'Milpa\\Command\\Effect\\Authority', 'Milpa\\Command\\Effect\\Externality', 'Milpa\\Command\\Effect\\Mutation',
                'Milpa\\Command\\Effect\\Reversibility', 'Milpa\\Command\\Effect\\Subject',
            ];

        if ($entityFqcns !== []) {
            $uses = array_values(array_unique([...$entityFqcns, ...$uses, 'Milpa\\Data\\RepositoryInterface']));
            sort($uses);
        }

        return implode("\n", array_map(static fn (string $use): string => "use {$use};", $uses)) . "\n";
    }

    /**
     * The parameters of `run()`: the repository of each entity it works over, then one collaborator per `--needs` class,
     * fully qualified.
     *
     * @param list<string> $repositories the parameter of each repository
     *
     * @throws \InvalidArgumentException when a token is not a valid PHP class/interface FQCN, points to
     *                                   `Milpa\Data\RepositoryInterface` or an app entity, or repeats a type
     */
    private static function collaborators(array $repositories, ?string $needs, GenerationContext $context, string $appNamespace, string $appDir): string
    {
        $seen = array_fill_keys($repositories, true);
        $types = $repositories === [] ? [] : ['milpa\\data\\repositoryinterface' => true];
        $parameters = array_map(static fn (string $name): string => "RepositoryInterface \${$name}", $repositories);
        $trimmedNeeds = trim($needs ?? '');
        if ($trimmedNeeds === '') {
            return implode(', ', $parameters);
        }

        $entityPattern = '/^(?i:' . preg_quote($appNamespace, '/') . '\\\\Plugins)\\\\([A-Za-z_][A-Za-z0-9_]*)\\\\(?i:Entities)\\\\([A-Za-z_][A-Za-z0-9_]*)$/D';
        foreach (explode(',', $trimmedNeeds) as $rawToken) {
            $trimmed = trim($rawToken);
            $fqcn = str_starts_with($trimmed, '\\') ? substr($trimmed, 1) : $trimmed;
            if ($trimmed === '' || preg_match(self::FQCN, $fqcn) !== 1 || \in_array(strtolower($fqcn), self::RESERVED_TYPES, true)) {
                throw new \InvalidArgumentException(
                    "«{$trimmed}» is not a valid class or interface name for needs — needs expects comma-separated fully-qualified PHP class/interface names (e.g. App\\Plugins\\...\\MyService), not name:Type; entity repositories belong in entity=<Entity> or entity=<Plugin>/<Entity>",
                );
            }
            if (strcasecmp($fqcn, 'Milpa\\Data\\RepositoryInterface') === 0) {
                throw new \InvalidArgumentException(
                    "«{$fqcn}» is never registered by class alone — name each entity in entity=<Entity>,<Entity> (or entity=<Plugin>/<Entity> for another plugin) instead",
                );
            }
            if (preg_match($entityPattern, $fqcn, $entityMatch) === 1
                && self::canonicalEntityFile($context->root, $appDir, $entityMatch[1], $entityMatch[2]) !== null) {
                $suggested = $entityMatch[1] === $context->plugin ? $entityMatch[2] : "{$entityMatch[1]}/{$entityMatch[2]}";

                throw new \InvalidArgumentException(
                    "«{$fqcn}» is an entity, not a container service — pass entity={$suggested} so run() receives its RepositoryInterface and operations() wires the repository resolver",
                );
            }
            if (isset($types[strtolower($fqcn)])) {
                throw new \InvalidArgumentException("«{$fqcn}» is named twice in needs — it is found by its type, so run() takes it once");
            }
            $types[strtolower($fqcn)] = true;
            $base = lcfirst(self::shortName($fqcn));
            $name = $base;
            for ($suffix = 2; isset($seen[$name]); $suffix++) {
                $name = $base . $suffix;
            }
            $seen[$name] = true;
            $parameters[] = "\\{$fqcn} \${$name}";
        }

        return implode(', ', $parameters);
    }

    private static function describe(GenerationContext $context): string
    {
        $description = $context->option('description');

        return $description !== null && trim($description) !== '' ? trim($description) : "{$context->name} operation.";
    }
}
