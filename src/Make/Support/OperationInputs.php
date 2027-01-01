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
 * Parses `--fields` specifications for {@see \Milpa\DevTools\Make\Generators\OperationGenerator} and renders
 * the operation's constructor and unheld-input contract advisories.
 *
 * @internal
 */
final class OperationInputs
{
    /** The inputs a scaffold declares, and the PHP type each one is: a field as it crosses a wire, so a date is its text. */
    private const INPUTS = [
        'string' => 'string', 'text' => 'string', 'int' => 'int', 'bigint' => 'int', 'bool' => 'bool', 'float' => 'float', 'decimal' => 'float',
        'date' => 'string', 'datetime' => 'string', 'timestamp' => 'string', 'uuid' => 'string', 'json' => 'array',
    ];

    /** What may follow a type, as it does in an entity's field, and after which: a length, or a precision and its scale. */
    private const MODIFIERS = ['string' => '/^[1-9]\d*$/D', 'decimal' => '/^([1-9]\d*)(?:,(\d+))?$/D'];

    /** The types whose form no contract holds: they arrive as whatever text, or whatever list, was sent. */
    private const FORMS = ['date', 'datetime', 'timestamp', 'uuid', 'json'];

    /**
     * The constructor the `--fields` declare — the operation's input contract — or nothing.
     *
     * Required inputs are emitted first and optional inputs after them so PHP always receives a valid parameter order
     * (greenhouse evidence/1297).
     *
     * @throws \InvalidArgumentException for a field or default value this scaffold cannot declare fail-closed
     */
    public static function constructor(?string $fields): string
    {
        $required = [];
        $optional = [];
        $documented = '';
        foreach (self::inputsIn($fields) as ['field' => $field, 'name' => $name, 'php' => $type, 'nullable' => $nullable, 'default' => $default]) {
            $parameter = '        public readonly ' . ($nullable ? '?' : '') . "{$type} \${$name}";
            if ($default !== null || $nullable) {
                $optional[] = $parameter . ' = ' . self::renderDefault($default ?? 'null', $type, $nullable, $field) . ',';
            } else {
                $required[] = $parameter . ',';
            }
            // An array says nothing of its values, and the analyser of a house asks (missingType.iterableValue).
            $documented .= $type === 'array' ? '     * @param array<mixed>' . ($nullable ? '|null' : '') . " \${$name}\n" : '';
        }
        if ($required === [] && $optional === []) {
            return '';
        }

        return ($documented === '' ? '' : "    /**\n{$documented}     */\n")
            . "    public function __construct(\n" . implode("\n", [...$required, ...$optional]) . "\n    ) {\n    }\n\n";
    }

    /** What the inputs say and their contract does not hold, for whoever writes the body — or nothing. */
    public static function unheldIn(?string $fields): string
    {
        $unheld = array_filter(array_column(self::inputsIn($fields), 'unheld'));

        return $unheld === [] ? '' : 'run() has to check what the input contract does not: ' . implode(', ', $unheld) . '. '
            . (preg_grep('/:json$/', $unheld) === [] ? '' : 'A json input is a JSON list: its contract (type: array) refuses an object, so take '
                . 'pairs as a list of {key, value}, or each key as a field of its own. ');
    }

    /**
     * The inputs the `--fields` name, read strictly.
     *
     * Supports required (`name:type`), nullable optional (`?name:type` or `name:?type`, with optional `=null` or typed
     * default), and non-null optional with a typed default (`name:type=default`, e.g. `page:int=1`, `order:string=asc`,
     * `active:bool=true`). A length after `string` and a precision after `decimal` are read as an entity's field has
     * them, and no input contract holds them: `unheld` is what the body has to check itself.
     *
     * @return list<array{field: string, name: string, php: string, nullable: bool, default: ?string, unheld: ?string}>
     *
     * @throws \InvalidArgumentException for a field that is not one
     */
    private static function inputsIn(?string $fields): array
    {
        $inputs = [];
        foreach (self::fieldsIn($fields ?? '') as $field) {
            if (preg_match('/^(\??)\s*([A-Za-z_][A-Za-z0-9_]*)\s*:\s*(\??)\s*enum(?=\s*(?::|=|$))(?:\s*:\s*\\\\?([A-Za-z_][A-Za-z0-9_]*)(?![\w\\\\]))?/', $field, $enum) === 1) {
                throw new \InvalidArgumentException(
                    "«{$field}» is an enum, and an operation scaffold declares scalar inputs — write " . ($enum[1] . $enum[3] === '' ? '' : '?')
                    . "{$enum[2]}:string and check it against " . ($enum[4] ?? 'the enum') . ' in run(), or, once scaffolded, give that parameter of the constructor '
                    . 'the enum as its type: its cases become the values it admits. enum:<Class>(case1,case2) is for make entity, crud, resource and form',
                );
            }
            $read = preg_match('/^(\??)([A-Za-z_][A-Za-z0-9_]*):(\??)([a-z]+)(?::([^=]*))?(?:=(.*))?$/D', $field, $parts, \PREG_UNMATCHED_AS_NULL);
            $type = $parts[4] ?? '';
            $modifier = $parts[5] ?? null;
            if ($read !== 1 || !isset(self::INPUTS[$type]) || !self::modifies($type, $modifier)) {
                throw new \InvalidArgumentException(
                    "«{$field}» is not an input an operation scaffold declares — it is name:type, with type one of "
                    . implode(', ', array_keys(self::INPUTS)) . '; a length may follow string (name:string:120) and a precision decimal (name:decimal:10,2); '
                    . 'mark optional fields with ? (?name:type or name:?type) or a default (name:type=value)',
                );
            }
            $name = (string) $parts[2];
            $inputs[] = [
                'field' => $field,
                'name' => $name,
                'php' => self::INPUTS[$type],
                'nullable' => $parts[1] === '?' || $parts[3] === '?',
                'default' => $parts[6] ?? null,
                'unheld' => match (true) {
                    $modifier !== null => "{$name}:{$type}:{$modifier}",
                    \in_array($type, self::FORMS, true) => "{$name}:{$type}",
                    default => null,
                },
            ];
        }

        return $inputs;
    }

    /**
     * The fields of a `--fields`, each whole: the comma in `name:decimal:10,2`, and those inside the parenthesis of
     * `name:enum:Kind(a,b)`, belong to its type, as they do for {@see \Milpa\DevTools\Make\FieldParser}. Any other comma
     * ends a field, and so does one in a default, which is text.
     *
     * @return list<string>
     */
    private static function fieldsIn(string $fields): array
    {
        $whole = [];
        foreach (explode(',', $fields) as $piece) {
            $last = array_key_last($whole);
            if ($last !== null && (self::isOpen($whole[$last])
                || preg_match('/^\d+\s*(?:=|$)/D', $piece) === 1 && preg_match('/^\s*\??\w+:\??decimal:\d+$/D', $whole[$last]) === 1)) {
                $whole[$last] .= ',' . $piece;
            } else {
                $whole[] = $piece;
            }
        }

        return array_values(array_filter(array_map(trim(...), $whole), static fn (string $field): bool => $field !== ''));
    }

    /** Whether a field still has a parenthesis to close in its type. Its default, after the `=`, is text and has none. */
    private static function isOpen(string $field): bool
    {
        $depth = 0;
        foreach (str_split($field) as $character) {
            if ($character === '=' && $depth === 0) {
                return false;
            }
            $depth = max(0, $depth + match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            });
        }

        return $depth > 0;
    }

    /** Whether `$modifier` is one its type takes. None is always one; a scale past its precision is not a number SQL holds. */
    private static function modifies(string $type, ?string $modifier): bool
    {
        if ($modifier === null) {
            return true;
        }

        return isset(self::MODIFIERS[$type]) && preg_match(self::MODIFIERS[$type], $modifier, $said) === 1
            && (int) ($said[2] ?? 0) <= (int) ($said[1] ?? 0);
    }

    /**
     * Validates and renders the default literal of an optional operation parameter: a scalar, or the empty list.
     *
     * @throws \InvalidArgumentException when the default does not match the declared PHP type
     */
    private static function renderDefault(string $raw, string $phpType, bool $nullable, string $field): string
    {
        $trimmed = trim($raw);
        if (strtolower($trimmed) === 'null') {
            if (!$nullable) {
                throw new \InvalidArgumentException("«{$field}» declares default null on non-nullable {$phpType} — mark it nullable (?{$phpType})");
            }

            return 'null';
        }

        if ($phpType === 'int') {
            if (preg_match('/^-?\d+$/', $trimmed) !== 1) {
                throw new \InvalidArgumentException("«{$field}» has invalid int default «{$trimmed}»");
            }

            return $trimmed;
        }

        if ($phpType === 'float') {
            if (preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed) !== 1) {
                throw new \InvalidArgumentException("«{$field}» has invalid float default «{$trimmed}»");
            }

            return str_contains($trimmed, '.') ? $trimmed : $trimmed . '.0';
        }

        if ($phpType === 'bool') {
            $lower = strtolower($trimmed);
            if ($lower !== 'true' && $lower !== 'false') {
                throw new \InvalidArgumentException("«{$field}» has invalid bool default «{$trimmed}» — use true or false");
            }

            return $lower;
        }

        if ($phpType === 'array') {
            return $trimmed === '[]' ? '[]' : throw new \InvalidArgumentException("«{$field}» has invalid json default «{$trimmed}» — use [], or mark it nullable");
        }

        // Strip matching outer single or double quotes when provided, then render safely as single-quoted PHP string.
        if (\strlen($trimmed) >= 2 && (($trimmed[0] === "'" && $trimmed[-1] === "'") || ($trimmed[0] === '"' && $trimmed[-1] === '"'))) {
            $trimmed = substr($trimmed, 1, -1);
        }

        return "'" . GeneratorSupport::singleQuoted($trimmed) . "'";
    }
}
