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

namespace Milpa\DevTools\Tools;

/**
 * Workflow reader: the block YAML a workflow of the family is written in, or a refusal.
 *
 * It exists for one question, whether a step is really guarded, and a wrong answer there skips tests.
 * So it is not a YAML parser with gaps: it reads a small grammar in which every line can only mean one
 * thing, and throws at anything else. What it returns is what GitHub reads; what it does not know, it
 * does not guess.
 *
 * It reads mappings with plain keys, sequences, block scalars, and values that begin and end on their
 * own line: plain, quoted, or a flat `[a, 'b']`. It refuses anchors, aliases, tags, escapes, nested or
 * multi-line flow, folded blocks, scalars that continue on the next line, repeated keys, tabs in the indentation,
 * documents and directives, and the characters YAML takes for a line break and an editor does not show.
 *
 * Every scalar is a string, as written. A block scalar loses its indentation and its final line breaks.
 */
final class WorkflowReader
{
    /** @var list<string> */
    private array $lines;

    private int $at = 0;

    private function __construct(string $text)
    {
        $this->lines = explode("\n", $text);
    }

    /**
     * Reads a workflow, or throws with the line it could not read.
     *
     * @return array<string, mixed> scalars as strings, mappings and sequences as arrays
     */
    public static function read(string $text): array
    {
        // Text that is not UTF-8 answers false here, which is not zero either.
        if (preg_match('/[^\P{Cc}\n\t]|[\x{2028}\x{2029}\x{FEFF}]/u', $text) !== 0) {
            throw new \RuntimeException('the workflow has characters that cannot be read for certain');
        }

        return (new self($text))->mapping(0);
    }

    /** @return array<string, mixed> */
    private function mapping(int $indent): array
    {
        $mapping = [];
        $seen = [];

        while (($line = $this->line()) !== null && $line[0] >= $indent) {
            if ($line[0] > $indent || preg_match('/\A([A-Za-z_][\w.-]*):(?: +(.*))?\z/', $line[1], $entry) !== 1 || isset($seen[strtolower($entry[1])])) {
                $this->refuse();
            }
            $seen[strtolower($entry[1])] = true;
            ++$this->at;
            $mapping[$entry[1]] = $this->value($entry[2] ?? '', $indent);
        }

        return $mapping;
    }

    /** @return list<mixed> */
    private function sequence(int $indent): array
    {
        $sequence = [];

        while (($line = $this->line()) !== null && $line[0] >= $indent && str_starts_with($line[1], '- ')) {
            if ($line[0] > $indent || preg_match('/\A-( +)([^\s#-].*)\z/', $line[1], $item) !== 1) {
                $this->refuse();
            }
            if (preg_match('/\A[A-Za-z_][\w.-]*:(?: |\z)/', $item[2]) === 1) {
                // The mapping of an item begins on the line of its dash, one column per character later.
                $column = $indent + 1 + \strlen($item[1]);
                array_splice($this->lines, $this->at, 1, [str_repeat(' ', $column) . $item[2]]);
                $sequence[] = $this->mapping($column);
            } else {
                $sequence[] = $this->scalar($item[2]);
                ++$this->at;
            }
        }

        return $sequence;
    }

    /** The value of a key, after its line was taken. */
    private function value(string $rest, int $indent): mixed
    {
        if (preg_match('/\A\|[+-]?(?: +#.*)?\z/', $rest) === 1) {
            return $this->block($indent);
        }
        if ($rest !== '' && $rest[0] !== '#') {
            --$this->at;
            $value = $this->scalar($rest);
            ++$this->at;

            return $value;
        }

        $next = $this->line();
        if ($next !== null && str_starts_with($next[1], '- ') && $next[0] >= $indent) {
            return $this->sequence($next[0]);
        }

        return $next !== null && $next[0] > $indent ? $this->mapping($next[0]) : '';
    }

    /**
     * A block scalar. Its first line with text sets the indentation; a blank line before it with more
     * spaces would set another one, and a line between the two indentations belongs to nothing.
     */
    private function block(int $indent): string
    {
        $text = [];
        $column = null;
        $blank = 0;

        for (; isset($this->lines[$this->at]); ++$this->at) {
            $line = $this->lines[$this->at];
            $spaces = strspn($line, ' ');
            if ($spaces === \strlen($line)) {
                $blank = max($blank, $spaces);
                $text[] = $column === null ? '' : substr($line, $column);
                continue;
            }
            if ($spaces <= $indent) {
                break;
            }
            if ($column === null) {
                $column = $spaces;
                if ($blank > $column || $line[$column] === "\t") {
                    $this->refuse();
                }
            }
            if ($spaces < $column) {
                $this->refuse();
            }
            $text[] = substr($line, $column);
        }

        return rtrim(implode("\n", $text), "\n");
    }

    /**
     * A value that ends on its own line, without its comment.
     *
     * @return string|list<string>
     */
    private function scalar(string $text): string|array
    {
        if (preg_match('/\A(?:"([^"\\\\]*)"|\'((?:[^\']|\'\')*)\')(?: +#.*)?\z/', $text, $quoted, \PREG_UNMATCHED_AS_NULL) === 1) {
            return $quoted[1] ?? str_replace("''", "'", (string) $quoted[2]);
        }

        if (preg_match('/\A\[([^\[\]]*)\](?: +#.*)?\z/', $text, $flow) === 1) {
            $items = trim($flow[1]) === '' ? [] : explode(',', $flow[1]);

            return array_map(fn (string $item): string => preg_match('~\A *(?:"([^"\\\\]*)"|\'([^\']*)\'|([\w./][\w./-]*)) *\z~', $item, $one, \PREG_UNMATCHED_AS_NULL) === 1
                ? $one[1] ?? $one[2] ?? (string) $one[3]
                : $this->refuse(), $items);
        }

        $plain = rtrim((string) preg_replace('/ +#.*\z/', '', $text), ' ');
        if (preg_match('/\A(?:[\[\]{}&*!|>\'"%@`,?#:]|-(?: |\z))|: |:\z/', $plain) === 1) {
            $this->refuse();
        }

        return $plain;
    }

    /**
     * The next line that says something, as its indentation and its text; null at the end.
     *
     * @return array{int, string}|null
     */
    private function line(): ?array
    {
        for (; isset($this->lines[$this->at]); ++$this->at) {
            $text = trim($this->lines[$this->at], ' ');
            if ($text !== '' && $text[0] !== '#') {
                return str_contains($text, "\t") ? $this->refuse() : [strspn($this->lines[$this->at], ' '), $text];
            }
        }

        return null;
    }

    private function refuse(): never
    {
        throw new \RuntimeException('line ' . ($this->at + 1) . ' of the workflow cannot be read for certain');
    }
}
