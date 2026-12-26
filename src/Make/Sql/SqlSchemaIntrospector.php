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
 * Reads the columns of an existing table from the database that has it: SQLite through `PRAGMA table_xinfo`, which is
 * `table_info` with the computed columns that one leaves out; MySQL, MariaDB and PostgreSQL through
 * `information_schema`.
 *
 * It only reads, and it fails closed. A name that is not a plain identifier is refused before the database is asked,
 * because it ends up inside SQL here and inside generated code later. A table that is not there, or that shows no
 * column to this connection, is an error and never an empty list.
 */
final class SqlSchemaIntrospector
{
    /** The names it accepts, for the table and for its columns: 63 characters is the shortest limit of the three. */
    public const string IDENTIFIER = '/\A[A-Za-z_][A-Za-z0-9_]{0,62}\z/';

    /**
     * The columns of `$table`, in the table's own order.
     *
     * @return non-empty-list<SqlColumn>
     *
     * @throws \InvalidArgumentException when `$table` is not a plain identifier
     * @throws \RuntimeException         when the table is not there, a column's name is not a plain identifier, or the
     *                                   driver is none of the three
     */
    public function columns(\PDO $pdo, string $table): array
    {
        if (preg_match(self::IDENTIFIER, $table) !== 1) {
            throw new \InvalidArgumentException('«' . $table . '» is not a table name: letters, digits and underscores, not starting with a digit, 63 at most');
        }

        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $columns = match ($driver) {
            'sqlite' => $this->sqlite($pdo, $table),
            'mysql', 'pgsql' => $this->server($pdo, $table, $driver),
            default => throw new \RuntimeException('A table can be read from sqlite, mysql and pgsql, not from «' . (\is_string($driver) ? $driver : '?') . '»'),
        };
        if ($columns === []) {
            throw new \RuntimeException("There is no table «{$table}» in this database, or this connection may not see its columns");
        }
        foreach ($columns as $column) {
            if (preg_match(self::IDENTIFIER, $column->name) !== 1) {
                throw new \RuntimeException("The column «{$column->name}» of «{$table}» has a name generated code cannot carry safely: letters, digits and underscores only. Rename it, or put a view with a plain name in front of it");
            }
        }

        return $columns;
    }

    /** @return list<SqlColumn> */
    private function sqlite(\PDO $pdo, string $table): array
    {
        $rows = $this->rows($pdo, 'PRAGMA table_xinfo("' . $table . '")');
        $keys = \count(array_filter($rows, static fn (array $row): bool => (int) $row['pk'] > 0));

        return array_map(static fn (array $row): SqlColumn => SqlColumn::declared(
            (string) $row['name'],
            (string) $row['type'],
            nullable: (int) $row['notnull'] === 0,
            key: (int) $row['pk'] > 0,
            // Only the lone key declared exactly INTEGER is SQLite's own row number.
            automatic: $keys === 1 && (int) $row['pk'] > 0 && strcasecmp((string) $row['type'], 'INTEGER') === 0,
            hasDefault: $row['dflt_value'] !== null,
            // 0 is a column like any other; the rest are computed, or a virtual table's own.
            generated: (int) $row['hidden'] !== 0,
        ), $rows);
    }

    /** @return list<SqlColumn> */
    private function server(\PDO $pdo, string $table, string $driver): array
    {
        $mysql = $driver === 'mysql';
        $schema = $mysql ? 'DATABASE()' : 'current_schema()';
        $own = $mysql
            ? 'c.column_type AS declared, c.extra AS filled, c.generation_expression AS computed'
            : 'c.data_type AS declared, c.is_identity AS filled, c.is_generated AS computed';
        $rows = $this->rows($pdo, <<<SQL
            SELECT c.column_name AS name, c.character_maximum_length AS size, c.is_nullable AS nullable,
                   c.column_default AS preset, k.column_name AS keyed, {$own}
            FROM information_schema.columns c
            LEFT JOIN (
                SELECT u.table_schema, u.table_name, u.column_name
                FROM information_schema.key_column_usage u
                JOIN information_schema.table_constraints t
                  ON t.constraint_schema = u.constraint_schema AND t.constraint_name = u.constraint_name
                 AND t.table_schema = u.table_schema AND t.table_name = u.table_name
                WHERE t.constraint_type = 'PRIMARY KEY'
            ) k ON k.table_schema = c.table_schema AND k.table_name = c.table_name AND k.column_name = c.column_name
            WHERE c.table_schema = {$schema} AND c.table_name = :table
            ORDER BY c.ordinal_position
            SQL, ['table' => $table]);

        return array_map(static function (array $row) use ($mysql): SqlColumn {
            $declared = (string) $row['declared'];
            $filled = $mysql ? str_contains(strtolower((string) $row['filled']), 'auto_increment') : $row['filled'] === 'YES';
            // MariaDB writes the word NULL where the others have no default at all.
            $preset = $row['preset'] !== null && !($mysql && $row['preset'] === 'NULL');
            $key = $row['keyed'] !== null;

            return SqlColumn::declared(
                (string) $row['name'],
                // PostgreSQL keeps the size apart from the type; MySQL writes both together.
                $mysql || $row['size'] === null ? $declared : "{$declared}({$row['size']})",
                nullable: $row['nullable'] === 'YES',
                key: $key,
                // PostgreSQL hands back the value it gave a key, whatever made it; MySQL only an AUTO_INCREMENT.
                automatic: $key && ($filled || (!$mysql && $preset)),
                hasDefault: $filled || $preset,
                // A counter that is not the key is the database's too: PostgreSQL refuses a value for it.
                generated: ($filled && !$key) || ($mysql ? (string) $row['computed'] !== '' : $row['computed'] === 'ALWAYS'),
            );
        }, $rows);
    }

    /**
     * @param array<string, string> $values
     *
     * @return list<array<string, mixed>>
     */
    private function rows(\PDO $pdo, string $sql, array $values = []): array
    {
        try {
            $statement = $pdo->prepare($sql);
            if ($statement !== false && $statement->execute($values)) {
                return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
            }
        } catch (\PDOException $e) {
            // Only the code, and no previous: a driver's message may repeat the user and the host it connected with.
            throw new \RuntimeException('The database refused to describe the table (SQLSTATE ' . $e->getCode() . ')');
        }

        throw new \RuntimeException('The database refused to describe the table');
    }
}
