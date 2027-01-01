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

    /** The inputs a scaffold declares, and the PHP type each one is: a field as it crosses a wire, so a date is its text. */
    private const INPUTS = [
        'string' => 'string', 'text' => 'string', 'int' => 'int', 'bigint' => 'int', 'bool' => 'bool', 'float' => 'float', 'decimal' => 'float',
        'date' => 'string', 'datetime' => 'string', 'timestamp' => 'string', 'uuid' => 'string', 'json' => 'array',
    ];

    /** What may follow a type, as it does in an entity's field, and after which: a length, or a precision and its scale. */
    private const MODIFIERS = ['string' => '/^[1-9]\d*$/D', 'decimal' => '/^([1-9]\d*)(?:,(\d+))?$/D'];

    /** The types whose form no contract holds: they arrive as whatever text, or whatever list, was sent. */
    private const FORMS = ['date', 'datetime', 'timestamp', 'uuid', 'json'];

    /** How the sentence an unfilled scaffold answers with ends, after its class name: what «unfilled» is read by. */
    public const UNFILLED = '::run() is a scaffold — fill it with implement';

    private const COMMAND_PROVIDER = 'Milpa\\Command\\CommandProvider';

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
        $named = self::entitiesNamed($context, $appDir);
        // WHERE ITS STATE LIVES IS NOT SOMETHING TO REMEMBER TO SAY (greenhouse evidence/1154): a plugin's only
        // entity is the one its operations work over. Which of several is a decision, and nobody made it.
        $has = $named === [] ? self::entitiesOf($context, $appDir) : [];
        $entities = \count($has) === 1 ? $has : $named;
        $entityFqcns = array_map(static fn (string $entity): string => "{$appNamespace}\\Plugins\\{$context->plugin}\\Entities\\{$entity}", $entities);
        $name = self::operationName($context);
        $httpPath = self::httpPathOf($context);
        $scope = self::domainOf($name) . ($reads ? ':read' : ':write');
        $description = self::describe($context);

        $pluginDir = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin;
        $contracts = [];
        foreach ($entities as $entity) {
            $contracts[] = self::entityContractLine($pluginDir . '/Entities/' . $entity . '.php', $entity);
            $contracts[] = "RepositoryInterface<{$entity}>::find() returns {$entity}|null and all() returns list<{$entity}> directly (no redundant instanceof checks). Prefer {$entity}'s immutable with*() or domain methods over positional new {$entity}(...) clones when updating rows.";
        }
        if ($entities !== []) {
            $contracts[] = '`RepositoryInterface::save($entity)` returns the id it stored; the readonly entity is not changed, so one built with `id: null` still has none.';
        }
        $siblings = self::siblingOperationsLine($pluginDir, $context->name);
        $readContract = $reads
            ? 'Filtered listing contract: when listing rows matching a state or filter, return ONLY the matching rows in one list key — never include non-matching rows with a status flag and never add a parallel unfiltered list key. Optional query, filter, pagination, or version constructor parameters MUST carry default values (e.g. ?string $category = null, int $page = 1, string $order = \'asc\') so callers omitting optional inputs pass schema validation.'
            : null;
        $contextLines = array_values(array_filter([...$contracts, $siblings, $readContract]));
        $entityContextDoc = $contextLines === []
            ? ''
            : " *\n" . implode("\n", array_map(static fn (string $line): string => ' * ' . str_replace('*/', '* /', $line), $contextLines)) . "\n";

        $contents = $this->renderer->render($this->stubs->path('operation.runtime.php.stub'), [
            'namespace' => $namespace,
            'class' => $context->name,
            'uses' => self::uses($reads, $entityFqcns),
            'docDescription' => str_replace('*/', '* /', $description),
            'entityContext' => $entityContextDoc,
            'description' => self::singleQuoted($description),
            'operationName' => $name,
            'httpPathArg' => $httpPath === null ? '' : ", path: '" . self::singleQuoted($httpPath) . "'",
            'effect' => $reads
                ? '#[Reads]'
                : '#[Mutates(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data)]',
            'scope' => $scope,
            'constructor' => self::constructor($context->option('fields')),
            'runDoc' => $entities === []
                ? '    /** @return array<string, mixed> */'
                : "    /**\n" . implode('', array_map(static fn (string $entity): string => "     * @param RepositoryInterface<{$entity}> \$" . self::repositoryParameter($entity) . "\n", $entities))
                    . "     *\n     * @return array<string, mixed>\n     */",
            'collaborators' => self::collaborators(array_map(self::repositoryParameter(...), $entities), $context->option('needs')),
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
                self::unheldIn($context->option('fields')),
                $contextLines === [] ? '' : implode(' ', $contextLines) . ' ',
                $wiring,
                $context->plugin,
                $context->name,
            ),
        );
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
            return self::kebab($context->plugin) . ':' . self::kebab($context->name);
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
        $ids = [];
        foreach ((array) $entityFqcn as $fqcn) {
            $ids[self::repositoryParameter(self::shortName($fqcn))] = '\\' . ltrim($fqcn, '\\') . "::class . 'Repository'";
        }
        $byName = \count($ids) > 1;
        $id = $byName
            ? 'match ($name) { ' . implode(', ', array_map(static fn (string $name, string $id): string => "'{$name}' => {$id}", array_keys($ids), $ids)) . ', default => $type }'
            : implode('', $ids);

        return '\\Milpa\\Command\\Declaration\\DeclaredOperation::from(\\' . ltrim($operationFqcn, '\\')
            . '::class, fn (string $type' . ($byName ? ', string $name' : '') . '): object => '
            . ($ids === [] ? '' : '$type === \\Milpa\\Data\\RepositoryInterface::class ? $this->container->get(' . $id . ') : ')
            . '$this->container->get($type)),';
    }

    /**
     * The entities `--entity` names, separated by commas, when the plugin has every one — or none when none was named.
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException when a name is not an entity file of this plugin, or is there twice
     */
    private static function entitiesNamed(GenerationContext $context, string $appDir): array
    {
        $given = trim($context->option('entity') ?? '');
        if ($given === '') {
            return [];
        }
        $named = [];
        foreach (array_map(trim(...), explode(',', $given)) as $entity) {
            if ($entity === '') {
                throw new \InvalidArgumentException("entity «{$given}» has a comma with no name beside it — write entity=<Entity>, or entity=<Entity>,<Entity>");
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $entity) !== 1
                || !is_file($context->root . '/' . $appDir . '/Plugins/' . $context->plugin . '/Entities/' . $entity . '.php')) {
                throw new \InvalidArgumentException(
                    "«{$entity}» is not an entity of plugin «{$context->plugin}» — scaffold it first: make entity {$context->plugin} {$entity}",
                );
            }
            // PHP does not tell one case from another, and both would be one parameter.
            if (isset($named[strtolower($entity)])) {
                throw new \InvalidArgumentException("«{$entity}» is named twice in entity «{$given}» — name each entity once");
            }
            $named[strtolower($entity)] = $entity;
        }

        return array_values($named);
    }

    /**
     * What the guidance says of the repositories `run()` receives.
     *
     * @param list<string> $named the entities the caller named
     * @param list<string> $has   those the plugin has, when none was named
     */
    private static function receives(array $named, array $has): string
    {
        if (\count($named) > 1) {
            $last = array_pop($named);
            $each = static fn (string $entity): string => $entity . ' ($' . self::repositoryParameter($entity) . ')';

            return 'Its run() receives the repositories of ' . implode(', ', array_map($each, $named)) . ' and ' . $each($last) . '. '
                . 'Its entry in operations() tells them apart by the name of the parameter — fn (string $type, string $name): object — so rename one in both places. ';
        }

        return match (true) {
            $named !== [] => "Its run() receives the repository of {$named[0]}. ",
            \count($has) === 1 => "Its run() receives the repository of {$has[0]} — the only entity of this plugin. ",
            $has !== [] => 'Its run() receives NO repository: this plugin has several entities (' . implode(', ', $has)
                . ') and none was named — if it stores or reads rows, scaffold it with entity=<Entity>. If it works over several, name them all: entity=<Entity>,<Entity>. ',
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
            $uses = [...$entityFqcns, ...$uses, 'Milpa\\Data\\RepositoryInterface'];
            sort($uses);
        }

        return implode("\n", array_map(static fn (string $use): string => "use {$use};", $uses)) . "\n";
    }

    /**
     * The constructor the `--fields` declare — the operation's input contract — or nothing.
     *
     * Required inputs are emitted first and optional inputs after them so PHP always receives a valid parameter order
     * (greenhouse evidence/1297).
     *
     * @throws \InvalidArgumentException for a field or default value this scaffold cannot declare fail-closed
     */
    private static function constructor(?string $fields): string
    {
        $required = [];
        $optional = [];
        $documented = '';
        foreach (self::inputsIn($fields) as ['field' => $field, 'name' => $name, 'php' => $type, 'nullable' => $nullable, 'default' => $default]) {
            $parameter = '        public readonly ' . ($nullable ? '?' : '') . "{$type} \${$name}";
            if ($default !== null || $nullable) {
                $optional[] = $parameter . ' = ' . self::renderDefault($default ?? 'null', $type, $nullable, $field) . ',';
            } else {
                $required[] = $parameter . ',';
            }
            // An array says nothing of its values, and the analyser of a house asks (missingType.iterableValue).
            $documented .= $type === 'array' ? '     * @param array<mixed>' . ($nullable ? '|null' : '') . " \${$name}\n" : '';
        }
        if ($required === [] && $optional === []) {
            return '';
        }

        return ($documented === '' ? '' : "    /**\n{$documented}     */\n")
            . "    public function __construct(\n" . implode("\n", [...$required, ...$optional]) . "\n    ) {\n    }\n\n";
    }

    /**
     * The inputs the `--fields` name, read strictly.
     *
     * Supports required (`name:type`), nullable optional (`?name:type` or `name:?type`, with optional `=null` or typed
     * default), and non-null optional with a typed default (`name:type=default`, e.g. `page:int=1`, `order:string=asc`,
     * `active:bool=true`). A length after `string` and a precision after `decimal` are read as an entity's field has
     * them, and no input contract holds them: `unheld` is what the body has to check itself.
     *
     * @return list<array{field: string, name: string, php: string, nullable: bool, default: ?string, unheld: ?string}>
     *
     * @throws \InvalidArgumentException for a field that is not one
     */
    private static function inputsIn(?string $fields): array
    {
        $inputs = [];
        foreach (self::fieldsIn($fields ?? '') as $field) {
            if (preg_match('/^(\??)\s*([A-Za-z_][A-Za-z0-9_]*)\s*:\s*(\??)\s*enum(?=\s*(?::|=|$))(?:\s*:\s*\\\\?([A-Za-z_][A-Za-z0-9_]*)(?![\w\\\\]))?/', $field, $enum) === 1) {
                throw new \InvalidArgumentException(
                    "«{$field}» is an enum, and an operation scaffold declares scalar inputs — write " . ($enum[1] . $enum[3] === '' ? '' : '?')
                    . "{$enum[2]}:string and check it against " . ($enum[4] ?? 'the enum') . ' in run(), or, once scaffolded, give that parameter of the constructor '
                    . 'the enum as its type: its cases become the values it admits. enum:<Class>(case1,case2) is for make entity, crud, resource and form',
                );
            }
            $read = preg_match('/^(\??)([A-Za-z_][A-Za-z0-9_]*):(\??)([a-z]+)(?::([^=]*))?(?:=(.*))?$/D', $field, $parts, \PREG_UNMATCHED_AS_NULL);
            $type = $parts[4] ?? '';
            $modifier = $parts[5] ?? null;
            if ($read !== 1 || !isset(self::INPUTS[$type]) || !self::modifies($type, $modifier)) {
                throw new \InvalidArgumentException(
                    "«{$field}» is not an input an operation scaffold declares — it is name:type, with type one of "
                    . implode(', ', array_keys(self::INPUTS)) . '; a length may follow string (name:string:120) and a precision decimal (name:decimal:10,2); '
                    . 'mark optional fields with ? (?name:type or name:?type) or a default (name:type=value)',
                );
            }
            $name = (string) $parts[2];
            $inputs[] = [
                'field' => $field,
                'name' => $name,
                'php' => self::INPUTS[$type],
                'nullable' => $parts[1] === '?' || $parts[3] === '?',
                'default' => $parts[6] ?? null,
                'unheld' => match (true) {
                    $modifier !== null => "{$name}:{$type}:{$modifier}",
                    \in_array($type, self::FORMS, true) => "{$name}:{$type}",
                    default => null,
                },
            ];
        }

        return $inputs;
    }

    /**
     * The fields of a `--fields`, each whole: the comma in `name:decimal:10,2`, and those inside the parenthesis of
     * `name:enum:Kind(a,b)`, belong to its type, as they do for {@see \Milpa\DevTools\Make\FieldParser}. Any other comma
     * ends a field, and so does one in a default, which is text.
     *
     * @return list<string>
     */
    private static function fieldsIn(string $fields): array
    {
        $whole = [];
        foreach (explode(',', $fields) as $piece) {
            $last = array_key_last($whole);
            if ($last !== null && (self::isOpen($whole[$last])
                || preg_match('/^\d+\s*(?:=|$)/D', $piece) === 1 && preg_match('/^\s*\??\w+:\??decimal:\d+$/D', $whole[$last]) === 1)) {
                $whole[$last] .= ',' . $piece;
            } else {
                $whole[] = $piece;
            }
        }

        return array_values(array_filter(array_map(trim(...), $whole), static fn (string $field): bool => $field !== ''));
    }

    /** Whether a field still has a parenthesis to close in its type. Its default, after the `=`, is text and has none. */
    private static function isOpen(string $field): bool
    {
        $depth = 0;
        foreach (str_split($field) as $character) {
            if ($character === '=' && $depth === 0) {
                return false;
            }
            $depth = max(0, $depth + match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            });
        }

        return $depth > 0;
    }

    /** Whether `$modifier` is one its type takes. None is always one; a scale past its precision is not a number SQL holds. */
    private static function modifies(string $type, ?string $modifier): bool
    {
        if ($modifier === null) {
            return true;
        }

        return isset(self::MODIFIERS[$type]) && preg_match(self::MODIFIERS[$type], $modifier, $said) === 1
            && (int) ($said[2] ?? 0) <= (int) ($said[1] ?? 0);
    }

    /** What the inputs say and their contract does not hold, for whoever writes the body — or nothing. */
    private static function unheldIn(?string $fields): string
    {
        $unheld = array_filter(array_column(self::inputsIn($fields), 'unheld'));

        return $unheld === [] ? '' : 'run() has to check what the input contract does not: ' . implode(', ', $unheld) . '. '
            . (preg_grep('/:json$/', $unheld) === [] ? '' : 'A json input is a JSON list: its contract (type: array) refuses an object, so take '
                . 'pairs as a list of {key, value}, or each key as a field of its own. ');
    }

    /**
     * Validates and renders the default literal of an optional operation parameter: a scalar, or the empty list.
     *
     * @throws \InvalidArgumentException when the default does not match the declared PHP type
     */
    private static function renderDefault(string $raw, string $phpType, bool $nullable, string $field): string
    {
        $trimmed = trim($raw);
        if (strtolower($trimmed) === 'null') {
            if (!$nullable) {
                throw new \InvalidArgumentException("«{$field}» declares default null on non-nullable {$phpType} — mark it nullable (?{$phpType})");
            }

            return 'null';
        }

        if ($phpType === 'int') {
            if (preg_match('/^-?\d+$/', $trimmed) !== 1) {
                throw new \InvalidArgumentException("«{$field}» has invalid int default «{$trimmed}»");
            }

            return $trimmed;
        }

        if ($phpType === 'float') {
            if (preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed) !== 1) {
                throw new \InvalidArgumentException("«{$field}» has invalid float default «{$trimmed}»");
            }

            return str_contains($trimmed, '.') ? $trimmed : $trimmed . '.0';
        }

        if ($phpType === 'bool') {
            $lower = strtolower($trimmed);
            if ($lower !== 'true' && $lower !== 'false') {
                throw new \InvalidArgumentException("«{$field}» has invalid bool default «{$trimmed}» — use true or false");
            }

            return $lower;
        }

        if ($phpType === 'array') {
            return $trimmed === '[]' ? '[]' : throw new \InvalidArgumentException("«{$field}» has invalid json default «{$trimmed}» — use [], or mark it nullable");
        }

        // Strip matching outer single or double quotes when provided, then render safely as single-quoted PHP string.
        if (\strlen($trimmed) >= 2 && (($trimmed[0] === "'" && $trimmed[-1] === "'") || ($trimmed[0] === '"' && $trimmed[-1] === '"'))) {
            $trimmed = substr($trimmed, 1, -1);
        }

        return "'" . self::singleQuoted($trimmed) . "'";
    }

    /**
     * The parameters of `run()`: the repository of each entity it works over, then one collaborator per `--needs` class,
     * fully qualified.
     *
     * @param list<string> $repositories the parameter of each repository
     *
     * @throws \InvalidArgumentException when two would have one type: their entry could not tell them apart
     */
    private static function collaborators(array $repositories, ?string $needs): string
    {
        $seen = array_fill_keys($repositories, true);
        $types = $repositories === [] ? [] : ['milpa\\data\\repositoryinterface' => true];
        $parameters = array_map(static fn (string $name): string => "RepositoryInterface \${$name}", $repositories);
        foreach (explode(',', $needs ?? '') as $fqcn) {
            $fqcn = ltrim(trim($fqcn), '\\');
            if ($fqcn === '') {
                continue;
            }
            if (isset($types[strtolower($fqcn)])) {
                throw new \InvalidArgumentException($repositories !== [] && strcasecmp($fqcn, 'Milpa\\Data\\RepositoryInterface') === 0
                    ? "needs does not say which entity «{$fqcn}» is of — name each entity in entity=<Entity>,<Entity>"
                    : "«{$fqcn}» is named twice in needs — it is found by its type, so run() takes it once");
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

    /** `ShipWidget` → `ship-widget`. */
    private static function kebab(string $value): string
    {
        return \Milpa\DevTools\Make\Support\GeneratorSupport::kebab($value);
    }

    /** Escapes `\` and `'` so `$value` is safe inside a single-quoted PHP string literal. */
    private static function singleQuoted(string $value): string
    {
        return \Milpa\DevTools\Make\Support\GeneratorSupport::singleQuoted($value);
    }
}
