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

namespace Milpa\DevTools\Tests\Tools;

use Milpa\DevTools\Tools\WorkflowReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/tools/workflow-reader.php';

/**
 * The controls of the workflow reader: it reads what GitHub reads, or it says it cannot.
 *
 * A structure it gets wrong could show a guard that is not there, so each way of writing YAML that this
 * grammar does not hold has its own refusal here.
 */
final class AWorkflowIsReadWholeOrRefusedTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function workflowsItReads(): iterable
    {
        yield 'nothing' => ["# only a note\n\n", []];
        yield 'a mapping in another' => ["a:\n  b: c\n  d:\ne: f", ['a' => ['b' => 'c', 'd' => ''], 'e' => 'f']];
        yield 'a key without a value at the end' => ["a:\n  b:\n", ['a' => ['b' => '']]];
        yield 'items inside their key' => ["a:\n  - b\n  - c d\n", ['a' => ['b', 'c d']]];
        yield 'items at the column of their key' => ["a:\n- b\n- c\nd: e\n", ['a' => ['b', 'c'], 'd' => 'e']];
        yield 'items that are mappings' => ["a:\n  - b: c\n    d: e\n  -   b: f\n      d: g\n", ['a' => [['b' => 'c', 'd' => 'e'], ['b' => 'f', 'd' => 'g']]]];
        yield 'an item that begins with a key without a value' => ["a:\n  - b:\n      c: d\n    e: f\n", ['a' => [['b' => ['c' => 'd'], 'e' => 'f']]]];
        yield 'a list that ends inside another' => ["a:\n  - b:\n      - c\n  - d\n", ['a' => [['b' => ['c']], 'd']]];
        yield 'an item with a key without a value' => ["a:\n  - b:\n  - c\n", ['a' => [['b' => ''], 'c']]];
        yield 'comments' => ["a: b # c\n  # d\ne: f#g\nh: # i\n  j: k\nl: 'm' # n\n", ['a' => 'b', 'e' => 'f#g', 'h' => ['j' => 'k'], 'l' => 'm']];
        yield 'quotes' => ["a: \"b: c # d\"\ne: 'it''s'\nf: ''\ng: \"\"\nh: b\"c'd\n", ['a' => 'b: c # d', 'e' => "it's", 'f' => '', 'g' => '', 'h' => "b\"c'd"]];
        yield 'flat lists' => ["a: [b, 'c d', \"8.3\"] # e\nf: []\ng: [ main ]\n", ['a' => ['b', 'c d', '8.3'], 'f' => [], 'g' => ['main']]];
        yield 'expressions' => ["a: \${{ b['c'] }}\nif: a.b != 'false' && c:d\n", ['a' => "\${{ b['c'] }}", 'if' => "a.b != 'false' && c:d"]];
        yield 'a block' => ["a: |\n  b: c\n    - d\n\n  # e\n\n\nf: g\n", ['a' => "b: c\n  - d\n\n# e", 'f' => 'g']];
        yield 'a block with tabs' => ["a: |\n  b\tc\n  \td\n", ['a' => "b\tc\n\td"]];
        yield 'a block with spaces of its own in a blank line' => ["a: |\n  b\n    \n \n  c\n", ['a' => "b\n  \n\nc"]];
        yield 'a block after blank lines' => ["a: |\n\n  \n  b\n", ['a' => "\n\nb"]];
        yield 'a block without text' => ["a: |\nb: c\n", ['a' => '', 'b' => 'c']];
        yield 'a block with a note' => ["a: |- # b\n  c\n  d\n", ['a' => "c\nd"]];
        yield 'a block in an item' => ["a:\n  - b: |\n      c\n    d: e\n", ['a' => [['b' => 'c', 'd' => 'e']]]];
        yield 'a block at the end' => ["a: |+\n  b", ['a' => 'b']];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('workflowsItReads')]
    public function testItReads(string $workflow, array $expected): void
    {
        self::assertSame($expected, WorkflowReader::read($workflow));
    }

    /** @return iterable<string, array{string, int}> the text, and the line that stops it */
    public static function workflowsItRefuses(): iterable
    {
        yield 'a key twice' => ["a: b\nc: d\na: e\n", 3];
        yield 'a key twice in other letters' => ["a: b\nA: c\n", 2];
        yield 'a quoted key' => ["\"a\": b\n", 1];
        yield 'an explicit key' => ["? a\n: b\n", 1];
        yield 'a key without its space' => ["a:b\n", 1];
        yield 'a merge' => ["a:\n  <<: b\n", 2];
        yield 'a line that is not a key' => ["a: b\nc\n", 2];
        yield 'a line indented for no reason' => ["a: b\n  c: d\n", 2];
        yield 'a line between two levels' => ["a:\n    b: c\n  d: e\n", 3];
        yield 'a list where a key goes' => ["a: b\n- c\n", 2];
        yield 'a list as the whole' => ["- a\n", 1];
        yield 'a value that continues' => ["a:\n  - b\n    c\n", 3];
        yield 'an item deeper than its list' => ["a:\n  - b\n    - c\n", 3];
        yield 'an item without a value' => ["a:\n  -\n    b: c\n", 2];
        yield 'a list in a list' => ["a:\n  - - b\n", 2];
        yield 'an item without a value after another' => ["a:\n- b\n-\nc: d\n", 3];
        yield 'an item with a note only' => ["a:\n  - # b\n", 2];
        yield 'a block in a list' => ["a:\n  - |\n    b\n", 2];
        yield 'an anchor' => ["a: &b c\n", 1];
        yield 'an alias' => ["a: *b\n", 1];
        yield 'a tag' => ["a: !!str b\n", 1];
        yield 'an escape' => ["a: \"\\x50\"\n", 1];
        yield 'text after a quote' => ["a: \"b\" c\n", 1];
        yield 'a quote that does not close' => ["a: \"b\n  c\"\n", 1];
        yield 'a single quote that does not close' => ["a: 'b\n  c'\n", 1];
        yield 'a mapping in braces' => ["a: {b: c}\n", 1];
        yield 'a list in a flat list' => ["a: [b, [c]]\n", 1];
        yield 'a mapping in a flat list' => ["a: [b: c]\n", 1];
        yield 'a flat list with a hole' => ["a: [b, , c]\n", 1];
        yield 'a flat list with an escape' => ["a: [\"\\x50\"]\n", 1];
        yield 'a flat list on two lines' => ["a: [b,\n  c]\n", 1];
        yield 'a mapping on one line' => ["a: b: c\n", 1];
        yield 'a value that ends as a key' => ["a: b:\n", 1];
        yield 'a dash as a value' => ["a: - b\n", 1];
        yield 'a dash alone as a value' => ["a: -\n", 1];
        yield 'reserved characters' => ["a: @b\n", 1];
        yield 'a tab between a key and its value' => ["a:\tb\n", 1];
        yield 'a tab as indentation' => ["a:\n\tb: c\n", 2];
        yield 'a tab before a note' => ["a: b\t# c\n", 1];
        yield 'a folded block' => ["a: >-\n  b\n  c\n", 1];
        yield 'a folded block of one line' => ["a: >\n  b\n", 1];
        yield 'a block that says its indentation' => ["a: |2\n    b\n", 1];
        yield 'a block whose indentation falls' => ["a: |\n    b\n  c\n", 3];
        yield 'a block with a longer blank line first' => ["a: |\n     \n  b\n", 3];
        yield 'a block that begins with a tab' => ["a: |\n  \tb\n", 2];
        yield 'a second document' => ["a: b\n---\nc: d\n", 2];
        yield 'the end of a document' => ["a: b\n...\n", 2];
        yield 'a directive' => ["%YAML 1.1\na: b\n", 1];
    }

    #[DataProvider('workflowsItRefuses')]
    public function testItRefuses(string $workflow, int $line): void
    {
        $this->expectExceptionObject(new \RuntimeException("line {$line} of the workflow cannot be read for certain"));
        WorkflowReader::read($workflow);
    }

    public function testItRefusesTheCharactersAnEditorDoesNotShow(): void
    {
        foreach (["\r", "\0", "\x07", "\x0B", "\x0C", "\x7F", "\u{85}", "\u{9B}", "\u{2028}", "\u{2029}", "\u{FEFF}", "\xFF"] as $character) {
            foreach (["a: b{$character}\n", "a: |\n  b{$character}  if: c\n", "# b{$character}\n"] as $workflow) {
                try {
                    WorkflowReader::read($workflow);
                    self::fail('it read ' . bin2hex($character));
                } catch (\RuntimeException $e) {
                    self::assertSame('the workflow has characters that cannot be read for certain', $e->getMessage());
                }
            }
        }

        self::assertSame(['a' => 'más — 日本'], WorkflowReader::read("a: más — 日本\n"));
    }

    public function testItReadsTheWorkflowsOfThisRepository(): void
    {
        $files = glob(\dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [];
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            $workflow = WorkflowReader::read((string) file_get_contents($file));
            self::assertIsArray($workflow['jobs'], $file);
            foreach ($workflow['jobs'] as $id => $job) {
                self::assertTrue(\is_array($job) && (\is_array($job['steps'] ?? null) || \is_string($job['uses'] ?? null)), "{$file}: {$id}");
            }
        }
    }
}
