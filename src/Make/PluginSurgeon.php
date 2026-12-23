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

namespace Milpa\DevTools\Make;

/**
 * Deterministic, token-based STRUCTURAL insertion into an existing plugin file that carries no
 * `// {marker}` anchor — the closure of the last guidance-prose fallback. When a generator knows the
 * exact registration a postcondition requires, handing it back as text for someone else to paste is
 * an incomplete run, not a deliverable: a measured cattle run had `make entity` create the file,
 * verify it, then return `ok:false` because the repository registration had landed as prose — and
 * the fix was handed to a language model as instructions. {@see MarkerInserter} stays the first
 * choice (an anchor is cheaper and survives any file shape); this class is the second, for files
 * with no anchor but a locatable structure.
 *
 * This is still NOT free-form AST rewriting. Every operation locates ONE unambiguous structural
 * anchor — a method's closing brace, a `return [` list's closing bracket, the class declaration —
 * via `PhpSource`, whose tokenizer atomizes comments and strings so brace counting cannot be
 * fooled by a `}` inside either, and splices at it, byte-preserving everything else. Anything it
 * cannot locate it REFUSES with a named reason (see {@see diagnose()}): failing closed into
 * guidance is the only remaining prose path, and the postcondition report names the file and the
 * reason.
 */
final class PluginSurgeon
{
    /**
     * Why `$contents` cannot be structurally edited — `null` when it can (parseable PHP with one
     * locatable class body). The non-null string is the reason a generator's fallback guidance and
     * the postcondition report must NAME, e.g. `PHP parse error: …`, `no class declaration found`.
     */
    public function diagnose(string $contents): ?string
    {
        try {
            $this->parse($contents)->classBody();

            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /** Whether the class in `$contents` declares a concrete (braced) method named `$method`. */
    public function hasMethod(string $contents, string $method): bool
    {
        try {
            return $this->parse($contents)->method($method) !== null;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Splices `$snippet` at the END of `$method`'s body — immediately before its closing brace,
     * each line re-indented one level deeper than that brace's own line, so the insertion reads as
     * hand-written code wherever the file put the method.
     *
     * @throws \RuntimeException When the file is unparseable, has no class, or has no `$method`.
     */
    public function insertIntoMethod(string $contents, string $method, string $snippet): string
    {
        $source = $this->parse($contents);
        $span = $source->method($method) ?? throw new \RuntimeException("method {$method}() not found");

        return $this->spliceBeforeOffset($contents, $source->tokens[$span['close']]->pos, $snippet);
    }

    /**
     * Splices `$snippet` (one array entry per line, each ending in `,`) at the END of the literal
     * `return [ … ]` list inside `$method` — before its closing `]`, adding the missing trailing
     * comma to the previous entry when the hand-written list lacks one.
     *
     * @throws \RuntimeException When the method is missing, or returns anything other than a
     *                           literal `[…]` array — the fail-closed case the caller reports.
     */
    public function insertIntoReturnArray(string $contents, string $method, string $snippet): string
    {
        $source = $this->parse($contents);
        $span = $source->method($method) ?? throw new \RuntimeException("method {$method}() not found");
        $return = $source->find([T_RETURN], $span['open'], $span['close'])
            ?? throw new \RuntimeException("{$method}() has no return statement to insert into");
        $open = $return + 1;
        if ($source->tokens[$open]->id !== ord('[')) {
            throw new \RuntimeException("{$method}() does not return a literal array");
        }
        $close = $source->closing($open);

        // A hand-written list whose last entry has no trailing comma would turn the splice into a
        // syntax error — add the comma first, then account for the one-byte shift.
        $closeOffset = $source->tokens[$close]->pos;
        $last = $source->tokens[$close - 1];
        if ($close > $open + 1 && !$last->is(',')) {
            $contents = substr_replace($contents, ',', $last->pos + \strlen($last->text), 0);
            ++$closeOffset;
        }

        return $this->spliceBeforeOffset($contents, $closeOffset, $snippet);
    }

    /**
     * Appends a complete `$methodSource` (as {@see wrapMethod()} renders it) at the END of the class
     * body — before the class's closing brace, indented one level in, separated by a blank line from
     * the previous member.
     *
     * @throws \RuntimeException When the file is unparseable or carries no locatable class body.
     */
    public function appendMethod(string $contents, string $methodSource): string
    {
        $source = $this->parse($contents);
        $closeOffset = $source->tokens[$source->classBody()['close']]->pos;
        [$lineStart, $indent] = $this->lineAt($contents, $closeOffset);
        $block = $this->indentBlock($methodSource, $indent . '    ');

        // No blank separator when the class body is empty (its opening brace is the previous line).
        $before = substr($contents, 0, $lineStart);
        $separator = str_ends_with(rtrim($before, " \t"), "{\n") ? '' : "\n";

        return $before . $separator . $block . "\n" . substr($contents, $lineStart);
    }

    /**
     * Adds `implements \$interfaceFqcn` to the class declaration (or appends it to an existing
     * `implements` list) so an appended method is actually reached by the kernel — a `routes()` on a
     * class that never declares `RouteProviderInterface` would be dead code wearing a wiring.
     * Idempotent: when the declaration already mentions the interface (short name or FQCN), the
     * contents come back unchanged.
     *
     * @throws \RuntimeException When the file is unparseable or carries no class declaration.
     */
    public function ensureImplements(string $contents, string $interfaceFqcn): string
    {
        $source = $this->parse($contents);
        $body = $source->classBody();
        $start = $source->tokens[$body['keyword']]->pos;
        $span = substr($contents, $start, $source->tokens[$body['open']]->pos - $start);

        $fqcn = ltrim($interfaceFqcn, '\\');
        $slash = strrpos($fqcn, '\\');
        $short = $slash === false ? $fqcn : substr($fqcn, $slash + 1);
        if (str_contains($span, $short)) {
            return $contents;
        }

        $implements = $source->find([T_IMPLEMENTS], $body['keyword'], $body['open']);
        $last = $source->tokens[$body['open'] - 1];
        $addition = ($implements !== null ? ', ' : ' implements ') . '\\' . $fqcn;

        return substr_replace($contents, $addition, $last->pos + \strlen($last->text), 0);
    }

    /**
     * Renders a complete method source — `$signature` plus a braced `$body` indented one level — in
     * the shape {@see appendMethod()} expects (no outer indentation; that is applied at splice time).
     */
    public function wrapMethod(string $signature, string $body): string
    {
        return $signature . "\n{\n" . $this->indentBlock($body, '    ') . "\n}";
    }

    /** The editing API consistently reports unusable source through a runtime exception. */
    private function parse(string $contents): PhpSource
    {
        try {
            return new PhpSource($contents);
        } catch (\ParseError $e) {
            throw new \RuntimeException('PHP parse error: ' . $e->getMessage());
        }
    }

    /** @return array{int, string, string} Line start, indentation and the full prefix before a delimiter. */
    private function lineAt(string $contents, int $offset): array
    {
        $newline = strrpos(substr($contents, 0, $offset), "\n");
        $start = $newline === false ? 0 : $newline + 1;
        $prefix = substr($contents, $start, $offset - $start);
        preg_match('/\A[ \t]*/', $prefix, $matches);

        return [$start, $matches[0], $prefix];
    }

    /**
     * Splices `$snippet` immediately before the delimiter at `$closeOffset`, re-indented one level
     * deeper than the delimiter's line. A delimiter sharing its line with code (a one-line method
     * body, a single-line `return [];`) is broken onto its own line first, so the result reads as
     * conventionally formatted code either way.
     */
    private function spliceBeforeOffset(string $contents, int $closeOffset, string $snippet): string
    {
        [$lineStart, $indent, $prefix] = $this->lineAt($contents, $closeOffset);
        $block = $this->indentBlock($snippet, $indent . '    ');

        if (trim($prefix) === '') {
            return substr($contents, 0, $lineStart) . $block . "\n" . substr($contents, $lineStart);
        }

        return substr($contents, 0, $closeOffset) . "\n" . $block . "\n" . $indent . substr($contents, $closeOffset);
    }

    /** Indents every non-empty line of `$text` with `$indent`; trailing newlines are trimmed first. */
    private function indentBlock(string $text, string $indent): string
    {
        return implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '' : $indent . $line,
            explode("\n", rtrim($text, "\n")),
        ));
    }
}
