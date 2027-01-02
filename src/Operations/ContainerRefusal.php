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
 * Formats container-construction refusals for routed controllers, plugins, and shared repository bindings.
 *
 * @phpstan-import-type UnresolvableParam from ConstructionProbe
 * @phpstan-import-type ControllerFailure from ConstructionProbe
 * @phpstan-import-type ServiceFailure from ConstructionProbe
 * @phpstan-import-type BootOrderFailure from ConstructionProbe
 * @phpstan-import-type ProbeResult from ConstructionProbe
 *
 * @internal
 */
final class ContainerRefusal
{
    /** Shared invariant explaining why per-entity repositories must never be bound under shared interfaces. */
    private const SHARED_REPO_WHY = "every entity has its own repository under Entity::class . 'Repository', and binding the shared interface collides across entities (handing one entity's rows to every repository parameter). "
        . "Do not re-register another plugin's Entity::class . 'Repository' either — that throws ServiceRedefinitionException or is silently ignored when the same concrete repository class is already registered.";

    /** The container contracts a controller should not ask for (greenhouse decisions/0541, point 3). */
    private const CONTAINERS = ['Milpa\\Interfaces\\Di\\DIContainerInterface', 'Psr\\Container\\ContainerInterface'];

    /**
     * Format the single-controller container refusal with ordered remediation steps.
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
                . "  1. Create your dedicated typed collaborator class (if it does not exist yet).\n"
                . "  2. Register that typed collaborator in {$plugin}::boot() with the lazy closure factory above.\n"
                . "  3. Update {$class}::__construct(...) to take that typed collaborator instead of " . implode(' / ', $repositories) . " and run implement {$class} again.";
        }

        $lines = self::registerLines($types, '       ', 'the');
        if ($repositories !== []) {
            return $text . "Make it buildable in this order — each step lands on its own:\n"
                . "  1. Create your dedicated typed collaborator class for the repository lookup(s) (if it does not exist yet).\n"
                . "  2. In {$plugin}::boot(), register that typed collaborator with the lazy closure factory above AND register the non-repository interface(s) under their types:\n"
                . $lines . "\n"
                . "  3. Update {$class}::__construct(...) to take your typed collaborator instead of " . implode(' / ', $repositories) . ", then implement {$class} again: the container then fills " . implode(', ', $params) . '.';
        }

        return $text . "Make it buildable in this order — each step lands on its own:\n"
            . "  1. In {$plugin}::boot(), register what the parameter asks for under its type:\n"
            . ($lines === '' ? "       \$this->container->registerService(SomeInterface::class, \$instance);\n" : $lines . "\n")
            . "  2. implement {$class} again: the container then fills " . ($params === [] ? 'those parameters' : implode(', ', $params)) . ".\n"
            . "(Registering the built controller instead — new {$class}(...) in boot() — only lands once {$class} already has that constructor.)";
    }

    /**
     * Format the container refusal for a failed {@see ConstructionProbe::probe()} result.
     *
     * @param ProbeResult $built
     */
    public static function refusalFor(string $plugin, string $class, array $built): string
    {
        $serviceFailures = self::serviceFailureEntries($built);
        $bootOrder = $built['boot_order_failure'] ?? null;
        $bootExtra = $bootOrder === null ? '' : "\nAdditional plugin boot-order failure observed:\n" . self::bootOrderDetail($plugin, $bootOrder);
        if (($built['shared_repositories'] ?? []) !== []) {
            return self::sharedRepositoryRefusal(
                $plugin,
                $class,
                $built['routes'] ?? [],
                $built['shared_repositories'],
                $built['shared_repository_origins'] ?? [],
                isset($built['operation']),
                $built['failures'] ?? [],
                $built['unresolvable'] ?? [],
                ($built['controller_takes_repository'] ?? false) === true,
                $serviceFailures,
            ) . $bootExtra;
        }
        if (($built['failures'] ?? []) !== []) {
            return self::pluginRefusal($plugin, $built['failures'], $serviceFailures) . $bootExtra;
        }
        if ($serviceFailures !== []) {
            return self::serviceRefusal($plugin, $class, $serviceFailures) . $bootExtra;
        }
        if ($bootOrder !== null) {
            return self::bootOrderRefusal($plugin, $bootOrder);
        }

        return self::refusal($plugin, $class, $built['routes'] ?? [], $built['error'] ?? '', $built['unresolvable'] ?? []);
    }

    /**
     * Format the refusal when a plugin's `boot()` fails if booted ahead of earlier sibling plugins.
     *
     * @param BootOrderFailure $failure
     */
    public static function bootOrderRefusal(string $plugin, array $failure): string
    {
        return 'refused: ' . self::bootOrderDetail($plugin, $failure);
    }

    /** @param BootOrderFailure $failure */
    private static function bootOrderDetail(string $plugin, array $failure): string
    {
        $pluginName = $failure['plugin'] !== '' ? $failure['plugin'] : $plugin;
        $service = $failure['service'];
        $missing = $service !== '' ? "«{$service}»" : 'a sibling plugin service';
        $serviceExpr = $service !== '' ? var_export($service, true) : 'SiblingService::class';

        return "«{$pluginName}» depends on plugin boot order — when booted before earlier sibling plugins, {$plugin}::boot() failed to resolve {$missing}.\n"
            . "Plugins must remain boot-order independent: resolve sibling plugin services lazily inside a container factory closure or route/operation handler instead of calling \$container->get() eagerly in boot(), or declare the dependency explicitly via `provides`/`requires` in #[PluginMetadata].\n"
            . "Example inside {$plugin}::boot():\n"
            . "  \$this->container->registerService(MyService::class, fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface \$c): MyService => new MyService(\$c->get({$serviceExpr})));";
    }

    /**
     * Normalize registered-service failure entries from a failed probe payload.
     *
     * @param ProbeResult $built
     *
     * @return list<ServiceFailure>
     */
    private static function serviceFailureEntries(array $built): array
    {
        if (($built['service_failures'] ?? []) !== []) {
            return $built['service_failures'];
        }
        if (isset($built['service']) && ($built['routes'] ?? []) === []) {
            return [[
                'service' => $built['service'],
                'error' => $built['error'] ?? 'registered service construction failed',
                'unresolvable' => $built['unresolvable'] ?? [],
            ] + (isset($built['target_class']) ? ['target_class' => $built['target_class']] : [])];
        }

        return [];
    }

    /**
     * Format the refusal when the container registers `RepositoryInterface::class` or `AtomicRepository::class` directly.
     *
     * @param list<string>            $routes
     * @param list<string>            $sharedRepositories
     * @param array<string, string>   $origins
     * @param list<ControllerFailure> $failures
     * @param list<UnresolvableParam> $unresolvable
     * @param list<ServiceFailure>    $serviceFailures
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
        $normalized = array_map(static fn (string $type): string => ltrim($type, '\\'), $sharedRepositories);
        $scope = $routes === [] ? "«{$class}»" : "«{$class}» (" . implode(' and ', $routes) . ')';
        $where = $origins === []
            ? 'from the plugin or config/boot.php that registered it'
            : 'at ' . implode(', ', array_values(array_unique($origins)));
        $registeredLine = $origins === [] ? '' : 'Registered at: ' . implode(', ', array_map(static fn (string $type, string $at): string => ltrim($type, '\\') . " ({$at})", array_keys($origins), $origins)) . ".\n";
        $why = "Remove the direct Milpa\\Data\\RepositoryInterface / Milpa\\Data\\AtomicRepository registration {$where}: " . self::SHARED_REPO_WHY . "\n";
        $subject = ($targetTakesRepository && $class !== $plugin) ? $class : 'MyController';
        $guidance = $isOperation
            ? "An operation never injects repositories or collaborators into __construct() (which carries only scalar, array, or enum input fields): its run() receives per-entity repositories through the entry in operations(), for example:\n"
                . "       DeclaredOperation::from({$class}::class, fn (string \$type): object => (\$type === \\Milpa\\Data\\RepositoryInterface::class || \$type === 'Milpa\\\\Data\\\\AtomicRepository') ? \$this->container->get(Entity::class . 'Repository') : \$this->container->get(\$type))\n"
                . "(or fn (string \$type, string \$name): object matching by parameter name for multiple entities). If removing the shared binding breaks an existing routed controller on disk, replace it in that same edit with an explicit lazy factory for that controller; then re-run implement {$class}."
            : "To escape an existing shared registration without a deadlock, replace it in ONE edit of that offending plugin's boot() (or config/boot.php) with explicit lazy factory registration(s) for any routed controller currently taking RepositoryInterface/AtomicRepository:\n"
                . "       \$this->container->registerService({$subject}::class, fn (): {$subject} => new {$subject}(\$this->container->get(EntityA::class . 'Repository'), \$this->container->get(EntityB::class . 'Repository')));\n"
                . "That explicit lazy controller factory is already a valid final wiring — once that edit lands, you can freely edit the controller body (for a single-entity CRUD controller, `make crud` registers the built controller directly in boot()).\n"
                . "If you later want to refactor {$subject} to inject a dedicated typed collaborator class (such as PanelData) instead of keeping the explicit controller factory, do so in four steps so every edit lands:\n"
                . "  1. Create the typed collaborator class file (for example PanelData).\n"
                . "  2. In one plugin edit, register that collaborator in boot() with a lazy closure factory reading \$this->container->get(Entity::class . 'Repository') and temporarily remove {$subject}'s explicit factory and its route.\n"
                . "  3. Update {$subject}::__construct(...) to accept that typed collaborator.\n"
                . "  4. Restore {$subject}'s route in the plugin.";

        return "refused: {$scope} cannot land while the container registers " . implode(', ', $normalized) . " directly as a shared service.\n"
            . $registeredLine . $why . $guidance . self::extraFailuresText($class, $failures, $unresolvable, $serviceFailures);
    }

    /**
     * Format the refusal when editing a plugin leaves one or more of its routed controllers unbuildable.
     *
     * @param list<ControllerFailure> $failures
     * @param list<ServiceFailure>    $serviceFailures
     */
    public static function pluginRefusal(string $plugin, array $failures, array $serviceFailures = []): string
    {
        $allUnresolvable = [];
        foreach ($failures as $failure) {
            array_push($allUnresolvable, ...$failure['unresolvable']);
        }
        ['container' => $takesContainer, 'repositories' => $repositories, 'types' => $types] = self::partitionUnresolvable($allUnresolvable);

        $text = "refused: «{$plugin}» broke construction of its routed controller(s) through the container:\n"
            . self::controllerFailureLines($failures) . "\n" . ControllerDependencies::RULE . "\n"
            . ($takesContainer ? self::containerWarning('the controller') : '')
            . ($repositories !== [] ? self::repositoryWarning($plugin, 'the controller') : '');
        $tail = $types === []
            ? "Fix the container registrations in {$plugin}::boot() or the failing controller constructor so every routed controller builds through the container."
            : "Fix the container registrations in {$plugin}::boot() so every routed controller builds:\n"
                . self::registerLines($types, '  ', 'compatible');

        return $text . $tail . self::extraServiceFailuresText($serviceFailures);
    }

    /**
     * Format the refusal when one or more explicitly registered container services cannot be built.
     *
     * @param list<ServiceFailure> $serviceFailures
     */
    public static function serviceRefusal(string $plugin, string $class, array $serviceFailures): string
    {
        $allUnresolvable = [];
        foreach ($serviceFailures as $failure) {
            array_push($allUnresolvable, ...$failure['unresolvable']);
        }
        ['repositories' => $repositories] = self::partitionUnresolvable($allUnresolvable);
        $first = $serviceFailures[0] ?? ['service' => $class, 'error' => 'registered service construction failed', 'unresolvable' => []];
        $serviceEdit = $class !== $plugin;
        $isType = self::serviceIdIsType($first);
        $targetShort = self::targetShortName($first, $serviceEdit && \count($serviceFailures) === 1 ? $class : '');
        $repoNote = $repositories !== []
            ? "Resolve per-entity repositories inside the factory via \$c->get(Entity::class . 'Repository') — never register Milpa\\Data\\RepositoryInterface::class or Milpa\\Data\\AtomicRepository::class directly.\n"
            : '';

        return self::serviceRefusalHeader($plugin, $class, $serviceEdit, $first, $serviceFailures)
            . self::serviceFactoryRule($first['service'], $targetShort, $isType)
            . $repoNote
            . self::serviceRefusalTail($plugin, $class, $serviceEdit, $first['service'], $targetShort, $isType, $serviceFailures);
    }

    /**
     * Format the leading refusal summary for single-service vs multi-service failures.
     *
     * @param ServiceFailure       $first
     * @param list<ServiceFailure> $serviceFailures
     */
    private static function serviceRefusalHeader(string $plugin, string $class, bool $serviceEdit, array $first, array $serviceFailures): string
    {
        if ($serviceEdit && \count($serviceFailures) === 1) {
            $origin = isset($first['origin']) && $first['origin'] !== '' ? "Registered at: {$first['origin']}.\n" : '';

            return "refused: the house cannot build registered service «{$first['service']}» through the container: {$first['error']}."
                . self::missingText($first['unresolvable']) . "\n" . $origin;
        }

        return ($serviceEdit
            ? "refused: the house cannot build registered service(s) targeting «{$class}» through the container:\n"
            : "refused: «{$plugin}» registered service(s) in the container that cannot be built:\n")
            . self::serviceFailureLines($serviceFailures, true) . "\n";
    }

    /**
     * Format the closing remediation guidance for broken registered-service bindings.
     *
     * @param list<ServiceFailure> $serviceFailures
     */
    private static function serviceRefusalTail(string $plugin, string $class, bool $serviceEdit, string $serviceId, string $targetShort, bool $isType, array $serviceFailures): string
    {
        $idRef = $isType ? self::shortName($serviceId) . '::class' : var_export($serviceId, true);
        $externalOrigins = array_values(array_unique(array_filter(
            array_map(static fn (array $f): string => $f['origin'] ?? '', $serviceFailures),
            static fn (string $at): bool => $at !== '' && !str_starts_with($at, $plugin . '.php:'),
        )));
        $where = $externalOrigins !== [] ? 'at ' . implode(', ', $externalOrigins) : "in {$plugin}::boot()";
        $subject = $externalOrigins !== [] ? 'it' : "{$plugin}::boot()";

        return match (true) {
            $serviceEdit && $isType => "Update the registration {$where} to pass an instance or lazy factory closure (if {$subject} currently binds {$idRef} as a bare class string while this constructor is not yet landed, replace it {$where} with an instance or lazy factory closure using today's constructor — or remove that registration — first, then implement {$class} again).",
            $serviceEdit => "Update the registration {$where} to pass an already-built instance for {$idRef} or switch the key to {$targetShort}::class with a lazy factory closure (if {$subject} currently binds {$idRef} as a bare class string while this constructor is not yet landed, update it {$where} using today's constructor — or remove that registration — first, then implement {$class} again).",
            $isType => "Fix the registration {$where} (pass an instance or lazy factory closure, and ensure any collaborators it fetches are registered) or the service constructor so every registered service builds through the container.",
            default => "Fix the registration {$where} (pass an already-built instance for {$idRef}, or register a lazy factory closure under {$targetShort}::class) or the service constructor so every registered service builds through the container.",
        };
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
            } elseif (\in_array($normalized, ConstructionProbe::REPOSITORIES, true)) {
                $repositories[$normalized] = $normalized;
            } else {
                $types[$normalized] = $normalized;
                $params[] = $entry['parameter'];
            }
        }

        return ['container' => $container, 'repositories' => array_values($repositories), 'types' => array_values($types), 'params' => $params];
    }

    /** Actionable guidance explaining why shared repository interfaces are never registered in `boot()` and how to wire typed collaborators. */
    private static function repositoryWarning(string $plugin, string $subject): string
    {
        return "Do not register Milpa\\Data\\RepositoryInterface::class or Milpa\\Data\\AtomicRepository::class in {$plugin}::boot(): "
            . self::SHARED_REPO_WHY . "\n"
            . "Instead, create a dedicated typed collaborator/service class first (for example a per-entity store or a service such as PanelData), register it in {$plugin}::boot() with a lazy closure factory reading \$this->container->get(Entity::class . 'Repository') (so cross-plugin boot order never collides and the service lands cleanly before implement on {$subject}):\n"
            . "       \$this->container->registerService(PanelData::class, fn (): PanelData => new PanelData(\$this->container->get(Entity::class . 'Repository')));\n"
            . "Then inject that typed collaborator class into {$subject}'s constructor (for a single-entity CRUD controller, `make crud` registers the built controller directly in boot()).\n";
    }

    /**
     * Surfaces any additional controller or registered-service construction failures observed alongside a shared repository registration.
     *
     * @param list<ControllerFailure> $failures
     * @param list<UnresolvableParam> $unresolvable
     * @param list<ServiceFailure>    $serviceFailures
     */
    private static function extraFailuresText(string $class, array $failures, array $unresolvable, array $serviceFailures = []): string
    {
        $text = '';
        if ($failures !== []) {
            $text .= "\nAdditional controller construction failure(s) observed:\n" . self::controllerFailureLines($failures);
        } elseif ($serviceFailures === [] && $unresolvable !== []) {
            $text .= "\nAdditional unresolvable dependency on «{$class}»:" . self::missingText($unresolvable);
        }

        return $text . self::extraServiceFailuresText($serviceFailures);
    }

    /**
     * Surfaces registered-service failures alongside another container refusal.
     *
     * @param list<ServiceFailure> $serviceFailures
     */
    private static function extraServiceFailuresText(array $serviceFailures): string
    {
        if ($serviceFailures === []) {
            return '';
        }
        $first = $serviceFailures[0];

        return "\nAdditional registered service construction failure(s) observed:\n"
            . self::serviceFailureLines($serviceFailures) . "\n"
            . rtrim(self::serviceFactoryRule($first['service'], self::targetShortName($first), self::serviceIdIsType($first)));
    }

    /** @param list<ControllerFailure> $failures */
    private static function controllerFailureLines(array $failures): string
    {
        return implode("\n", array_map(static fn (array $f): string => '  - ' . $f['controller'] . ' (' . implode(' and ', $f['routes']) . '): ' . $f['error'] . '.' . self::missingText($f['unresolvable']), $failures));
    }

    /** @param list<ServiceFailure> $serviceFailures */
    private static function serviceFailureLines(array $serviceFailures, bool $withOrigin = false): string
    {
        return implode("\n", array_map(static fn (array $f): string => '  - ' . $f['service'] . ($withOrigin && isset($f['origin']) && $f['origin'] !== '' ? " (registered at {$f['origin']})" : '') . ': ' . $f['error'] . '.' . self::missingText($f['unresolvable']), $serviceFailures));
    }

    /** @param array{service: string, target_class?: string, id_is_type?: bool} $entry */
    private static function serviceIdIsType(array $entry): bool
    {
        if (isset($entry['id_is_type'])) {
            return $entry['id_is_type'];
        }
        $norm = ltrim($entry['service'], '\\');

        return preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/', $norm) === 1
            && strcasecmp($norm, 'Closure') !== 0;
    }

    /** @param array{service: string, target_class?: string} $entry */
    private static function targetShortName(array $entry, string $fallbackClass = ''): string
    {
        $candidate = isset($entry['target_class']) && $entry['target_class'] !== ''
            ? self::shortName($entry['target_class'])
            : ($fallbackClass !== '' ? $fallbackClass : self::shortName($entry['service']));

        return preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $candidate) === 1 ? $candidate : 'Service';
    }

    private static function serviceFactoryRule(string $serviceId, string $targetShort, bool $idIsType): string
    {
        if ($idIsType) {
            $idShort = self::shortName($serviceId);
            $name = $idShort !== '' ? $idShort : $targetShort;

            return "\$container->registerService() accepts an already-built instance (new {$targetShort}(...)) OR a lazy factory closure — not a bare class string when the constructor requires arguments or the class cannot be instantiated directly:\n"
                . "  \$this->container->registerService({$name}::class, fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface \$c): {$name} => new {$targetShort}(...));\n";
        }
        $alias = var_export($serviceId, true);

        return "\$container->registerService() accepts an already-built instance for string alias {$alias} — not a bare class string when the constructor requires arguments (lazy factory closures only work when the service id is an existing class or interface):\n"
            . "  \$this->container->registerService({$alias}, new {$targetShort}(...));\n"
            . "Or register a lazy factory closure under the concrete class/interface name instead:\n"
            . "  \$this->container->registerService({$targetShort}::class, fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface \$c): {$targetShort} => new {$targetShort}(...));\n";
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
