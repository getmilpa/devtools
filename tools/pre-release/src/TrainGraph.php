<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tools\PreRelease;

/** Prerequisites for one train. A blocked consumer is different from a member of a cycle. */
final class TrainGraph
{
    /** @var array<string, array<string, true>> consumer => prerequisites */
    private array $needs = [];

    /** @var array<string, true> */
    private array $impossible = [];

    /** @var list<string> */
    private array $incompatible = [];

    /** @var list<array{before:string, after:string, kind:string, constraint:string}> */
    private array $edges = [];

    /** Keep dependency edges unless a known prior release can satisfy the consumer. */
    public function __construct(private readonly TrainInput $input)
    {
        $this->needs = array_fill_keys(array_keys($input->versions), []);
        $conflicts = [];
        foreach ($input->links as $link) {
            if ($link->kind === 'conflict' && $this->needsTarget($link)) {
                $conflicts[$link->owner][$link->target] = true;
            }
        }
        foreach ($input->links as $link) {
            $candidate = $input->versions[$link->target];
            if ($candidate !== null && !$link->accepts($candidate)) {
                $this->impossible[$link->owner] = true;
                $this->incompatible[] = $link->describe() . " is incompatible with $link->target $candidate";
                continue;
            }
            if (!$this->needsTarget($link)) {
                continue;
            }
            // The bridge may run on the previous provider. Until its version is supplied the
            // corresponding prefix remains conditional. Never drop a hard lower bound.
            if (isset($conflicts[$link->target][$link->owner]) && $this->canBridge($link)) {
                continue;
            }
            $this->needs[$link->owner][$link->target] = true;
            $this->edges[] = $link->edge();
        }
    }

    private function needsTarget(TrainLink $link): bool
    {
        $before = $this->input->published[$link->target] ?? null;
        if ($before !== null) {
            return !$link->accepts($before);
        }
        $version = $this->input->versions[$link->target];

        return $link->kind !== 'conflict' || $version === null || $link->intersectsEarlier($version);
    }

    private function canBridge(TrainLink $link): bool
    {
        return $link->kind !== 'conflict'
            && !isset($this->input->published[$link->target])
            && $link->intersectsEarlier($this->input->versions[$link->target]);
    }

    /**
     * Remove each whole frontier at once. The input order and every frontier are lexical.
     *
     * @return array<string, mixed>
     */
    public function plan(): array
    {
        $remaining = $this->needs;
        $levels = [];
        $prefixes = [];
        $selected = [];
        while ($remaining !== []) {
            $ready = array_diff_key(array_filter($remaining, static fn (array $needs): bool => $needs === []), $this->impossible);
            if ($ready === []) {
                break;
            }
            $levels[] = array_keys($ready);
            foreach (array_keys($ready) as $name) {
                $selected[$name] = true;
                $prefixes[] = $this->prefix($selected, \count($levels));
            }
            $remaining = array_diff_key($remaining, $ready);
            foreach ($remaining as $owner => $needs) {
                $remaining[$owner] = array_diff_key($needs, $ready);
            }
        }

        return [
            'scope' => $this->input->productionOnly ? 'changed production links' : 'changed production and development links',
            'versions' => $this->input->versions,
            'published' => (object) $this->input->published,
            'edges' => $this->edges,
            'levels' => $levels,
            'prefixes' => $prefixes,
            'cycles' => self::cycles($remaining),
            'incompatible' => $this->incompatible,
            'blocked' => array_keys($remaining),
        ];
    }

    /**
     * Recheck the selected constraints against candidates or the specific published witnesses.
     * An unknown version cannot certify a prefix. Composer must still solve the whole application.
     *
     * @param array<string, true> $selected
     *
     * @return array{level:int, packages:list<string>, installable:?bool, conditions:list<string>}
     */
    private function prefix(array $selected, int $level): array
    {
        $conditions = [];
        foreach ($this->input->links as $link) {
            if (!isset($selected[$link->owner])) {
                continue;
            }
            $local = isset($selected[$link->target]);
            $version = $local ? $this->input->versions[$link->target] : ($this->input->published[$link->target] ?? null);
            if ($version === null) {
                $conditions[] = ($local ? 'Confirm candidate for ' : 'Confirm published version for ') . $link->describe();
            } elseif (!$link->accepts($version)) {
                throw new Incomplete('Unresolved prerequisite: ' . $link->describe());
            }
        }

        return ['level' => $level, 'packages' => array_keys($selected), 'installable' => $conditions === [] ? true : null, 'conditions' => $conditions];
    }

    /**
     * Group mutually reachable nodes. A downstream node cannot reach itself through the cycle.
     *
     * @param array<string, array<string, true>> $remaining
     *
     * @return list<list<string>>
     */
    private static function cycles(array $remaining): array
    {
        $paths = $remaining;
        foreach (array_keys($remaining) as $through) {
            foreach ($paths as $start => $targets) {
                if (isset($targets[$through])) {
                    $paths[$start] += $paths[$through];
                }
            }
        }
        $seen = $cycles = [];
        foreach ($paths as $start => $targets) {
            if (isset($seen[$start]) || !isset($targets[$start])) {
                continue;
            }
            $group = [];
            foreach ($paths as $other => $destinations) {
                if (isset($targets[$other], $destinations[$start])) {
                    $group[] = $other;
                    $seen[$other] = true;
                }
            }
            $cycles[] = $group;
        }

        return $cycles;
    }
}
