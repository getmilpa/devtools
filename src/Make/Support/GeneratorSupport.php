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

use Milpa\DevTools\Support\ComposerAutoload;

/**
 * Shared deterministic formatting, namespace resolution, and storage snippet helpers for Make generators
 * (greenhouse decisions/0650).
 */
final class GeneratorSupport
{
    /**
     * Resolves the application's primary PSR-4 `[namespace, dir]`, defaulting to `['App', 'src']`.
     *
     * @return array{0: string, 1: string}
     */
    public static function primaryNamespace(string $root): array
    {
        return ComposerAutoload::primaryNamespace($root) ?? ['App', 'src'];
    }

    /**
     * Escapes `\` and `'` for safe embedding inside a single-quoted PHP string literal.
     * Unlike `addslashes()`, double quotes and NUL sequences are not corruptively escaped.
     */
    public static function singleQuoted(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    /**
     * Formats a list of strings as a comma-separated list of single-quoted PHP literals.
     *
     * @param list<string> $values
     */
    public static function quotedList(array $values): string
    {
        return implode(', ', array_map(
            static fn (string $value): string => "'" . self::singleQuoted($value) . "'",
            $values,
        ));
    }

    /** PHP source without its comments, so that what is commented out is not there. The file does not have to parse. */
    public static function withoutComments(string $php): string
    {
        return implode('', array_map(
            static fn (\PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text,
            \PhpToken::tokenize($php),
        ));
    }

    /**
     * What `DeclaredOperation::from()` is given after the class, in the call with which a plugin lists it — or
     * nothing when none does.
     *
     * It ends where that call does, told as PHP tells it: what a method below does, another entry or a comment is no
     * part of it, and a parenthesis inside a text closes nothing.
     */
    public static function entryOf(string $plugin, string $class): string
    {
        $code = self::withoutComments($plugin);
        if (preg_match('/::from\(\s*(?:class:\s*)?\\\\?(?:\w+\\\\)*' . preg_quote($class, '/') . '::class\s*,/', $code, $listed, \PREG_OFFSET_CAPTURE) !== 1) {
            return '';
        }
        $entry = '';
        $open = 1;
        foreach (\PhpToken::tokenize('<?php ' . substr($code, $listed[0][1] + \strlen($listed[0][0]))) as $token) {
            $open += match ($token->id) {
                \ord('(') => 1,
                \ord(')') => -1,
                default => 0,
            };
            if ($open === 0) {
                return $entry;
            }
            $entry .= $token->text;
        }

        return '';
    }

    /**
     * Whether a plugin hands this class to its container: by its whole name, and not as a route does, with an action
     * after it. Who writes a plugin and who checks it ask here.
     */
    public static function registers(string $plugin, string $class): bool
    {
        return preg_match('/\b' . preg_quote($class, '/') . "::class(?!\s*,\s*')/", self::withoutComments($plugin)) === 1;
    }

    /**
     * The same for the repository of an entity, kept under the class and a suffix. The class may go by the name its
     * import gives it, as it does in a plugin called like the entity; and who asks for the repository does not register it.
     */
    public static function registersRepository(string $plugin, string $entity): bool
    {
        $code = self::withoutComments($plugin);
        $name = preg_quote($entity, '/');
        $alias = preg_match("/\\\\{$name}\s+as\s+(\w+)/i", $code, $import) === 1 ? "|{$import[1]}" : '';

        return preg_match("/\b(?:{$name}{$alias})::class\s*\.\s*'Repository'\s*(?:,|=>)/", $code) === 1;
    }

    /**
     * Whether every `Route(...)` declaration naming `$routeName` in `$plugin` carries non-empty middleware.
     *
     * Inspects each token-bounded `Route(...)` call with comments stripped so commented-out middleware,
     * empty array literals (`[]` / `array()`), and middleware declared on a neighbouring route never pass.
     * Supports arbitrary named-argument order (`middleware:` before or after `name:`), the 4th positional
     * argument of `Route::__construct()`, non-empty array literals, and non-empty variables/expressions.
     */
    public static function routeHasMiddleware(string $plugin, string $routeName): bool
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($plugin),
            static fn (\PhpToken $token): bool => !$token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT]),
        ));
        $aliases = self::routeClassAliases($tokens);
        $count = \count($tokens);
        $matched = false;

        for ($i = 0; $i + 2 < $count; ++$i) {
            if (
                !$tokens[$i]->is([\T_NEW, \T_ATTRIBUTE])
                || !self::isRouteClassName($tokens[$i + 1], $aliases)
                || $tokens[$i + 2]->id !== \ord('(')
            ) {
                continue;
            }

            $close = self::matchingCloser($tokens, $i + 2, [\ord('(')], \ord(')'));
            if ($close === null) {
                return false;
            }

            [$nameTokens, $middlewareTokens] = self::extractRouteArguments(
                self::splitCallArguments($tokens, $i + 2, $close),
            );
            if (!self::isNamedRoute($nameTokens, $routeName)) {
                continue;
            }

            $matched = true;
            if (!self::hasNonEmptyMiddleware($middlewareTokens)) {
                return false;
            }
        }

        return $matched;
    }

    /**
     * Collects lowercase local aliases imported for `Milpa\Http\Routing\Route`.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return list<string>
     */
    private static function routeClassAliases(array $tokens): array
    {
        $aliases = [];
        $count = \count($tokens);

        for ($i = 0; $i + 3 < $count; ++$i) {
            if (!$tokens[$i]->is(\T_USE) || $tokens[$i + 1]->is([\ord('('), \T_FUNCTION, \T_CONST])) {
                continue;
            }

            $group = '';
            for ($j = $i + 1; $j < $count && $tokens[$j]->id !== \ord(';'); ++$j) {
                $token = $tokens[$j];
                if ($j + 1 < $count && $tokens[$j + 1]->id === \T_NS_SEPARATOR) {
                    $group = ltrim($token->text, '\\') . '\\';
                    continue;
                }
                if (!$token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }
                $fqcn = $group . ltrim($token->text, '\\');
                $alias = $j + 2 < $count && $tokens[$j + 1]->is(\T_AS)
                    ? $tokens[$j += 2]->text
                    : substr('\\' . $token->text, (int) strrpos('\\' . $token->text, '\\') + 1);
                if (strcasecmp($fqcn, 'Milpa\\Http\\Routing\\Route') === 0) {
                    $aliases[] = strtolower($alias);
                }
            }
            $i = $j;
        }

        return $aliases;
    }

    /** @param list<string> $aliases */
    private static function isRouteClassName(\PhpToken $token, array $aliases): bool
    {
        if (!$token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE])) {
            return false;
        }

        $name = strtolower(ltrim($token->text, '\\'));

        return $name === 'route'
            || str_ends_with($name, '\\route')
            || \in_array($name, $aliases, true);
    }

    /**
     * @param list<\PhpToken> $tokens
     * @param list<int>       $openIds
     */
    private static function matchingCloser(array $tokens, int $openIndex, array $openIds, int $closeId): ?int
    {
        $depth = 1;
        for ($i = $openIndex + 1, $count = \count($tokens); $i < $count; ++$i) {
            $id = $tokens[$i]->id;
            if (\in_array($id, $openIds, true)) {
                ++$depth;
            } elseif ($id === $closeId && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return list<list<\PhpToken>>
     */
    private static function splitCallArguments(array $tokens, int $openParen, int $closeParen): array
    {
        $args = [];
        $current = [];
        $depth = 0;

        for ($i = $openParen + 1; $i < $closeParen; ++$i) {
            $token = $tokens[$i];
            if (\in_array($token->id, [\ord('('), \ord('['), \ord('{'), \T_ATTRIBUTE, \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                ++$depth;
                $current[] = $token;
                continue;
            }
            if (\in_array($token->id, [\ord(')'), \ord(']'), \ord('}')], true)) {
                --$depth;
                $current[] = $token;
                continue;
            }
            if ($depth === 0 && $token->id === \ord(',')) {
                if ($current !== []) {
                    $args[] = $current;
                    $current = [];
                }
                continue;
            }
            $current[] = $token;
        }

        if ($current !== []) {
            $args[] = $current;
        }

        return $args;
    }

    /**
     * Extracts the `name` and `middleware` argument token slices from a `Route(...)` call's arguments.
     *
     * @param list<list<\PhpToken>> $arguments
     *
     * @return array{0: ?list<\PhpToken>, 1: ?list<\PhpToken>}
     */
    private static function extractRouteArguments(array $arguments): array
    {
        $nameTokens = null;
        $middlewareTokens = null;
        $seenNamed = false;

        foreach ($arguments as $position => $argTokens) {
            if (\count($argTokens) >= 2 && $argTokens[0]->is(\T_STRING) && $argTokens[1]->id === \ord(':')) {
                $seenNamed = true;
                $label = $argTokens[0]->text;
                $value = \array_slice($argTokens, 2);
                if ($label === 'name') {
                    $nameTokens = $value;
                } elseif ($label === 'middleware') {
                    $middlewareTokens = $value;
                }
                continue;
            }
            if ($seenNamed) {
                continue;
            }
            if ($position === 2) {
                $nameTokens = $argTokens;
            } elseif ($position === 3) {
                $middlewareTokens = $argTokens;
            }
        }

        return [$nameTokens, $middlewareTokens];
    }

    /** @param ?list<\PhpToken> $nameTokens */
    private static function isNamedRoute(?array $nameTokens, string $routeName): bool
    {
        if ($nameTokens === null || \count($nameTokens) !== 1 || $nameTokens[0]->id !== \T_CONSTANT_ENCAPSED_STRING) {
            return false;
        }

        $raw = $nameTokens[0]->text;
        $inner = substr($raw, 1, -1);
        $decoded = str_starts_with($raw, "'")
            ? (string) preg_replace('/\\\\([\'\\\\])/', '$1', $inner)
            : stripcslashes($inner);

        return $decoded === $routeName;
    }

    /**
     * Requires a non-empty array literal (`[...]` / `array(...)`) or a non-empty non-null expression.
     *
     * @param ?list<\PhpToken> $tokens
     */
    private static function hasNonEmptyMiddleware(?array $tokens): bool
    {
        if ($tokens === null || $tokens === []) {
            return false;
        }

        $count = \count($tokens);
        if ($tokens[0]->id === \ord('[')) {
            $close = self::matchingCloser($tokens, 0, [\ord('['), \T_ATTRIBUTE], \ord(']'));
            if ($close === $count - 1) {
                return self::sliceHasNonCommaToken($tokens, 1, $close);
            }
        }

        if ($tokens[0]->id === \T_ARRAY && $count >= 2 && $tokens[1]->id === \ord('(')) {
            $close = self::matchingCloser($tokens, 1, [\ord('(')], \ord(')'));
            if ($close === $count - 1) {
                return self::sliceHasNonCommaToken($tokens, 2, $close);
            }
        }

        if ($count === 1 && $tokens[0]->id === \T_STRING && strtolower($tokens[0]->text) === 'null') {
            return false;
        }

        return true;
    }

    /** @param list<\PhpToken> $tokens */
    private static function sliceHasNonCommaToken(array $tokens, int $start, int $end): bool
    {
        for ($i = $start; $i < $end; ++$i) {
            if ($tokens[$i]->id !== \ord(',')) {
                return true;
            }
        }

        return false;
    }

    /** Converts `ShipWidget` or `ship_widget` to `ship-widget`. */
    public static function kebab(string $value): string
    {
        return strtolower(trim((string) preg_replace('/(?<!^)[A-Z]/', '-$0', str_replace('_', '-', $value)), '-'));
    }

    /** Converts `ShipWidget` or `ship-widget` to `ship_widget`. */
    public static function snake(string $value): string
    {
        return strtolower(trim((string) preg_replace('/(?<!^)[A-Z]/', '_$0', str_replace('-', '_', $value)), '_'));
    }

    /**
     * Renders the canonical fully-qualified `storage` config lookup snippet for generated `boot()` methods.
     */
    public static function storageLookupSnippet(string $table): string
    {
        $safeTable = self::singleQuoted($table);

        return "\$storage = \$this->container->get(\\Milpa\\Runtime\\Config::class)->get('storage', [\n"
            . "    'driver' => 'file',\n"
            . "    'path' => (new \\Milpa\\Runtime\\Support\\RootResolver())->resolve() . '/var/{$safeTable}.json',\n"
            . "]);\n"
            . "\\assert(\\is_array(\$storage));";
    }
}
