<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\Command\Operation;
use Milpa\DevTools\Operations\DevToolsOperations;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\Live\Support\StrictCspMarkup;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `make what=controller returns=page` in a house that booted and offers no `screen:declare` (getmilpa/framework#275).
 *
 * The answer used to be a declaration nobody there could run, and the author went on to write the page as strings of
 * HTML. Such a house now gets a controller that composes the page. Every other house gets the answer it already had.
 *
 * @guards the page is served at its route by the booted house, with nothing a strict Content-Security-Policy refuses
 *
 * @refuses a route where a screen is mounted, and a scaffold that names a class the house does not have
 *
 * @subject-in milpa/devtools
 */
final class AHouseWithoutScreensGetsAPageControllerTest extends TestCase
{
    private const string PACKAGE = __DIR__ . '/../..';

    private const array NO_SCREENS = ['booted' => true, 'served' => [], 'commands' => ['validate'], 'livePluginAvailable' => true];

    private string $root;

    /** One name per test: `make` verifies the class in this process, and a process loads a class once. */
    private string $plugin;

    private \Closure $autoload;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-page-controller-' . bin2hex(random_bytes(6));
        foreach (['config', 'src', 'vendor/milpa'] as $directory) {
            mkdir($this->root . '/' . $directory, 0o775, true);
        }
        $this->root = (string) realpath($this->root);
        $this->plugin = 'Catalog' . bin2hex(random_bytes(4));
        $this->autoload = function (string $class): void {
            $file = $this->root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (str_starts_with($class, 'App\\') && is_file($file)) {
                require $file;
            }
        };
        spl_autoload_register($this->autoload);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($this->root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export((string) realpath(self::PACKAGE . '/vendor/autoload.php'), true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\nreturn \$loader;\n");
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        // The link first: what it points at belongs to this package.
        @unlink($this->root . '/vendor/milpa/live-web');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return iterable<string, array{bool}> */
    public static function houses(): iterable
    {
        yield 'with milpa/live-web' => [true];
        yield 'without milpa/live-web' => [false];
    }

    #[DataProvider('houses')]
    public function testThePageIsServedAtItsRouteByTheHouseThatBooted(bool $liveWeb): void
    {
        $liveWeb && $this->installLiveWeb();
        // No surface is supplied: the house itself is booted and asked.
        $made = (new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null))->handle($this->controller());

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame([
            ['path' => $this->path('Controllers/PriceListController.php'), 'action' => 'created'],
            ['path' => $this->path($this->plugin . '.php'), 'action' => 'created'],
        ], $made['files']);
        self::assertSame(
            ['kind' => 'visual', 'route' => 'GET /prices', 'preferred_authoring' => 'screen', 'screen' => 'pricelist', 'declared' => false],
            $made['surface'],
        );
        self::assertSame('screen:declare', $made['prerequisite']['missing_operation']);
        self::assertSame($liveWeb, str_contains($this->read('Controllers/PriceListController.php'), 'Milpa\\Live\\'));

        [$answer] = $this->visit('/prices');
        self::assertSame(200, $answer['status']);
        self::assertSame('text/html; charset=utf-8', $answer['type']);
        self::assertStringStartsWith('<!DOCTYPE html>', $answer['body']);
        self::assertSame([], StrictCspMarkup::violations($answer['body']));
        self::assertStringNotContainsString('rel="stylesheet"', $answer['body'], 'nobody serves a stylesheet here');

        $page = $this->page($answer['body']);
        self::assertSame('en', $page->documentElement?->getAttribute('lang'));
        self::assertSame(['Price List'], $this->texts($page, '//head/title'));
        self::assertSame(['Price List'], $this->texts($page, '//body/main/h1'));
        self::assertCount(1, $this->texts($page, '//h1'));
        self::assertCount(1, $this->texts($page, '//main'));
        self::assertNotSame('', trim(implode('', $this->texts($page, '//main//p'))));
    }

    /** The scaffold's own words need no escaping; the ones an author puts there do. */
    #[DataProvider('houses')]
    public function testWhatAnAuthorWritesInItIsText(bool $liveWeb): void
    {
        $liveWeb && $this->installLiveWeb();
        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller())['ok']);
        $written = str_replace("'Price List'", "'<i>Tom & \"Ann\"</i>'", $this->read('Controllers/PriceListController.php'), $times);
        self::assertSame(1, $times);
        file_put_contents($this->path('Controllers/PriceListController.php'), $written);

        $page = $this->page($this->visit('/prices')[0]['body']);

        self::assertSame(['<i>Tom & "Ann"</i>'], $this->texts($page, '//body/main/h1'));
        self::assertSame(['<i>Tom & "Ann"</i>'], $this->texts($page, '//head/title'));
        self::assertSame([], $this->texts($page, '//i'));
    }

    /** The class is what an author opens next, so it has to satisfy the level a house is held to. */
    public function testBothControllersPassTheStrictestAnalysisAHouseRuns(): void
    {
        $this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'PlainController', 'route' => '/plain']));
        $this->installLiveWeb();
        $this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'ComposedController', 'route' => '/composed']));
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 8\n    paths:\n        - src\n    tmpDir: var\n");

        exec('cd ' . escapeshellarg($this->root) . ' && ' . escapeshellarg(\PHP_BINARY) . ' -d memory_limit=1G '
            . escapeshellarg((string) realpath(self::PACKAGE . '/vendor/bin/phpstan'))
            . ' analyse --no-progress --error-format=raw --autoload-file=vendor/autoload.php 2>&1 < /dev/null', $said, $exit);

        self::assertSame(0, $exit, implode("\n", $said));
        self::assertStringNotContainsString('Milpa\\Live\\', $this->read('Controllers/PlainController.php'));
        self::assertStringContainsString('Milpa\\Live\\', $this->read('Controllers/ComposedController.php'), 'the control: both kinds were analysed');
    }

    public function testThePageLinksTheDesignFilesOfTheHouseThatServesThem(): void
    {
        $this->installLiveWeb();
        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller())['ok']);
        mkdir($this->root . '/src/Plugins/HelloPlugin', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/HelloPlugin/HelloPlugin.php', "<?php\nnamespace App\\Plugins\\HelloPlugin;\n"
            . "final class HelloPlugin { public static function designPrefix(): string { return '/look'; } }\n");

        [$answer] = $this->visit('/prices');

        self::assertSame(200, $answer['status']);
        self::assertSame(['/look/milpa-fonts.css', '/look/milpa-tokens.css'], $this->texts($this->page($answer['body']), '//head/link[@rel="stylesheet"]/@href'));
    }

    /** @return iterable<string, array{array<string, mixed>}> houses where a page is still answered with its screen */
    public static function otherHouses(): iterable
    {
        yield 'it offers screen:declare' => [['commands' => ['screen:declare', 'validate']] + self::NO_SCREENS];
        yield 'it did not boot' => [['booted' => false, 'commands' => [], 'livePluginAvailable' => false]];
    }

    /** @param array<string, mixed> $surface */
    #[DataProvider('otherHouses')]
    public function testAnyOtherHouseIsAnsweredWithTheScreenAsBefore(array $surface): void
    {
        $this->installLiveWeb();
        $entity = ['entity' => 'Card', 'fields' => 'title:string, body:text, published:bool', 'public_when' => 'published', 'dry_run' => true];

        $made = $this->makeIn($surface, $this->controller($entity));

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame($this->makeIn($surface, ['what' => 'page', 'name' => 'pricelist'] + $this->controller($entity)), $made);
        self::assertSame('screen:declare', $made['next']['operation']);
        self::assertArrayNotHasKey('prerequisite', $made);
        self::assertStringNotContainsString('Controller', json_encode($made['files']) ?: '');
        self::assertStringContainsString('needs «entity»', (string) $this->makeIn($surface, $this->controller())['error']);
        self::assertDirectoryDoesNotExist($this->path(''));
    }

    /** Booting a house costs a process, so one answer is worth one question. */
    public function testTheHouseIsAskedOnce(): void
    {
        foreach ([self::NO_SCREENS, ['commands' => ['screen:declare']] + self::NO_SCREENS] as $surface) {
            $asked = 0;
            $make = new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null, null, static function () use (&$asked, $surface): array {
                ++$asked;

                return $surface;
            });
            $make->handle($this->controller(['entity' => 'Card', 'fields' => 'title:string, published:bool', 'public_when' => 'published', 'dry_run' => true]));
            self::assertSame(1, $asked);
        }
    }

    public function testARouteWhereAScreenIsMountedIsRefusedAndNothingIsWritten(): void
    {
        foreach (['news', 'pricelist'] as $mounted) {
            $surface = ['served' => [['method' => 'GET', 'path' => '/Prices', 'name' => 'live.screen.' . $mounted]]] + self::NO_SCREENS;

            $refused = $this->makeIn($surface, $this->controller());

            self::assertFalse($refused['ok']);
            self::assertStringContainsString("GET /prices is where the screen «{$mounted}» is mounted", (string) $refused['error']);
            self::assertDirectoryDoesNotExist($this->path(''));
            self::assertTrue($this->makeIn($surface, $this->controller(['route' => '/other', 'dry_run' => true]))['ok'], 'the control: only that route is taken');
        }
    }

    public function testTheAnswerSaysWhatHappenedAndWhatWasNotUsed(): void
    {
        $this->installLiveWeb();
        $made = $this->makeIn(['livePluginAvailable' => false] + self::NO_SCREENS, $this->controller(
            ['entity' => 'Card', 'columns' => 'title', 'fields' => 'title:string, published:bool', 'public_when' => 'published'],
        ));

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame('live_plugin_not_installed', $made['prerequisite']['reason']);
        self::assertArrayNotHasKey('next', $made, 'a call this house cannot run is not the next step');
        self::assertStringStartsWith(
            '`screen:declare` is NOT currently offered by this house (live_plugin_not_installed), so the page is a controller instead of a screen: '
                . 'a declarative page controller for GET /prices, composed with milpa/live-web and with no raw HTML to write.',
            $made['guidance'],
        );
        self::assertStringContainsString('Not used, because it is for a screen only: fields, public_when, entity, columns.', $made['guidance']);
        self::assertStringContainsString($made['prerequisite']['action'], $made['guidance']);
        self::assertStringContainsString('config/plugins.php', $made['guidance'], 'the generator still says how the route is reached');
        self::assertStringContainsString($this->plugin . '::boot()', $made['guidance'], 'and where a collaborator is registered');
        self::assertDirectoryDoesNotExist($this->path('Entities'));

        $bare = $this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'OtherController', 'route' => '/other']));
        self::assertStringNotContainsString('Not used', $bare['guidance'], 'the control: nothing was left out of this one');
    }

    /** Without the package the page is plain, and the answer does not claim a composition that is not there. */
    public function testAPackageTooOldForAPageIsTheSameAsNone(): void
    {
        mkdir($this->root . '/vendor/milpa/live-web/src/Http', 0o775, true);
        file_put_contents($this->root . '/vendor/milpa/live-web/src/Http/LiveBoot.php', "<?php\n");

        $made = $this->makeIn(self::NO_SCREENS, $this->controller());

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertStringNotContainsString('Milpa\\Live\\', $this->read('Controllers/PriceListController.php'));
        self::assertStringNotContainsString('composed with milpa/live-web', $made['guidance']);
        self::assertStringContainsString('plain because this house has no PublicPage of milpa/live-web', $made['guidance']);
    }

    /** The class is there and PHP cannot read it: a page made of it would end in a fatal error. */
    public function testAPackageThatCannotBeReadIsTheSameAsNone(): void
    {
        $file = $this->root . '/vendor/milpa/live-web/src/Http/PublicPage.php';
        mkdir(\dirname($file), 0o775, true);
        file_put_contents($file, "<?php\n");
        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'ReadableController', 'route' => '/readable', 'no_verify' => true]))['ok']);
        self::assertStringContainsString('Milpa\\Live\\', $this->read('Controllers/ReadableController.php'), 'the control: the same file, readable');
        unlink($file);
        mkdir($file);
        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'FolderController', 'route' => '/folder', 'no_verify' => true]))['ok']);
        self::assertStringNotContainsString('Milpa\\Live\\', $this->read('Controllers/FolderController.php'), 'a folder of that name is not the class');
        rmdir($file);
        file_put_contents($file, "<?php\n");
        chmod($file, 0o000);
        if (is_readable($file)) {
            self::markTestSkipped('this user reads every file, whatever its mode');
        }

        $made = $this->makeIn(self::NO_SCREENS, $this->controller());

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertStringNotContainsString('Milpa\\Live\\', $this->read('Controllers/PriceListController.php'));
        self::assertStringContainsString('plain because this house has no PublicPage of milpa/live-web', $made['guidance']);
    }

    public function testAPlanWritesNothingAndAnExistingControllerIsKept(): void
    {
        $plan = $this->makeIn(self::NO_SCREENS, $this->controller(['dry_run' => true]));
        self::assertSame(['would-create', 'would-create'], array_column($plan['files'], 'action'));
        self::assertDirectoryDoesNotExist($this->path(''));

        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller())['ok']);
        file_put_contents($this->path('Controllers/PriceListController.php'), '<?php // mine');
        $again = $this->makeIn(self::NO_SCREENS, $this->controller());

        self::assertFalse($again['ok']);
        self::assertArrayNotHasKey('prerequisite', $again, 'the refusal is about the file, not about the house');
        self::assertNull($again['guidance']);
        self::assertSame('<?php // mine', $this->read('Controllers/PriceListController.php'));
    }

    public function testASecondPageJoinsThePluginThatIsAlreadyThere(): void
    {
        $this->installLiveWeb();
        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller())['ok']);
        $second = $this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'HTTPStatusController', 'route' => '/status']));

        self::assertSame(['created', 'merged'], array_column($second['files'], 'action'));
        [$prices, $status] = $this->visit('/prices', '/status');
        self::assertSame([200, 200], [$prices['status'], $status['status']]);
        self::assertSame(['HTTP Status'], $this->texts($this->page($status['body']), '//h1'));
    }

    public function testAHouseMayBringItsOwnStub(): void
    {
        $this->installLiveWeb();
        mkdir($this->root . '/stubs');
        file_put_contents($this->root . '/stubs/page-controller.runtime.php.stub', "<?php\n// {{title}} at {{route}}\nnamespace {{namespace}};\nfinal class {{class}} {}\n");

        $this->makeIn(self::NO_SCREENS, $this->controller(['no_verify' => true]));

        self::assertStringContainsString('// Price List at /prices', $this->read('Controllers/PriceListController.php'));
    }

    /** What returns data is not a page, whatever the house offers. */
    public function testAControllerOfDataIsWhatItWas(): void
    {
        $this->installLiveWeb();
        $made = $this->makeIn(self::NO_SCREENS, $this->controller(['returns' => 'data']));

        self::assertSame(['kind' => 'data', 'route' => 'GET /prices'], $made['surface']);
        self::assertArrayNotHasKey('prerequisite', $made);
        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertStringContainsString('text/plain', $this->read('Controllers/PriceListController.php'));
        self::assertStringNotContainsString('Milpa\\Live\\', $this->read('Controllers/PriceListController.php'));
    }

    /** `what=page` keeps its answer, and says what to do where the plugin list is out of reach. */
    public function testAPageNamesTheControllerAsTheOtherWay(): void
    {
        $page = ['what' => 'page', 'plugin' => $this->plugin, 'name' => 'prices', 'route' => '/price-list', 'entity' => 'Card',
            'fields' => 'title:string, body:text, published:bool', 'public_when' => 'published', 'dry_run' => true];
        $other = 'If config/plugins.php cannot be edited here, call make(what=controller, plugin=' . $this->plugin . ', name=PricesController, route=/price-list, returns=page)';

        $made = $this->makeIn(self::NO_SCREENS, $page);
        self::assertSame('live_plugin_not_enabled', $made['prerequisite']['reason']);
        self::assertSame('screen:declare', $made['next']['operation']);
        self::assertStringContainsString($other, $made['guidance']);
        self::assertStringContainsString('at GET /price-list', $made['guidance']);
        self::assertStringNotContainsString('make(what=controller', $this->makeIn(['commands' => ['screen:declare']] + self::NO_SCREENS, $page)['guidance']);

        // The call it names is one that works.
        self::assertTrue($this->makeIn(self::NO_SCREENS, $this->controller(['name' => 'PricesController', 'route' => '/price-list']))['ok']);
    }

    public function testTheContractSaysWhenAPageIsAControllerAndHowALargeFileIsWritten(): void
    {
        $operations = array_column(array_map(
            static fn (Operation $operation): array => ['name' => $operation->name, 'is' => $operation],
            (new DevToolsOperations())->operations(),
        ), 'is', 'name');
        $returns = $operations['make']->inputSchema['properties']['returns']['description'];
        self::assertStringContainsString('without screen:declare', $returns);
        self::assertStringNotContainsString('no controller is written, the answer', $returns);

        $mode = $operations['implement']->inputSchema['properties']['mode']['description'];
        foreach ([$operations['implement']->description, $mode] as $said) {
            self::assertStringContainsString('32768 bytes', $said);
            self::assertStringContainsString('one call', $said);
            self::assertStringContainsString('If finish fails, patch the draft in place with mode=amend', $said);
            self::assertStringNotContainsString('small section', $said);
            // The host's own steps are the host's to tell (greenhouse decisions/0661).
            self::assertDoesNotMatchRegularExpression('/promot|sandbox|trial|workspace/i', $said);
        }
        self::assertStringContainsString('only for a larger file', $mode);
        self::assertStringContainsString('instead of reset + start + append', $mode);
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function controller(array $more = []): array
    {
        return $more + ['what' => 'controller', 'plugin' => $this->plugin, 'name' => 'PriceListController', 'route' => '/prices', 'returns' => 'page'];
    }

    /**
     * @param array<string, mixed> $surface
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function makeIn(array $surface, array $input): array
    {
        return (new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null, null, static fn (): array => $surface))->handle($input);
    }

    private function installLiveWeb(): void
    {
        self::assertTrue(symlink((string) realpath(self::PACKAGE . '/vendor/milpa/live-web'), $this->root . '/vendor/milpa/live-web'));
    }

    private function path(string $file): string
    {
        return rtrim("{$this->root}/src/Plugins/{$this->plugin}/{$file}", '/');
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->path($file));
    }

    /**
     * The house boots with the scaffolded plugin, in a process of its own, and answers.
     *
     * @return list<array{status: int, type: string, body: string}>
     */
    private function visit(string ...$uris): array
    {
        $process = proc_open([\PHP_BINARY, self::PACKAGE . '/tests/Make/Schema/visit.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], serialize(['root' => $this->root, 'plugin' => "App\\Plugins\\{$this->plugin}\\{$this->plugin}",
            'requests' => array_map(static fn (string $uri): array => ['method' => 'GET', 'uri' => $uri], $uris)]));
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $err . $out);

        return json_decode($out, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function page(string $html): \DOMDocument
    {
        $page = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $page->loadHTML('<?xml encoding="UTF-8">' . $html);
        // libxml does not know the elements of HTML 5; anything else it reports is a page badly written.
        $errors = array_filter(libxml_get_errors(), static fn (\LibXMLError $error): bool => $error->code !== 801);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        self::assertSame([], array_map(static fn (\LibXMLError $error): string => $error->message, $errors));

        return $page;
    }

    /** @return list<string> */
    private function texts(\DOMDocument $page, string $path): array
    {
        $found = (new \DOMXPath($page))->query($path);
        self::assertInstanceOf(\DOMNodeList::class, $found);

        return array_map(static fn (\DOMNode $node): string => trim($node->textContent), iterator_to_array($found, false));
    }
}
