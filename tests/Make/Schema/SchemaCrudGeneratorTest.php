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

use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\Generators\SchemaCrudGenerator;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Tests\Make\Sql\NeedsSqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What `schema-crud` plans, what it refuses to start, and what it never writes twice. */
final class SchemaCrudGeneratorTest extends TestCase
{
    use NeedsSqlite;

    private const string TABLE = 'CREATE TABLE parts (id INTEGER PRIMARY KEY, name TEXT NOT NULL, photo BLOB)';

    public function testItPlansWhatItWillWriteAgainApartFromWhatIsYours(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);

        $made = $app->make('Part', 'parts');

        self::assertTrue($made['ok']);
        self::assertSame([
            'Controllers/PartController.php' => 'created',
            'Crud/PartPage.php' => 'created',
            'Crud/PartScript.php' => 'created',
            'Crud/PartTable.php' => 'created',
            'Http/PartCaller.php' => 'created',
            'Http/PartGate.php' => 'created',
            'Rules/PartRules.php' => 'created',
            'Rules/RowRules.php' => 'created',
            'Shop.php' => 'created',
        ], $this->actions($app, $made));
        self::assertStringContainsString('Left out, because a form cannot hold bytes: photo.', $made['guidance']);
        self::assertStringContainsString('reading included', $made['guidance']);
        self::assertSame(['controller_file', 'rules_file', 'controller_registered', 'routes_declared', 'writes_gated', 'plugin_registered'], array_column($made['postconditions']['checks'], 'name'));
        self::assertSame([true], array_values(array_unique(array_column($made['postconditions']['checks'], 'ok'))));

        // Nothing changed, so nothing changes: not a byte, and the four of yours are not even mentioned.
        $before = $app->digests();
        $again = $app->make('Part', 'parts');
        self::assertSame([
            'Controllers/PartController.php' => 'regenerated',
            'Crud/PartPage.php' => 'regenerated',
            'Crud/PartScript.php' => 'regenerated',
            'Crud/PartTable.php' => 'regenerated',
            'Rules/RowRules.php' => 'regenerated',
        ], $this->actions($app, $again));
        self::assertSame($before, $app->digests());
    }

    public function testItSaysWhenNoNewRowCanComeFromItsForm(): void
    {
        $said = (new SchemaApp('Shop', 'CREATE TABLE parts (id INTEGER PRIMARY KEY, photo BLOB NOT NULL, thumb BLOB)'))->make('Part', 'parts')['guidance'];

        self::assertStringContainsString('Left out, because a form cannot hold bytes: photo, thumb. A new row cannot do without photo,', $said);
        self::assertStringNotContainsString('cannot do without', (new SchemaApp('Shop', self::TABLE))->make('Part', 'parts')['guidance']);
    }

    /** `force` is for the files that are generated. There is no way to ask for the others. */
    public function testForceDoesNotReachWhatIsYours(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        $app->make('Part', 'parts');
        $mine = ['Rules/PartRules.php', 'Http/PartGate.php', 'Http/PartCaller.php', 'Shop.php'];
        foreach ($mine as $file) {
            file_put_contents($app->path($file), "\n// mine\n", \FILE_APPEND);
        }
        $before = array_intersect_key($app->digests(), array_flip($mine));

        self::assertTrue($app->make('Part', 'parts', ['force' => true, 'public_reads' => true])['ok']);

        self::assertSame($before, array_intersect_key($app->digests(), array_flip($mine)));
    }

    /** Somebody who edited the wrong file is told, and loses nothing. */
    public function testAGeneratedFileSomebodyEditedIsNotReplacedWithoutForce(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        $app->make('Part', 'parts');
        file_put_contents($app->path('Crud/PartPage.php'), str_replace("'Save'", "'Keep'", $app->read('Crud/PartPage.php')));
        $app->database()->exec('ALTER TABLE parts ADD COLUMN size TEXT');
        $before = $app->digests();

        $refused = $app->make('Part', 'parts');

        self::assertFalse($refused['ok']);
        self::assertStringContainsString('PartPage.php is not as it was generated: somebody edited it', $refused['error']);
        self::assertSame($before, $app->digests(), 'the refusal came before the first write');

        self::assertTrue($app->make('Part', 'parts', ['force' => true])['ok']);
        self::assertStringContainsString("'size'", $app->read('Crud/PartTable.php'));
        self::assertStringNotContainsString("'Keep'", $app->read('Crud/PartPage.php'));
    }

    /** A class of the same name that `make` did not generate this way is somebody's. */
    public function testAControllerThatWasAlreadyThereIsNotTaken(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        mkdir($app->path('Controllers'), 0o777, true);
        file_put_contents($app->path('Controllers/PartController.php'), "<?php // by hand\n");

        self::assertFalse($app->make('Part', 'parts')['ok']);
        self::assertSame(['Controllers/PartController.php'], array_keys($app->digests()));
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function whatItWillNotStart(): iterable
    {
        yield 'a table that is not there' => [self::TABLE, ['table' => 'prats'], 'There is no table «prats»'];
        yield 'a malformed name' => [self::TABLE, ['table' => 'parts"; DROP TABLE parts; --'], 'is not a table name'];
        yield 'no table' => [self::TABLE, ['table' => ''], 'name it with table='];
        yield 'no key' => ['CREATE TABLE parts (name TEXT)', [], 'this connection sees none'];
        yield 'a view' => [self::TABLE . '; CREATE VIEW seen AS SELECT * FROM parts', ['table' => 'seen'], 'this connection sees none'];
        yield 'a key of two columns' => ['CREATE TABLE parts (a TEXT, b TEXT, PRIMARY KEY (a, b))', [], 'its key is a + b'];
        yield 'a key of bytes' => ['CREATE TABLE parts (id BLOB PRIMARY KEY, name TEXT)', [], 'its key is id'];
        yield 'a database that is not there' => [self::TABLE, ['dsn' => 'sqlite:var/none.sqlite'], 'There is no SQLite database at'];
        yield 'a database in memory' => [self::TABLE, ['dsn' => 'sqlite::memory:'], 'There is no SQLite database at'];
        yield 'a driver this PHP lacks' => [self::TABLE, ['dsn' => 'oci:dbname=x'], 'no PDO driver'];
        yield 'a password in an argument' => [self::TABLE, ['dsn' => 'mysql:host=db;dbname=x;password=FAKE-hunter2'], 'A password does not belong in «dsn»'];
        yield 'the legacy convention' => [self::TABLE, ['flavor' => 'legacy'], 'for the runtime convention only'];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('whatItWillNotStart')]
    public function testItRefusesBeforeItWritesAnything(string $ddl, array $options, string $why): void
    {
        $app = new SchemaApp('Shop', $ddl);

        $made = $app->make('Part', 'parts', $options);

        self::assertFalse($made['ok']);
        self::assertStringContainsString($why, $made['error']);
        self::assertStringNotContainsString('hunter2', (string) json_encode($made));
        self::assertDirectoryDoesNotExist($app->root . '/src/Plugins');
        self::assertFileDoesNotExist($app->root . '/var/none.sqlite', 'looking for a database does not make one');
        self::assertCount(0, $app->rows('SELECT * FROM parts'), 'and the table is still there');
    }

    /** What the driver says may name the user and the host; the answer does not. */
    public function testADatabaseThatDoesNotOpenIsNamedByItsCodeOnly(): void
    {
        if (!\in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_mysql is not installed');
        }
        $app = new SchemaApp('Shop', self::TABLE);
        file_put_contents($app->root . '/config/app.php', "<?php return ['sql' => ['dsn' => 'mysql:host=FAKE-host.invalid;dbname=FAKE-db', 'username' => 'FAKE-user', 'password' => 'FAKE-hunter2']];\n");

        $made = $app->make('Part', 'parts');

        self::assertFalse($made['ok']);
        self::assertSame('The mysql database could not be opened (code 2002)', $made['error']);
        self::assertStringNotContainsString('FAKE', (string) json_encode($made));
    }

    /** @return iterable<string, array{string, string}> */
    public static function configurations(): iterable
    {
        yield 'the sql block' => ["['sql' => ['dsn' => 'sqlite:' . dirname(__DIR__) . '/var/mine.sqlite'], 'storage' => ['driver' => 'sqlite', 'path' => 'x']]", 'mine'];
        yield 'the storage block' => ["['storage' => ['driver' => 'sqlite', 'path' => dirname(__DIR__) . '/var/mine.sqlite']]", 'mine'];
        yield 'neither: where milpa/sql keeps it' => ["['storage' => ['driver' => 'file', 'path' => 'x']]", 'app'];
        yield 'no configuration at all' => ['[]', 'app'];
    }

    /** The table is read from the same database the screens will open. */
    #[DataProvider('configurations')]
    public function testItReadsTheDatabaseItsScreensWillOpen(string $config, string $file): void
    {
        $app = new SchemaApp('Shop', self::TABLE . "; INSERT INTO parts (name) VALUES ('screw')");
        rename("{$app->root}/var/app.sqlite", "{$app->root}/var/{$file}.sqlite");
        file_put_contents($app->root . '/config/app.php', "<?php return {$config};\n");

        self::assertTrue($app->make('Part', 'parts')['ok']);
        self::assertStringContainsString('screw', $app->visit('GET', '/parts')->text());
    }

    public function testTheDsnIsForReadingTheTableAndIsNotWrittenDown(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        rename($app->root . '/var/app.sqlite', $app->root . '/var/elsewhere.sqlite');

        self::assertTrue($app->make('Part', 'parts', ['dsn' => 'sqlite:var/elsewhere.sqlite'])['ok']);

        foreach (array_keys($app->digests()) as $file) {
            self::assertStringNotContainsString('elsewhere', $app->read($file));
        }
        rename($app->root . '/var/elsewhere.sqlite', $app->root . '/var/app.sqlite');
    }

    public function testTwoTablesLiveInOnePluginWithRoutesOfTheirOwn(): void
    {
        $app = new SchemaApp('Shop', self::TABLE . "; CREATE TABLE makers (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO makers VALUES (1, 'Acme')");

        self::assertTrue($app->make('Part', 'parts', ['route' => '/stock/parts'])['ok']);
        $second = $app->make('Maker', 'makers', ['public_reads' => true]);

        self::assertTrue($second['ok'], json_encode($second, \JSON_PRETTY_PRINT));
        self::assertSame('merged', $this->actions($app, $second)['Shop.php']);
        self::assertSame('regenerated', $this->actions($app, $second)['Rules/RowRules.php'], 'both keep to one contract');
        self::assertSame(200, $app->visit('GET', '/stock/parts')->status);
        self::assertSame('/stock/parts/new', $app->visit('GET', '/stock/parts')->find('//main//a')[0]->getAttribute('href'));
        self::assertSame(404, $app->visit('GET', '/parts')->status);
        self::assertStringContainsString('Acme', $app->visit('GET', '/makers', ['actor' => null])->text());
        self::assertSame(401, $app->visit('GET', '/stock/parts', ['actor' => null])->status);
    }

    /** One name may end like another, and the second is not taken for wired because the first is. */
    public function testANameThatEndsLikeAnotherIsWiredToo(): void
    {
        $app = new SchemaApp('Shop', self::TABLE . '; CREATE TABLE spare_parts (id INTEGER PRIMARY KEY, name TEXT)');
        self::assertTrue($app->make('SparePart', 'spare_parts')['ok']);

        $made = $app->make('Part', 'parts');

        self::assertTrue($made['ok'], json_encode($made, \JSON_PRETTY_PRINT));
        self::assertSame([200, 200], [$app->visit('GET', '/parts')->status, $app->visit('GET', '/spare_parts')->status]);
    }

    /** Its routes are named after the table, so a second name for it in one plugin would never be reached. */
    public function testATableThePluginServesUnderAnotherNameIsRefused(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        self::assertTrue($app->make('Part', 'parts')['ok']);

        $before = $app->digests();

        $made = $app->make('Stock', 'parts', ['route' => '/stock']);

        self::assertFalse($made['ok']);
        self::assertStringContainsString('already has routes for «parts» that do not go to StockController', $made['error']);
        self::assertSame($before, $app->digests());
    }

    /** Routes to a controller nobody registers answer 500, so what is missing is put back. */
    public function testARegistrationThatWasLostIsPutBack(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        $app->make('Part', 'parts');
        $whole = $app->read('Shop.php');
        file_put_contents($app->path('Shop.php'), (string) preg_replace('/^ *\/\/ The screens of Part\..*?PartGate\(\)\);\n/ms', '', $whole, -1, $times));
        self::assertSame(1, $times);

        self::assertTrue($app->make('Part', 'parts')['ok']);

        self::assertSame($whole, $app->read('Shop.php'));
    }

    /** A person may drop a route. The rest are still there, and none of them comes back. */
    public function testARouteSomebodyRemovedStaysRemoved(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        $app->make('Part', 'parts');
        file_put_contents($app->path('Shop.php'), (string) preg_replace("/^.*'parts_index'.*\n/m", '', $app->read('Shop.php'), -1, $times));
        self::assertSame(1, $times);
        $before = $app->read('Shop.php');

        $app->make('Part', 'parts');

        self::assertSame($before, $app->read('Shop.php'));
    }

    public function testTheListMayBeTheFrontPage(): void
    {
        $app = new SchemaApp('Shop', self::TABLE . "; INSERT INTO parts (name) VALUES ('screw')");
        self::assertTrue($app->make('Part', 'parts', ['route' => '/'])['ok']);

        $list = $app->visit('GET', '/');
        self::assertSame(['/new', '/1'], array_map(static fn (\DOMElement $link): string => $link->getAttribute('href'), $list->find('//main//a')));
        $form = $app->visit('GET', '/1');
        self::assertSame(['/1', '/'], [$form->find('//form')[0]->getAttribute('action'), $form->find('//main//a')[0]->getAttribute('href')]);
        self::assertStringStartsWith('text/javascript', $app->visit('GET', $form->find('//script')[0]->getAttribute('src'))->type);
        $new = $app->visit('GET', '/new')->find('//form')[0]->getAttribute('action');
        self::assertStringContainsString("path: '/',", $app->read('Shop.php'));
        self::assertStringContainsString("path: '/new',", $app->read('Shop.php'));
        self::assertSame(['/', '/2'], [$new, $app->visit('POST', $new, ['form' => ['name' => 'nut']])->location]);
    }

    /**
     * An app may keep its own copy of one stub and take the others from the package, so what a page and a controller of two
     * versions do together is somebody's app. The stubs here are those of 0.58.0, where the page carried its script.
     */
    public function testAnAppThatKeptOneOlderStubKeepsItsScreens(): void
    {
        foreach (['page' => false, 'controller' => true] as $kept => $told) {
            $app = new SchemaApp('Shop', self::TABLE . "; INSERT INTO parts (name) VALUES ('screw')");
            mkdir($app->root . '/stubs');
            copy(\dirname(__DIR__, 2) . "/Fixtures/stubs-0.58.0/{$kept}.stub", $app->root . "/stubs/schema-crud-{$kept}.runtime.php.stub");
            $made = $app->make('Part', 'parts');
            self::assertTrue($made['ok']);

            $row = $app->visit('GET', '/parts/1');
            self::assertSame([200, 'screw'], [$row->status, $row->fields()['name']['value']], $kept);
            self::assertSame($told, str_contains($made['guidance'], 'stubs/schema-crud-controller.runtime.php.stub'), $kept);
        }
    }

    /** The same reading of `route` as every other kind: a slash is added, and what is not a path is refused. */
    public function testItsRouteIsReadAsAnyOther(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);

        self::assertFalse($app->make('Part', 'parts', ['route' => '/a b'])['ok']);
        self::assertTrue($app->make('Part', 'parts', ['route' => 'stock/parts'])['ok']);
        self::assertStringContainsString("path: '/stock/parts',", $app->read('Shop.php'));
    }

    /** @return iterable<string, array{string}> */
    public static function pluginsOfSomebody(): iterable
    {
        $head = "<?php\n\nnamespace App\\Plugins\\Shop;\n\n#[\\Milpa\\Attributes\\PluginMetadata(version: '1.0.0', author: 'a', site: 'https://example.com', name: 'Shop', type: 'Web')]\nfinal class Shop extends \\Milpa\\Support\\AbstractPlugin";
        yield 'with nothing in it' => [$head . "\n{\n}\n"];
        yield 'with its own boot and no anchors' => [$head . "\n{\n    public function boot(): void\n    {\n        \$own = 1;\n    }\n}\n"];
        yield 'with an anchor in a list it builds first' => [$head . " implements \\Milpa\\Runtime\\Http\\RouteProviderInterface\n{\n    public function boot(): void\n    {\n    }\n\n    public function routes(): array\n    {\n        \$routes = [\n            // {coa:routes}\n        ];\n\n        return \$routes;\n    }\n}\n"];
        yield 'with its own routes' => [$head . " implements \\Milpa\\Runtime\\Http\\RouteProviderInterface\n{\n    public function boot(): void\n    {\n    }\n\n    public function routes(): array\n    {\n        return [];\n    }\n}\n"];
    }

    #[DataProvider('pluginsOfSomebody')]
    public function testAPluginThatExistsGetsTheScreensAdded(string $plugin): void
    {
        $app = new SchemaApp('Shop', self::TABLE . "; INSERT INTO parts (name) VALUES ('screw')");
        mkdir($app->path(''), 0o777, true);
        file_put_contents($app->path('Shop.php'), $plugin);

        $made = $app->make('Part', 'parts');

        self::assertTrue($made['ok'], json_encode($made, \JSON_PRETTY_PRINT));
        self::assertStringContainsString('screw', $app->visit('GET', '/parts')->text());
        self::assertSame(401, $app->visit('GET', '/parts', ['actor' => null])->status);

        // They are there now, so it is not touched again.
        $before = $app->digests();
        self::assertStringContainsString('already has these screens', $app->make('Part', 'parts')['guidance']);
        self::assertSame($before, $app->digests());
    }

    /** What cannot be added is handed over to be added, and the run says it is not finished. */
    public function testAPluginThatCannotBeEditedIsLeftAndTheRunIsIncomplete(): void
    {
        $app = new SchemaApp('Shop', self::TABLE);
        mkdir($app->path(''), 0o777, true);
        $plugin = "<?php\nnamespace App\\Plugins\\Shop;\nfinal class Shop { public function boot(): void {} public function routes(): array { return \$this->mine(); } }\n";
        file_put_contents($app->path('Shop.php'), $plugin);

        $made = $app->make('Part', 'parts');

        self::assertFalse($made['ok']);
        self::assertTrue($made['incomplete']);
        self::assertStringContainsString('Add these to its routes() by hand (routes() does not return a literal array)', $made['guidance']);
        self::assertStringContainsString("name: 'parts_index', middleware: [", $made['guidance']);
        self::assertStringNotContainsString('parts_index', $app->read('Shop.php'));
    }

    /** As a library: the connection is the caller's, and so is the namespace. */
    public function testItTakesAConnectionAndANamespace(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec(self::TABLE);
        $root = sys_get_temp_dir() . '/milpa-nothing-is-written-here';

        $result = (new SchemaCrudGenerator($pdo))->generate(new GenerationContext('Shop', 'Part', ['table' => 'parts', 'namespace' => 'Acme\\Store'], $root));

        self::assertSame('Acme\\Store\\Plugins\\Shop\\Controllers\\PartController', $result->verifyTarget);
        self::assertStringContainsString('namespace Acme\\Store\\Plugins\\Shop\\Crud;', $this->contents($result, 'PartTable.php'));
        self::assertSame(5, \count(array_filter($result->files, static fn (PlannedFile $file): bool => $file->generated)));
        self::assertDirectoryDoesNotExist($root);

        $this->expectException(\InvalidArgumentException::class);
        (new SchemaCrudGenerator($pdo))->generate(new GenerationContext('Shop', 'Part', ['table' => 'parts', 'namespace' => 'Acme; evil()'], $root));
    }

    private function contents(GenerationResult $result, string $file): string
    {
        foreach ($result->files as $planned) {
            if (str_ends_with($planned->path, '/' . $file)) {
                return $planned->contents;
            }
        }
        self::fail("{$file} is not planned");
    }

    /**
     * @param array<string, mixed> $made
     *
     * @return array<string, string>
     */
    private function actions(SchemaApp $app, array $made): array
    {
        $actions = [];
        foreach ($made['files'] as $file) {
            $actions[substr($file['path'], \strlen($app->path('')))] = $file['action'];
        }
        ksort($actions);

        return $actions;
    }
}
