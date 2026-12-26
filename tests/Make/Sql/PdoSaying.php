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

namespace Milpa\DevTools\Tests\Make\Sql;

/** An in-memory database that says it is another one, with that one's `information_schema`. */
final class PdoSaying extends \PDO
{
    public function __construct(private readonly string $driver)
    {
        parent::__construct('sqlite::memory:');
    }

    /** What a server would answer for a table `items` of the current schema `app`. */
    public static function withInformationSchema(string $driver): self
    {
        $pdo = new self($driver);
        $pdo->sqliteCreateFunction($driver === 'mysql' ? 'DATABASE' : 'current_schema', static fn (): string => 'app', 0);
        $pdo->exec("ATTACH ':memory:' AS information_schema");
        $extra = $driver === 'mysql'
            ? 'column_type, extra, generation_expression'
            : 'is_identity, is_generated';
        $pdo->exec("CREATE TABLE information_schema.columns (table_schema, table_name, ordinal_position, column_name, data_type, character_maximum_length, is_nullable, column_default, {$extra})");
        $pdo->exec('CREATE TABLE information_schema.table_constraints (constraint_schema, constraint_name, table_schema, table_name, constraint_type)');
        $pdo->exec('CREATE TABLE information_schema.key_column_usage (constraint_schema, constraint_name, table_schema, table_name, column_name)');
        $rows = $driver === 'mysql' ? [
            ['app', 'items', 2, 'sku', 'varchar', 24, 'YES', null, 'varchar(24)', '', ''],
            ['app', 'items', 1, 'id', 'bigint', null, 'NO', null, 'bigint unsigned', 'auto_increment', ''],
            ['app', 'items', 3, 'units', 'int', null, 'NO', '0', 'int', '', ''],
            ['app', 'items', 4, 'total', 'int', null, 'YES', null, 'int', 'STORED GENERATED', '`units` * 2'],
            ['app', 'items', 5, 'made', 'datetime', null, 'NO', 'CURRENT_TIMESTAMP', 'datetime', 'DEFAULT_GENERATED', ''],
            // MariaDB spells «no default» as the word.
            ['app', 'items', 6, 'note', 'text', null, 'YES', 'NULL', 'text', '', null],
            ['app', 'other', 1, 'units', 'int', null, 'NO', null, 'int', '', ''],
            ['old', 'items', 9, 'retired', 'int', null, 'NO', null, 'int', '', ''],
            ['old', 'elsewhere', 1, 'id', 'int', null, 'NO', null, 'int', '', ''],
        ] : [
            ['app', 'items', 2, 'sku', 'character varying', 24, 'YES', null, 'NO', 'NEVER'],
            ['app', 'items', 1, 'id', 'bigint', null, 'NO', null, 'YES', 'NEVER'],
            ['app', 'items', 3, 'units', 'integer', null, 'NO', '0', 'NO', 'NEVER'],
            ['app', 'items', 4, 'total', 'integer', null, 'YES', null, 'NO', 'ALWAYS'],
            ['app', 'items', 5, 'made', 'timestamp without time zone', null, 'NO', 'now()', 'NO', 'NEVER'],
            ['app', 'items', 6, 'note', 'text', null, 'YES', null, 'NO', 'NEVER'],
            ['app', 'items', 7, 'turn', 'bigint', null, 'NO', null, 'YES', 'NEVER'],
            ['old', 'items', 9, 'retired', 'integer', null, 'NO', null, 'NO', 'NEVER'],
        ];
        foreach ($rows as $row) {
            $pdo->prepare('INSERT INTO information_schema.columns VALUES (' . implode(',', array_fill(0, \count($row), '?')) . ')')->execute($row);
        }
        // Every primary key of a MySQL schema has the same name.
        [$key, $other] = $driver === 'mysql' ? ['PRIMARY', 'PRIMARY'] : ['items_pkey', 'other_pkey'];
        $pdo->exec("INSERT INTO information_schema.table_constraints VALUES ('app', '{$key}', 'app', 'items', 'PRIMARY KEY'), ('app', 'one_sku', 'app', 'items', 'UNIQUE'), ('app', '{$other}', 'app', 'other', 'PRIMARY KEY')");
        $pdo->exec("INSERT INTO information_schema.key_column_usage VALUES ('app', '{$key}', 'app', 'items', 'id'), ('app', 'one_sku', 'app', 'items', 'sku'), ('app', '{$other}', 'app', 'other', 'units')");

        return $pdo;
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === \PDO::ATTR_DRIVER_NAME ? $this->driver : parent::getAttribute($attribute);
    }
}
