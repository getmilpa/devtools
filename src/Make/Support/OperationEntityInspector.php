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

namespace Milpa\DevTools\Make\Support;

/**
 * Canonical path containment and token-level `Milpa\Data\EntityInterface` declaration checks for
 * {@see \Milpa\DevTools\Make\Generators\OperationGenerator}.
 *
 * @internal
 */
final class OperationEntityInspector
{
    /** Valid bare PHP identifier (plugin name or entity class name). */
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /** Canonical lowercase FQCN of the runtime entity contract. */
    private const ENTITY_INTERFACE = 'milpa\\data\\entityinterface';

    /**
     * Resolves `<root>/<appDir>/Plugins/<plugin>/Entities/<entity>.php` strictly inside canonical `$root`,
     * rejecting symlinks on any intermediate directory or the file itself, and verifying that the source
     * declares a concrete class implementing `Milpa\Data\EntityInterface`.
     */
    public static function canonicalEntityFile(string $root, string $appDir, string $plugin, string $entity): ?string
    {
        if (preg_match(self::IDENTIFIER, $plugin) !== 1 || preg_match(self::IDENTIFIER, $entity) !== 1) {
            return null;
        }
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot)) {
            return null;
        }

        $segments = self::directorySegments($appDir, $plugin);
        if ($segments === null) {
            return null;
        }

        $current = $realRoot;
        foreach ($segments as $segment) {
            $next = $current . '/' . $segment;
            if (is_link($next) || !is_dir($next)) {
                return null;
            }
            $resolved = realpath($next);
            if ($resolved === false || $resolved !== $next) {
                return null;
            }
            $current = $resolved;
        }

        $candidate = $current . '/' . $entity . '.php';
        if (is_link($candidate) || !is_file($candidate)) {
            return null;
        }
        $realFile = realpath($candidate);
        if ($realFile === false || $realFile !== $candidate) {
            return null;
        }

        $source = file_get_contents($realFile);
        if ($source === false || !self::declaresEntityClass($source, $entity)) {
            return null;
        }

        return $realFile;
    }

    /**
     * Uses `\PhpToken::tokenize()` to verify that `$source` declares a concrete `class <expectedClass>`
     * (never an `enum`, `interface`, `trait`, `abstract class`, or anonymous `new class`) whose `implements`
     * clause resolves to `Milpa\Data\EntityInterface`.
     */
    public static function declaresEntityClass(string $source, string $expectedClass): bool
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT]),
        ));
        $count = \count($tokens);
        $namespace = '';
        /** @var array<string, string> $imports */
        $imports = [];
        $braceDepth = 0;

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token->id === \ord('{') || $token->is([\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$braceDepth;
                continue;
            }
            if ($token->id === \ord('}')) {
                $braceDepth = max(0, $braceDepth - 1);
                continue;
            }
            if ($braceDepth > 0) {
                continue;
            }
            if ($token->is(\T_NAMESPACE) && ($i + 1 < $count) && !$tokens[$i + 1]->is(\T_NS_SEPARATOR)) {
                [$namespace, $i] = self::readNamespace($tokens, $i, $count);
                $imports = [];
                continue;
            }
            if ($token->is(\T_USE)) {
                $i = self::collectImports($tokens, $i, $count, $imports);
                continue;
            }
            if ($token->is(\T_CLASS) && self::isMatchingConcreteClass($tokens, $i, $count, $expectedClass)) {
                if (self::implementsEntityInterface($tokens, $i + 2, $count, $namespace, $imports)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Builds the validated directory chain `[<appDir segments...>, 'Plugins', $plugin, 'Entities']`.
     *
     * @return list<string>|null
     */
    private static function directorySegments(string $appDir, string $plugin): ?array
    {
        $trimmed = trim($appDir, '/');
        $segments = $trimmed === '' ? [] : explode('/', $trimmed);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                return null;
            }
        }
        $segments[] = 'Plugins';
        $segments[] = $plugin;
        $segments[] = 'Entities';

        return $segments;
    }

    /**
     * Reads a namespace declaration up to `;` or `{`.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array{0: string, 1: int}
     */
    private static function readNamespace(array $tokens, int $start, int $count): array
    {
        $parts = '';
        for ($i = $start + 1; $i < $count; ++$i) {
            if ($tokens[$i]->id === \ord(';') || $tokens[$i]->id === \ord('{')) {
                return [trim($parts, '\\'), $i];
            }
            if ($tokens[$i]->is([\T_STRING, \T_NAME_QUALIFIED, \T_NS_SEPARATOR])) {
                $parts .= $tokens[$i]->text;
            }
        }

        return [trim($parts, '\\'), $count - 1];
    }

    /**
     * Collects top-level class/namespace `use` aliases (including grouped and `as` forms) up to `;`.
     *
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $imports
     */
    private static function collectImports(array $tokens, int $start, int $count, array &$imports): int
    {
        if ($start + 1 >= $count || $tokens[$start + 1]->is([\ord('('), \T_FUNCTION, \T_CONST])) {
            return $start;
        }
        $group = '';
        for ($j = $start + 1; $j < $count && $tokens[$j]->id !== \ord(';'); ++$j) {
            $tok = $tokens[$j];
            if ($tok->is([\T_FUNCTION, \T_CONST])) {
                // Skip function/const items inside grouped `use Foo\{function bar, ClassBaz};`.
                while ($j + 1 < $count && $tokens[$j + 1]->id !== \ord(',') && $tokens[$j + 1]->id !== \ord('}') && $tokens[$j + 1]->id !== \ord(';')) {
                    ++$j;
                }
                continue;
            }
            if ($j + 1 < $count && $tokens[$j + 1]->id === \T_NS_SEPARATOR && $j + 2 < $count && $tokens[$j + 2]->id === \ord('{')) {
                $group = ltrim($tok->text, '\\') . '\\';
                $j += 2;
                continue;
            }
            if (!$tok->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $fqcn = $group . ltrim($tok->text, '\\');
            $alias = ($j + 2 < $count && $tokens[$j + 1]->is(\T_AS) && $tokens[$j + 2]->is(\T_STRING))
                ? $tokens[$j += 2]->text
                : substr('\\' . $fqcn, (int) strrpos('\\' . $fqcn, '\\') + 1);
            $imports[strtolower($alias)] = strtolower($fqcn);
        }

        return $j;
    }

    /**
     * Checks that `$tokens[$index]` is a concrete class declaration named `$expectedClass`
     * (excluding `::class`, `new class`, and `abstract class`).
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isMatchingConcreteClass(array $tokens, int $index, int $count, string $expectedClass): bool
    {
        if ($index + 1 >= $count || !$tokens[$index + 1]->is(\T_STRING) || strcasecmp($tokens[$index + 1]->text, $expectedClass) !== 0) {
            return false;
        }
        if ($index > 0 && $tokens[$index - 1]->is(\T_DOUBLE_COLON)) {
            return false;
        }
        for ($k = $index - 1; $k >= 0; --$k) {
            if ($tokens[$k]->is([\T_FINAL, \T_READONLY])) {
                continue;
            }

            return !$tokens[$k]->is([\T_ABSTRACT, \T_NEW]);
        }

        return true;
    }

    /**
     * Inspects the `implements` list between the class name and `{` for `Milpa\Data\EntityInterface`.
     *
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $imports
     */
    private static function implementsEntityInterface(array $tokens, int $start, int $count, string $namespace, array $imports): bool
    {
        $inImplements = false;
        for ($i = $start; $i < $count && $tokens[$i]->id !== \ord('{'); ++$i) {
            if ($tokens[$i]->is(\T_IMPLEMENTS)) {
                $inImplements = true;
                continue;
            }
            if (!$inImplements || !$tokens[$i]->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE])) {
                continue;
            }
            if (self::resolveName($tokens[$i], $namespace, $imports) === self::ENTITY_INTERFACE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves a PHP class/interface name token to its lowercase FQCN using PHP's namespace & import rules.
     *
     * @param array<string, string> $imports
     */
    private static function resolveName(\PhpToken $token, string $namespace, array $imports): string
    {
        $raw = $token->text;
        $prefix = $namespace !== '' ? strtolower($namespace) . '\\' : '';
        if ($token->is(\T_NAME_FULLY_QUALIFIED)) {
            return strtolower(ltrim($raw, '\\'));
        }
        if ($token->is(\T_NAME_RELATIVE)) {
            return $prefix . strtolower(substr($raw, 10));
        }
        if ($token->is(\T_STRING)) {
            return $imports[strtolower($raw)] ?? ($prefix . strtolower($raw));
        }
        $slash = strpos($raw, '\\');
        if ($slash === false) {
            return $imports[strtolower($raw)] ?? ($prefix . strtolower($raw));
        }
        $head = strtolower(substr($raw, 0, $slash));
        $tail = strtolower(substr($raw, $slash + 1));

        return isset($imports[$head]) ? ($imports[$head] . '\\' . $tail) : ($prefix . strtolower($raw));
    }
}
