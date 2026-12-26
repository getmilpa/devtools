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

namespace Milpa\DevTools\Make\Sql;

/**
 * One column of an existing table, reduced to what a screen needs to know: how a person edits it, whether it may be
 * left empty, and whether the database fills it alone.
 */
final readonly class SqlColumn
{
    public const string INTEGER = 'integer';
    public const string FLOAT = 'float';
    public const string DECIMAL = 'decimal';
    public const string BOOLEAN = 'boolean';
    public const string DATE = 'date';
    public const string DATETIME = 'datetime';
    public const string TIME = 'time';
    public const string JSON = 'json';
    public const string STRING = 'string';
    public const string TEXT = 'text';
    /** Bytes. Nothing a form can show or take back. */
    public const string BINARY = 'binary';

    /**
     * The first pattern a declared type matches decides. A type none of them knows is edited as text, and the
     * database keeps the last word on it.
     */
    private const array TYPES = [
        '/\A(tinyint\(1\)|bool(ean)?\b)/' => self::BOOLEAN,
        '/\A(tiny|small|medium|big)?int(eger|2|4|8)?\b/' => self::INTEGER,
        '/\A(small|big)?serial\b/' => self::INTEGER,
        '/\A(real|float[48]?|double)\b/' => self::FLOAT,
        '/\A(decimal|numeric|dec)\b/' => self::DECIMAL,
        '/\A(blob|bytea|binary|varbinary|tinyblob|mediumblob|longblob)\b/' => self::BINARY,
        '/\Ajsonb?\b/' => self::JSON,
        '/\Adate\z/' => self::DATE,
        '/\A(datetime|timestamp)(?!.*with time zone)(?!tz)/' => self::DATETIME,
        '/\Atime(?!.*with time zone)(?!tz|stamp)\b/' => self::TIME,
        '/\A(tiny|medium|long)?text\b|\Aclob\b/' => self::TEXT,
    ];

    /**
     * @param string $name       the name as the table has it
     * @param string $type       one of this class's constants
     * @param ?int   $length     the most characters it holds, when the table says so
     * @param bool   $key        it is, or is part of, the primary key
     * @param bool   $automatic  the database gives this key its value
     * @param bool   $hasDefault the database fills it when an insert does not name it
     * @param bool   $generated  the database computes it, so nothing may write it
     */
    public function __construct(
        public string $name,
        public string $type,
        public ?int $length = null,
        public bool $nullable = true,
        public bool $key = false,
        public bool $automatic = false,
        public bool $hasDefault = false,
        public bool $generated = false,
    ) {
    }

    /** The column a declared SQL type describes, e.g. `varchar(24)` or `timestamp without time zone`. */
    public static function declared(
        string $name,
        string $sqlType,
        bool $nullable = true,
        bool $key = false,
        bool $automatic = false,
        bool $hasDefault = false,
        bool $generated = false,
    ): self {
        $declared = strtolower(trim($sqlType));
        $type = self::STRING;
        foreach (self::TYPES as $pattern => $candidate) {
            if (preg_match($pattern, $declared) === 1) {
                $type = $candidate;
                break;
            }
        }
        $sized = preg_match('/char[a-z ]*\((\d+)\)/', $declared, $size) === 1;

        return new self($name, $type, $sized ? (int) $size[1] : null, $nullable && !$key, $key, $automatic, $hasDefault, $generated);
    }
}
