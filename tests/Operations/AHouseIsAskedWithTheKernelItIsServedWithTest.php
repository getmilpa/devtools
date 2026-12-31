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

use Milpa\DevTools\Operations\ConstructionProbe;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Operations\ServedRoutes;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Validators\OpenApiRouteParityValidator;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\TestCase;

/**
 * A house of `milpa/app-runtime` is booted by its `AppKernel` on every surface (getmilpa/framework#284).
 *
 * That kernel registers defaults before the routes are collected. A house that mounts its OpenAPI document needs one
 * of them, so the same house booted by hand did not boot at all, and everything that asks it went silent: the page
 * controller, the parity of its routes, the judge of its controllers.
 *
 * The `AppKernel` here is a stand-in, because this package does not require the runtime. It does the one thing that
 * matters: it gives the source of the document before the plugins boot.
 *
 * @guards a house whose routes need what `AppKernel` gives is asked, once, and answers
 *
 * @refuses to report a house as booted when only its own kernel could have booted it and that kernel is not there
 *
 * @subject-in milpa/devtools
 */
final class AHouseIsAskedWithTheKernelItIsServedWithTest extends TestCase
{
    private const string KERNEL = '/vendor/milpa/app-runtime/src/Support/AppKernel.php';

    private const string PLUGIN = '/src/Plugins/OperationsHttp/OperationsHttp.php';

    private string $root;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/milpa-app-kernel-' . bin2hex(random_bytes(6));
        foreach (['config', 'src/Plugins/OperationsHttp', \dirname(self::KERNEL), 'vendor/milpa/openapi/src'] as $directory) {
            mkdir($root . '/' . $directory, 0o775, true);
        }
        $this->root = (string) realpath($root);
        $this->put('/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        $this->put('/openapi.json', '{"openapi":"3.0.3","info":{"title":"t","version":"1"},"paths":{"/openapi.json":{"get":{"responses":{}}}}}');
        $this->put('/config/app.php', '<?php return [];');
        $this->put('/config/http.php', "<?php return ['openapi' => '/openapi.json'];");
        $this->put('/config/boot.php', "<?php return ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\App\\Plugins\\OperationsHttp\\OperationsHttp::class]];");
        $this->put('/vendor/autoload.php', "<?php\n\$loader = require " . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "foreach (['App\\\\' => '/../src/', 'Milpa\\\\AppRuntime\\\\' => '/milpa/app-runtime/src/', 'Milpa\\\\OpenApi\\\\' => '/milpa/openapi/src/'] as \$prefix => \$directory) {\n"
            . "    \$loader->addPsr4(\$prefix, __DIR__ . \$directory, true);\n}\nreturn \$loader;\n");
        $this->put('/vendor/milpa/openapi/src/OpenApiSourceInterface.php', "<?php\nnamespace Milpa\\OpenApi;\ninterface OpenApiSourceInterface {}\n");
        $this->put(self::KERNEL, <<<'PHP'
            <?php
            namespace Milpa\AppRuntime\Support;
            final class AppKernel
            {
                public static function boot(string $root): \Milpa\Runtime\Kernel
                {
                    echo "a house may print while it boots\n";
                    $boot = require $root . '/config/boot.php';
                    $boot['container']->registerService(\Milpa\OpenApi\OpenApiSourceInterface::class, new class () implements \Milpa\OpenApi\OpenApiSourceInterface {});

                    return \Milpa\Runtime\Kernel::boot(['root' => $root, 'plugins' => $boot['plugins'], 'config' => [], 'container' => $boot['container']]);
                }
            }
            PHP);
        $this->put('/src/Plugins/OperationsHttp/Document.php', "<?php\nnamespace App\\Plugins\\OperationsHttp;\n"
            . "final class Document { public function __construct(public \\Milpa\\OpenApi\\OpenApiSourceInterface \$source) {} }\n");
        $this->plugin();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAHouseThatMountsItsDocumentSaysItsRoutes(): void
    {
        self::assertSame([
            'booted' => true, 'reason' => null,
            'served' => [['method' => 'GET', 'path' => '/openapi.json', 'name' => 'openapi']],
            'commands' => [], 'livePluginAvailable' => false,
        ], (new ServedRoutes())->houseSurface($this->root));
        self::assertSame('.', file_get_contents($this->root . '/boots'), 'the house was booted once');
    }

    /** One fault at a time: without its kernel that house cannot boot, and without the document any kernel will do. */
    public function testOnlyTheDocumentNeedsThatKernel(): void
    {
        unlink($this->root . self::KERNEL);
        self::assertSame('house boot failed', (new ServedRoutes())->houseSurface($this->root)['reason']);

        $this->put('/config/http.php', "<?php return ['openapi' => false];");
        self::assertTrue((new ServedRoutes())->houseSurface($this->root)['booted'], 'a house without the runtime is still booted by hand');
    }

    public function testAPageInThatHouseIsAControllerAndSaysWhatIsMissing(): void
    {
        $page = ['what' => 'controller', 'plugin' => 'Prices', 'name' => 'PriceListController', 'route' => '/prices', 'returns' => 'page', 'dry_run' => true];
        $make = new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null);

        $made = $make->handle($page);

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame('screen:declare', $made['prerequisite']['missing_operation'] ?? null);
        self::assertStringContainsString('the page is a controller instead of a screen', (string) $made['guidance']);
        self::assertStringEndsWith('/PriceListController.php', $made['files'][0]['path']);

        unlink($this->root . self::KERNEL);
        $silent = $make->handle($page);
        self::assertFalse($silent['ok'], 'the control: a house that did not boot gets the answer of a screen');
        self::assertArrayNotHasKey('prerequisite', $silent);
    }

    public function testTheParityOfItsRoutesIsJudged(): void
    {
        $parity = new OpenApiRouteParityValidator();
        self::assertSame(['ok' => true, 'findings' => []], $parity->validate($this->root, 'openapi.json'));

        $this->put('/openapi.json', '{"openapi":"3.0.3","info":{"title":"t","version":"1"},"paths":{"/absent":{"get":{"responses":{}}}}}');
        self::assertSame(['declared OpenAPI route GET /absent is not mounted in the house HTTP router'], $parity->validate($this->root, 'openapi.json')['findings']);

        unlink($this->root . self::KERNEL);
        self::assertSame(['the house did not boot to inspect mounted HTTP routes'], $parity->validate($this->root, 'openapi.json')['findings']);
    }

    public function testAControllerIsBuiltWithWhatThatKernelRegistered(): void
    {
        $probe = new ConstructionProbe();
        self::assertSame(['routes' => ['GET /openapi.json'], 'built' => true], $probe->probe($this->root, 'App\\Plugins\\OperationsHttp\\Document'));

        unlink($this->root . self::KERNEL);
        self::assertSame(['unjudged' => 'the house did not boot: house boot failed'], $probe->probe($this->root, 'App\\Plugins\\OperationsHttp\\Document'));
    }

    /** What stops the boot is still told apart: the declaration asked about, another one, or anything else. */
    public function testABrokenDeclarationIsStillSaidInItsOwnWords(): void
    {
        $this->operation('Broken', 'public \\ArrayObject $rows');
        $this->operation('Sound', '');
        $this->plugin('Broken', 'Sound');
        $probe = new ConstructionProbe();
        $said = 'Operation App\\Plugins\\OperationsHttp\\Broken: parameter $rows is typed ArrayObject';

        self::assertStringStartsWith($said, $probe->probe($this->root, 'App\\Plugins\\OperationsHttp\\Broken')['declaration'] ?? '');
        self::assertStringStartsWith('the house did not boot: ' . $said, $probe->probe($this->root, 'App\\Plugins\\OperationsHttp\\Sound')['unjudged'] ?? '');

        $this->put(self::KERNEL, "<?php\nnamespace Milpa\\AppRuntime\\Support;\nfinal class AppKernel { public static function boot(string \$root): never { throw new \\RuntimeException('sk_live_canary'); } }\n");
        self::assertSame(['unjudged' => 'the house did not boot: house boot failed'], $probe->probe($this->root, 'App\\Plugins\\OperationsHttp\\Sound'));
    }

    private function put(string $path, string $contents): void
    {
        file_put_contents($this->root . $path, $contents);
    }

    private function operation(string $class, string $input): void
    {
        $this->put("/src/Plugins/OperationsHttp/{$class}.php", "<?php\nnamespace App\\Plugins\\OperationsHttp;\n"
            . "#[\\Milpa\\Command\\Declaration\\Operation(name: 'docs:" . strtolower($class) . "', description: 'd')]\n#[\\Milpa\\Command\\Declaration\\Reads]\n"
            . "final class {$class}\n{\n    public function __construct({$input}) {}\n    /** @return array<string, mixed> */\n    public function run(): array { return ['ok' => true]; }\n}\n");
    }

    /** The plugin that mounts the document, as the skeleton's does: with no source for it, it does not boot. */
    private function plugin(string ...$operations): void
    {
        $listed = implode(', ', array_map(static fn (string $class): string => "\\Milpa\\Command\\Declaration\\DeclaredOperation::from({$class}::class)", $operations));
        $this->put(self::PLUGIN, <<<PHP
            <?php
            namespace App\\Plugins\\OperationsHttp;

            use Milpa\\Http\\Routing\\Route;

            #[\\Milpa\\Attributes\\PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'OperationsHttp', type: 'Web')]
            final class OperationsHttp extends \\Milpa\\Support\\AbstractPlugin implements \\Milpa\\Runtime\\Http\\RouteProviderInterface, \\Milpa\\Command\\CommandProvider
            {
                public function boot(): void
                {
                    file_put_contents(__DIR__ . '/../../../boots', '.', FILE_APPEND);
                }

                public function operations(): array
                {
                    return [{$listed}];
                }

                public function routes(): array
                {
                    \$path = (require __DIR__ . '/../../../config/http.php')['openapi'];
                    if (\$path === false) {
                        return [];
                    }
                    if (!\$this->container->has(\\Milpa\\OpenApi\\OpenApiSourceInterface::class)) {
                        throw new \\LogicException('config/http.php mounts a document and nothing gives its source');
                    }

                    return [new Route(\$path, \\Milpa\\Http\\HttpMethod::GET, 'openapi', [], new \\Milpa\\Http\\Routing\\HandlerReference(Document::class, 'index'))];
                }
            }
            PHP);
    }
}
