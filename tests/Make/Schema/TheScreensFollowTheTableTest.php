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

namespace Milpa\DevTools\Tests\Make\Schema;

use Milpa\DevTools\Tests\Make\Sql\NeedsSqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A list and an edit form made from a table that already exists, which follow the table when it grows and never
 * touch the rules a person wrote.
 *
 * The whole life of it, twice, over two tables that share nothing: generate, write a rule, list, edit, be refused,
 * add a column, generate again. Every visit goes through the real kernel, router and middleware of a new process.
 */
final class TheScreensFollowTheTableTest extends TestCase
{
    use NeedsSqlite;

    /** @return iterable<string, array<string, mixed>> */
    public static function tables(): iterable
    {
        yield 'inventory_items' => [[
            'plugin' => 'Inventory',
            'name' => 'InventoryItem',
            'table' => 'inventory_items',
            'ddl' => "CREATE TABLE inventory_items (id INTEGER PRIMARY KEY, sku VARCHAR(24) NOT NULL, quantity INTEGER NOT NULL DEFAULT 0, price DECIMAL(10,2), active BOOLEAN NOT NULL DEFAULT 1);"
                . "INSERT INTO inventory_items VALUES (1, 'SAMPLE-07', 9, 12.5, 1), (2, 'SAMPLE-08', 3, NULL, 0)",
            'key' => '1',
            'seen' => ['SAMPLE-07', 'SAMPLE-08', '12.5'],
            'headings' => ['Id', 'Sku', 'Quantity', 'Price', 'Active'],
            'inputs' => ['sku' => 'text', 'quantity' => 'number', 'price' => 'number', 'active' => 'checkbox'],
            'column' => 'quantity',
            'rule' => "if (\$row['quantity'] < 0) {\n            \$errors['quantity'] = 'There cannot be fewer than none';\n        }",
            'said' => 'There cannot be fewer than none',
            'good' => '4',
            'later' => '6',
            'bad' => '-1',
            'grow' => "ALTER TABLE inventory_items ADD COLUMN barcode VARCHAR(24) NOT NULL DEFAULT 'BAR-42'",
            'new' => 'barcode',
            'newHeading' => 'Barcode',
            'newValue' => 'BAR-42',
            'typed' => 'BAR-77',
        ]];
        yield 'library_books' => [[
            'plugin' => 'Library',
            'name' => 'LibraryBook',
            'table' => 'library_books',
            'ddl' => 'CREATE TABLE library_books (isbn TEXT NOT NULL PRIMARY KEY, title TEXT NOT NULL, published_year INT NOT NULL, acquired_on DATE, weight REAL, notes TEXT);'
                . "INSERT INTO library_books VALUES ('978-0/1', 'Pedro <Páramo> & \"others\"', 1955, '2020-02-29', 0.25, NULL)",
            'key' => '978-0%2F1',
            'seen' => ['Pedro <Páramo> & "others"', '1955', '2020-02-29'],
            'headings' => ['Isbn', 'Title', 'Published year', 'Acquired on', 'Weight', 'Notes'],
            'inputs' => ['title' => 'textarea', 'published_year' => 'number', 'acquired_on' => 'date', 'weight' => 'number', 'notes' => 'textarea'],
            'column' => 'published_year',
            'rule' => "if (\$row['published_year'] < 1450) {\n            \$errors['published_year'] = 'No book was printed before 1450';\n        }",
            'said' => 'No book was printed before 1450',
            'good' => '1450',
            'later' => '1967',
            'bad' => '1449',
            'grow' => 'ALTER TABLE library_books ADD COLUMN returned_at DATETIME',
            'new' => 'returned_at',
            'newHeading' => 'Returned at',
            'newValue' => '',
            'typed' => '2026-12-25T10:30',
            'stored' => '2026-12-25 10:30:00',
        ]];
    }

    /** @param array<string, mixed> $t */
    #[DataProvider('tables')]
    public function testARuleWrittenByAPersonOutlivesTheScreensAroundIt(array $t): void
    {
        $app = new SchemaApp($t['plugin'], $t['ddl']);
        $rules = "Rules/{$t['name']}Rules.php";
        $edit = "/{$t['table']}/{$t['key']}";
        $value = "SELECT {$t['column']} AS v FROM {$t['table']} ORDER BY 1 DESC LIMIT 1";

        $made = $app->make($t['name'], $t['table']);

        self::assertTrue($made['ok'], json_encode($made, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
        self::assertTrue($made['verify']['ok'], 'the controller passes the shape check of any other');
        self::assertArrayNotHasKey('incomplete', $made);

        // What was there before anyone generated anything is on the page.
        $list = $app->visit('GET', "/{$t['table']}");
        self::assertSame([200, 'text/html; charset=utf-8'], [$list->status, $list->type]);
        self::assertSame($t['headings'], $list->headings());
        foreach ($t['seen'] as $seen) {
            self::assertStringContainsString($seen, $list->text());
        }
        self::assertSame($edit, $list->find('//tbody//a')[0]->getAttribute('href'));

        $form = $app->visit('GET', $edit);
        self::assertSame(200, $form->status);
        $types = array_map(static fn (array $field): string => $field['type'], $form->fields());
        self::assertSame($t['inputs'], $types, 'each column has the input of its type, and the key has none');

        // THE CONTROL: before the rule is written nothing refuses the value it will refuse.
        $before = $app->rows($value)[0]['v'];
        self::assertSame(303, $app->visit('POST', $edit, ['form' => $form->filled([$t['column'] => $t['bad']])])->status);
        self::assertEquals($t['bad'], $app->rows("SELECT {$t['column']} AS v FROM {$t['table']} WHERE {$t['column']} = {$t['bad']}")[0]['v']);
        $app->visit('POST', $edit, ['form' => $form->filled([$t['column'] => (string) $before])]);

        $this->write($app, $rules, $t['rule']);
        $owned = $app->digests();

        $this->ruled($app, $t, $edit, $t['good']);

        // The table grows, and nobody has told the screens yet.
        $app->database()->exec($t['grow']);
        self::assertNotContains($t['newHeading'], $app->visit('GET', "/{$t['table']}")->headings());

        $again = $app->make($t['name'], $t['table']);

        self::assertTrue($again['ok'], json_encode($again, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
        $now = $app->digests();
        self::assertSame($owned[$rules], $now[$rules], 'the rules are the same bytes');
        $changed = array_keys(array_diff_assoc($now, $owned));
        self::assertSame(["Crud/{$t['name']}Table.php"], $changed, 'and only what describes the table changed');

        $list = $app->visit('GET', "/{$t['table']}");
        self::assertSame([...$t['headings'], $t['newHeading']], $list->headings());
        self::assertStringContainsString($t['newValue'], $list->text());
        $form = $app->visit('GET', $edit);
        self::assertSame($t['newValue'], $form->fields()[$t['new']]['value']);

        self::assertSame(303, $app->visit('POST', $edit, ['form' => $form->filled([$t['new'] => $t['typed']])])->status);
        self::assertSame($t['stored'] ?? $t['typed'], $app->rows("SELECT {$t['new']} AS v FROM {$t['table']} ORDER BY {$t['new']} DESC")[0]['v']);

        $this->ruled($app, $t, $edit, $t['later']);
    }

    /**
     * The rule refuses through the form and through JSON, nothing is written, and a value it accepts is saved.
     *
     * @param array<string, mixed> $t
     */
    private function ruled(SchemaApp $app, array $t, string $edit, string $good): void
    {
        $all = "SELECT * FROM {$t['table']}";
        $before = $app->rows($all);
        $form = $app->visit('GET', $edit);

        $refused = $app->visit('POST', $edit, ['form' => $form->filled([$t['column'] => $t['bad']])]);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString($t['said'], $refused->text());
        self::assertSame($t['bad'], $refused->fields()[$t['column']]['value'], 'what was typed is still there to correct');
        self::assertSame('true', $refused->fields()[$t['column']]['aria-invalid']);

        $json = $app->visit('PUT', $edit, ['headers' => ['Content-Type' => 'application/json'], 'body' => (string) json_encode([$t['column'] => (int) $t['bad']])]);
        self::assertSame([422, [$t['column'] => $t['said']]], [$json->status, $json->json()['errors']]);
        self::assertSame($before, $app->rows($all), 'a refusal writes nothing');

        $saved = $app->visit('POST', $edit, ['form' => $form->filled([$t['column'] => $good])]);
        self::assertSame([303, $edit], [$saved->status, $saved->location]);
        self::assertContains($good, array_map(strval(...), array_column($app->rows($all), $t['column'])));
        self::assertSame($good, $app->visit('GET', $edit)->fields()[$t['column']]['value']);
    }

    /** A person opens the rules file and writes one. */
    private function write(SchemaApp $app, string $file, string $rule): void
    {
        $source = $app->read($file);
        self::assertSame(1, substr_count($source, 'return $errors;'), 'the file has one place to write');
        file_put_contents($app->path($file), str_replace('return $errors;', $rule . "\n\n        return \$errors;", $source));
    }
}
