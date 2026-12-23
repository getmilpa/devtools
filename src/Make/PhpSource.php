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
 * Structural anchors in a single parsed PHP file.
 *
 * Keep byte positions on the significant tokens. Strings and comments never supply delimiters,
 * while interpolation and attributes open scopes that end with the ordinary closing punctuation.
 * No class is loaded and no application code is evaluated.
 *
 * @internal
 */
final readonly class PhpSource
{
    /** @var list<\PhpToken> */
    public array $tokens;

    /** Parse once. The caller decides how to report a syntax error. */
    public function __construct(string $contents)
    {
        $this->tokens = array_values(array_filter(
            \PhpToken::tokenize($contents, TOKEN_PARSE),
            static fn (\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /**
     * Find the next token with one of these IDs, excluding both endpoints.
     *
     * @param list<int> $ids
     */
    public function find(array $ids, int $after, int $before): ?int
    {
        for ($i = $after + 1; $i < $before; ++$i) {
            if ($this->tokens[$i]->is($ids)) {
                return $i;
            }
        }

        return null;
    }

    /** Match a body or literal array, including nested interpolation braces and attributes. */
    public function closing(int $open): int
    {
        $array = $this->tokens[$open]->is('[');
        $starts = $array ? [ord('['), T_ATTRIBUTE] : [ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
        $end = ord($array ? ']' : '}');
        $depth = 1;
        for ($i = $open + 1, $n = \count($this->tokens); $i < $n; ++$i) {
            $token = $this->tokens[$i];
            if ($token->is($starts)) {
                ++$depth;
            } elseif ($token->id === $end && --$depth === 0) {
                return $i;
            }
        }

        throw new \RuntimeException('unbalanced braces after the class declaration');
    }

    /**
     * Locate the class declaration, skipping class constants and anonymous classes.
     *
     * @return array{keyword: int, open: int, close: int}
     */
    public function classBody(): array
    {
        foreach ($this->tokens as $index => $token) {
            if (!$token->is(T_CLASS) || ($index > 0 && $this->tokens[$index - 1]->is([T_DOUBLE_COLON, T_NEW]))) {
                continue;
            }
            return $this->bodyAt($index);
        }

        throw new \RuntimeException('no class declaration found');
    }

    /**
     * Match the declaration from the controller's PSR-4 path. A file can include helper
     * classes, bracketed namespaces and class constants in attributes.
     *
     * @return array{keyword: int, open: int, close: int}|null
     */
    private function namedClass(string $fqcn): ?array
    {
        $namespace = '';
        for ($i = 0, $n = \count($this->tokens); $i < $n; ++$i) {
            $token = $this->tokens[$i];
            if ($token->is(T_NAMESPACE)) {
                $namespace = $this->tokens[++$i]->is('{') ? '' : $this->tokens[$i]->text . '\\';
                if ($namespace !== '') {
                    ++$i; // Skip the semicolon or namespace opening brace.
                }
            } elseif ($token->id === ord('{')) {
                $i = $this->closing($i);
            } elseif ($token->is(T_CLASS) && $this->tokens[$i + 1]->is(T_STRING)
                && strcasecmp($namespace . $this->tokens[$i + 1]->text, $fqcn) === 0) {
                return $this->bodyAt($i);
            }
        }

        return null;
    }

    /** @return array{keyword: int, open: int, close: int} */
    private function bodyAt(int $index): array
    {
        $open = $this->find([ord('{')], $index, \count($this->tokens))
            ?? throw new \RuntimeException('unbalanced braces after the class declaration');

        return ['keyword' => $index, 'open' => $open, 'close' => $this->closing($open)];
    }

    /**
     * Locate a concrete method at class level. Skip complete nested blocks so that a closure
     * or another class inside a method can never supply the anchor.
     *
     * @return array{open: int, close: int}|null
     */
    public function method(string $name, ?string $fqcn = null): ?array
    {
        $body = $fqcn === null ? $this->classBody() : $this->namedClass($fqcn);

        return $body === null ? null : $this->methodIn($name, $body['open'], $body['close']);
    }

    /** @return array{open: int, close: int}|null */
    private function methodIn(string $name, int $begin, int $end): ?array
    {
        for ($i = $begin + 1; $i < $end; ++$i) {
            $token = $this->tokens[$i];
            if ($token->id === ord('{')) {
                $i = $this->closing($i);
            } elseif ($token->is(T_FUNCTION) && $this->tokens[$i + 1]->is(T_STRING)
                && strcasecmp($this->tokens[$i + 1]->text, $name) === 0) {
                $open = $this->find([ord('{'), ord(';')], $i + 1, $end);
                if ($open !== null && $this->tokens[$open]->id === ord('{')) {
                    return ['open' => $open, 'close' => $this->closing($open)];
                }
            }
        }

        return null;
    }
}
