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

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\DevToolsOperations;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Operations\ServedRoutes;
use Milpa\DevTools\Support\RootResolver;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `make what=controller returns=data method=POST` wires a route that answers POST (getmilpa/framework#285).
 *
 * Every controller used to be wired to GET, so whoever had to receive a webhook rewrote the plugin by hand or declared
 * an operation that cannot read the bytes or the headers of a request.
 *
 * @guards the verb asked for is the verb the booted house serves, and the same path may answer two of them
 *
 * @refuses a verb no route answers here, a page read with anything but GET, and a verb given to what does not take one
 *
 * @subject-in milpa/devtools
 */
final class AControllerOfDataAnswersTheVerbItIsGivenTest extends TestCase
{
    private const array NO_SCREENS = ['booted' => true, 'served' => [], 'commands' => [], 'livePluginAvailable' => true];

    private string $root;

    /** One name per test: `make` verifies the class in this process, and a process loads a class once. */
    private string $plugin;

    private \Closure $autoload;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/milpa-verb-' . bin2hex(random_bytes(6));
        foreach (['config', 'src', 'vendor'] as $directory) {
            mkdir($root . '/' . $directory, 0o775, true);
        }
        $this->root = (string) realpath($root);
        $this->plugin = 'Hooks' . bin2hex(random_bytes(4));
        $this->autoload = function (string $class): void {
            $file = $this->root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (str_starts_with($class, 'App\\') && is_file($file)) {
                require $file;
            }
        };
        spl_autoload_register($this->autoload);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->root . '/config/app.php', '<?php return [];');
        file_put_contents($this->root . '/config/boot.php', "<?php return ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\App\\Plugins\\{$this->plugin}\\{$this->plugin}::class]];");
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require " . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true)
            . ";\n\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\nreturn \$loader;\n");
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return iterable<string, array{mixed, string, string}> what is typed, the verb, the name of the route */
    public static function verbs(): iterable
    {
        yield 'none' => [null, 'GET', 'api_webhooks_partner_index'];
        yield 'an empty one' => ['', 'GET', 'api_webhooks_partner_index'];
        yield 'GET' => ['GET', 'GET', 'api_webhooks_partner_index'];
        yield 'POST' => ['POST', 'POST', 'api_webhooks_partner_post'];
        yield 'PUT' => ['Put', 'PUT', 'api_webhooks_partner_put'];
        yield 'PATCH' => ['patch', 'PATCH', 'api_webhooks_partner_patch'];
        yield 'DELETE' => [' delete ', 'DELETE', 'api_webhooks_partner_delete'];
    }

    #[DataProvider('verbs')]
    public function testTheBootedHouseServesTheVerbThatWasAsked(mixed $typed, string $verb, string $name): void
    {
        $made = $this->make(['method' => $typed]);

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame(['kind' => 'data', 'route' => $verb . ' /api/webhooks/partner'], $made['surface']);
        self::assertSame([['method' => $verb, 'path' => '/api/webhooks/partner', 'name' => $name]], (new ServedRoutes())->table($this->root));
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $asked) {
            self::assertSame($asked === $verb ? 200 : 405, $this->visit($asked)['status'], $asked);
        }
    }

    /** @return iterable<string, array{string}> how the plugin that is already there is written */
    public static function plugins(): iterable
    {
        yield 'with the marker' => ['            // {coa:routes}' . "\n"];
        yield 'without the marker' => [''];
    }

    #[DataProvider('plugins')]
    public function testOnePathAnswersTwoVerbsWithAControllerEach(string $marker): void
    {
        self::assertTrue($this->make([])['ok']);
        $file = $this->root . "/src/Plugins/{$this->plugin}/{$this->plugin}.php";
        file_put_contents($file, str_replace("            // {coa:routes}\n", $marker, (string) file_get_contents($file), $found));
        self::assertSame(1, $found);

        $second = $this->make(['name' => 'ReceiveController', 'method' => 'POST']);

        self::assertTrue($second['ok'], json_encode($second) ?: '');
        self::assertSame(['created', 'merged'], array_column($second['files'], 'action'));
        self::assertSame(['GET api_webhooks_partner_index', 'POST api_webhooks_partner_post'], $this->served());
        self::assertSame('PartnerController is running.', $this->visit('GET')['body']);
        self::assertSame('ReceiveController is running.', $this->visit('POST')['body']);

        $before = file_get_contents($file);
        $again = $this->make(['name' => 'ReceiveController', 'method' => 'post', 'force' => true]);
        self::assertStringStartsWith('Already wired', (string) $again['guidance'], 'the same call twice adds nothing');
        self::assertSame($before, file_get_contents($file));
    }

    /** A name is not a route: the CRUD of a table names its own `<table>_delete`, at another path. */
    public function testANameTakenByAnotherRouteIsNotTakenForTheRouteAskedFor(): void
    {
        self::assertTrue($this->make([])['ok']);
        $file = $this->root . "/src/Plugins/{$this->plugin}/{$this->plugin}.php";
        file_put_contents($file, str_replace("name: 'api_webhooks_partner_index'", "name: 'api_webhooks_partner_delete'", (string) file_get_contents($file)));

        $made = $this->make(['name' => 'ForgetController', 'method' => 'DELETE']);

        self::assertFalse($made['ok']);
        self::assertStringContainsString("another route named 'api_webhooks_partner_delete'", (string) $made['error']);
        self::assertFileDoesNotExist($this->root . "/src/Plugins/{$this->plugin}/Controllers/ForgetController.php");
        self::assertTrue($this->make(['name' => 'ForgetController', 'method' => 'PATCH'])['ok'], 'the control: only that name is taken');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        $verbs = '«method» is GET, POST, PUT, PATCH or DELETE';
        yield 'a verb no route answers' => [['method' => 'TRACE'], $verbs];
        yield 'code in the place of a verb' => [['method' => 'GET, name: \'x\''], $verbs];
        yield 'two verbs' => [['method' => 'GET,POST'], $verbs];
        yield 'a flag with no value' => [['method' => true], $verbs];
        yield 'a list' => [['method' => ['POST']], $verbs];
        yield 'a verb no route answers, for something else' => [['method' => 'TRACE', 'what' => 'service'], $verbs];
        yield 'a page' => [['method' => 'POST', 'returns' => 'page'], 'a page is read with GET'];
        yield 'a screen' => [['method' => 'POST', 'what' => 'page', 'name' => 'partner', 'entity' => 'Partner'], 'what=page takes no method=POST'];
        yield 'a CRUD, which has five' => [['method' => 'PUT', 'what' => 'crud', 'fields' => 'title:string'], 'what=crud takes no method=PUT'];
        yield 'what serves no route' => [['method' => 'DELETE', 'what' => 'service'], 'what=service takes no method=DELETE'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('refusals')]
    public function testAnythingElseIsRefusedAndNothingIsWritten(array $input, string $why): void
    {
        $made = $this->make($input);

        self::assertFalse($made['ok']);
        self::assertStringContainsString($why, (string) $made['error']);
        self::assertSame([], glob($this->root . '/src/*'));
    }

    /** GET said out loud is what every one of them had before. */
    public function testGetIsAcceptedWhereItIsWhatHappens(): void
    {
        self::assertTrue($this->make(['method' => 'get', 'what' => 'service', 'name' => 'Clock', 'dry_run' => true])['ok']);
        self::assertTrue($this->make(['method' => 'get', 'returns' => 'page', 'dry_run' => true])['ok']);
    }

    public function testTheQuestionNamesTheVerbAndOffersOnlyWhatItCanBe(): void
    {
        $asked = $this->make(['method' => 'post', 'returns' => '']);

        self::assertStringContainsString('would serve POST /api/webhooks/partner', (string) $asked['error']);
        self::assertStringNotContainsString('returns=page', (string) $asked['error']);
        self::assertSame(['kind' => 'undeclared', 'route' => 'POST /api/webhooks/partner', 'ask' => 'returns', 'options' => ['data']], $asked['surface']);
    }

    /** A legacy controller names its methods, and each has its verb: `method` would be a word nobody reads. */
    public function testALegacyControllerSaysItsMethodsInstead(): void
    {
        mkdir($this->root . '/plugins/' . $this->plugin, 0o775, true);

        $made = $this->make(['method' => 'POST', 'flavor' => 'legacy']);

        self::assertFalse($made['ok']);
        self::assertStringContainsString('methods=store', (string) $made['error']);
        self::assertTrue($this->make(['methods' => 'store', 'flavor' => 'legacy', 'dry_run' => true])['ok'], 'the control');
    }

    /** A house may bring its own plugin stub, and one written before this option wires GET whatever it is told. */
    public function testAStubThatDoesNotWriteTheVerbIsNotTakenForOneThatDoes(): void
    {
        mkdir($this->root . '/stubs');
        $stub = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Make/stubs/plugin.runtime.php.stub');
        file_put_contents($this->root . '/stubs/plugin.runtime.php.stub', str_replace('{{method}}', 'GET', $stub, $found));
        self::assertSame(1, $found);

        $made = $this->make(['method' => 'POST']);

        self::assertFalse($made['ok']);
        self::assertStringContainsString('stubs/plugin.runtime.php.stub', (string) $made['error']);
        self::assertSame([], glob($this->root . '/src/*'));
        self::assertTrue($this->make(['method' => 'GET'])['ok'], 'the control: it still wires what it always did');
    }

    /** The doors compare an `enum` letter by letter, and this verb may be typed in any case. */
    public function testTheContractNamesTheVerbsAndClosesNoDoorOnTheirCase(): void
    {
        foreach ((new DevToolsOperations())->operations() as $operation) {
            if ($operation->name === 'make') {
                $method = $operation->inputSchema['properties']['method'];
                self::assertSame('string', $method['type']);
                self::assertArrayNotHasKey('enum', $method);
                self::assertStringContainsString('GET (the default), POST, PUT, PATCH or DELETE', $method['description']);

                return;
            }
        }
        self::fail('no make');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function make(array $input): array
    {
        return (new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null, null, static fn (): array => self::NO_SCREENS))
            ->handle($input + ['what' => 'controller', 'plugin' => $this->plugin, 'name' => 'PartnerController', 'route' => '/api/webhooks/partner', 'returns' => 'data']);
    }

    /** @return list<string> */
    private function served(): array
    {
        return array_map(static fn (array $row): string => $row['method'] . ' ' . $row['name'], (new ServedRoutes())->table($this->root));
    }

    /** @return array{status: int, body: string} */
    private function visit(string $method): array
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__) . '/Make/Schema/visit.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], serialize(['root' => $this->root, 'plugin' => "App\\Plugins\\{$this->plugin}\\{$this->plugin}",
            'requests' => [['method' => $method, 'uri' => '/api/webhooks/partner']]]));
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), $out);

        return json_decode($out, true, flags: \JSON_THROW_ON_ERROR)[0];
    }
}
