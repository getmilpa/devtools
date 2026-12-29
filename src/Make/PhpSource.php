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

    /** Match a body, a literal array or the arguments of a call, including nested interpolation braces and attributes. */
    public function closing(int $open): int
    {
        [$starts, $end] = match ($this->tokens[$open]->text) {
            '[' => [[ord('['), T_ATTRIBUTE], ord(']')],
            '(' => [[ord('(')], ord(')')],
            default => [[ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], ord('}')],
        };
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

    /** Whether the class says it implements this interface, by whatever name the file gives it. */
    public function implementing(string $interface): bool
    {
        $body = $this->classBody();
        $from = $this->find([T_IMPLEMENTS], $body['keyword'], $body['open']);

        return $from !== null && $this->named($interface, $from, $body['open']) !== [];
    }

    /**
     * Where the class, or one of its methods, uses this other class: `new Name` and `Name::`. A method or a constant of
     * that name is not it, and neither is a class of that name in another namespace.
     *
     * @return list<int>
     */
    public function uses(string $class, ?string $method = null): array
    {
        $span = $method === null ? $this->classBody() : $this->method($method);

        return $span === null ? [] : array_values(array_filter(
            $this->named($class, $span['open'], $span['close']),
            fn (int $at): bool => $this->tokens[$at - 1]->is(T_NEW)
                || ($this->tokens[$at + 1]->is(T_DOUBLE_COLON) && !$this->tokens[$at - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])),
        ));
    }

    /** Whether the code goes on like this after a token, one text for each of the next. */
    public function follows(int $at, string ...$texts): bool
    {
        return $texts === array_column(\array_slice($this->tokens, $at + 1, \count($texts)), 'text');
    }

    /** @return list<int> the names between two tokens that stand for this class, read through the imports of the file */
    private function named(string $class, int $after, int $before): array
    {
        [$namespace, $imports] = $this->imports();
        $found = [];
        for ($i = $after + 1; $i < $before; ++$i) {
            if (!$this->tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                continue;
            }
            $name = $this->tokens[$i]->text;
            $parts = explode('\\', $name, 2);
            [$first, $rest] = [strtolower($parts[0]), $parts[1] ?? null];
            $name = match (true) {
                $first === '' => (string) $rest,
                $this->tokens[$i]->is(T_NAME_RELATIVE) => $namespace . $rest,
                isset($imports[$first]) => $imports[$first] . ($rest === null ? '' : '\\' . $rest),
                default => $namespace . $name,
            };
            if (strcasecmp($name, ltrim($class, '\\')) === 0) {
                $found[] = $i;
            }
        }

        return $found;
    }

    /** @return array{string, array<string, string>} the namespace of the class, and what each imported name stands for */
    private function imports(): array
    {
        $namespace = '';
        $imports = [];
        for ($i = 0, $class = $this->classBody()['keyword']; $i < $class; ++$i) {
            if ($this->tokens[$i]->is(T_NAMESPACE)) {
                $namespace = $this->tokens[$i + 1]->is('{') ? '' : $this->tokens[$i + 1]->text . '\\';
            }
            if (!$this->tokens[$i]->is(T_USE) || $this->tokens[$i + 1]->is([ord('('), T_FUNCTION, T_CONST])) {
                continue;
            }
            for ($group = ''; !$this->tokens[++$i]->is(';');) {
                $name = $this->tokens[$i]->text;
                if ($this->tokens[$i + 1]->is(T_NS_SEPARATOR)) {
                    $group = ltrim($name, '\\') . '\\';
                } elseif ($this->tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    $as = $this->tokens[$i + 1]->is(T_AS) ? $this->tokens[$i += 2]->text : substr('\\' . $name, (int) strrpos('\\' . $name, '\\') + 1);
                    $imports[strtolower($as)] = $group . ltrim($name, '\\');
                }
            }
        }

        return [$namespace, $imports];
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
        $at = $this->functionIn($name, $begin, $end);
        $open = $at === null ? null : $this->find([ord('{'), ord(';')], $at, $end);

        return $open !== null && $this->tokens[$open]->id === ord('{')
            ? ['open' => $open, 'close' => $this->closing($open)] : null;
    }

    /** Where a method of this class body is named, whether or not it has a body of its own. */
    private function functionIn(string $name, int $begin, int $end): ?int
    {
        for ($i = $begin + 1; $i < $end; ++$i) {
            $token = $this->tokens[$i];
            if ($token->id === ord('{')) {
                $i = $this->closing($i);
            } elseif ($token->is(T_FUNCTION) && $this->tokens[$i + 1]->is(T_STRING)
                && strcasecmp($this->tokens[$i + 1]->text, $name) === 0) {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * The parameters a call of this method cannot leave out: neither a default nor variadic. Empty when the class
     * does not declare the method here, which says nothing about one it inherits.
     *
     * @return list<string>
     */
    public function required(string $class, string $method): array
    {
        $body = $this->namedClass($class);
        $at = $body === null ? null : $this->functionIn($method, $body['open'], $body['close']);
        if ($at === null) {
            return [];
        }
        $names = [];
        $name = null;
        // A default, an attribute and a property hook hold commas, variables and equals signs of their own.
        for ($i = $at + 2, $depth = 1; $depth > 0; ++$i) {
            $token = $this->tokens[$i];
            if ($token->is(['(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
            } elseif ($token->is([')', ']', '}'])) {
                --$depth;
            }
            if ($depth === 0 || ($depth === 1 && $token->is(','))) {
                $names[] = $name;
                $name = null;
            } elseif ($depth === 1) {
                $name = match (true) {
                    $token->is(T_VARIABLE) => $name ?? $token->text,
                    $token->is(['=', T_ELLIPSIS]) => '',
                    default => $name,
                };
            }
        }

        return array_values(array_filter($names));
    }
}
