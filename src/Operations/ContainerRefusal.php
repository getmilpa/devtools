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
 * @internal
 */
final class ContainerRefusal
{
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
     * Format the container refusal for a failed {@see ConstructionProbe::probe()} result.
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
     * Format the refusal when the container registers `RepositoryInterface::class` or `AtomicRepository::class` directly.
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
     * Format the refusal when editing a plugin leaves one or more of its routed controllers unbuildable.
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
