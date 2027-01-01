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

use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Support\GeneratorSupport;

/**
 * Formats ordered remediation steps when the booted house cannot hand an operation's `run()` its collaborators.
 *
 * @internal
 */
final class OperationCollaboratorGuidance
{
    /**
     * Builds the refusal explaining what `run()` asked for, what the house answered, and the exact fix order.
     *
     * @param string                                                       $pluginDir the plugin's source directory
     * @param string                                                       $fqcn      the operation's class
     * @param list<array{type: string, error: string, parameter?: string}> $unhanded
     */
    public static function format(string $pluginDir, string $plugin, string $class, string $fqcn, string $name, array $unhanded): string
    {
        $asked = implode('; ', array_map(static fn (array $u): string => $u['type'] . (isset($u['parameter']) ? ' $' . $u['parameter'] : '') . ', and the house answered: ' . rtrim($u['error'], '. '), $unhanded));
        $text = "refused: the house cannot hand «{$class}» what its run() works through — «{$name}» asked for {$asked}.\n"
            . "What run() takes is found by the entry that lists this operation in operations() of its plugin, and by nothing else.\n";
        $repoUnhanded = array_values(array_filter($unhanded, static fn (array $u): bool => \in_array($u['type'], ConstructionProbe::REPOSITORIES, true)));
        $others = array_values(array_filter(array_column($unhanded, 'type'), static fn (string $type): bool => !\in_array($type, ConstructionProbe::REPOSITORIES, true)));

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

    /** Returns the unqualified class or interface name from a FQCN. */
    private static function shortName(string $fqcn): string
    {
        return substr((string) strrchr('\\' . $fqcn, '\\'), 1);
    }
}
