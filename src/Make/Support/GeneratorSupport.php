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
