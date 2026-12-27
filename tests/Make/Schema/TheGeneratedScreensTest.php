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

/** What the screens of an existing table answer to whoever comes, through the kernel of a generated app. */
final class TheGeneratedScreensTest extends TestCase
{
    use NeedsSqlite;

    private const string TABLE = 'CREATE TABLE things (id INTEGER PRIMARY KEY, name VARCHAR(10) NOT NULL UNIQUE, amount INTEGER NOT NULL DEFAULT 5, '
        . "price DECIMAL(10,2), ratio REAL, ready BOOLEAN, day DATE, moment DATETIME, hour TIME, data JSON, notes TEXT, remark VARCHAR(20) NOT NULL DEFAULT '');"
        . "INSERT INTO things (id, name) VALUES (1, 'lamp')";

    private const array JSON = ['Content-Type' => 'application/json'];

    private SchemaApp $app;

    /** @param array<string, mixed> $options */
    private function things(array $options = [], string $ddl = self::TABLE): SchemaApp
    {
        $this->app = new SchemaApp('Shop', $ddl);
        $made = $this->app->make('Thing', 'things', $options);
        self::assertTrue($made['ok'], json_encode($made, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        return $this->app;
    }

    /** @return array<string, mixed> */
    private function row(int $id = 1): array
    {
        return $this->app->rows("SELECT * FROM things WHERE id = {$id}")[0] ?? [];
    }

    /** @return list<array{string, string, bool}> method, path, whether it only reads rows */
    private static function doors(): array
    {
        return [['GET', '/things', true], ['GET', '/things/1', true], ['GET', '/things/new', false], ['POST', '/things', false], ['POST', '/things/1', false], ['PUT', '/things/1', false], ['DELETE', '/things/1', false]];
    }

    /** Nobody said the rows of a table that was already there are public. */
    public function testAStrangerReachesNothingUntilSomebodyOpensTheReads(): void
    {
        foreach ([false, true] as $open) {
            $app = $this->things($open ? ['public_reads' => true] : []);
            $before = $app->rows('SELECT * FROM things');
            foreach (self::doors() as [$method, $path, $reads]) {
                $answer = $app->visit($method, $path, ['actor' => null, 'form' => ['name' => 'two', 'amount' => '1']]);

                self::assertSame($open && $reads ? 200 : 401, $answer->status, "{$method} {$path}, open: " . var_export($open, true));
                if ($answer->status === 401) {
                    self::assertStringNotContainsString('lamp', $answer->body);
                }
            }
            self::assertSame($before, $app->rows('SELECT * FROM things'));
        }
    }

    /** A strict Content-Security-Policy runs a file of the app and no code written in a page, and neither does it apply a style. */
    public function testNoPageCarriesCodeOrStylesOfItsOwn(): void
    {
        $app = $this->things();
        $forms = ['new' => ['GET', '/things/new', []], 'row' => ['GET', '/things/1', []], 'refused' => ['POST', '/things', ['form' => ['name' => '']]], 'refused row' => ['POST', '/things/1', ['form' => ['name' => '']]]];
        $files = [];
        foreach ([...$forms, 'list' => ['GET', '/things', []], 'missing' => ['GET', '/things/9', []]] as $which => [$method, $path, $with]) {
            $page = $app->visit($method, $path, $with);
            self::assertStringStartsWith('text/html', $page->type, $which);
            self::assertSame([], $page->find('//script[not(@src)] | //style | //@*[name() = "style" or starts-with(name(), "on")]/..'), $which);
            $scripts = array_map(static fn (\DOMElement $script): string => $script->getAttribute('src'), $page->find('//script'));
            self::assertCount(isset($forms[$which]) ? 1 : 0, $scripts, $which);
            $files = [...$files, ...$scripts];
        }
        self::assertCount(1, array_unique($files), 'every form asks for the same file');

        $file = $app->visit('GET', $files[0]);
        self::assertSame([200, 'text/javascript; charset=utf-8'], [$file->status, $file->type]);
        self::assertSame('nosniff', $file->headers['X-Content-Type-Options'] ?? null);
        self::assertSame('public, max-age=31536000, immutable', $file->headers['Cache-Control'] ?? null);
        self::assertStringContainsString("form.matches('form[data-row]')", $file->body);
        self::assertSame('/things/form.' . substr(hash('sha256', $file->body), 0, 16) . '.js', $files[0], 'its name is its content, so a browser may keep it');
    }

    /** The file answers where a row does, so a plugin that was there before needs no route for it, and no row is hidden by it. */
    public function testTheFileOfTheFormHidesNoRow(): void
    {
        $app = new SchemaApp('Shop', "CREATE TABLE things (code VARCHAR(40) PRIMARY KEY, name TEXT); INSERT INTO things VALUES ('form.js', 'x'), ('form.0000000000000000.js', 'y')");
        self::assertTrue($app->make('Thing', 'things', ['public_reads' => true])['ok']);

        self::assertSame('x', $app->visit('GET', '/things/form.js')->fields()['name']['value']);
        self::assertSame('y', $app->visit('GET', '/things/form.0000000000000000.js')->fields()['name']['value']);
        self::assertSame(404, $app->visit('GET', '/things/form.1111111111111111.js')->status, 'the file of another version');
        $file = $app->visit('GET', '/things/new')->find('//script')[0]->getAttribute('src');
        self::assertSame(200, $app->visit('GET', $file, ['actor' => null])->status, 'whoever may read a row may read the file');
    }

    /** What the table holds and what a person typed are text, in every place a page puts them. */
    public function testMarkupIsNeverMarkup(): void
    {
        $evil = '"><script>alert(1)</script>';
        $app = $this->things(ddl: str_replace('VARCHAR(10)', 'VARCHAR(90)', self::TABLE));
        $app->database()->prepare('UPDATE things SET name = ?, notes = ?')->execute([$evil, '</textarea>' . $evil]);

        $pages = [
            'list' => $app->visit('GET', '/things'),
            'form' => $app->visit('GET', '/things/1'),
            'refused' => $app->visit('POST', '/things/1', ['form' => ['name' => $evil, 'amount' => $evil, $evil => 'x']]),
            'token' => $app->visit('GET', '/things/1', ['csrf' => $evil]),
        ];

        foreach ($pages as $which => $page) {
            self::assertStringNotContainsString('<script>alert', $page->body, $which);
            self::assertStringNotContainsString('"><script', $page->body, $which);
        }
        self::assertSame([422, $evil], [$pages['refused']->status, $pages['refused']->fields()['amount']['value']]);
        self::assertSame('</textarea>' . $evil, $pages['form']->fields()['notes']['value']);
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function origins(): iterable
    {
        yield 'a page of this site' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'http://shop.test'], true];
        yield 'an older browser on this site' => [['Origin' => 'http://shop.test'], true];
        yield 'behind a proxy that ends TLS' => [['Origin' => 'https://shop.test'], true];
        yield 'not a browser' => [[], true];
        yield 'another site' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'http://evil.test'], false];
        yield 'a sibling host' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'http://blog.shop.test'], false];
        yield 'an older browser on another site' => [['Origin' => 'http://evil.test'], false];
        yield 'another port' => [['Origin' => 'http://shop.test:8080'], false];
        yield 'a page with no origin' => [['Origin' => 'null'], false];
        yield 'another site that says no origin' => [['Sec-Fetch-Site' => 'cross-site'], false];
        yield 'typed by hand' => [['Sec-Fetch-Site' => 'none'], true];
        yield 'a name that starts the same' => [['Origin' => 'http://shop.test.evil.test'], false];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('origins')]
    public function testAnotherSiteCannotWriteWithThisPersonsSession(array $headers, bool $allowed): void
    {
        $app = $this->things();

        $form = $app->visit('POST', '/things/1', ['headers' => $headers, 'form' => ['amount' => '8']]);
        $json = $app->visit('PUT', '/things/1', ['headers' => [...$headers, ...self::JSON], 'body' => '{"amount": 9}']);
        $new = $app->visit('POST', '/things', ['headers' => $headers, 'form' => ['name' => 'two']]);
        $gone = $app->visit('DELETE', '/things/1', ['headers' => $headers]);

        self::assertSame($allowed ? [303, 200, 303, 204] : [403, 403, 403, 403], [$form->status, $json->status, $new->status, $gone->status]);
        self::assertSame($allowed ? ['two'] : ['lamp'], array_column($app->rows('SELECT name FROM things'), 'name'));
    }

    public function testTheTokenOfACsrfMiddlewareTravelsInTheForm(): void
    {
        $app = $this->things();

        $slot = $app->visit('GET', '/things/1', ['csrf' => 't0k3n'])->fields()['_csrf'];
        self::assertSame(['hidden', 't0k3n'], [$slot['type'], $slot['value']]);
        self::assertArrayNotHasKey('_csrf', $app->visit('GET', '/things/1')->fields());
        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => ['_csrf' => 't0k3n', 'amount' => '6']])->status, 'and it is not taken for a column');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function wrongValues(): iterable
    {
        yield 'letters for a whole number' => ['amount', 'abc', 'whole number'];
        yield 'a fraction for a whole number' => ['amount', '1.5', 'whole number'];
        yield 'more than a whole number holds' => ['amount', '99999999999999999999', 'whole number'];
        yield 'letters for a price' => ['price', '12,50', 'This is a number'];
        yield 'a hexadecimal price' => ['price', '0x1A', 'This is a number'];
        yield 'letters for a ratio' => ['ratio', 'half', 'This is a number'];
        yield 'neither yes nor no' => ['ready', 'maybe', 'yes or no'];
        yield 'a day that does not exist' => ['day', '2026-02-30', 'a date'];
        yield 'a day in another order' => ['day', '25/12/2026', 'a date'];
        yield 'an hour that does not exist' => ['moment', '2026-12-25T25:00', 'a date and a time'];
        yield 'half a time' => ['hour', '10', 'a time'];
        yield 'broken JSON' => ['data', '{"a":', 'not valid JSON'];
        yield 'bytes that are not text' => ['remark', "\xff", 'This is text'];
        yield 'more letters than fit' => ['name', 'ñandúes-1234', 'too long'];
        yield 'nothing where something is needed' => ['name', '', 'cannot be empty'];
        yield 'nothing for a number with a default' => ['amount', '', 'cannot be empty'];
        yield 'a column that is not there' => ['colour', 'red', 'no such column'];
    }

    #[DataProvider('wrongValues')]
    public function testAValueOfAnotherTypeIsRefusedWithItsReason(string $column, string $value, string $reason): void
    {
        $app = $this->things();
        $before = $this->row();

        $answer = $app->visit('POST', '/things/1', ['form' => ['notes' => 'never saved', $column => $value]]);

        self::assertSame(422, $answer->status);
        self::assertStringContainsString($reason, $answer->text());
        self::assertSame($before, $this->row());
        if ($column !== 'colour') {
            $field = $answer->fields()[$column];
            self::assertSame("error-{$column}", $field['aria-describedby']);
            self::assertCount(1, $answer->find("//*[@id='error-{$column}']"));
        }
    }

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function rightValues(): iterable
    {
        yield 'a whole number' => ['amount', '-7', -7, '-7'];
        yield 'a price' => ['price', '19.90', 19.9, '19.9'];
        yield 'every digit of a ratio' => ['ratio', '0.1234567890123456', 0.1234567890123456, '0.1234567890123456'];
        yield 'yes' => ['ready', '1', 1, '1'];
        yield 'no' => ['ready', '0', 0, '0'];
        yield 'a leap day' => ['day', '2024-02-29', '2024-02-29', '2024-02-29'];
        yield 'to the minute' => ['moment', '2026-12-25T10:30', '2026-12-25 10:30:00', '2026-12-25T10:30'];
        yield 'to the second' => ['moment', '2026-12-25T10:30:15', '2026-12-25 10:30:15', '2026-12-25T10:30:15'];
        yield 'an hour' => ['hour', '08:05', '08:05:00', '08:05'];
        yield 'JSON' => ['data', '{"a":[1,2]}', '{"a":[1,2]}', '{"a":[1,2]}'];
        yield 'ten letters that are more bytes' => ['name', 'ññññññññññ', 'ññññññññññ', 'ññññññññññ'];
        yield 'two lines' => ['notes', "\r\nfirst\r\nsecond", "\nfirst\nsecond", "\nfirst\nsecond"];
    }

    #[DataProvider('rightValues')]
    public function testAValueOfItsTypeIsSavedAndShownBack(string $column, string $sent, mixed $stored, string $shown): void
    {
        $app = $this->things();

        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => [$column => $sent]])->status);

        self::assertSame($stored, $this->row()[$column]);
        $field = $app->visit('GET', '/things/1')->fields()[$column];
        self::assertSame($shown, $field['value']);
        self::assertNotSame($column === 'notes' ? '' : 'text', $column === 'name' ? '' : $field['type'], 'a value that fits keeps the input of its type');
    }

    /** A form cannot hold every value. What the person did not touch is not rewritten into what the form could show. */
    public function testSavingOneColumnRewritesNoOther(): void
    {
        $app = $this->things();
        $app->database()->exec("UPDATE things SET moment = '2026-12-25 10:30:00.123456', hour = '10:30:00', notes = 'a' || char(13) || char(10) || 'b', day = 'someday', remark = '', price = 3");
        $before = $this->row();

        $form = $app->visit('GET', '/things/1');
        self::assertSame('2026-12-25T10:30', $form->fields()['moment']['value']);
        self::assertSame(['text', 'someday'], [$form->fields()['day']['type'], $form->fields()['day']['value']], 'a value its input cannot show is shown as text');
        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => $form->filled(['amount' => '6'])])->status);

        self::assertSame([...$before, 'amount' => 6], $this->row());
    }

    public function testSavingWithoutTouchingAnythingIsFine(): void
    {
        $app = $this->things();
        $before = $this->row();

        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => $app->visit('GET', '/things/1')->filled()])->status);
        self::assertSame($before, $this->row());
    }

    /** `name[]=x` and `{"name": {}}` are not text, and are not taken for an empty one. */
    public function testAValueThatIsNotOneValueIsRefused(): void
    {
        $app = $this->things();

        self::assertSame(422, $app->visit('POST', '/things/1', ['form' => ['name' => ['x']]])->status);
        foreach (['{"name": ["x"]}', '{"notes": {"a": 1}}', '{"name": true}', '{"amount": true}', '{"ready": [1]}'] as $body) {
            self::assertSame(422, $app->visit('PUT', '/things/1', ['headers' => self::JSON, 'body' => $body])->status, $body);
        }
        self::assertSame('lamp', $this->row()['name']);
    }

    /** An empty box sends nothing, so a field before it says no. */
    public function testABoxThatMustBeYesOrNoSaysBoth(): void
    {
        $app = $this->things(ddl: 'CREATE TABLE things (id INTEGER PRIMARY KEY, live BOOLEAN NOT NULL); INSERT INTO things VALUES (1, 1)');
        $state = static fn (): array => array_map(
            static fn (\DOMElement $field): string => $field->getAttribute('type') . ' ' . $field->getAttribute('value') . ($field->hasAttribute('checked') ? ' checked' : ''),
            $app->visit('GET', '/things/1')->find("//*[@name='live']"),
        );
        self::assertSame(['hidden 0', 'checkbox 1 checked'], $state());

        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => ['live' => '0']])->status);

        self::assertSame(['hidden 0', 'checkbox 1'], $state());
        self::assertSame(0, $this->row()['live']);
    }

    /** What the table works out by itself, and what a form cannot hold. */
    public function testAColumnNobodyWritesIsShownAndNotAsked(): void
    {
        $app = $this->things(ddl: 'CREATE TABLE things (id INTEGER PRIMARY KEY, amount INTEGER, total INTEGER GENERATED ALWAYS AS (amount * 2) VIRTUAL, photo BLOB); INSERT INTO things (amount) VALUES (21)');

        self::assertSame(['Id', 'Amount', 'Total'], array_map(static fn (\DOMElement $head): string => $head->textContent, $app->visit('GET', '/things')->find('//thead//th')));
        self::assertStringContainsString('42', $app->visit('GET', '/things')->text());
        self::assertSame(['amount'], array_keys(array_diff_key($app->visit('GET', '/things/1')->fields(), ['_csrf' => 1])));
        // A row that was read can come back whole, and this is not a column to write.
        self::assertSame([200, 4], [$app->visit('PUT', '/things/1', ['headers' => self::JSON, 'body' => '{"amount": 2, "total": 99}'])->status, $this->row()['total']]);
    }

    /** Whatever connection the plugin gives them, a write that fails is not reported as saved. */
    public function testASilentConnectionDoesNotHideAFailure(): void
    {
        $app = $this->things();
        $app->database()->exec("INSERT INTO things (name) VALUES ('two')");
        $this->connectWith('public function __construct(string $dsn)
            {
                parent::__construct($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
            }');

        self::assertSame(422, $app->visit('POST', '/things/2', ['form' => ['name' => 'lamp']])->status);
    }

    /** How the script of the form sends it: JSON there, and a page back. */
    public function testAPageIsTheAnswerForWhoeverAsksForOneInJson(): void
    {
        $app = $this->things();
        $headers = [...self::JSON, 'Accept' => 'text/html'];

        $refused = $app->visit('POST', '/things/1', ['headers' => $headers, 'body' => '{"amount": "x"}']);
        self::assertSame([422, 'text/html; charset=utf-8', 'x'], [$refused->status, $refused->type, $refused->fields()['amount']['value']]);
        self::assertSame(303, $app->visit('POST', '/things/1', ['headers' => $headers, 'body' => '{"amount": "7"}'])->status);

        // A client that takes either gets the page a browser would.
        self::assertStringStartsWith('text/html', $app->visit('GET', '/things', ['headers' => ['Accept' => 'text/html, application/json']])->type);
    }

    public function testAnEmptyFieldIsNoValueWhereTheTableAllowsNone(): void
    {
        $app = $this->things();
        $app->database()->exec("UPDATE things SET notes = 'x', price = 3, ready = 1, day = '2026-01-01', remark = 'y'");

        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => ['notes' => '', 'price' => '', 'ready' => '', 'day' => '', 'remark' => '']])->status);

        self::assertSame([null, null, null, null, ''], array_values(array_intersect_key($this->row(), ['notes' => 1, 'price' => 1, 'ready' => 1, 'day' => 1, 'remark' => 1])));
    }

    public function testANewRowTakesTheDefaultsOfTheTable(): void
    {
        $app = $this->things();
        $form = $app->visit('GET', '/things/new');
        self::assertSame(200, $form->status);
        self::assertArrayNotHasKey('id', $form->fields(), 'the database counts it');
        self::assertArrayHasKey('required', $form->fields()['name']);
        self::assertArrayNotHasKey('required', $form->fields()['amount']);

        $refused = $app->visit('POST', '/things', ['form' => $form->filled()]);
        self::assertSame(422, $refused->status);
        self::assertSame('/things', $refused->find('//form')[0]->getAttribute('action'));

        $made = $app->visit('POST', '/things', ['form' => $form->filled(['name' => 'two'])]);
        self::assertSame([303, '/things/2'], [$made->status, $made->location]);
        self::assertSame(['two', 5, null, ''], [$this->row(2)['name'], $this->row(2)['amount'], $this->row(2)['price'], $this->row(2)['remark']]);
    }

    /** A constraint the screens know nothing of is the database's to defend, and a refusal and not a crash. */
    public function testWhatTheDatabaseRefusesIsSaidAndNotThrown(): void
    {
        $app = $this->things();
        $app->database()->exec("INSERT INTO things (name) VALUES ('two')");

        $form = $app->visit('POST', '/things/2', ['form' => ['name' => 'lamp']]);
        $json = $app->visit('POST', '/things', ['headers' => self::JSON, 'body' => '{"name": "lamp"}']);

        self::assertSame([422, 422], [$form->status, $json->status]);
        self::assertStringContainsString('The database does not accept these values', $form->text());
        self::assertStringNotContainsString('SQLSTATE', $form->body . $json->body);
        self::assertSame([''], array_keys($json->json()['errors']));
        self::assertSame('two', $this->row(2)['name']);
    }

    /** @return iterable<string, array{string, int, bool}> what a driver says, and whether the values are to blame */
    public static function driverErrors(): iterable
    {
        yield 'a CHECK of MySQL, which has no SQLSTATE of its own' => ['HY000', 3819, true];
        yield 'a trigger that signals' => ['45000', 1644, true];
        yield 'a trigger that raises, in PostgreSQL' => ['P0001', 7, true];
        yield 'a value that does not fit' => ['22003', 1264, true];
        yield 'a connection that was lost' => ['HY000', 2006, false];
        yield 'a table that is gone' => ['42S02', 1146, false];
    }

    /** Only what the values are to blame for is told to the person who sent them. */
    #[DataProvider('driverErrors')]
    public function testARefusalOfTheDatabaseIsToldFromAFailure(string $state, int $code, bool $refusal): void
    {
        $app = $this->things();
        $this->connectWith("public function prepare(string \$query, array \$options = []): \\PDOStatement|false
            {
                if (!str_starts_with(\$query, 'UPDATE')) {
                    return parent::prepare(\$query, \$options);
                }
                \$e = new class('FAKE-detail') extends \\PDOException { protected \$code = '{$state}'; };
                \$e->errorInfo = ['{$state}', {$code}, 'FAKE-detail'];
                throw \$e;
            }");

        if (!$refusal) {
            $this->expectExceptionMessage('FAKE-detail');
        }
        $answer = $app->visit('POST', '/things/1', ['form' => ['amount' => '6']]);

        self::assertSame(422, $answer->status);
        self::assertStringNotContainsString('FAKE', $answer->body);
    }

    public function testAKeyTheDatabaseMakesUpIsFollowed(): void
    {
        $app = $this->things(ddl: 'CREATE TABLE things (id TEXT PRIMARY KEY DEFAULT (lower(hex(randomblob(8)))), name TEXT NOT NULL)');

        $made = $app->visit('POST', '/things', ['form' => ['id' => '', 'name' => 'two']]);

        self::assertSame([303, '/things/' . $app->rows('SELECT id FROM things')[0]['id']], [$made->status, $made->location]);
    }

    /** MySQL does not say which key it made up. The row is saved, so the answer is the list and not a page that is missing. */
    public function testAKeyTheDatabaseKeepsToItselfLeadsToTheList(): void
    {
        $app = $this->things(ddl: 'CREATE TABLE things (id TEXT PRIMARY KEY DEFAULT (lower(hex(randomblob(8)))), name TEXT NOT NULL)');
        $this->connectWith("public function getAttribute(int \$attribute): mixed
            {
                return \$attribute === \\PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute(\$attribute);
            }

            public function lastInsertId(?string \$name = null): string|false
            {
                return '0';
            }");

        $form = $app->visit('POST', '/things', ['form' => ['name' => 'two']]);
        $json = $app->visit('POST', '/things', ['headers' => self::JSON, 'body' => '{"name": "three"}']);

        self::assertSame([303, '/things'], [$form->status, $form->location]);
        self::assertSame([201, ['name' => 'three']], [$json->status, $json->json()]);
        self::assertCount(2, $app->rows('SELECT * FROM things'));
    }

    /** Wires the screens to a connection of the plugin's own choosing, which is SQLite with `$methods` replaced. */
    private function connectWith(string $methods): void
    {
        $wiring = "ThingTable::ofTheApp(\$this->container->get(\\Milpa\\Runtime\\Config::class))";
        $plugin = str_replace($wiring, "ThingTable(static fn (): \\PDO => new class('sqlite:' . dirname(__DIR__, 3) . '/var/app.sqlite') extends \\PDO {\n{$methods}\n})", $this->app->read('Shop.php'), $times);
        self::assertSame(1, $times);
        file_put_contents($this->app->path('Shop.php'), str_replace('\\App\\Plugins\\Shop\\Crud\\ThingTable(', 'new \\App\\Plugins\\Shop\\Crud\\ThingTable(', $plugin));
    }

    public function testARowSomethingElseNeedsIsNotDeleted(): void
    {
        $app = $this->things(ddl: self::TABLE . '; CREATE TABLE parts (thing INTEGER REFERENCES things (id)); INSERT INTO parts VALUES (1);'
            . "CREATE TRIGGER kept BEFORE DELETE ON things BEGIN SELECT RAISE(ABORT, 'needed'); END");

        self::assertSame(409, $app->visit('DELETE', '/things/1')->status);
        self::assertNotSame([], $this->row());
    }

    public function testTheSameRowsAreAnApiForWhoeverAsksForJson(): void
    {
        $app = $this->things();
        $asks = ['headers' => ['Accept' => 'application/json']];

        $list = $app->visit('GET', '/things', $asks);
        self::assertSame([200, 'application/json'], [$list->status, $list->type]);
        self::assertSame('no-store', $list->headers['Cache-Control']);
        self::assertSame([1, 50, 0], [\count($list->json()['items']), $list->json()['limit'], $list->json()['offset']]);

        $made = $app->visit('POST', '/things', ['headers' => self::JSON, 'body' => '{"name": "two", "price": "10.10", "ready": true, "data": {"k": 1}, "amount": 0}']);
        self::assertSame(201, $made->status);
        self::assertSame([2, 'two', 0, '10.1', true, '{"k":1}'], [$made->json()['id'], $made->json()['name'], $made->json()['amount'], $made->json()['price'], $made->json()['ready'], $made->json()['data']]);

        // A row that was read can be sent back whole, its key included.
        $back = $app->visit('PUT', '/things/2', ['headers' => self::JSON, 'body' => (string) json_encode([...$made->json(), 'amount' => 3])]);
        self::assertSame([200, 3, 'two'], [$back->status, $back->json()['amount'], $back->json()['name']]);

        self::assertSame(204, $app->visit('DELETE', '/things/2')->status);
        foreach ([['GET', '/things/2'], ['PUT', '/things/2'], ['DELETE', '/things/2'], ['GET', '/things/x'], ['GET', '/things/1x']] as [$method, $path]) {
            self::assertSame(404, $app->visit($method, $path, [...$asks, ...($method === 'PUT' ? ['headers' => self::JSON, 'body' => '{}'] : [])])->status, "{$method} {$path}");
        }
        self::assertStringContainsString('There is nothing here', $app->visit('GET', '/things/2')->text());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function bodiesNobodyCanRead(): iterable
    {
        yield 'broken JSON' => [self::JSON, '{"name": '];
        yield 'a list' => [self::JSON, '[1]'];
        yield 'a number' => [self::JSON, '7'];
        yield 'an empty JSON body' => [self::JSON, ''];
        yield 'no type' => [[], '{"amount": 9}'];
        yield 'another type' => [['Content-Type' => 'text/plain'], 'amount=9'];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('bodiesNobodyCanRead')]
    public function testABodyThatIsNeitherAFormNorAnObjectChangesNothing(array $headers, string $body): void
    {
        $app = $this->things();

        self::assertSame(400, $app->visit('PUT', '/things/1', ['headers' => $headers, 'body' => $body])->status);
        self::assertSame(400, $app->visit('POST', '/things', ['headers' => $headers, 'body' => $body])->status);
        self::assertCount(1, $app->rows('SELECT * FROM things'));
        self::assertSame(5, $this->row()['amount']);
    }

    /** PHP hands over the parsed form of a POST only, so a PUT that sends one is read from its body. */
    public function testAFormSentWithPutIsRead(): void
    {
        $app = $this->things();

        $app->visit('PUT', '/things/1', ['form' => ['amount' => '9']]);

        self::assertSame(9, $this->row()['amount']);
    }

    public function testAListIsAPageAndNeverTheWholeTable(): void
    {
        $app = $this->things();
        $app->database()->exec('WITH RECURSIVE n(i) AS (SELECT 2 UNION ALL SELECT i + 1 FROM n WHERE i < 300) INSERT INTO things (id, name) SELECT i, i FROM n');
        $size = static fn (string $query): int => \count($app->visit('GET', '/things' . $query, ['headers' => ['Accept' => 'application/json']])->json()['items']);

        self::assertSame([50, 200, 1, 1, 50], [$size(''), $size('?limit=5000'), $size('?limit=0'), $size('?limit=-3'), $size('?offset=-9')]);
        self::assertSame(0, $app->visit('GET', '/things?offset=-9', ['headers' => ['Accept' => 'application/json']])->json()['offset']);

        $links = static fn (string $query): array => array_map(static fn (\DOMElement $link): string => $link->textContent . ' ' . $link->getAttribute('href'), $app->visit('GET', '/things' . $query)->find('//main/a'));
        self::assertSame(['Next /things?limit=50&offset=50'], $links(''));
        self::assertSame(['Previous /things?limit=50&offset=10', 'Next /things?limit=50&offset=110'], $links('?limit=50&offset=60'));
        self::assertSame('Previous /things?limit=50&offset=0', $links('?offset=30')[0], 'never before the first row');
        self::assertSame(['Previous /things?limit=50&offset=220'], $links('?offset=270'));
    }

    /** The words of a person live in the plugin, which make never writes again. */
    public function testItsWordsAreReplacedWhereThePageIsBuilt(): void
    {
        $app = $this->things();
        $plugin = $app->read('Shop.php');
        file_put_contents($app->path('Shop.php'), str_replace('ThingPage()', "ThingPage(['lang' => 'es', 'save' => 'Guardar', 'column.amount' => 'Cantidad', 'error.integer' => 'Es un número entero'])", $plugin, $times));
        self::assertSame(1, $times);
        $app->database()->exec('ALTER TABLE things ADD COLUMN colour TEXT');
        self::assertTrue($app->make('Thing', 'things')['ok']);

        $page = $app->visit('POST', '/things/1', ['form' => ['amount' => 'x']]);

        self::assertStringContainsString('<html lang="es">', $page->body);
        self::assertSame('Guardar', $page->find('//button')[0]->textContent);
        self::assertStringContainsString('Cantidad: Es un número entero', $page->text());
        self::assertArrayHasKey('colour', $page->fields());
    }

    /** A rule may speak of the row as a whole, and every column is there for it to read. */
    public function testARuleReadsTheWholeRowAndMaySpeakOfAllOfIt(): void
    {
        $app = $this->things();
        file_put_contents($app->path('Rules/ThingRules.php'), str_replace(
            'return $errors;',
            "if (\$current === null && \$row['price'] === null && \$row['amount'] === null) {\n            \$errors[''] = 'A new thing says its price or its amount';\n        }\n\n        return \$errors;",
            $app->read('Rules/ThingRules.php'),
        ));

        $refused = $app->visit('POST', '/things', ['form' => ['name' => 'two']]);

        self::assertSame(422, $refused->status);
        self::assertStringContainsString('A new thing says its price or its amount', $refused->text());
        self::assertSame(303, $app->visit('POST', '/things', ['form' => ['name' => 'two', 'price' => '1']])->status);
        self::assertSame(303, $app->visit('POST', '/things/1', ['form' => ['remark' => 'z']])->status, 'and it knows a row that exists from a new one');
    }

    /** With milpa/forms installed the page is the one it ships; without it, it is a whole page all the same. */
    public function testThePageAroundItIsTheOneOfMilpaFormsWhenItIsInstalled(): void
    {
        $app = $this->things();

        $with = $app->visit('GET', '/things/1', ['shell' => true]);
        $without = $app->visit('GET', '/things/1');

        self::assertStringContainsString('<title>milpa/forms</title>', $with->body);
        self::assertStringStartsWith('<!doctype html>', $without->body);
        self::assertSame($without->fields(), $with->fields());
        self::assertSame('Edit · Things', $without->find('//h1')[0]->textContent);
    }

    public function testATableNamedByTextIsCreatedAndReachedByThatText(): void
    {
        $app = new SchemaApp('Shop', "CREATE TABLE things (code VARCHAR(20) PRIMARY KEY, name TEXT); INSERT INTO things VALUES ('a b/ç?', 'x')");
        self::assertTrue($app->make('Thing', 'things')['ok']);

        $link = $app->visit('GET', '/things')->find('//tbody//a')[0]->getAttribute('href');
        self::assertSame('/things/a%20b%2F%C3%A7%3F', $link);
        self::assertSame('x', $app->visit('GET', $link)->fields()['name']['value']);
        self::assertArrayHasKey('required', $app->visit('GET', '/things/new')->fields()['code']);

        $made = $app->visit('POST', '/things', ['form' => ['code' => 'n/1', 'name' => 'y']]);
        self::assertSame([303, '/things/n%2F1'], [$made->status, $made->location]);
        $app->visit('POST', $made->location, ['form' => ['code' => 'stolen', 'name' => 'z']]);
        self::assertSame([['code' => 'a b/ç?', 'name' => 'x'], ['code' => 'n/1', 'name' => 'z']], $app->rows('SELECT * FROM things ORDER BY code'), 'the key of a row that exists does not change');
    }
}
