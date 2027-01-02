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
 * Only routed controllers are instantiated via `$container->get()`: the house builds nothing else by
 * route name, and invoking arbitrary service constructors or lazy factories during a probe would cause
 * side effects, deadlocks, or false failures when runtime env/network resources are absent. For bare
 * class-string service registrations on Symfony `ContainerBuilder` (`registerService($id, Service::class)`),
 * the probe verifies instantiability and zero-argument constructibility via pure `ReflectionClass` with
 * zero execution (getmilpa/framework#307). A house that does not boot is left UNJUDGED and says so — the
 * boot witness refuses a broken boot at the promotion (0512/0515); a second judge of the same fact would
 * be a second authority. One reason is not left to it: a declaration no contract can be derived from is
 * known from the class alone, and is said here in the words of `milpa/command`.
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
     * `unresolvable` (parameter → type) when it did not. `built: false` may also be returned with
     * `routes: []` when `shared_repositories` is non-empty (a routeless booted plugin or declared
     * operation in a house whose container binds `RepositoryInterface` or `AtomicRepository` directly),
     * or when `service_failures` is non-empty (one or more bare class-string service registrations on
     * `ContainerBuilder` whose target class is missing, not instantiable, incompatible with the service
     * id, or has required constructor parameters); `shared_repository_origins` maps each bound interface
     * to its `File.php:line` origin when known, and `service` names the first failing (or verified bare)
     * registered service id.
     *
     * `operation` is there when the class is an operation the booted house offers (greenhouse evidence/1154): its
     * name, whether the entry that lists it handed `run()` everything it works through, and — when it did not —
     * each type it could not hand with what the house answered, and the parameter when that entry is told its name.
     *
     * `declaration` is there, alone, when the contract of a declared operation cannot be derived — of this class, or
     * of one that keeps the house down while this class is not itself a sound operation: the contract's own sentence.
     *
     * @return array{unjudged?: string, declaration?: string, routes?: list<string>, built?: bool, controller?: string, service?: string, target_class?: string, error?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, service_failures?: list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>, shared_repository_origins?: array<string, string>, controller_takes_repository?: bool, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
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

        return \is_array($answer)
            ? self::interpretAnswer($answer)
            : ['unjudged' => 'the house gave no answer when booted (exit ' . $exit . ')'];
    }

    /**
     * Interpret the decoded JSON payload returned by the child probe script.
     *
     * @param array<mixed> $answer
     *
     * @return array{unjudged?: string, declaration?: string, routes?: list<string>, built?: bool, controller?: string, service?: string, target_class?: string, error?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, service_failures?: list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>, shared_repository_origins?: array<string, string>, controller_takes_repository?: bool, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
     */
    private static function interpretAnswer(array $answer): array
    {
        if (($answer['declaration_error'] ?? false) === true && ($answer['elsewhere'] ?? null) === false && \is_string($answer['reason'] ?? null)) {
            return ['declaration' => $answer['reason']];
        }
        if (($answer['booted'] ?? false) !== true) {
            return ['unjudged' => 'the house did not boot: ' . (\is_string($answer['reason'] ?? null) ? $answer['reason'] : 'no reason given')];
        }

        $asked = self::operationIn($answer);
        $routes = self::stringsIn($answer['routes'] ?? []);
        $shared = self::stringsIn($answer['shared_repositories'] ?? []);
        if ($shared !== [] || ($answer['built'] ?? null) === false) {
            return self::failureIn($answer, $routes, $asked, $shared);
        }
        if ($routes !== []) {
            return ($answer['built'] ?? false) === true
                ? ['routes' => $routes, 'built' => true] + $asked
                : self::failureIn($answer, $routes, $asked);
        }

        return self::nonRoutedSuccess($answer, $asked);
    }

    /**
     * Format a successful non-routed probe result (unprobed or explicitly registered service(s) built).
     *
     * @param array<mixed>                                                                                                                        $answer
     * @param array{}|array{operation: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}} $asked
     *
     * @return array{routes: list<string>, built?: bool, service?: string, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
     */
    private static function nonRoutedSuccess(array $answer, array $asked): array
    {
        if (($answer['built'] ?? null) !== true) {
            return ['routes' => []] + $asked;
        }
        $service = \is_string($answer['service'] ?? null) && $answer['service'] !== '' ? ['service' => $answer['service']] : [];

        return ['routes' => [], 'built' => true] + $service + $asked;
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
     * Strictly read a `string => string` origin map from the decoded child payload.
     *
     * @return array<string, string>
     */
    private static function originsIn(mixed $raw): array
    {
        $origins = [];
        foreach (\is_array($raw) ? $raw : [] as $key => $value) {
            if (\is_string($key) && $key !== '' && \is_string($value) && $value !== '') {
                $origins[ltrim($key, '\\')] = $value;
            }
        }

        return $origins;
    }

    /**
     * Strictly read a container failure payload from the child JSON.
     *
     * @param array<mixed>                                                                                                                        $answer
     * @param list<string>                                                                                                                        $routes
     * @param array{}|array{operation: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}} $asked
     * @param list<string>                                                                                                                        $shared
     *
     * @return array{routes: list<string>, built: bool, controller?: string, service?: string, target_class?: string, error: string, unresolvable: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, service_failures?: list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>, shared_repository_origins?: array<string, string>, controller_takes_repository?: bool, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
     */
    private static function failureIn(array $answer, array $routes, array $asked, array $shared = []): array
    {
        $failures = self::failuresIn($answer['failures'] ?? []);
        $serviceFailures = self::serviceFailuresIn($answer['service_failures'] ?? []);
        $origins = $shared === [] ? [] : self::originsIn($answer['shared_repository_origins'] ?? null);

        return [
            'routes' => $routes,
            'built' => false,
            'error' => self::errorIn($answer['error'] ?? null),
            'unresolvable' => self::unresolvableIn($answer['unresolvable'] ?? []),
        ]
            + (\is_string($answer['controller'] ?? null) && $answer['controller'] !== '' ? ['controller' => $answer['controller']] : [])
            + (\is_string($answer['service'] ?? null) && $answer['service'] !== '' ? ['service' => $answer['service']] : [])
            + (\is_string($answer['target_class'] ?? null) && $answer['target_class'] !== '' ? ['target_class' => $answer['target_class']] : [])
            + ($failures !== [] ? ['failures' => $failures] : [])
            + ($serviceFailures !== [] ? ['service_failures' => $serviceFailures] : [])
            + ($shared !== [] ? ['shared_repositories' => $shared] : [])
            + ($origins !== [] ? ['shared_repository_origins' => $origins] : [])
            + (($answer['controller_takes_repository'] ?? false) === true ? ['controller_takes_repository' => true] : [])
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
     * Strictly read per-service construction failures reported for explicitly registered container services.
     *
     * @return list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}>
     */
    private static function serviceFailuresIn(mixed $raw): array
    {
        return array_values(array_map(
            static fn (array $e): array => [
                'service' => $e['service'],
                'error' => self::errorIn($e['error'] ?? null),
                'unresolvable' => self::unresolvableIn($e['unresolvable'] ?? []),
            ]
                + (\is_string($e['target_class'] ?? null) && $e['target_class'] !== '' ? ['target_class' => $e['target_class']] : [])
                + (\is_bool($e['id_is_type'] ?? null) ? ['id_is_type' => $e['id_is_type']] : [])
                + (\is_string($e['origin'] ?? null) && $e['origin'] !== '' ? ['origin' => $e['origin']] : []),
            array_filter((array) $raw, static fn (mixed $e): bool => \is_array($e) && \is_string($e['service'] ?? null) && $e['service'] !== ''),
        ));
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
        return ContainerRefusal::refusal($plugin, $class, $routes, $error, $unresolvable);
    }

    /**
     * Format the container refusal for a failed {@see self::probe()} result: shared-repository
     * registration first, then per-controller plugin failures, broken registered services, or the
     * single-controller refusal.
     *
     * @param array{routes?: list<string>, error?: string, service?: string, target_class?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, service_failures?: list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>, shared_repository_origins?: array<string, string>, controller_takes_repository?: bool, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}} $built
     */
    public static function refusalFor(string $plugin, string $class, array $built): string
    {
        return ContainerRefusal::refusalFor($plugin, $class, $built);
    }

    /**
     * The refusal when the container registers `RepositoryInterface::class` or `AtomicRepository::class` directly.
     *
     * @param list<string>                                                                                                                                                       $routes
     * @param list<string>                                                                                                                                                       $sharedRepositories
     * @param array<string, string>                                                                                                                                              $origins
     * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>                                   $failures
     * @param list<array{parameter: string, type: string}>                                                                                                                       $unresolvable
     * @param list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}> $serviceFailures
     */
    public static function sharedRepositoryRefusal(
        string $plugin,
        string $class,
        array $routes,
        array $sharedRepositories,
        array $origins = [],
        bool $isOperation = false,
        array $failures = [],
        array $unresolvable = [],
        bool $targetTakesRepository = false,
        array $serviceFailures = [],
    ): string {
        return ContainerRefusal::sharedRepositoryRefusal($plugin, $class, $routes, $sharedRepositories, $origins, $isOperation, $failures, $unresolvable, $targetTakesRepository, $serviceFailures);
    }

    /**
     * The refusal when editing a plugin leaves one or more of its routed controllers unbuildable.
     *
     * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>                                   $failures
     * @param list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}> $serviceFailures
     */
    public static function pluginRefusal(string $plugin, array $failures, array $serviceFailures = []): string
    {
        return ContainerRefusal::pluginRefusal($plugin, $failures, $serviceFailures);
    }

    /**
     * The refusal when one or more explicitly registered container services cannot be built.
     *
     * @param list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}> $serviceFailures
     */
    public static function serviceRefusal(string $plugin, string $class, array $serviceFailures): string
    {
        return ContainerRefusal::serviceRefusal($plugin, $class, $serviceFailures);
    }
}
