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

namespace Milpa\DevTools\Tests\Make\Form;

use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\PostconditionVerifier;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Tests\Make\Schema\SchemaApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** A form joins the plugin that is there, and one that could not be joined, or could not be made, says so. */
final class TheFormIsWiredOrSaidSoTest extends TestCase
{
    private const array FORM = ['what' => 'form', 'fields' => 'name:string:80'];

    private const array WIRED = ['entity_file', 'controller_file', 'repository_registered', 'controller_registered', 'operation_registered', 'routes_declared'];

    public function testANewPluginIsSaidOnceAndTheNextFormJoinsIt(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $made = $app->make('Inquiry', 'inquiries', [...self::FORM, 'route' => '/contacts/', 'operation' => 'desk:ask', 'description' => "What a visitor's asks"]);

        self::assertTrue($made['ok']);
        self::assertSame(1, substr_count($made['guidance'], 'New plugin — register it so the kernel boots it: run `plugins.register` with name=Desk (it lists Desk::class in config/plugins.php).'));
        self::assertStringNotContainsString('Its boot()', $made['guidance'], 'the entity says nothing of its own');
        foreach (['GET and POST /contacts serve the form', '`php bin/coa desk:ask`', 'var/inquiries.json'] as $said) {
            self::assertStringContainsString($said, $made['guidance']);
        }
        self::assertSame(array_fill_keys(self::WIRED, true) + ['plugin_registered' => true], self::checks($made));
        self::assertSame("What a visitor's asks", $app->call('desk:ask', ['name' => 'Ana'])['operation']['description']);

        $second = $app->make('Complaint', 'complaints', self::FORM);

        self::assertTrue($second['ok']);
        self::assertSame(['created', 'created', 'merged'], array_column($second['files'], 'action'));
        self::assertStringStartsWith("Wired into {$app->path('Desk.php')}. GET and POST /complaints serve the form", $second['guidance']);
        foreach (['/contacts' => 'Inquiry', '/complaints' => 'Complaint'] as $route => $title) {
            $page = $app->visit('GET', $route);
            self::assertStringContainsString("<title>{$title}</title>", $page->body);
            self::assertSame(403, $app->visit('POST', $route, ['form' => ['name' => 'Ana']])->status);
            self::assertStringNotContainsString('; Secure', $app->visit('GET', $route, ['host' => 'http://localhost'])->headers['Set-Cookie']);
            self::assertStringContainsString('; Secure', $page->headers['Set-Cookie']);
        }
        self::assertTrue($app->call('desk:submit_complaint', ['name' => 'Ana'])['result']['ok']);
        self::assertTrue($app->call('desk:ask', ['name' => 'Ana'])['result']['ok']);
    }

    /** @return iterable<string, array{list<array<string, string>>}> what `make` wrote before, in the order it wrote it */
    public static function before(): iterable
    {
        $plugin = ['what' => 'plugin', 'plugin' => 'Desk', 'name' => 'Desk'];
        $crud = ['what' => 'crud', 'plugin' => 'Desk', 'name' => 'Note', 'fields' => 'text:string', 'route' => '/notes'];
        yield 'a plugin' => [[$plugin]];
        yield 'a plugin with an operation' => [[$plugin, ['what' => 'operation', 'plugin' => 'Desk', 'name' => 'Ping', 'operation' => 'desk:ping']]];
        yield 'a plugin with a CRUD' => [[$crud]];
        yield 'a plugin with an entity and a migration' => [[['what' => 'entity', 'plugin' => 'Desk', 'name' => 'Note', 'fields' => 'text:string'], ['what' => 'migration', 'plugin' => 'Desk', 'name' => 'CreateNotes']]];
    }

    /** @param list<array<string, string>> $before */
    #[DataProvider('before')]
    public function testAnyPluginMakeWroteTakesAForm(array $before): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        foreach ($before as $input) {
            self::assertTrue($app->make($input['name'], 'notes', $input)['ok']);
        }

        $made = $app->make('Inquiry', 'inquiries', self::FORM);

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);
        self::assertSame(['id' => 1, 'name' => 'Ana'], $app->call('desk:submit_inquiry', ['name' => 'Ana'])['result']['item']);
        if ($before[0]['what'] === 'crud') {
            self::assertSame(200, $app->visit('GET', '/notes')->status, 'what was there still answers');
        }
    }

    public function testAPluginSomebodyWroteTakesItToo(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $this->plugin($app, "final class Desk extends \\Milpa\\Support\\AbstractPlugin implements \\Milpa\\Command\\CommandProvider\n{\n    public function operations(): array\n    {\n        return [];\n    }\n}\n");

        self::assertTrue($app->make('Inquiry', 'inquiries', self::FORM)['ok']);
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);
        self::assertTrue($app->call('desk:submit_inquiry', ['name' => 'Ana'])['result']['ok']);
    }

    /** An entity `make` scaffolded first keeps its registration, and running a form again adds nothing twice. */
    #[TestWith(['entity'])]
    #[TestWith(['form'])]
    public function testWhatIsWiredIsNotWiredAgain(string $first): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $app->make('Inquiry', 'inquiries', ['what' => $first, 'fields' => 'name:string:80']);
        $made = $app->make('Inquiry', 'inquiries', [...self::FORM, 'force' => true]);
        self::assertTrue($made['ok'], (string) json_encode($made));
        foreach (['RepositoryFactory::fromConfig', "'inquiries_form'", '->operation(),'] as $once) {
            self::assertSame(1, substr_count($app->read('Desk.php'), $once), $once);
        }
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);

        $before = $app->read('Desk.php');
        $again = $app->make('Inquiry', 'inquiries', [...self::FORM, 'force' => true]);
        self::assertTrue($again['ok']);
        self::assertSame(['overwritten', 'overwritten'], array_column($again['files'], 'action'));
        self::assertSame($before, $app->read('Desk.php'));
    }

    /** What the plugin cannot take is said with its reason and its code, and what it can take is not held back by it. */
    public function testAPartThatDoesNotFitIsHandedOverAndTheRunIsIncomplete(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $this->plugin($app, "final class Desk extends \\Milpa\\Support\\AbstractPlugin implements \\Milpa\\Runtime\\Http\\RouteProviderInterface\n{\n    public function routes(): array\n    {\n        return array_merge([], []);\n    }\n}\n");

        $made = $app->make('Inquiry', 'inquiries', self::FORM);

        self::assertFalse($made['ok']);
        self::assertTrue($made['incomplete']);
        self::assertSame(['routes_declared'], $made['postconditions']['missing']);
        foreach (['routes() does not return a literal array', "name: 'inquiries_form'", '\Milpa\Forms\FormMiddlewareStack::forPath(', 'does not work'] as $said) {
            self::assertStringContainsString($said, $made['guidance']);
        }
        self::assertStringNotContainsString('In boot()', $made['guidance']);
        self::assertTrue($app->call('desk:submit_inquiry', ['name' => 'Ana'])['result']['ok']);

        // The same code, put where it says, is the form.
        preg_match('/new \\\\Milpa\\\\Http.*?\n\),/s', $made['guidance'], $code);
        file_put_contents($app->path('Desk.php'), str_replace('array_merge([], [])', "array_merge([], [{$code[0]}])", $app->read('Desk.php')));
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);
        self::assertTrue($this->report($app)['routes_declared']);
    }

    public function testAPluginThatCannotBeReadIsLeftAloneAndEverythingIsHandedOver(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $this->plugin($app, "// nothing here yet\n");
        $before = $app->read('Desk.php');

        $made = $app->make('Inquiry', 'inquiries', self::FORM);

        self::assertFalse($made['ok']);
        self::assertSame(\array_slice(self::WIRED, 2), $made['postconditions']['missing']);
        self::assertSame($before, $app->read('Desk.php'));
        foreach (['no class declaration found', 'RepositoryFactory::fromConfig', 'new \App\Plugins\Desk\Controllers\InquiryFormController(', '->operation(),', "'inquiries_form'"] as $said) {
            self::assertStringContainsString($said, $made['guidance']);
        }
    }

    /** @return iterable<string, array{string, string, string}> what to take out of a whole plugin, and what goes red */
    public static function halves(): iterable
    {
        yield 'the controller is not registered' => ['$this->container->registerService(InquiryFormController::class, new InquiryFormController($repository));', '', 'controller_registered'];
        yield 'the repository is not registered' => ["\$this->container->registerService(Inquiry::class . 'Repository', \$repository);", '', 'repository_registered'];
        yield 'the operation is not listed' => ['$this->container->get(InquiryFormController::class)->operation(),', '', 'operation_registered'];
        yield 'the operation is commented out' => ['$this->container->get(InquiryFormController::class)->operation(),', '// $this->container->get(InquiryFormController::class)->operation(),', 'operation_registered'];
        yield 'the route has another name' => ["'inquiries_form'", "'other_form'", 'routes_declared'];
        yield 'the route has no CSRF' => ['middleware: FormMiddlewareStack::forPath(', 'middleware: $this->open(', 'routes_declared'];
        yield 'the route has none, and the stack is built further down' => ['middleware: FormMiddlewareStack::forPath(', "middleware: []),\n \$this->later(FormMiddlewareStack::forPath(", 'routes_declared'];
        yield 'the route is built by a method nobody asks' => ['public function routes(): array', 'public function later(): array', 'routes_declared'];
        yield 'the plugin does not say it has routes' => ['implements CommandProvider, RouteProviderInterface', 'implements CommandProvider /* RouteProviderInterface */', 'routes_declared'];
        yield 'the plugin does not say it has operations' => ['implements CommandProvider, RouteProviderInterface', 'implements RouteProviderInterface /* CommandProvider */', 'operation_registered'];
        yield 'the operation is listed by a method nobody asks' => ['public function operations(): array', 'public function later(): array', 'operation_registered'];
        yield 'the repository is commented out' => ["\$this->container->registerService(Inquiry::class . 'Repository', \$repository);", "// \$this->container->registerService(Inquiry::class . 'Repository', \$repository);", 'repository_registered'];
        yield 'the repository is only asked for' => ["\$this->container->registerService(Inquiry::class . 'Repository', \$repository);", "\$this->container->get(Inquiry::class . 'Repository');", 'repository_registered'];
        yield 'the controller is only named by its route' => ['$this->container->registerService(InquiryFormController::class, new InquiryFormController($repository));', 'new HandlerReference(InquiryFormController::class, action: self::class);', 'controller_registered'];
        yield 'only the route before has it' => ['// {coa:routes}', "new Route('/other', HttpMethod::GET, name: 'inquiries_form'),", 'routes_declared'];
        yield 'only the next route has it' => ['middleware: FormMiddlewareStack::forPath(', "handler: null),\n new Route('/other', middleware: FormMiddlewareStack::forPath(", 'routes_declared'];
    }

    #[DataProvider('halves')]
    public function testEachMissingHalfTurnsTheRunRed(string $code, string $instead, string $check): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $app->make('Inquiry', 'inquiries', self::FORM);
        $whole = $app->read('Desk.php');
        self::assertSame([], array_keys($this->report($app), false, true));

        self::assertSame(1, substr_count($whole, $code), 'the control: the plugin says it, once');
        file_put_contents($app->path('Desk.php'), str_replace($code, $instead, $whole));

        self::assertSame([$check], array_keys($this->report($app), false, true));
    }

    /**
     * The arguments of a route are named, so they come in any order; and a class may have another name in the file.
     *
     * @param array<string, string> $changes
     */
    #[TestWith([["                name: 'inquiries_form',\n" => '', "::class, 'index'),\n" => "::class, 'index'),\n                name: 'inquiries_form',\n"]])]
    #[TestWith([['use Milpa\Http\Routing\Route;' => 'use Milpa\Http\Routing\Route as Page;', 'new Route(' => 'new Page(', 'use Milpa\Forms\FormMiddlewareStack;' => 'use Milpa\Forms\{FormMiddlewareStack as Guard};', 'FormMiddlewareStack::' => 'Guard::']])]
    #[TestWith([["'inquiries_form'" => '"inquiries_form"']])]
    #[TestWith([['    /** @return list<Route> */' => "    public function old(): Route\n    {\n        return new Route('/old', HttpMethod::GET, name: 'inquiries_form');\n    }\n\n    /** @return list<Route> */"]])]
    #[TestWith([['// {coa:routes}' => "new Route('/other', HttpMethod::GET, name: 'other', handler: new HandlerReference(self::class, 'inquiries_form')),"]])]
    public function testARouteWrittenAnotherWayIsTheSameRoute(array $changes): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $app->make('Inquiry', 'inquiries', self::FORM);
        $rewritten = strtr($app->read('Desk.php'), $changes);
        self::assertNotSame($app->read('Desk.php'), $rewritten);
        file_put_contents($app->path('Desk.php'), $rewritten);

        self::assertSame([], array_keys($this->report($app), false, true));
        self::assertTrue($app->make('Inquiry', 'inquiries', [...self::FORM, 'force' => true])['ok']);
        self::assertSame($rewritten, $app->read('Desk.php'));
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);
    }

    /** What a plugin lists without saying it has it is read by nobody: the form says it for the plugin, and lists nothing twice. */
    #[TestWith(['CommandProvider, RouteProviderInterface', 'CommandProvider'])]
    #[TestWith(['CommandProvider, RouteProviderInterface', 'RouteProviderInterface'])]
    public function testAPluginThatDoesNotSayWhatItHasIsMadeToSayIt(string $both, string $one): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $app->make('Inquiry', 'inquiries', self::FORM);
        file_put_contents($app->path('Desk.php'), str_replace("implements {$both}", "implements {$one}", $app->read('Desk.php')));

        self::assertTrue($app->make('Inquiry', 'inquiries', [...self::FORM, 'force' => true])['ok']);

        self::assertSame([1, 1], [substr_count($app->read('Desk.php'), "'inquiries_form'"), substr_count($app->read('Desk.php'), '->operation(),')]);
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);
        self::assertTrue($app->call('desk:submit_inquiry', ['name' => 'Ana'])['result']['ok']);
    }

    /** The same, for a plugin somebody wrote whose routes() and operations() nobody was reading. */
    public function testListsNobodyReadAreReadOnceTheFormJoinsThem(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $this->plugin($app, "final class Desk extends \\Milpa\\Support\\AbstractPlugin\n{\n    public function operations(): array\n    {\n        return [];\n    }\n\n    public function routes(): array\n    {\n        return [];\n    }\n}\n");

        self::assertTrue($app->make('Inquiry', 'inquiries', self::FORM)['ok']);
        self::assertSame(200, $app->visit('GET', '/inquiries')->status);
        self::assertTrue($app->call('desk:submit_inquiry', ['name' => 'Ana'])['result']['ok']);
    }

    /** A second route under the same name would leave the open one answering, and the run saying that it is closed. */
    public function testARouteOfTheFormThatIsOpenIsSaidAndNotHiddenBehindAnother(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $app->make('Inquiry', 'inquiries', self::FORM);
        $open = (string) preg_replace('/middleware: FormMiddlewareStack::forPath\(.*?\n                \),/s', 'middleware: [],', $app->read('Desk.php'), count: $times);
        self::assertSame(1, $times);
        file_put_contents($app->path('Desk.php'), $open);

        $made = $app->make('Inquiry', 'inquiries', [...self::FORM, 'force' => true]);

        self::assertFalse($made['ok']);
        self::assertSame(['routes_declared'], $made['postconditions']['missing']);
        self::assertSame($open, $app->read('Desk.php'));
        self::assertStringContainsString("the route 'inquiries_form' is there without FormMiddlewareStack", $made['guidance']);

        // And one that is closed does not answer for the open one beside it.
        $closed = "new \\Milpa\\Http\\Routing\\Route('/inquiries', \\Milpa\\Http\\HttpMethod::GET, name: 'inquiries_form', middleware: FormMiddlewareStack::forPath('/', '/', new Psr17Factory())),";
        file_put_contents($app->path('Desk.php'), str_replace('// {coa:routes}', $closed, $open));
        self::assertFalse($this->report($app)['routes_declared']);
    }

    /** An entity named like its plugin, or like a class the plugin imports, has another name in the file. Running it again changes nothing. */
    #[TestWith(['Contact', 'Contact'])]
    #[TestWith(['Roads', 'Route'])]
    public function testAFormWithAnAliasIsNotWiredAgain(string $plugin, string $name): void
    {
        $app = new SchemaApp($plugin, 'SELECT 1');
        self::assertTrue($app->make($name, 'rows', self::FORM)['ok']);
        $before = $app->read("{$plugin}.php");
        self::assertStringContainsString("{$name}Entity::class . 'Repository'", $before, 'the control: it goes by another name');

        $again = $app->make($name, 'rows', [...self::FORM, 'force' => true]);

        self::assertTrue($again['ok'], (string) json_encode($again));
        self::assertSame(['overwritten', 'overwritten'], array_column($again['files'], 'action'));
        self::assertSame($before, $app->read("{$plugin}.php"));
        self::assertSame(200, $app->visit('GET', '/rows')->status);
    }

    /** A choice between cases nobody declared, and no file has, is a page that cannot be shown. */
    public function testAnEnumThatIsNowhereTurnsTheRunRed(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $made = $app->make('Inquiry', 'inquiries', ['fields' => 'kind:enum:Missing'] + self::FORM);

        self::assertFalse($made['ok']);
        self::assertSame(['enum:Missing'], $made['postconditions']['missing']);
    }

    public function testAFileThatIsGoneTurnsTheRunRed(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $app->make('Inquiry', 'inquiries', self::FORM);
        unlink($app->path('Entities/Inquiry.php'));
        unlink($app->path('Controllers/InquiryFormController.php'));

        self::assertSame(['entity_file', 'controller_file'], array_keys($this->report($app), false, true));
    }

    /** @param array<string, mixed> $input */
    #[TestWith([['fields' => ''], 'a form needs «fields»'])]
    #[TestWith([['fields' => 'name:string, extra:json'], "field 'extra' is json"])]
    #[TestWith([['fields' => 'owner:belongsTo:User'], 'store the related id as a plain scalar field'])]
    #[TestWith([['fields' => '_csrf:string'], "field '_csrf'"])]
    #[TestWith([['fields' => "a' . exit() . 'b:string"], 'field name'])]
    #[TestWith([['fields' => 'm:enum:../Entities/Inquiry'], 'enum «../Entities/Inquiry»'])]
    #[TestWith([['fields' => 'name:string, shown:bool', 'public_when' => 'shown'], 'a form takes no «public_when»'])]
    #[TestWith([['table' => "x'; exit;//"], 'is not a table name'])]
    #[TestWith([['route' => '/contacts/{id}'], 'is not a base route'])]
    #[TestWith([['operation' => 'Not a name'], 'is not an operation name'])]
    #[TestWith([['flavor' => 'legacy'], 'make:form targets the runtime milpa/forms contract'])]
    public function testWhatCannotBeAFormIsRefusedBeforeAnythingIsWritten(array $input, string $reason): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $refused = $app->make('Inquiry', 'inquiries', [...self::FORM, ...$input]);

        self::assertFalse($refused['ok']);
        self::assertStringContainsString($reason, $refused['error']);
        self::assertSame([], $refused['files']);
        self::assertDirectoryDoesNotExist($app->root . '/src/Plugins');
    }

    /** @param list<string> $installed */
    #[TestWith([[], 'milpa/forms'])]
    #[TestWith([['milpa/web-security', 'milpa/forms-extra'], 'milpa/forms'])]
    #[TestWith([['milpa/forms'], 'milpa/web-security'])]
    #[TestWith([['milpa/forms', 'milpa/web-security'], null])]
    public function testAnInstalledAppNeedsBothPackages(array $installed, ?string $missing): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        mkdir($app->root . '/vendor/composer');
        file_put_contents($app->root . '/vendor/composer/installed.json', json_encode(['packages' => array_map(static fn (string $name): array => ['name' => $name], $installed)]));

        $made = (new MakeHandler(new RootResolver($app->root), static fn (): null => null, static fn (): array => []))
            ->handle([...self::FORM, 'plugin' => 'Desk', 'name' => 'Inquiry', 'dry_run' => true]);

        self::assertSame($missing === null, $made['ok']);
        if ($missing !== null) {
            self::assertStringContainsString("requires {$missing}. Run `php bin/coa capabilities:enable {$missing}`", $made['error']);
        }
    }

    public function testAScreenKeepsItsRoute(): void
    {
        $app = new SchemaApp('Desk', 'SELECT 1');
        $refused = (new MakeHandler(new RootResolver($app->root), static fn (): null => null, static fn (): array => ['/inquirys' => 'inquiries']))
            ->handle([...self::FORM, 'plugin' => 'Desk', 'name' => 'Inquiry']);

        self::assertFalse($refused['ok']);
        self::assertStringContainsString('GET /inquirys is where the screen «inquiries» is mounted', $refused['error']);
    }

    private function plugin(SchemaApp $app, string $body): void
    {
        mkdir(\dirname($app->path('Desk.php')), 0o775, true);
        file_put_contents($app->path('Desk.php'), "<?php\n\nnamespace App\\Plugins\\Desk;\n\n" . str_replace('final class', "#[\\Milpa\\Attributes\\PluginMetadata(version: '1.0.0', author: 'A', site: 'https://example.com', name: 'Desk', type: 'Web')]\nfinal class", $body));
    }

    /** @return array<string, bool> */
    private function report(SchemaApp $app): array
    {
        $context = new GenerationContext('Desk', 'Inquiry', ['table' => 'inquiries', 'fields' => 'name:string:80'], $app->root);

        return self::checks(['postconditions' => (new PostconditionVerifier())->verify('form', $context, Flavor::Runtime)->toArray()]);
    }

    /**
     * @param array<string, mixed> $made
     *
     * @return array<string, bool>
     */
    private static function checks(array $made): array
    {
        return array_column($made['postconditions']['checks'], 'ok', 'name');
    }
}
