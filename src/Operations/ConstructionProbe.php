<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

use Milpa\DevTools\Make\ControllerDependencies;

/**
 * Asks a booted house to build a routed controller, the way serving its route does.
 *
 * ── WHY EXECUTION AND NOT A READING OF THE CONSTRUCTOR (greenhouse decisions/0541) ──────────────
 *
 * Rod's first live run (evidence/1071) landed GREEN a controller whose constructor asked for
 * `DIContainerInterface`; nothing registers it, and `GET /blog` went from 200 to 500. A reading would
 * have to guess: an interface may be registered in some plugin's boot(), a concrete class may still
 * refuse to build. The house's own act does not guess — `ContainerHandlerResolver` asks the container
 * for the class a route names — so this runs that act in a child process ({@see self::SCRIPT}), on the
 * root it is given, and reports what the container said.
 *
 * Only a class some route names is built: the house builds nothing else by name, and a judge that
 * constructs what nothing constructs invents the use. A house that does not boot is left UNJUDGED and
 * says so — the boot witness refuses a broken boot at the promotion (0512/0515); a second judge of the
 * same fact would be a second authority. One reason is not left to it: a declaration no contract can be
 * derived from is known from the class alone, and is said here in the words of `milpa/command`.
 */
final class ConstructionProbe
{
    /** The child that boots the house and asks its container; one JSON object on its STDOUT. */
    public const SCRIPT = __DIR__ . '/../../resources/construction-probe.php';

    /**
     * What an operation over stored rows takes: registered by nobody, handed by the entry that names its entity.
     *
     * @internal
     */
    public const REPOSITORIES = ['Milpa\\Data\\RepositoryInterface', 'Milpa\\Data\\AtomicRepository'];

    /** The container contracts a controller should not ask for (greenhouse decisions/0541, point 3). */
    private const CONTAINERS = ['Milpa\\Interfaces\\Di\\DIContainerInterface', 'Psr\\Container\\ContainerInterface'];

    /**
     * @param string|null $php the PHP binary for the child, or `null` for this process's own
     */
    public function __construct(private readonly ?string $php = null)
    {
    }

    /**
     * What the house said about building `$class`.
     *
     * `unjudged` carries the reason nothing was built (no autoloader, a boot that failed, a child that
     * answered nothing); otherwise `routes` lists the routes that name the class — empty when none does —
     * and, when some does, `built` says whether the container gave it back, with `error` and
     * `unresolvable` (parameter → type) when it did not.
     *
     * `operation` is there when the class is an operation the booted house offers (greenhouse evidence/1154): its
     * name, whether the entry that lists it handed `run()` everything it works through, and — when it did not —
     * each type it could not hand with what the house answered, and the parameter when that entry is told its name.
     *
     * `declaration` is there, alone, when the contract of a declared operation cannot be derived — of this class, or
     * of one that keeps the house down while this class is not itself a sound operation: the contract's own sentence.
     *
     * @return array{unjudged?: string, declaration?: string, routes?: list<string>, built?: bool, controller?: string, error?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
     */
    public function probe(string $root, string $class): array
    {
        if (!is_file($root . '/vendor/autoload.php')) {
            return ['unjudged' => 'this app has no vendor/autoload.php'];
        }

        // The same binary `test` runs under; one that cannot start answers nothing, and that is said.
        $php = $this->php ?? \PHP_BINARY;
        exec('timeout 60 ' . escapeshellarg($php) . ' ' . escapeshellarg(self::SCRIPT) . ' '
            . escapeshellarg($root) . ' ' . escapeshellarg($class) . ' 2>/dev/null', $lines, $exit);
        $answer = json_decode(implode("\n", $lines), true);
        if (!\is_array($answer)) {
            return ['unjudged' => 'the house gave no answer when booted (exit ' . $exit . ')'];
        }
        if (($answer['declaration_error'] ?? false) === true && ($answer['elsewhere'] ?? null) === false && \is_string($answer['reason'] ?? null)) {
            return ['declaration' => $answer['reason']];
        }
        if (($answer['booted'] ?? false) !== true) {
            return ['unjudged' => 'the house did not boot: ' . (\is_string($answer['reason'] ?? null) ? $answer['reason'] : 'no reason given')];
        }

        $asked = self::operationIn($answer);
        $routes = self::stringsIn($answer['routes'] ?? []);
        $shared = self::stringsIn($answer['shared_repositories'] ?? []);
        if ($shared !== []) {
            return ['routes' => $routes, 'built' => false, 'error' => self::errorIn($answer['error'] ?? null), 'unresolvable' => [], 'shared_repositories' => $shared] + $asked;
        }
        if ($routes === []) {
            return ['routes' => []] + $asked;
        }
        if (($answer['built'] ?? false) === true) {
            return ['routes' => $routes, 'built' => true] + $asked;
        }

        return self::failureIn($answer, $routes, $asked);
    }

    /**
     * Strictly read a list of strings from a decoded child payload field.
     *
     * @return list<string>
     */
    private static function stringsIn(mixed $raw): array
    {
        return array_values(array_filter((array) $raw, 'is_string'));
    }

    /**
     * Strictly read a container failure payload from the child JSON.
     *
     * @param array<mixed>                                                                                                                        $answer
     * @param list<string>                                                                                                                        $routes
     * @param array{}|array{operation: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}} $asked
     *
     * @return array{routes: list<string>, built: bool, controller?: string, error: string, unresolvable: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
     */
    private static function failureIn(array $answer, array $routes, array $asked): array
    {
        $failures = self::failuresIn($answer['failures'] ?? []);

        return [
            'routes' => $routes,
            'built' => false,
            'error' => self::errorIn($answer['error'] ?? null),
            'unresolvable' => self::unresolvableIn($answer['unresolvable'] ?? []),
        ]
            + (\is_string($answer['controller'] ?? null) && $answer['controller'] !== '' ? ['controller' => $answer['controller']] : [])
            + ($failures !== [] ? ['failures' => $failures] : [])
            + $asked;
    }

    /** Reads a container error string or falls back to the neutral public phrasing. */
    private static function errorIn(mixed $raw): string
    {
        return \is_string($raw) ? $raw : 'the container gave nothing back';
    }

    /**
     * Strictly read unresolvable constructor parameter entries from the child JSON.
     *
     * @return list<array{parameter: string, type: string}>
     */
    private static function unresolvableIn(mixed $raw): array
    {
        return array_values(array_map(static fn (array $e): array => ['parameter' => $e['parameter'], 'type' => $e['type']], array_filter((array) $raw, static fn (mixed $e): bool => \is_array($e) && \is_string($e['parameter'] ?? null) && \is_string($e['type'] ?? null))));
    }

    /**
     * Strictly read per-controller construction failures reported for a plugin class.
     *
     * @return list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>
     */
    private static function failuresIn(mixed $raw): array
    {
        return array_values(array_map(static fn (array $e): array => ['controller' => $e['controller'], 'routes' => self::stringsIn($e['routes'] ?? []), 'error' => self::errorIn($e['error'] ?? null), 'unresolvable' => self::unresolvableIn($e['unresolvable'] ?? [])], array_filter((array) $raw, static fn (mixed $e): bool => \is_array($e) && \is_string($e['controller'] ?? null) && $e['controller'] !== '')));
    }

    /**
     * What the child said of the operation this class is, read strictly — or nothing: it is none.
     *
     * @param array<mixed> $answer
     *
     * @return array{}|array{operation: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
     */
    private static function operationIn(array $answer): array
    {
        $said = $answer['operation'] ?? null;
        if (!\is_array($said) || !\is_string($said['name'] ?? null) || !\is_bool($said['handed'] ?? null)) {
            return [];
        }

        return ['operation' => ['name' => $said['name'], 'handed' => $said['handed'], 'unhanded' => array_values(array_map(static fn (array $e): array => ['type' => $e['type'], 'error' => \is_string($e['error'] ?? null) ? $e['error'] : ''] + (\is_string($e['parameter'] ?? null) ? ['parameter' => $e['parameter']] : []), array_filter((array) ($said['unhanded'] ?? []), static fn (mixed $e): bool => \is_array($e) && \is_string($e['type'] ?? null))))]];
    }

    /**
     * The refusal a model corrects from when the house cannot hand an operation what its `run()` works through:
     * what it asked for, what the house answered, why, and THE WAY with the order in which it lands.
     *
     * ── A REPOSITORY IS REACHED BY ITS ENTITY (greenhouse evidence/1154) ──────────────────────────────────────────
     *
     * `Milpa\Data\RepositoryInterface` is registered by nobody, and should not be: there is one repository per
     * entity, under the id `make entity` gave it. What hands it to `run()` is the entry that lists the operation in
     * its plugin — written with the entity when the operation was scaffolded with one, and by class when it was
     * not. A real resident scaffolded with none, wrote `run()` against the repository, and nothing said a word
     * until the first call. The fix is one exact edit of that entry, and it is written out here: with one entity
     * in the plugin it names it; with several it leaves the name to whoever knows which.
     *
     * Over several entities the entry goes by the name of each parameter (getmilpa/framework#271). What it does not
     * hand then is a name it does not have — a parameter renamed in `run()` — and the names it has are said.
     *
     * Anything else nobody registered is the defect a controller's constructor has, and takes the same fix: its
     * type registered in the plugin's `boot()`.
     *
     * @param string                                                       $pluginDir the plugin's source directory
     * @param string                                                       $fqcn      the operation's class
     * @param list<array{type: string, error: string, parameter?: string}> $unhanded
     */
    public static function unhanded(string $pluginDir, string $plugin, string $class, string $fqcn, string $name, array $unhanded): string
    {
        return OperationCollaboratorGuidance::format($pluginDir, $plugin, $class, $fqcn, $name, $unhanded);
    }

    /**
     * The refusal a model corrects from: which route asks, what could not be filled, the rule, and the ORDER
     * in which the fix lands.
     *
     * ── WHY THE PARAMETER'S TYPE AND NOT THE BUILT CONTROLLER (greenhouse evidence/1075) ──────────────
     *
     * The first version said «register the built controller in boot()». A real resident followed it and hit a
     * wall: `new BlogController($repository)` in the plugin is refused by static analysis while the live
     * controller has no such constructor, and the controller is refused by THIS judge until something is
     * registered. Registering the parameter's TYPE names no controller, so it lands on its own — and then the
     * container fills the parameter and the controller lands.
     *
     * @param list<string>                                 $routes
     * @param list<array{parameter: string, type: string}> $unresolvable
     */
    public static function refusal(string $plugin, string $class, array $routes, string $error, array $unresolvable): string
    {
        ['container' => $takesContainer, 'repositories' => $repositories, 'types' => $types, 'params' => $params] = self::partitionUnresolvable($unresolvable);

        $text = "refused: the house cannot build «{$class}» — " . implode(' and ', $routes) . " asks the container for it, and the container said: {$error}."
            . self::missingText($unresolvable) . "\n" . ControllerDependencies::RULE . "\n"
            . ($takesContainer ? self::containerWarning($class, ' Then make those parameters buildable as below.') : '')
            . ($repositories !== [] ? self::repositoryWarning($plugin, $class) : '');
        if (!$takesContainer && $repositories === [] && $types === []) {
            return $text . 'The constructor itself failed: fix what it does, or move that work out of the constructor.';
        }
        if ($repositories !== [] && $types === []) {
            return $text . "Make it buildable in this order — each step lands on its own:\n"
                . "  1. Register your dedicated typed collaborator class in {$plugin}::boot() with the lazy closure factory above.\n"
                . "  2. Update {$class}::__construct(...) to take that typed collaborator instead of " . implode(' / ', $repositories) . " and run implement {$class} again.";
        }

        $lines = self::registerLines($types, '       ', 'the');

        return $text . "Make it buildable in this order — each step lands on its own:\n"
            . "  1. In {$plugin}::boot(), register what the parameter asks for under its type:\n"
            . ($lines === '' ? "       \$this->container->registerService(SomeInterface::class, \$instance);\n" : $lines . "\n")
            . "  2. implement {$class} again: the container then fills " . ($params === [] ? 'those parameters' : implode(', ', $params)) . ".\n"
            . "(Registering the built controller instead — new {$class}(...) in boot() — only lands once {$class} already has that constructor.)";
    }

    /**
     * Format the container refusal for a failed {@see self::probe()} result: shared-repository
     * registration first, then per-controller plugin failures, or the single-controller refusal.
     *
     * @param array{routes?: list<string>, error?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>} $built
     */
    public static function refusalFor(string $plugin, string $class, array $built): string
    {
        if (($built['shared_repositories'] ?? []) !== []) {
            return self::sharedRepositoryRefusal($plugin, $class, $built['routes'] ?? [], $built['shared_repositories']);
        }

        return ($built['failures'] ?? []) !== []
            ? self::pluginRefusal($plugin, $built['failures'])
            : self::refusal($plugin, $class, $built['routes'] ?? [], $built['error'] ?? '', $built['unresolvable'] ?? []);
    }

    /**
     * The refusal when a plugin registers `RepositoryInterface::class` or `AtomicRepository::class` directly in the container.
     *
     * @param list<string> $routes
     * @param list<string> $sharedRepositories
     */
    public static function sharedRepositoryRefusal(string $plugin, string $class, array $routes, array $sharedRepositories): string
    {
        $bound = implode(', ', array_map(static fn (string $type): string => ltrim($type, '\\'), $sharedRepositories));
        $scope = $routes === [] ? "«{$class}»" : "«{$class}» (" . implode(' and ', $routes) . ')';

        return "refused: {$scope} cannot land while the container registers {$bound} directly as a shared service.\n"
            . self::repositoryWarning($plugin, $class === $plugin ? 'the controller' : $class, true);
    }

    /**
     * The refusal when editing a plugin leaves one or more of its routed controllers unbuildable.
     *
     * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}> $failures
     */
    public static function pluginRefusal(string $plugin, array $failures): string
    {
        $items = $allUnresolvable = [];
        foreach ($failures as $failure) {
            $items[] = '  - ' . $failure['controller'] . ' (' . implode(' and ', $failure['routes']) . '): ' . $failure['error'] . '.' . self::missingText($failure['unresolvable']);
            array_push($allUnresolvable, ...$failure['unresolvable']);
        }
        ['container' => $takesContainer, 'repositories' => $repositories, 'types' => $types] = self::partitionUnresolvable($allUnresolvable);

        $text = "refused: «{$plugin}» broke construction of its routed controller(s) through the container:\n"
            . implode("\n", $items) . "\n" . ControllerDependencies::RULE . "\n"
            . ($takesContainer ? self::containerWarning('the controller') : '')
            . ($repositories !== [] ? self::repositoryWarning($plugin, 'the controller') : '');
        if ($types === []) {
            return $text . "Fix the container registrations in {$plugin}::boot() or the failing controller constructor so every routed controller builds through the container.";
        }

        return $text . "Fix the container registrations in {$plugin}::boot() so every routed controller builds:\n"
            . self::registerLines($types, '  ', 'compatible');
    }

    /**
     * Classify unresolvable constructor parameters into container contracts, repository contracts, and deduplicated custom types.
     *
     * @param list<array{parameter: string, type: string}> $unresolvable
     *
     * @return array{container: bool, repositories: list<string>, types: list<string>, params: list<string>}
     */
    private static function partitionUnresolvable(array $unresolvable): array
    {
        $container = false;
        $repositories = $types = $params = [];
        foreach ($unresolvable as $entry) {
            $normalized = ltrim($entry['type'], '\\');
            if (\in_array($normalized, self::CONTAINERS, true)) {
                $container = true;
            } elseif (\in_array($normalized, self::REPOSITORIES, true)) {
                $repositories[$normalized] = $normalized;
            } else {
                $types[$normalized] = $normalized;
                $params[] = $entry['parameter'];
            }
        }

        return ['container' => $container, 'repositories' => array_values($repositories), 'types' => array_values($types), 'params' => $params];
    }

    /** Actionable guidance explaining why shared repository interfaces are never registered in `boot()` and how to wire typed collaborators. */
    private static function repositoryWarning(string $plugin, string $subject, bool $alreadyRegistered = false): string
    {
        $lead = $alreadyRegistered
            ? "Remove the direct Milpa\\Data\\RepositoryInterface / Milpa\\Data\\AtomicRepository registration from {$plugin}::boot(): "
            : "Do not register Milpa\\Data\\RepositoryInterface::class or Milpa\\Data\\AtomicRepository::class in {$plugin}::boot(): ";

        return $lead
            . "every entity has its own repository under Entity::class . 'Repository', and binding the shared interface collides across entities (handing one entity's rows to every repository parameter). "
            . "Do not re-register another plugin's Entity::class . 'Repository' either — that throws ServiceRedefinitionException across plugins and storage backends.\n"
            . "Instead, wrap the repository lookup(s) in a dedicated typed collaborator/service class (for example a per-entity store or a service such as PanelData), register it in {$plugin}::boot() with a lazy closure factory reading \$this->container->get(Entity::class . 'Repository') (so cross-plugin boot order never collides and the service lands cleanly before implement on {$subject}):\n"
            . "       \$this->container->registerService(PanelData::class, fn (): PanelData => new PanelData(\$this->container->get(Entity::class . 'Repository')));\n"
            . "Then inject that typed collaborator class into {$subject}'s constructor (for a single-entity CRUD controller, `make crud` registers the built controller directly in boot()).\n";
    }

    /** @param list<string> $types */
    private static function registerLines(array $types, string $indent, string $label): string
    {
        return implode("\n", array_map(static fn (string $type): string => "{$indent}\$this->container->registerService(\\{$type}::class, /* {$label} " . self::shortName($type) . ' instance */);', $types));
    }

    /** @param list<array{parameter: string, type: string}> $unresolvable */
    private static function missingText(array $unresolvable): string
    {
        return $unresolvable === [] ? '' : ' It could not fill ' . implode(', ', array_map(static fn (array $u): string => $u['parameter'] . ' (' . ltrim($u['type'], '\\') . ')', $unresolvable)) . '.';
    }

    private static function containerWarning(string $subject, string $tail = ''): string
    {
        return "Do not take the container: take what {$subject} would pull from it as constructor parameters, not the container — a controller that pulls its collaborators from the container fails at request time, where no trial sees it.{$tail}\n";
    }

    /** Returns the unqualified class or interface name from a FQCN. */
    private static function shortName(string $fqcn): string
    {
        return substr((string) strrchr('\\' . $fqcn, '\\'), 1);
    }
}
