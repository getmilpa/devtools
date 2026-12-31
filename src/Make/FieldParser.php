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
 * Parses the `--fields` DSL (`name:type[:mods]`, comma-separated; a `?` before the name or before the type =
 * nullable) into a list of {@see FieldSpec}. Supports scalars (+ length / precision,scale mods), `enum:<Enum>`, and
 * `<name>:belongsTo:<Target>` for callers that can honor or deliberately degrade a relation token.
 * Runtime entity callers pass `supportsRelations: false`, which removes that token from unknown-type
 * suggestions and routes every explicit relation token to the scalar-first refusal.
 */
final class FieldParser
{
    /** @var array<string, array{0: string, 1: string}> DSL type => [php type, doctrine column] */
    private const SCALARS = [
        'string' => ['string', 'string'],
        'text' => ['string', 'text'],
        'int' => ['int', 'integer'],
        'bigint' => ['int', 'bigint'],
        'bool' => ['bool', 'boolean'],
        'float' => ['float', 'float'],
        'decimal' => ['string', 'decimal'],
        'datetime' => ['\DateTime', 'datetime'],
        'date' => ['\DateTime', 'date'],
        'timestamp' => ['\DateTime', 'datetime'],
        'uuid' => ['string', 'guid'],
        'json' => ['array', 'json'],
    ];

    /** What PHP reads as a type or as a value, and lets no class be called. The rest of its words are not even names. */
    private const NOT_A_CLASS = ['self', 'parent', 'bool', 'int', 'float', 'string', 'true', 'false', 'null', 'void', 'iterable', 'object', 'mixed', 'never'];

    /**
     * Parses the full `--fields` DSL string into a list of {@see FieldSpec}.
     *
     * @param bool $supportsRelations Whether the caller can honor a `belongsTo:<Entity>` token
     *
     * @return list<FieldSpec>
     *
     * @throws \InvalidArgumentException when a field cannot be read, or two of them cannot be in one class
     */
    public function parse(string $dsl, bool $supportsRelations = true): array
    {
        $dsl = trim($dsl);
        if ($dsl === '') {
            return [];
        }

        $out = $enums = [];
        foreach (explode(',', $this->splitTopLevel($dsl)) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $field = $this->parseField($token, $supportsRelations);
            // A method and a column do not tell `Name` from `name`.
            if (isset($out[strtolower($field->name)])) {
                throw new \InvalidArgumentException("field name «{$field->name}» is declared twice: each field needs a name of its own");
            }
            if ($field->cases !== [] && ($enums[$field->target] ??= $field->cases) !== $field->cases) {
                throw new \InvalidArgumentException("enum «{$field->target}» is declared twice, with other cases: name each one, or declare its cases once");
            }
            $out[strtolower($field->name)] = $field;
        }

        return array_values($out);
    }

    /**
     * These names are written as code: a property, a column, a class and the path of its file.
     *
     * @throws \InvalidArgumentException when it is not one word
     */
    private static function oneWord(string $name, string $what): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new \InvalidArgumentException("{$what} is not a name: write it as one word, with letters, digits and _, not starting with a digit");
        }
    }

    private function parseField(string $token, bool $supportsRelations): FieldSpec
    {
        $parts = array_map(trim(...), explode(':', $token));
        // One mark each: before the name, or before the type as PHP writes it. A second one is part of no name and no type.
        $name = (string) preg_replace('/^\?\s*/', '', $parts[0]);
        $type = (string) preg_replace('/^\?\s*/', '', $parts[1] ?? '');
        $nullable = $name !== $parts[0] || $type !== ($parts[1] ?? '');

        if ($name === '' || $type === '') {
            throw new \InvalidArgumentException("malformed field '{$token}' (expected name:type)");
        }
        self::oneWord($name, "field name «{$name}»");
        if ($name === 'this') {
            throw new \InvalidArgumentException('field name «this» is the object itself in PHP — choose a different name');
        }

        if ($type === 'enum') {
            $target = trim($parts[2] ?? '');
            if ($target === '') {
                throw new \InvalidArgumentException("enum field '{$name}' needs an enum name (name:enum:MyEnum, or name:enum:MyEnum(a,b,c) to generate it)");
            }

            // `Class(a,b,c)` declares the cases so the enum is GENERATED with them (no dangling
            // reference, no guessing case names). `Class` alone references an enum made elsewhere.
            // Commas were encoded as `|` in splitTopLevel; decode them here.
            $cases = [];
            // `\UserRole` is PHP's own way to write a class of no namespace. One mark, of one word: any other `\` is a
            // namespace, and is refused below as it was written.
            $target = (string) preg_replace('/^\\\\(?=[^\\\\]+$)/D', '', $target);
            if (preg_match('/^([A-Za-z_]\w*)\((.*)\)$/', $target, $m) === 1) {
                $target = $m[1];
                $cases = array_values(array_filter(
                    array_map('trim', explode('|', $m[2])),
                    static fn (string $c): bool => $c !== '',
                ));
            }

            self::oneWord($target, 'enum «' . strtr($target, '|', ',') . "» of field «{$name}»");
            if (!\PhpToken::tokenize("<?php {$target}")[1]->is(T_STRING) || \in_array(strtolower($target), self::NOT_A_CLASS, true)) {
                throw new \InvalidArgumentException("enum «{$target}» of field «{$name}» is a word of PHP — choose a different name");
            }

            return new FieldSpec($name, 'enum', $target, 'string', $nullable, [], $target, $cases);
        }

        if ($type === 'belongsTo') {
            if (!$supportsRelations) {
                throw $this->unsupportedRuntimeRelation($name);
            }

            $target = trim($parts[2] ?? '');
            if ($target === '') {
                throw new \InvalidArgumentException("relation field '{$name}' needs a target (name:belongsTo:Target)");
            }

            self::oneWord($target, "entity «{$target}» of field «{$name}»");

            return new FieldSpec($name, 'belongsTo', $target, '', $nullable, [], $target);
        }

        if (!isset(self::SCALARS[$type])) {
            // The message NAMES the valid ones. The DSL says `int`/`bool` where Doctrine's column
            // types say `integer`/`boolean`, so writing the column name is the natural first guess —
            // an agent scaffolding a CRUD made exactly that guess, and the old message sent it to
            // read this file instead of letting it retry. An error that lists the alternatives is
            // the difference between one wasted step and a dead end.
            $relationType = $supportsRelations ? ', or belongsTo:<Entity>' : '';

            throw new \InvalidArgumentException(
                "unknown field type '{$type}' for field '{$name}' — valid: "
                . implode(', ', array_keys(self::SCALARS)) . $relationType,
            );
        }

        [$phpType, $columnType] = self::SCALARS[$type];
        $modifiers = $this->modifiers($type, $parts, $name);

        return new FieldSpec($name, 'scalar', $phpType, $columnType, $nullable, $modifiers);
    }

    private function unsupportedRuntimeRelation(string $name): \InvalidArgumentException
    {
        return new \InvalidArgumentException(
            "field '{$name}': store the related id as a plain scalar field (e.g. '{$name}:int'); "
            . 'runtime entities do not support belongsTo relations yet because milpa/data has no relation concept. '
            . 'Use --flavor=legacy for a Doctrine relation',
        );
    }

    /**
     * Inner commas — the decimal `precision,scale` modifier, and the enum `Class(a,b,c)` case list —
     * must not be mistaken for the top-level field separator. Encode them as `|` before the split; the
     * field parsers decode `|` back.
     */
    private function splitTopLevel(string $dsl): string
    {
        $dsl = (string) preg_replace_callback(
            '/decimal:(\d+),(\d+)/',
            static fn (array $m): string => "decimal:{$m[1]}|{$m[2]}",
            $dsl,
        );

        return (string) preg_replace_callback(
            '/\(([^)]*)\)/',
            static fn (array $m): string => '(' . str_replace(',', '|', $m[1]) . ')',
            $dsl,
        );
    }

    /**
     * @param list<string> $parts
     *
     * @return array<string, int>
     */
    private function modifiers(string $type, array $parts, string $name): array
    {
        $mod = trim($parts[2] ?? '');
        if ($mod === '') {
            return [];
        }

        if ($type === 'decimal') {
            if (preg_match('/^([1-9]\d*)\|(\d+)$/D', $mod, $m) !== 1 || (int) $m[2] > (int) $m[1]) {
                throw new \InvalidArgumentException('invalid decimal modifier \'' . strtr($mod, '|', ',') . "' on '{$name}' (expected precision,scale)");
            }

            return ['precision' => (int) $m[1], 'scale' => (int) $m[2]];
        }

        if ($type === 'string') {
            if (preg_match('/^[1-9]\d*$/D', $mod) !== 1) {
                throw new \InvalidArgumentException("invalid length modifier '{$mod}' on '{$name}'");
            }

            return ['length' => (int) $mod];
        }

        throw new \InvalidArgumentException("type '{$type}' takes no modifier (got '{$mod}' on '{$name}')");
    }
}
