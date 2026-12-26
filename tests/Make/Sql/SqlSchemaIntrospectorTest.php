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

use Milpa\DevTools\Make\Sql\SqlColumn;
use Milpa\DevTools\Make\Sql\SqlSchemaIntrospector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a table holds is read from the database, and what cannot be read is refused.
 */
final class SqlSchemaIntrospectorTest extends TestCase
{
    use NeedsSqlite;

    public function testItReadsEachColumnInTheOrderOfTheTable(): void
    {
        $columns = $this->read(
            'CREATE TABLE items (id INTEGER PRIMARY KEY, sku VARCHAR(24) NOT NULL, units INTEGER NOT NULL DEFAULT 0, note TEXT)',
            'items',
        );

        self::assertEquals([
            new SqlColumn('id', SqlColumn::INTEGER, nullable: false, key: true, automatic: true),
            new SqlColumn('sku', SqlColumn::STRING, length: 24, nullable: false),
            new SqlColumn('units', SqlColumn::INTEGER, nullable: false, hasDefault: true),
            new SqlColumn('note', SqlColumn::TEXT),
        ], $columns);
    }

    public function testAColumnAddedLaterIsRead(): void
    {
        $pdo = $this->database('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $pdo->exec('ALTER TABLE items ADD COLUMN barcode VARCHAR(24)');

        self::assertSame(['id', 'barcode'], array_column((new SqlSchemaIntrospector())->columns($pdo, 'items'), 'name'));
    }

    /** @return iterable<string, array{string, string, ?int}> */
    public static function types(): iterable
    {
        yield 'int' => ['INT', SqlColumn::INTEGER, null];
        yield 'unsigned bigint' => ['bigint(20) unsigned', SqlColumn::INTEGER, null];
        yield 'smallint' => ['smallint', SqlColumn::INTEGER, null];
        yield 'mysql yes or no' => ['tinyint(1)', SqlColumn::BOOLEAN, null];
        yield 'mysql small number' => ['tinyint(4)', SqlColumn::INTEGER, null];
        yield 'boolean' => ['BOOLEAN', SqlColumn::BOOLEAN, null];
        yield 'bool' => ['bool', SqlColumn::BOOLEAN, null];
        yield 'real' => ['REAL', SqlColumn::FLOAT, null];
        yield 'double' => ['double precision', SqlColumn::FLOAT, null];
        yield 'float' => ['FLOAT', SqlColumn::FLOAT, null];
        yield 'decimal' => ['DECIMAL(10,2)', SqlColumn::DECIMAL, null];
        yield 'numeric' => ['numeric', SqlColumn::DECIMAL, null];
        yield 'varchar' => ['VARCHAR(120)', SqlColumn::STRING, 120];
        yield 'char' => ['char(2)', SqlColumn::STRING, 2];
        yield 'postgres varchar' => ['character varying(40)', SqlColumn::STRING, 40];
        yield 'text' => ['TEXT', SqlColumn::TEXT, null];
        yield 'longtext' => ['longtext', SqlColumn::TEXT, null];
        yield 'date' => ['DATE', SqlColumn::DATE, null];
        yield 'datetime' => ['datetime(6)', SqlColumn::DATETIME, null];
        yield 'timestamp' => ['timestamp without time zone', SqlColumn::DATETIME, null];
        yield 'a time zone does not fit a date input' => ['timestamp with time zone', SqlColumn::STRING, null];
        yield 'time' => ['time without time zone', SqlColumn::TIME, null];
        yield 'json' => ['jsonb', SqlColumn::JSON, null];
        yield 'blob' => ['BLOB', SqlColumn::BINARY, null];
        yield 'varbinary' => ['varbinary(16)', SqlColumn::BINARY, null];
        yield 'bytea' => ['bytea', SqlColumn::BINARY, null];
        yield 'a type nobody foresaw is edited as text' => ['uuid', SqlColumn::STRING, null];
        yield 'an enum is edited as text' => ["enum('a','point')", SqlColumn::STRING, null];
        yield 'an interval is not an integer' => ['interval', SqlColumn::STRING, null];
        yield 'a point is not an integer' => ['point', SqlColumn::STRING, null];
        yield 'no type at all' => ['', SqlColumn::STRING, null];
    }

    #[DataProvider('types')]
    public function testADeclaredTypeIsReadAsWhatAPersonEdits(string $declared, string $type, ?int $length): void
    {
        $column = SqlColumn::declared('x', $declared);

        self::assertSame([$type, $length], [$column->type, $column->length]);
    }

    /** SQLite fills a missing value only for the one key declared exactly INTEGER. */
    public function testOnlyTheKeySqliteFillsIsAutomatic(): void
    {
        self::assertTrue($this->read('CREATE TABLE t (id integer PRIMARY KEY)', 't')[0]->automatic);
        self::assertFalse($this->read('CREATE TABLE t (id INT PRIMARY KEY)', 't')[0]->automatic);
        self::assertFalse($this->read('CREATE TABLE t (code TEXT PRIMARY KEY)', 't')[0]->automatic);
        self::assertFalse($this->read('CREATE TABLE t (a INTEGER, b INTEGER, PRIMARY KEY (a, b))', 't')[0]->automatic);
    }

    /** SQLite lets a key that is not INTEGER hold NULL; a row nobody can name is not a row to edit. */
    public function testAKeyIsNeverNullable(): void
    {
        self::assertFalse($this->read('CREATE TABLE t (code TEXT PRIMARY KEY, x TEXT)', 't')[0]->nullable);
    }

    public function testATableThatIsNotThereIsRefused(): void
    {
        $pdo = $this->database('CREATE TABLE items (id INTEGER PRIMARY KEY)');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('There is no table «itens»');
        (new SqlSchemaIntrospector())->columns($pdo, 'itens');
    }

    /** @return iterable<string, array{string}> */
    public static function malformedNames(): iterable
    {
        yield 'empty' => [''];
        yield 'a second statement' => ['items; DROP TABLE items'];
        yield 'a closing quote' => ['items")--'];
        yield 'a backtick' => ['items`'];
        yield 'a space' => ['my items'];
        yield 'a dot' => ['main.items'];
        yield 'a leading digit' => ['1items'];
        yield 'a trailing newline' => ["items\n"];
        yield 'a null byte' => ["items\0"];
        yield 'not ascii' => ['artículos'];
        yield 'too long' => [str_repeat('a', 64)];
    }

    #[DataProvider('malformedNames')]
    public function testAMalformedNameNeverReachesTheDatabase(string $table): void
    {
        $pdo = new class () extends \PDO {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function getAttribute(int $attribute): mixed
            {
                throw new \LogicException('the database was asked');
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a table name');
        (new SqlSchemaIntrospector())->columns($pdo, $table);
    }

    /** `PRAGMA table_info` says nothing of these columns, and a list would lose them in silence. */
    public function testSqliteColumnsTheTableComputesAreReadAndNeverWritten(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE lines (id INTEGER PRIMARY KEY, units INTEGER, twice INTEGER GENERATED ALWAYS AS (units * 2) VIRTUAL, thrice INTEGER AS (units * 3) STORED)');

        $generated = [];
        foreach ((new SqlSchemaIntrospector())->columns($pdo, 'lines') as $column) {
            $generated[$column->name] = $column->generated;
        }

        self::assertSame(['id' => false, 'units' => false, 'twice' => true, 'thrice' => true], $generated);
    }

    /** The name is refused before it becomes a PHP string, an SQL identifier and an HTML name in generated code. */
    public function testAColumnWhoseNameCannotBeWrittenSafelyIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('«unit\' price»');
        $this->read('CREATE TABLE items (id INTEGER PRIMARY KEY, "unit\' price" TEXT)', 'items');
    }

    /** A connection that reports errors by returning false is not a table without columns. */
    public function testASilentConnectionIsStillReadAndStillRefused(): void
    {
        $pdo = $this->database('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        self::assertCount(1, (new SqlSchemaIntrospector())->columns($pdo, 'items'));
        self::assertSame(\PDO::ERRMODE_SILENT, $pdo->getAttribute(\PDO::ATTR_ERRMODE), 'the caller keeps its connection as it was');
        $this->expectException(\RuntimeException::class);
        (new SqlSchemaIntrospector())->columns($pdo, 'nothing');
    }

    public function testADriverItDoesNotKnowIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sqlite, mysql and pgsql');
        (new SqlSchemaIntrospector())->columns(new PdoSaying('oci'), 'items');
    }

    /** @return iterable<string, array{string}> */
    public static function serverDrivers(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'pgsql' => ['pgsql'];
    }

    /** The other databases describe themselves in information_schema; here it is a stand-in with the same names. */
    #[DataProvider('serverDrivers')]
    public function testAServerDatabaseIsReadFromItsInformationSchema(string $driver): void
    {
        $columns = (new SqlSchemaIntrospector())->columns(PdoSaying::withInformationSchema($driver), 'items');

        self::assertSame(['id', 'sku', 'units', 'total', 'made', 'note'], \array_slice(array_column($columns, 'name'), 0, 6), 'in ordinal order, only this table of this schema');
        [$id, $sku, $units, $total, $made, $note] = $columns;
        self::assertTrue($id->key);
        self::assertTrue($id->automatic);
        self::assertFalse($id->nullable);
        self::assertSame([SqlColumn::STRING, 24, true, false], [$sku->type, $sku->length, $sku->nullable, $sku->hasDefault]);
        self::assertSame([SqlColumn::INTEGER, false, true], [$units->type, $units->nullable, $units->hasDefault]);
        self::assertTrue($total->generated, 'a column the database computes is never written');
        self::assertFalse($made->generated, 'a default is not a computed column');
        self::assertFalse($note->hasDefault);
        self::assertFalse($note->generated);
    }

    /** PostgreSQL refuses a value for an identity column, so one that is not the key is never written. */
    public function testANumberTheDatabaseCountsAloneIsNeverWritten(): void
    {
        $columns = array_column((new SqlSchemaIntrospector())->columns(PdoSaying::withInformationSchema('pgsql'), 'items'), null, 'name');

        self::assertTrue($columns['turn']->generated);
        self::assertFalse($columns['id']->generated);
    }

    /** PostgreSQL gives back the key it made from any default, a uuid included. */
    public function testAKeyWithADefaultIsAutomaticWhereTheDatabaseGivesItBack(): void
    {
        foreach (['pgsql' => true, 'mysql' => false] as $driver => $automatic) {
            $pdo = PdoSaying::withInformationSchema($driver);
            $pdo->exec("UPDATE information_schema.columns SET column_default = 'uuid()', " . ($driver === 'mysql' ? "extra = ''" : "is_identity = 'NO'") . " WHERE column_name = 'id'");

            self::assertSame($automatic, (new SqlSchemaIntrospector())->columns($pdo, 'items')[0]->automatic, $driver);
        }
    }

    /** Whichever way the driver fails, the answer is a refusal, and it does not repeat what the driver said. */
    public function testADatabaseThatCannotAnswerIsARefusal(): void
    {
        foreach ([\PDO::ERRMODE_SILENT, \PDO::ERRMODE_EXCEPTION] as $mode) {
            $pdo = new PdoSaying('mysql');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, $mode);
            try {
                (new SqlSchemaIntrospector())->columns($pdo, 'items');
                self::fail('it answered without an information_schema');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('The database refused to describe the table', $e->getMessage());
                self::assertStringNotContainsString('information_schema', $e->getMessage());
                self::assertNull($e->getPrevious());
            }
        }
    }

    public function testATableOfAnotherSchemaIsNotThisOne(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('There is no table «elsewhere»');
        (new SqlSchemaIntrospector())->columns(PdoSaying::withInformationSchema('mysql'), 'elsewhere');
    }

    /** @return list<SqlColumn> */
    private function read(string $ddl, string $table): array
    {
        return (new SqlSchemaIntrospector())->columns($this->database($ddl), $table);
    }

    private function database(string $ddl): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec($ddl);

        return $pdo;
    }
}
