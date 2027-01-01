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
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Support\GeneratorSupport;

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

    /** What an operation over stored rows takes: registered by nobody, handed by the entry that names its entity. */
    private const REPOSITORIES = ['Milpa\\Data\\RepositoryInterface', 'Milpa\\Data\\AtomicRepository'];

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
     * @return array{unjudged?: string, declaration?: string, routes?: list<string>, built?: bool, controller?: string, error?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}}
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
        $routes = array_values(array_filter((array) ($answer['routes'] ?? []), 'is_string'));
        if ($routes === []) {
            return ['routes' => []] + $asked;
        }
        if (($answer['built'] ?? false) === true) {
            return ['routes' => $routes, 'built' => true] + $asked;
        }

        $failures = self::failuresIn($answer['failures'] ?? []);

        return [
            'routes' => $routes,
            'built' => false,
            'error' => \is_string($answer['error'] ?? null) ? $answer['error'] : 'the container gave nothing back',
            'unresolvable' => self::unresolvableIn($answer['unresolvable'] ?? []),
        ]
            + (\is_string($answer['controller'] ?? null) && $answer['controller'] !== '' ? ['controller' => $answer['controller']] : [])
            + ($failures !== [] ? ['failures' => $failures] : [])
            + $asked;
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
        return array_values(array_map(static fn (array $e): array => ['controller' => $e['controller'], 'routes' => array_values(array_filter((array) ($e['routes'] ?? []), 'is_string')), 'error' => \is_string($e['error'] ?? null) ? $e['error'] : 'the container gave nothing back', 'unresolvable' => self::unresolvableIn($e['unresolvable'] ?? [])], array_filter((array) $raw, static fn (mixed $e): bool => \is_array($e) && \is_string($e['controller'] ?? null) && $e['controller'] !== '')));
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
        $asked = implode('; ', array_map(static fn (array $u): string => $u['type'] . (isset($u['parameter']) ? ' $' . $u['parameter'] : '') . ', and the house answered: ' . rtrim($u['error'], '. '), $unhanded));
        $text = "refused: the house cannot hand «{$class}» what its run() works through — «{$name}» asked for {$asked}.\n"
            . "What run() takes is found by the entry that lists this operation in operations() of its plugin, and by nothing else.\n";
        $repoUnhanded = array_values(array_filter($unhanded, static fn (array $u): bool => \in_array($u['type'], self::REPOSITORIES, true)));
        $others = array_values(array_filter(array_column($unhanded, 'type'), static fn (string $type): bool => !\in_array($type, self::REPOSITORIES, true)));

        [$repoNote, $steps] = $repoUnhanded === []
            ? ['', []]
            : self::repositoryGuidance($pluginDir, $plugin, $class, $fqcn, $repoUnhanded);
        $text .= $repoNote;
        foreach ($others as $type) {
            $steps[] = "Register «{$type}» in boot() of {$plugin} — \$this->container->registerService(\\" . ltrim($type, '\\')
                . '::class, <how it is built>); — or take a concrete class the container can build.';
        }
        $steps[] = "Then send this same implement plugin={$plugin} class={$class} again.";

        return $text . "In this order:\n" . implode("\n", array_map(static fn (int $n, string $step): string => ($n + 1) . '. ' . $step, array_keys($steps), $steps));
    }

    /**
     * Builds the diagnostic note and ordered remediation steps for unhanded repository collaborators.
     *
     * @param list<array{type: string, error: string, parameter?: string}> $repoUnhanded
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function repositoryGuidance(string $pluginDir, string $plugin, string $class, string $fqcn, array $repoUnhanded): array
    {
        $steps = $wiring = [];
        $multiRepo = false;
        foreach ($repoUnhanded as $entry) {
            if (str_contains($entry['error'], 'does not exist in this app')) {
                $steps[] = "Upgrade milpa/data to 0.7 or later for «{$entry['type']}», or type-hint Milpa\\Data\\RepositoryInterface.";
            } elseif (str_contains($entry['error'], 'does not implement')) {
                $downgrade = $entry['type'] === 'Milpa\\Data\\AtomicRepository' ? ', or type-hint Milpa\\Data\\RepositoryInterface if atomic transitions are not needed' : '';
                $steps[] = "Register a repository implementing «{$entry['type']}» in boot() of {$plugin}{$downgrade}.";
            } elseif (str_contains($entry['error'], 'multiple repository parameters')) {
                $multiRepo = true;
            } else {
                $wiring[] = $entry;
            }
        }

        $namespace = substr($fqcn, 0, (int) strrpos($fqcn, '\\Operations\\'));
        if ($multiRepo) {
            $entities = OperationGenerator::entitiesIn($pluginDir);
            $targets = \count($entities) >= 2
                ? array_map(static fn (string $e): string => "{$namespace}\\Entities\\{$e}", $entities)
                : ["{$namespace}\\Entities\\" . ($entities[0] ?? '<EntityA>'), "{$namespace}\\Entities\\<EntityB>"];

            return ['', [...$steps, "Make the entry that lists it in operations() of {$plugin} distinguish each repository by parameter name (fn (string \$type, string \$name): object) — the named resolver `make` writes is:\n   " . OperationGenerator::entry($fqcn, $targets)]];
        }

        return $wiring === []
            ? ['', $steps]
            : self::repositoryWiringSteps($pluginDir, $plugin, $class, $fqcn, $namespace, $wiring, $steps);
    }

    /**
     * Builds entry-wiring remediation steps when a repository could not be resolved by the plugin's `operations()` entry.
     *
     * @param list<array{type: string, error: string, parameter?: string}> $wiring
     * @param list<string>                                                 $steps
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function repositoryWiringSteps(string $pluginDir, string $plugin, string $class, string $fqcn, string $namespace, array $wiring, array $steps): array
    {
        $source = (string) @file_get_contents($pluginDir . '/' . $plugin . '.php');
        $handed = OperationGenerator::entitiesHandedTo($source, $class);
        $byName = array_diff_key($handed, ['' => true]);
        $repoTypes = array_values(array_unique(array_column($wiring, 'type')));
        if ($byName !== []) {
            $note = 'Its entry hands each repository by the name of its parameter: '
                . implode(', ', array_map(static fn (string $n, string $entity): string => "\${$n} (" . self::shortName($entity) . ')', array_keys($byName), $byName)) . ".\n";
            $more = \in_array('Milpa\\Data\\AtomicRepository', $repoTypes, true) && !str_contains(GeneratorSupport::entryOf($source, $class), 'AtomicRepository')
                ? ["Update the entry in operations() of {$plugin} to resolve 'Milpa\\\\Data\\\\AtomicRepository' alongside \\Milpa\\Data\\RepositoryInterface::class — edit plugin={$plugin} class={$plugin}:\n   " . OperationGenerator::entry($fqcn, array_values($byName))]
                : self::handedByName($plugin, $byName, array_column($wiring, 'parameter'));

            return [$note, [...$steps, ...$more]];
        }

        $entities = OperationGenerator::entitiesIn($pluginDir);
        $byClass = OperationGenerator::entry($fqcn);
        $byEntity = OperationGenerator::entry($fqcn, $handed[''] ?? ($namespace . '\\Entities\\' . (\count($entities) === 1 ? $entities[0] : '<Entity>')));
        if ($entities === []) {
            $steps[] = "Scaffold the entity it stores — make what=entity plugin={$plugin} name=<Entity> fields=….";
        }
        $steps[] = str_contains($source, $byClass)
            ? "Make its entry say which entity — edit plugin={$plugin} class={$plugin} with one {find, replace} pair:\n   find: {$byClass}\n   replace: {$byEntity}"
            : "Make the entry that lists it in operations() of {$plugin} resolve " . implode(' / ', $repoTypes) . " to its entity's repository — the resolver `make` writes is:\n   {$byEntity}";

        return [
            'A repository has no class to be found by: it is reached by its entity, under the id `make entity` registered it with. '
                . ($entities === [] ? "This plugin has no entity yet.\n" : "This plugin's entities: " . implode(', ', $entities) . ".\n"),
            $steps,
        ];
    }

    /**
     * What fixes an entry that hands repositories by name, for each it could not hand: a name it does not have, or one
     * whose repository nobody registered. With no name at all, nobody told it one.
     *
     * @param array<string, string> $byName the entity of each name the entry has
     * @param list<string>          $asked  the parameters it handed nothing for
     *
     * @return list<string>
     */
    private static function handedByName(string $plugin, array $byName, array $asked): array
    {
        if ($asked === []) {
            return ['Update milpa/command to 0.32.3 or later: the one installed tells an entry the type alone, and this one goes by the name of the parameter.'];
        }
        $steps = [];
        $renamed = array_diff($asked, array_keys($byName));
        if ($renamed !== []) {
            $steps[] = 'Name the parameters of run() as its entry does, or add an arm for $' . implode(' and $', $renamed)
                . " to the match of its entry — edit plugin={$plugin} class={$plugin}.";
        }
        foreach (array_intersect_key($byName, array_flip($asked)) as $entity) {
            $steps[] = 'Register the repository of ' . self::shortName($entity) . " in boot() of {$plugin}, under \\{$entity}::class . 'Repository', as `make entity` does.";
        }

        return $steps;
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
        $container = array_values(array_filter($unresolvable, static fn (array $u): bool => \in_array($u['type'], self::CONTAINERS, true)));
        $types = array_values(array_filter($unresolvable, static fn (array $u): bool => !\in_array($u['type'], self::CONTAINERS, true)));

        $text = "refused: the house cannot build «{$class}» — " . implode(' and ', $routes) . " asks the container for it, and the container said: {$error}."
            . self::missingText($unresolvable) . "\n" . ControllerDependencies::RULE . "\n"
            . ($container === [] ? '' : self::containerWarning($class, ' Then make those parameters buildable as below.'));
        if ($types === [] && $container === []) {
            return $text . 'The constructor itself failed: fix what it does, or move that work out of the constructor.';
        }

        $lines = array_map(static fn (array $u): string => "       \$this->container->registerService(\\{$u['type']}::class, /* the " . self::shortName($u['type']) . ' instance */);', $types);

        return $text . "Make it buildable in this order — each step lands on its own:\n"
            . "  1. In {$plugin}::boot(), register what the parameter asks for under its type:\n"
            . ($lines === [] ? "       \$this->container->registerService(SomeInterface::class, \$instance);\n" : implode("\n", $lines) . "\n")
            . "  2. implement {$class} again: the container then fills " . ($types === [] ? 'those parameters' : implode(', ', array_map(static fn (array $u): string => $u['parameter'], $types))) . ".\n"
            . "(Registering the built controller instead — new {$class}(...) in boot() — only lands once {$class} already has that constructor.)";
    }

    /**
     * Format the container refusal for a failed {@see self::probe()} result: per-controller when
     * a plugin edit broke its routed controllers, or the single-controller refusal otherwise.
     *
     * @param array{routes?: list<string>, error?: string, unresolvable?: list<array{parameter: string, type: string}>, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>} $built
     */
    public static function refusalFor(string $plugin, string $class, array $built): string
    {
        return ($built['failures'] ?? []) !== []
            ? self::pluginRefusal($plugin, $built['failures'])
            : self::refusal($plugin, $class, $built['routes'] ?? [], $built['error'] ?? '', $built['unresolvable'] ?? []);
    }

    /**
     * The refusal when editing a plugin leaves one or more of its routed controllers unbuildable.
     *
     * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}> $failures
     */
    public static function pluginRefusal(string $plugin, array $failures): string
    {
        $items = $types = [];
        $takesContainer = false;
        foreach ($failures as $failure) {
            $items[] = '  - ' . $failure['controller'] . ' (' . implode(' and ', $failure['routes']) . '): ' . $failure['error'] . '.' . self::missingText($failure['unresolvable']);
            foreach ($failure['unresolvable'] as $entry) {
                $normalized = ltrim($entry['type'], '\\');
                \in_array($normalized, self::CONTAINERS, true) ? ($takesContainer = true) : ($types[$normalized] = $normalized);
            }
        }

        $text = "refused: «{$plugin}» broke construction of its routed controller(s) through the container:\n"
            . implode("\n", $items) . "\n" . ControllerDependencies::RULE . "\n"
            . ($takesContainer ? self::containerWarning('the controller') : '');
        if ($types === []) {
            return $text . "Fix the container registrations in {$plugin}::boot() or the failing controller constructor so every routed controller builds through the container.";
        }

        return $text . "Fix the container registrations in {$plugin}::boot() so every routed controller builds:\n"
            . implode("\n", array_map(static fn (string $type): string => "  \$this->container->registerService(\\{$type}::class, /* compatible " . self::shortName($type) . ' instance */);', array_values($types)));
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
