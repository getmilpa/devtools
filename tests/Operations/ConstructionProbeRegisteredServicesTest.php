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

use Milpa\DevTools\Operations\ConstructionProbe;
use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/**
 * Bare class-string service registrations on `ContainerBuilder` (`registerService($id, Service::class)`)
 * are verified via pure `ReflectionClass` on both plugin edits and service edits — catching required
 * constructor arguments, missing/non-instantiable/incompatible classes, and autoload compile fatals
 * fail-closed with zero constructor or lazy-factory execution (getmilpa/framework#307).
 *
 * @guards that broken bare class-string service registrations cannot land silently on routeless or routed plugins
 *
 * @refuses to allow bare class-string registrations with required constructor arguments or non-instantiable target classes, and never executes service constructors or lazy factories during probe
 *
 * @subject-in milpa/devtools
 */
final class ConstructionProbeRegisteredServicesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-service-probe-' . bin2hex(random_bytes(4));
        foreach ([
            'vendor',
            'config',
            'src/Plugins/Academias/Entities',
            'src/Plugins/Academias/Services',
            'src/Plugins/Academias/Controllers',
            'src/Plugins/Academias/Operations',
            'src/Plugins/Other',
        ] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }

        $package = \dirname(__DIR__, 2);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export($package . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\n\nreturn ['app' => ['debug' => false]];\n");
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Academias\\Academias::class]];\n");

        $this->writeEntity('Academy');
        $this->writeResolverService();
        $this->writeZeroArgService();
        $this->writeAcademiasPlugin('');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * Core #307 defect: registering a service requiring `DIContainerInterface` as a bare class string on a
     * routeless plugin MUST be refused BOTH when landing the plugin AND when landing the service class.
     */
    public function testBareClassStringServiceWithContainerArgIsRefusedOnBothPluginAndService(): void
    {
        $beforePlugin = (string) file_get_contents($this->pluginFile());

        // 1. Editing routeless Academias plugin to bind TenantContextResolver::class as a bare class string -> refused!
        $pluginEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'Academias',
            'edits' => [[
                'find' => "public function boot(): void\n    {\n        \n    }",
                'replace' => "public function boot(): void\n    {\n        \$this->container->registerService(\\App\\Plugins\\Academias\\Services\\TenantContextResolver::class, \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);\n    }",
            ]],
        ]);

        self::assertFalse($pluginEdit['ok'], 'bare class-string service with mandatory DIContainerInterface arg must be refused on plugin edit');
        self::assertSame('container', $pluginEdit['diagnostic']['phase'] ?? null);
        self::assertTrue($pluginEdit['diagnostic']['rolled_back'] ?? false);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $pluginEdit['diagnostic']['result']['service'] ?? null);
        self::assertSame(
            [['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']],
            $pluginEdit['diagnostic']['result']['unresolvable'] ?? null,
        );
        self::assertCount(1, $pluginEdit['diagnostic']['result']['service_failures'] ?? []);
        $pluginError = (string) $pluginEdit['error'];
        self::assertStringContainsString('App\\Plugins\\Academias\\Services\\TenantContextResolver', $pluginError);
        self::assertStringContainsString('$container (Milpa\\Interfaces\\Di\\DIContainerInterface)', $pluginError);
        self::assertStringContainsString('$container->registerService() accepts an already-built instance (new TenantContextResolver(...)) OR a lazy factory closure', $pluginError);
        self::assertStringContainsString('fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): TenantContextResolver => new TenantContextResolver(...)', $pluginError);
        self::assertSame($beforePlugin, (string) file_get_contents($this->pluginFile()), 'refused plugin edit must roll back byte-for-byte');

        // 2. When that broken bare class-string registration is on disk, editing TenantContextResolver itself -> refused!
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\TenantContextResolver::class, \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');
        $serviceFile = $this->root . '/src/Plugins/Academias/Services/TenantContextResolver.php';
        $beforeService = (string) file_get_contents($serviceFile);

        $serviceEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'TenantContextResolver',
            'edits' => [[
                'find' => "return 'default';",
                'replace' => "return 'resolved';",
            ]],
        ]);

        self::assertFalse($serviceEdit['ok'], 'landing a service class registered as a bare class string with mandatory args must be refused');
        self::assertSame('container', $serviceEdit['diagnostic']['phase'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $serviceEdit['diagnostic']['result']['service'] ?? null);
        self::assertSame(
            [['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']],
            $serviceEdit['diagnostic']['result']['unresolvable'] ?? null,
        );
        $serviceError = (string) $serviceEdit['error'];
        self::assertStringContainsString('registered service «App\\Plugins\\Academias\\Services\\TenantContextResolver»', $serviceError);
        self::assertStringContainsString('$container (Milpa\\Interfaces\\Di\\DIContainerInterface)', $serviceError);
        self::assertStringContainsString('lazy factory closure', $serviceError);
        self::assertStringContainsString("using today's constructor", $serviceError);
        self::assertSame($beforeService, (string) file_get_contents($serviceFile), 'refused service edit must roll back byte-for-byte');
    }

    /**
     * Bare class-string registrations with custom collaborators, mandatory scalars, interface-keyed bindings,
     * leading-backslash keys, and missing/abstract/private-constructor/incompatible classes all fail closed.
     */
    public function testBareClassStringWithCustomCollaboratorScalarNonInstantiableAndInterfaceKeyIsRefused(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/ClockPort.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            interface ClockPort
            {
                public function now(): string;
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/SystemClockPort.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class SystemClockPort implements ClockPort
            {
                public function now(): string
                {
                    return '2027-01-02';
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/AuditService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class AuditService
            {
                public function __construct(private readonly ClockPort $clock)
                {
                }

                public function stamp(): string
                {
                    return $this->clock->now();
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/HeaderParser.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class HeaderParser
            {
                public function __construct(private readonly string $headerName)
                {
                }

                public function header(): string
                {
                    return $this->headerName;
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/ResolverPort.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            interface ResolverPort
            {
                public function resolve(): string;
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/PortBackedResolver.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            use Milpa\Interfaces\Di\DIContainerInterface;

            final class PortBackedResolver implements ResolverPort
            {
                public function __construct(private readonly DIContainerInterface $container)
                {
                }

                public function resolve(): string
                {
                    return $this->container::class;
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/AbstractResolver.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            abstract class AbstractResolver {}

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/PrivateCtorService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class PrivateCtorService
            {
                private function __construct() {}
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. Custom collaborator (even when ClockPort IS registered!): bare class string would throw ArgumentCountError.
        $this->writeAcademiasPlugin(
            '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\ClockPort::class, new \\App\\Plugins\\Academias\\Services\\SystemClockPort());'
            . "\n        \$this->container->registerService(\\App\\Plugins\\Academias\\Services\\AuditService::class, \\App\\Plugins\\Academias\\Services\\AuditService::class);",
        );
        foreach (['App\\Plugins\\Academias\\Academias', 'App\\Plugins\\Academias\\Services\\AuditService'] as $target) {
            $audit = $probe->probe($this->root, $target);
            self::assertFalse($audit['built'] ?? null, $target);
            self::assertSame('App\\Plugins\\Academias\\Services\\AuditService', $audit['service'] ?? null, $target);
            self::assertSame([['parameter' => '$clock', 'type' => 'App\\Plugins\\Academias\\Services\\ClockPort']], $audit['unresolvable'] ?? null, $target);
        }

        // 2. Mandatory scalar without default.
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\HeaderParser::class, \\App\\Plugins\\Academias\\Services\\HeaderParser::class);');
        foreach (['App\\Plugins\\Academias\\Academias', 'App\\Plugins\\Academias\\Services\\HeaderParser'] as $target) {
            $scalar = $probe->probe($this->root, $target);
            self::assertFalse($scalar['built'] ?? null, $target);
            self::assertSame([['parameter' => '$headerName', 'type' => 'string']], $scalar['unresolvable'] ?? null, $target);
        }

        // 3. Interface-keyed bare class string (`ResolverPort::class => PortBackedResolver::class`) caught on plugin, interface, AND concrete class.
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\ResolverPort::class, \\App\\Plugins\\Academias\\Services\\PortBackedResolver::class);');
        foreach ([
            'App\\Plugins\\Academias\\Academias',
            'App\\Plugins\\Academias\\Services\\ResolverPort',
            'App\\Plugins\\Academias\\Services\\PortBackedResolver',
        ] as $target) {
            $res = $probe->probe($this->root, $target);
            self::assertFalse($res['built'] ?? null, "expected failure for {$target}");
            self::assertSame('App\\Plugins\\Academias\\Services\\ResolverPort', $res['service'] ?? null, $target);
            self::assertSame([['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']], $res['unresolvable'] ?? null, $target);
        }

        // 4. Non-existent class, abstract class, interface-as-class, private constructor, and incompatible class under interface key.
        foreach ([
            'non-existent class' => [
                '$this->container->registerService(\'App\\\\Plugins\\\\Academias\\\\Services\\\\GhostService\', \'App\\\\Plugins\\\\Academias\\\\Services\\\\GhostService\');',
                'App\\Plugins\\Academias\\Services\\GhostService',
            ],
            'abstract class' => [
                '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\AbstractResolver::class, \\App\\Plugins\\Academias\\Services\\AbstractResolver::class);',
                'App\\Plugins\\Academias\\Services\\AbstractResolver',
            ],
            'interface as class' => [
                '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\ResolverPort::class, \\App\\Plugins\\Academias\\Services\\ResolverPort::class);',
                'App\\Plugins\\Academias\\Services\\ResolverPort',
            ],
            'private constructor' => [
                '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\PrivateCtorService::class, \\App\\Plugins\\Academias\\Services\\PrivateCtorService::class);',
                'App\\Plugins\\Academias\\Services\\PrivateCtorService',
            ],
            'incompatible target class for interface' => [
                '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\ResolverPort::class, \\App\\Plugins\\Academias\\Services\\ZeroArgService::class);',
                'App\\Plugins\\Academias\\Services\\ResolverPort',
            ],
        ] as $label => [$bootLine, $expectedService]) {
            $this->writeAcademiasPlugin($bootLine);
            $res = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
            self::assertFalse($res['built'] ?? null, "{$label} must fail closed");
            self::assertSame($expectedService, $res['service'] ?? null, $label);
            self::assertSame([], $res['unresolvable'] ?? null, $label);
        }

        // 5. Leading-backslash registration key caught on both plugin and service.
        $this->writeAcademiasPlugin('$this->container->registerService(\'\\\\App\\\\Plugins\\\\Academias\\\\Services\\\\TenantContextResolver\', \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');
        foreach (['App\\Plugins\\Academias\\Academias', 'App\\Plugins\\Academias\\Services\\TenantContextResolver'] as $target) {
            $lead = $probe->probe($this->root, $target);
            self::assertFalse($lead['built'] ?? null, $target);
            self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $lead['service'] ?? null, $target);
        }
    }

    /**
     * Compile-time autoload fatal (incompatible interface signature) and `ParseError` in a bare-registered
     * service fail closed via shutdown fallback without degrading to `unjudged`, and preserve
     * `shared_repositories` when also present.
     */
    public function testAutoloadCompileFatalAndParseErrorInBareServiceFailClosedAndPreserveSharedRepository(): void
    {
        $probe = new ConstructionProbe();
        $fatalPath = $this->root . '/src/Plugins/Academias/Services/FatalService.php';
        $incompatibleCode = <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class FatalService implements \Countable
            {
                public function count(int $extra): string
                {
                    return (string) $extra;
                }
            }

            PHP;

        // 1. Incompatible interface signature (E_COMPILE_ERROR during autoload) -> shutdown fallback catches fail-closed.
        file_put_contents($fatalPath, $incompatibleCode);
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\FatalService::class, \\App\\Plugins\\Academias\\Services\\FatalService::class);');
        foreach (['App\\Plugins\\Academias\\Academias', 'App\\Plugins\\Academias\\Services\\FatalService'] as $target) {
            $probed = $probe->probe($this->root, $target);
            self::assertArrayNotHasKey('unjudged', $probed, "compile fatal on {$target} must not degrade to unjudged");
            self::assertFalse($probed['built'] ?? null, "compile fatal on {$target} must return built: false");
            self::assertSame('App\\Plugins\\Academias\\Services\\FatalService', $probed['service'] ?? null, $target);
            self::assertCount(1, $probed['service_failures'] ?? [], $target);
        }

        // 2. ParseError in bare-registered service -> fails closed without leaking syntax detail.
        file_put_contents($fatalPath, "<?php\nnamespace App\\Plugins\\Academias\\Services;\nfinal class FatalService { public function (\n");
        $parsed = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertArrayNotHasKey('unjudged', $parsed);
        self::assertFalse($parsed['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\FatalService', $parsed['service'] ?? null);

        // 3. Autoload compile fatal + shared repository registration preserves BOTH shared_repositories and service_failures.
        file_put_contents($fatalPath, $incompatibleCode);
        $this->writeAcademiasPlugin(
            '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Academias\\Entities\\Academy::class));'
            . "\n        \$this->container->registerService(\\App\\Plugins\\Academias\\Services\\FatalService::class, \\App\\Plugins\\Academias\\Services\\FatalService::class);",
        );
        foreach (['App\\Plugins\\Academias\\Academias', 'App\\Plugins\\Academias\\Services\\FatalService'] as $target) {
            $both = $probe->probe($this->root, $target);
            self::assertArrayNotHasKey('unjudged', $both, $target);
            self::assertFalse($both['built'] ?? null, $target);
            self::assertSame(['Milpa\\Data\\RepositoryInterface'], $both['shared_repositories'] ?? null, $target);
            self::assertMatchesRegularExpression('/^Academias\.php:\d+$/', (string) ($both['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''), $target);
            self::assertSame('App\\Plugins\\Academias\\Services\\FatalService', $both['service'] ?? null, $target);
            self::assertCount(1, $both['service_failures'] ?? [], $target);

            $refusal = ConstructionProbe::refusalFor('Academias', basename(str_replace('\\', '/', $target)), $both);
            self::assertStringContainsString('Milpa\\Data\\RepositoryInterface', $refusal, $target);
            self::assertStringContainsString('Additional registered service construction failure(s) observed:', $refusal, $target);
            self::assertStringContainsString('App\\Plugins\\Academias\\Services\\FatalService', $refusal, $target);
        }
    }

    /**
     * Regression B1: updating the constructor of a service wired via a lazy factory closure (`fn () => new PanelData(...)`)
     * lands without a container deadlock (matching v0.63.0 + ConstructorWiring advisory).
     */
    public function testLazyFactoryServiceConstructorChangeLandsWithoutDeadlock(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/PanelData.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class PanelData
            {
                public function __construct(public readonly string $primary)
                {
                }
            }

            PHP);
        $this->writeAcademiasPlugin(
            '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\PanelData::class, fn (): \\App\\Plugins\\Academias\\Services\\PanelData => new \\App\\Plugins\\Academias\\Services\\PanelData(\'a\'));',
        );

        // Adding a mandatory 2nd parameter while boot()'s lazy factory still passes 1 argument MUST land (not deadlock!).
        $landed = (new ImplementHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'PanelData',
            'content' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Academias\Services;

                final class PanelData
                {
                    public function __construct(
                        public readonly string $primary,
                        public readonly string $secondary,
                    ) {
                    }
                }

                PHP,
        ]);

        self::assertTrue($landed['ok'], (string) ($landed['error'] ?? ''));
        self::assertSame(['routes' => []], (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Academias\\Services\\PanelData'));
    }

    /**
     * Regression B2: a plugin with a broken routed controller OR a shared `RepositoryInterface` binding PLUS
     * a lazy-factory service that writes to STDOUT / calls `exit(1)` / throws (or a bare 0-arg service whose
     * constructor would write to STDOUT / `exit(1)`) STILL refuses the broken controller / shared repository!
     */
    public function testSideEffectingOrExitingServicesNeverEraseControllerOrSharedRepositoryRefusals(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/MissingPort.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Academias\\Services;\n\ninterface MissingPort {}\n");
        file_put_contents($this->root . '/src/Plugins/Academias/Services/LoudBareService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class LoudBareService
            {
                public function __construct()
                {
                    fwrite(\STDOUT, 'CORRUPTED_STDOUT');
                    exit(1);
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Controllers/AcademyController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Controllers;

            use App\Plugins\Academias\Services\MissingPort;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class AcademyController
            {
                public function __construct(private readonly MissingPort $port) {}

                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200);
                }
            }

            PHP);

        $writeRouted = function (string $boot): void {
            file_put_contents($this->pluginFile(), <<<PHP
                <?php

                declare(strict_types=1);

                namespace App\\Plugins\\Academias;

                use App\\Plugins\\Academias\\Controllers\\AcademyController;
                use Milpa\\Attributes\\PluginMetadata;
                use Milpa\\Http\\HttpMethod;
                use Milpa\\Http\\Routing\\HandlerReference;
                use Milpa\\Http\\Routing\\Route;
                use Milpa\\Interfaces\\Di\\DIContainerInterface;
                use Milpa\\Interfaces\\Plugin\\PluginInterface;
                use Milpa\\Runtime\\Http\\RouteProviderInterface;

                #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Academias', type: 'Web')]
                final class Academias implements PluginInterface, RouteProviderInterface
                {
                    public function __construct(private readonly DIContainerInterface \$container) {}
                    public function boot(): void
                    {
                        {$boot}
                    }
                    public function install(): void {}
                    public function uninstall(): void {}
                    public function enable(): void {}
                    public function disable(): void {}

                    /** @return list<Route> */
                    public function routes(): array
                    {
                        return [new Route(path: '/academies', methods: HttpMethod::GET, name: 'academies_index', handler: new HandlerReference(AcademyController::class, 'index'))];
                    }
                }

                PHP);
        };

        $probe = new ConstructionProbe();

        // 1. Broken routed controller + lazy factory writing STDOUT & exiting + bare 0-arg service writing STDOUT & exiting.
        $writeRouted(<<<'PHP'
            $this->container->registerService(\App\Plugins\Academias\Services\TenantContextResolver::class, static function (): \App\Plugins\Academias\Services\TenantContextResolver {
                        fwrite(\STDOUT, 'LAZY_CORRUPT');
                        exit(1);
                    });
                    $this->container->registerService(\App\Plugins\Academias\Services\LoudBareService::class, \App\Plugins\Academias\Services\LoudBareService::class);
            PHP);
        $ctrl = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertArrayNotHasKey('unjudged', $ctrl);
        self::assertFalse($ctrl['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Controllers\\AcademyController', $ctrl['controller'] ?? null);
        self::assertSame(['GET /academies'], $ctrl['routes'] ?? null);

        // 2. Shared RepositoryInterface + same loud/exiting lazy factory and bare 0-arg service.
        $writeRouted(<<<'PHP'
            $this->container->registerService(\Milpa\Data\RepositoryInterface::class, new \Milpa\Data\InMemoryRepository(\App\Plugins\Academias\Entities\Academy::class));
                    $this->container->registerService(\App\Plugins\Academias\Services\TenantContextResolver::class, static function (): \App\Plugins\Academias\Services\TenantContextResolver {
                        fwrite(\STDOUT, 'LAZY_CORRUPT');
                        exit(1);
                    });
                    $this->container->registerService(\App\Plugins\Academias\Services\LoudBareService::class, \App\Plugins\Academias\Services\LoudBareService::class);
            PHP);
        $shared = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertArrayNotHasKey('unjudged', $shared);
        self::assertFalse($shared['built'] ?? null);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $shared['shared_repositories'] ?? null);
    }

    /**
     * Regressions B3 & Nit 5: a healthy lazy factory reading a missing env var (`PAYMENTS_KEY`) or
     * a service constructor with filesystem side effects is NEVER executed during probe!
     */
    public function testEnvDependentLazyFactoriesAndSideEffectingConstructorsAreNeverExecutedDuringProbe(): void
    {
        $markerLazy = $this->root . '/lazy-marker.txt';
        $markerBare = $this->root . '/bare-marker.txt';

        file_put_contents($this->root . '/src/Plugins/Academias/Services/PaymentsClient.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Academias\\Services;

            final class PaymentsClient
            {
                public function __construct(public readonly string \$apiKey)
                {
                    file_put_contents({$this->export($markerLazy)}, 'executed');
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/SideEffectZeroArg.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Academias\\Services;

            final class SideEffectZeroArg
            {
                public function __construct()
                {
                    file_put_contents({$this->export($markerBare)}, 'executed');
                }
            }

            PHP);
        $this->writeAcademiasPlugin(<<<'PHP'
            $this->container->registerService(\App\Plugins\Academias\Services\PaymentsClient::class, static function (): \App\Plugins\Academias\Services\PaymentsClient {
                        $key = getenv('MILPA_TEST_ABSENT_PAYMENTS_KEY');
                        if (!\is_string($key) || $key === '') {
                            throw new \RuntimeException('MILPA_TEST_ABSENT_PAYMENTS_KEY not configured');
                        }

                        return new \App\Plugins\Academias\Services\PaymentsClient($key);
                    });
                    $this->container->registerService(\App\Plugins\Academias\Services\SideEffectZeroArg::class, \App\Plugins\Academias\Services\SideEffectZeroArg::class);
            PHP);

        $edit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'Academias',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // no side effects\n    }",
            ]],
        ]);

        self::assertTrue($edit['ok'], (string) ($edit['error'] ?? ''));
        self::assertFileDoesNotExist($markerLazy, 'lazy factory must never be executed during construction probe');
        self::assertFileDoesNotExist($markerBare, 'bare class-string service constructor must never be executed during construction probe');

        // Also probe PaymentsClient directly (lazy factory only -> returns routes: [] without throwing or writing marker).
        self::assertSame(['routes' => []], (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Academias\\Services\\PaymentsClient'));
        self::assertFileDoesNotExist($markerLazy);
    }

    /**
     * Positive controls: valid already-built instances, valid lazy factory closures (0-arg and container-arg),
     * valid 0-arg bare class strings, valid per-entity repositories, unrouted unregistered classes, and
     * unbooted/vetoed plugins MUST all pass cleanly with zero false positives.
     */
    public function testValidRegistrationsUnregisteredServicesAndUnbootedOrVetoedPluginsPassCleanly(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/UnregisteredBoom.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class UnregisteredBoom
            {
                public function __construct()
                {
                    throw new \RuntimeException('must never be instantiated by probe');
                }
            }

            PHP);

        $this->writeAcademiasPlugin(<<<'PHP'
            $this->container->registerService(\App\Plugins\Academias\Entities\Academy::class . 'Repository', new \Milpa\Data\InMemoryRepository(\App\Plugins\Academias\Entities\Academy::class));
                    $this->container->registerService(\App\Plugins\Academias\Services\ZeroArgService::class, \App\Plugins\Academias\Services\ZeroArgService::class);
                    $this->container->registerService(\App\Plugins\Academias\Services\TenantContextResolver::class, fn (\Milpa\Interfaces\Di\DIContainerInterface $c): \App\Plugins\Academias\Services\TenantContextResolver => new \App\Plugins\Academias\Services\TenantContextResolver($c));
            PHP);

        $probe = new ConstructionProbe();

        // 1. Routeless plugin with valid entity repo + valid 0-arg bare class + lazy factory closure -> built: true.
        self::assertSame(
            ['routes' => [], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'),
        );

        // 2. Directly editing the valid 0-arg bare-registered service lands cleanly with honest non-execution receipt wording.
        $bareLand = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'ZeroArgService',
            'edits' => [['find' => 'return true;', 'replace' => 'return 1 === 1;']],
        ]);
        self::assertTrue($bareLand['ok'], (string) ($bareLand['error'] ?? ''));
        self::assertStringContainsString('registration (bare class string needs no constructor arguments; not built)', (string) $bareLand['verified']);
        self::assertStringNotContainsString('builds through the container', (string) $bareLand['verified']);

        // 3. Directly editing the lazy-factory-registered service lands cleanly (not executed -> routes: []).
        $lazyLand = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'TenantContextResolver',
            'edits' => [['find' => "return 'default';", 'replace' => "return 'tenant-a';"]],
        ]);
        self::assertTrue($lazyLand['ok'], (string) ($lazyLand['error'] ?? ''));
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\TenantContextResolver'));

        // 4. Directly editing the routeless plugin with valid bare + instance + lazy services lands cleanly with honest receipt wording.
        $pluginLand = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'Academias',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // clean\n    }",
            ]],
        ]);
        self::assertTrue($pluginLand['ok'], (string) ($pluginLand['error'] ?? ''));
        self::assertStringContainsString('registration (bare class strings need no constructor arguments; not built)', (string) $pluginLand['verified']);
        self::assertStringNotContainsString('build through the container', (string) $pluginLand['verified']);

        // 5. Plugin with ONLY instance + lazy factory (zero bare definitions) returns routes: [] honestly (never claims unexecuted factory built).
        $this->writeAcademiasPlugin(<<<'PHP'
            $this->container->registerService(\App\Plugins\Academias\Services\ZeroArgService::class, new \App\Plugins\Academias\Services\ZeroArgService());
                    $this->container->registerService(\App\Plugins\Academias\Services\TenantContextResolver::class, fn (): \App\Plugins\Academias\Services\TenantContextResolver => new \App\Plugins\Academias\Services\TenantContextResolver($this->container));
            PHP);
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'));

        // 6. Unrouted, unregistered class with throwing 0-arg constructor MUST NOT be probed or blocked.
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\UnregisteredBoom'));
        $unregLand = (new ImplementHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'UnregisteredBoom',
            'content' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Academias\Services;

                final class UnregisteredBoom
                {
                    public function __construct()
                    {
                        throw new \RuntimeException('still unregistered');
                    }
                }

                PHP,
        ]);
        self::assertTrue($unregLand['ok'], (string) ($unregLand['error'] ?? ''));
        self::assertStringNotContainsString('construction', (string) $unregLand['verified']);

        // 7. Unregistered & vetoed plugins remain unblocked even while another plugin in the SAME namespace has a broken bare service.
        file_put_contents($this->root . '/src/Plugins/Academias/UnregisteredAcademias.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'UnregisteredAcademias', type: 'Service')]
            final class UnregisteredAcademias implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\TenantContextResolver::class, \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\UnregisteredAcademias'));

        file_put_contents($this->root . '/src/Plugins/Other/VetoAcademias.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Other;

            use App\Plugins\Academias\Services\TenantContextResolver;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Event\EventSubscriberInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Event\RuntimeEvents;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'VetoAcademias', type: 'System')]
            final class VetoAcademias implements PluginInterface, EventSubscriberInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(TenantContextResolver::class, TenantContextResolver::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return array<string, string> */
                public static function getSubscribedEvents(): array
                {
                    return [RuntimeEvents::PLUGIN_BOOTING => 'onBooting'];
                }

                /** @param array<string, mixed> $payload */
                public function onBooting(string $event, array $payload): void
                {
                    $subject = $payload[RuntimeEvents::SUBJECT_KEY] ?? null;
                    $slot = $payload[RuntimeEvents::SLOT_KEY] ?? null;
                    if (is_object($subject) && property_exists($subject, 'pluginName') && $subject->pluginName === 'Academias'
                        && $slot instanceof \Milpa\Events\InterceptionSlot) {
                        $slot->stop();
                    }
                }
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Other\\VetoAcademias::class, \\App\\Plugins\\Academias\\Academias::class]];\n");
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'));
    }

    /**
     * Regression Nit 1: a custom `DIContainerInterface` returning `$this` from `getContainer()` with
     * autowiring `has()` MUST NOT false-positive on unregistered classes (even throwing or unresolvable ones).
     */
    public function testCustomAutowiringContainerReturningSelfDoesNotFalsePositiveOnUnregisteredClasses(): void
    {
        file_put_contents($this->root . '/src/Plugins/Other/AutowiringSelfContainer.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Other;

            use Milpa\Exceptions\ServiceNotFoundException;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Psr\Container\ContainerInterface;

            final class AutowiringSelfContainer implements DIContainerInterface
            {
                /** @var array<string, string|object> */
                private array $entries = [];

                public function getContainer(): ContainerInterface { return $this; }
                public function registerService(string $id, string|object $classOrInstance): void { $this->entries[$id] = $classOrInstance; }
                public function compileContainer(): void {}
                public function has(string $id): bool { return array_key_exists($id, $this->entries) || class_exists($id); }
                public function get(string $id): mixed
                {
                    if (array_key_exists($id, $this->entries)) {
                        $entry = $this->entries[$id];

                        return \is_string($entry) ? new $entry() : $entry;
                    }
                    if (class_exists($id)) {
                        return new $id();
                    }
                    throw ServiceNotFoundException::forId($id);
                }
                public function resolve(string $className, bool $singleton = true): mixed { return new $className(); }
                public function tryGet(string $id): mixed { return $this->has($id) ? $this->get($id) : null; }
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\App\\Plugins\\Other\\AutowiringSelfContainer(), "
            . "'plugins' => [\\App\\Plugins\\Academias\\Academias::class]];\n");
        $this->writeAcademiasPlugin('');

        $probe = new ConstructionProbe();
        // Unregistered TenantContextResolver has mandatory DIContainerInterface arg and AutowiringSelfContainer::has() returns true -> MUST NOT false-positive!
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\TenantContextResolver'));
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'));
    }

    /**
     * Regression Nit 6 mutant kills: verifies plugin-self exclusion, routed-controller exclusion,
     * shared-repository key exclusion, and clearing the pre-`$isOperation()` shutdown fallback.
     */
    public function testExclusionGuardsAndFallbackResetHoldStrictly(): void
    {
        $probe = new ConstructionProbe();

        // Mutant 1 kill (`$normId !== $target && $targetClass !== $target`): plugin registering itself as a bare class string is excluded from its own service scan.
        $this->writeAcademiasPlugin('$this->container->registerService(self::class, self::class);');
        self::assertSame(
            ['routes' => []],
            $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'),
            'plugin class itself must be excluded from bare-service scan',
        );

        // Mutant 2 kill (`!isset($byController[$normId])`): routed controller registered as bare class string is reported ONLY as a controller failure, never duplicated into service_failures.
        file_put_contents($this->root . '/src/Plugins/Academias/Controllers/AcademyController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Controllers;

            use Milpa\Interfaces\Di\DIContainerInterface;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class AcademyController
            {
                public function __construct(private readonly DIContainerInterface $container) {}

                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200);
                }
            }

            PHP);
        file_put_contents($this->pluginFile(), <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias;

            use App\Plugins\Academias\Controllers\AcademyController;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Academias', type: 'Web')]
            final class Academias implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(AcademyController::class, AcademyController::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<Route> */
                public function routes(): array
                {
                    return [new Route(path: '/academies', methods: HttpMethod::GET, name: 'academies_index', handler: new HandlerReference(AcademyController::class, 'index'))];
                }
            }

            PHP);
        $routedDup = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($routedDup['built'] ?? null);
        self::assertCount(1, $routedDup['failures'] ?? []);
        self::assertArrayNotHasKey('service_failures', $routedDup, 'already-probed routed controller must not also emit service_failures');
        self::assertArrayNotHasKey('service', $routedDup, 'already-probed routed controller must not set service key');

        // Mutant 3 kill (`\in_array($normId, $repositories, true)`): bare class string under RepositoryInterface::class whose target is in plugin namespace is handled ONLY as shared_repositories, never duplicated into service_failures.
        $this->writeAcademiasPlugin('$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');
        $repoBare = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($repoBare['built'] ?? null);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $repoBare['shared_repositories'] ?? null);
        self::assertArrayNotHasKey('service_failures', $repoBare, 'shared repository keys must be excluded from bare-service definitions');
        self::assertArrayNotHasKey('service', $repoBare);

        // Mutant 4 kill (`$fallback = null` after `$isOperation()`): a valid 0-arg Operation registered as a bare class string whose collaborator resolver exits must return unjudged, NOT a stale service_failures fallback!
        file_put_contents($this->root . '/src/Plugins/Academias/Operations/PingOp.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Operations;

            use App\Plugins\Academias\Services\ZeroArgService;
            use Milpa\Command\Declaration\Operation;
            use Milpa\Command\Declaration\Reads;

            #[Operation(name: 'academias:ping', description: 'Ping')]
            #[Reads]
            final class PingOp
            {
                /** @return array{ok: bool} */
                public function run(ZeroArgService $service): array
                {
                    return ['ok' => $service->ok()];
                }
            }

            PHP);
        file_put_contents($this->pluginFile(), <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias;

            use App\Plugins\Academias\Operations\PingOp;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Command\CommandProvider;
            use Milpa\Command\Declaration\DeclaredOperation;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Academias', type: 'Service')]
            final class Academias implements PluginInterface, CommandProvider
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(PingOp::class, PingOp::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<\Milpa\Command\Operation> */
                public function operations(): array
                {
                    return [DeclaredOperation::from(PingOp::class, static function (string $type): object { exit(1); })];
                }
            }

            PHP);
        $staleFallback = $probe->probe($this->root, 'App\\Plugins\\Academias\\Operations\\PingOp');
        self::assertSame(
            'the house gave no answer when booted (exit 1)',
            $staleFallback['unjudged'] ?? null,
            'pre-$isOperation() fallback must be cleared before collaborator inspection',
        );
        self::assertArrayNotHasKey('service_failures', $staleFallback);
    }

    /** `ConstructionProbe::serviceRefusal()` formats actionable guidance and never suggests registering shared repositories. */
    public function testServiceRefusalFormatsGuidanceForSingleServicePluginAndRepositoryParams(): void
    {
        $pluginMsg = ConstructionProbe::serviceRefusal('Academias', 'Academias', [[
            'service' => 'App\\Plugins\\Academias\\Services\\TenantContextResolver',
            'error' => 'registered service construction failed',
            'unresolvable' => [['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']],
        ]]);
        self::assertStringContainsString('refused: «Academias» registered service(s) in the container that cannot be built:', $pluginMsg);
        self::assertStringContainsString('App\\Plugins\\Academias\\Services\\TenantContextResolver', $pluginMsg);
        self::assertStringContainsString('$container (Milpa\\Interfaces\\Di\\DIContainerInterface)', $pluginMsg);
        self::assertStringContainsString('$container->registerService() accepts an already-built instance (new TenantContextResolver(...)) OR a lazy factory closure', $pluginMsg);
        self::assertStringContainsString('fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): TenantContextResolver => new TenantContextResolver(...)', $pluginMsg);

        $repoMsg = ConstructionProbe::serviceRefusal('Academias', 'TenantData', [[
            'service' => 'App\\Plugins\\Academias\\Services\\TenantData',
            'error' => 'registered service construction failed',
            'unresolvable' => [['parameter' => '$academies', 'type' => 'Milpa\\Data\\RepositoryInterface']],
        ]]);
        self::assertStringContainsString('registered service «App\\Plugins\\Academias\\Services\\TenantData»', $repoMsg);
        self::assertStringContainsString("Entity::class . 'Repository'", $repoMsg);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', $repoMsg);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $repoMsg);
    }

    /** A routed plugin whose routed controller builds cleanly STILL fails closed when it registers a broken bare service. */
    public function testRoutedPluginWithHealthyControllerStillRefusesBrokenRegisteredService(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Controllers/AcademyController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Controllers;

            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class AcademyController
            {
                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], 'ok');
                }
            }

            PHP);
        file_put_contents($this->pluginFile(), <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias;

            use App\Plugins\Academias\Controllers\AcademyController;
            use App\Plugins\Academias\Services\TenantContextResolver;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Academias', type: 'Web')]
            final class Academias implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}

                public function boot(): void
                {
                    $this->container->registerService(TenantContextResolver::class, TenantContextResolver::class);
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<Route> */
                public function routes(): array
                {
                    return [new Route(path: '/academies', methods: HttpMethod::GET, name: 'academies_index', handler: new HandlerReference(AcademyController::class, 'index'))];
                }
            }

            PHP);

        $probe = new ConstructionProbe();
        $probed = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($probed['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $probed['service'] ?? null);
        self::assertSame([['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']], $probed['unresolvable'] ?? null);
        self::assertArrayNotHasKey('failures', $probed);

        $refusal = ConstructionProbe::refusalFor('Academias', 'Academias', $probed);
        self::assertStringContainsString('App\\Plugins\\Academias\\Services\\TenantContextResolver', $refusal);
        self::assertStringContainsString('lazy factory closure', $refusal);
    }

    /**
     * Regression B2: interface-keyed bare bindings (`Port::class => Needs::class`) suggest instantiating the
     * concrete `Needs` (never `new Port(...)`) and landing that fix passes PHPStan, while non-class string
     * aliases (`'demo.needs' => Needs::class`) never suggest a closure under `'demo.needs'` or `demo.needs::class`.
     */
    public function testTargetClassAdviceForInterfaceKeyAndStringAliasIsValidAndNeverSuggestsClosureUnderStringAlias(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/Port.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            interface Port
            {
                public function value(): int;
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Academias/Services/Needs.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class Needs implements Port
            {
                public function __construct(private readonly int $limit)
                {
                }

                public function value(): int
                {
                    return $this->limit;
                }
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. Interface key (`Port::class => Needs::class`): probe reports target_class=Needs, id_is_type=true; advice says new Needs(...), NEVER new Port(...).
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\Port::class, \\App\\Plugins\\Academias\\Services\\Needs::class);');
        $ifaceProbe = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($ifaceProbe['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\Port', $ifaceProbe['service'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\Needs', $ifaceProbe['target_class'] ?? null);
        self::assertTrue($ifaceProbe['service_failures'][0]['id_is_type'] ?? false);
        self::assertSame('App\\Plugins\\Academias\\Services\\Needs', $ifaceProbe['service_failures'][0]['target_class'] ?? null);

        $ifaceAdvice = ConstructionProbe::refusalFor('Academias', 'Academias', $ifaceProbe);
        self::assertStringContainsString('$this->container->registerService(Port::class, fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): Port => new Needs(...));', $ifaceAdvice);
        self::assertStringNotContainsString('new Port(', $ifaceAdvice);

        // Following the interface-key advice with PHPStan lands cleanly!
        $phpstan = \dirname(__DIR__, 2) . '/vendor/bin/phpstan';
        $analyzer = 'timeout 60 ' . escapeshellarg($phpstan) . ' analyse --level=6 --no-progress --error-format=json --autoload-file=' . escapeshellarg($this->root . '/vendor/autoload.php');
        $followed = (new ImplementHandler(new RootResolver($this->root), analyzer: $analyzer))->edit([
            'plugin' => 'Academias',
            'class' => 'Academias',
            'edits' => [[
                'find' => '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\Port::class, \\App\\Plugins\\Academias\\Services\\Needs::class);',
                'replace' => '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\Port::class, fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): \\App\\Plugins\\Academias\\Services\\Port => new \\App\\Plugins\\Academias\\Services\\Needs(10));',
            ]],
        ]);
        self::assertTrue($followed['ok'], (string) ($followed['error'] ?? ''));

        // 2. String alias (`'demo.needs' => Needs::class`): probe reports id_is_type=false, target_class=Needs;
        //    advice NEVER emits `demo.needs::class` and NEVER suggests a closure under `'demo.needs'`.
        $this->writeAcademiasPlugin('$this->container->registerService(\'demo.needs\', \\App\\Plugins\\Academias\\Services\\Needs::class);');
        $aliasProbe = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($aliasProbe['built'] ?? null);
        self::assertSame('demo.needs', $aliasProbe['service'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\Needs', $aliasProbe['target_class'] ?? null);
        self::assertFalse($aliasProbe['service_failures'][0]['id_is_type'] ?? true);

        $aliasAdvice = ConstructionProbe::refusalFor('Academias', 'Academias', $aliasProbe);
        self::assertStringContainsString("\$this->container->registerService('demo.needs', new Needs(...));", $aliasAdvice);
        self::assertStringContainsString('$this->container->registerService(Needs::class, fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): Needs => new Needs(...));', $aliasAdvice);
        self::assertStringNotContainsString('demo.needs::class', $aliasAdvice);
        self::assertStringNotContainsString("registerService('demo.needs', fn", $aliasAdvice);
        self::assertStringNotContainsString('new demo.needs(', $aliasAdvice);

        // Editing Needs itself while `'demo.needs' => Needs::class` is on disk also carries string-alias + "using today's constructor" advice.
        $aliasServiceAdvice = ConstructionProbe::refusalFor('Academias', 'Needs', $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\Needs'));
        self::assertStringContainsString("\$this->container->registerService('demo.needs', new Needs(...));", $aliasServiceAdvice);
        self::assertStringContainsString("using today's constructor", $aliasServiceAdvice);
        self::assertStringNotContainsString('demo.needs::class', $aliasServiceAdvice);
        self::assertStringNotContainsString("registerService('demo.needs', fn", $aliasServiceAdvice);
    }

    /**
     * Regression B3: when `Billing::boot()` registers `'billing.needs' => App\Plugins\Demo\Services\Needs::class`,
     * landing `Billing` MUST be refused (blaming `Billing::boot()`), while editing innocent `Demo` MUST land cleanly!
     */
    public function testCrossPluginBareAliasBlamesRegisteringPluginNotTargetNamespacePlugin(): void
    {
        foreach (['src/Plugins/Billing', 'src/Plugins/Demo/Services'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        file_put_contents($this->root . '/src/Plugins/Demo/Services/Needs.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo\Services;

            final class Needs
            {
                public function __construct(private readonly int $x) {}
                public function x(): int { return $this->x; }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Demo/Demo.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Demo', type: 'Service')]
            final class Demo implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Billing/Billing.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Billing;

            use App\Plugins\Demo\Services\Needs;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Billing', type: 'Service')]
            final class Billing implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService('billing.needs', Needs::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Demo\\Demo::class, \\App\\Plugins\\Billing\\Billing::class]];\n");

        // 1. Editing Billing (the registering plugin) MUST be refused, blaming Billing::boot() and 'billing.needs'.
        $billingEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Billing',
            'class' => 'Billing',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // still broken\n    }",
            ]],
        ]);
        self::assertFalse($billingEdit['ok'], 'Billing registered the broken cross-plugin alias and must be refused');
        self::assertSame('container', $billingEdit['diagnostic']['phase'] ?? null);
        self::assertSame('billing.needs', $billingEdit['diagnostic']['result']['service'] ?? null);
        self::assertSame('App\\Plugins\\Demo\\Services\\Needs', $billingEdit['diagnostic']['result']['target_class'] ?? null);
        self::assertStringContainsString('Billing::boot()', (string) $billingEdit['error']);
        self::assertStringContainsString("\$this->container->registerService('billing.needs', new Needs(...));", (string) $billingEdit['error']);

        // 2. Editing innocent Demo (adding a comment) MUST land cleanly!
        $demoEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Demo',
            'class' => 'Demo',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // innocent edit\n    }",
            ]],
        ]);
        self::assertTrue($demoEdit['ok'], 'innocent Demo plugin must not be blamed for Billing::boot() registration: ' . (string) ($demoEdit['error'] ?? ''));
        self::assertSame(['routes' => []], (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Demo\\Demo'));

        // 3. Even when Billing::boot() registers Demo's own FQCN (`Needs::class => Needs::class`), unique plugin-file origin (`Billing.php`) wins over Demo's namespace!
        file_put_contents($this->root . '/src/Plugins/Billing/Billing.php', str_replace(
            "\$this->container->registerService('billing.needs', Needs::class);",
            '$this->container->registerService(Needs::class, Needs::class);',
            (string) file_get_contents($this->root . '/src/Plugins/Billing/Billing.php'),
        ));
        $billingFqcn = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Billing\\Billing');
        self::assertFalse($billingFqcn['built'] ?? null, 'Billing.php registering Demo\\Services\\Needs::class must be blamed on Billing via unique plugin-file origin');
        self::assertSame('App\\Plugins\\Demo\\Services\\Needs', $billingFqcn['service'] ?? null);
        self::assertSame(['routes' => []], (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Demo\\Demo'));
    }

    /**
     * Regression B4: numeric service IDs (`'42'`) coerced to `int` by PHP array keys MUST NEVER throw
     * `TypeError` or open a broken routed-controller guard.
     */
    public function testNumericServiceIdNeverThrowsTypeErrorOrOpensControllerGuard(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/MissingDep.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Academias\\Services;\n\ninterface MissingDep {}\n");
        file_put_contents($this->root . '/src/Plugins/Academias/Controllers/AcademyController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Controllers;

            use App\Plugins\Academias\Services\MissingDep;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class AcademyController
            {
                public function __construct(private readonly MissingDep $dep) {}
                public function index(ServerRequestInterface $request): ResponseInterface { return new Response(200); }
            }

            PHP);
        file_put_contents($this->pluginFile(), <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias;

            use App\Plugins\Academias\Controllers\AcademyController;
            use App\Plugins\Academias\Services\ZeroArgService;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Academias', type: 'Web')]
            final class Academias implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService('42', ZeroArgService::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<Route> */
                public function routes(): array
                {
                    return [new Route(path: '/academies', methods: HttpMethod::GET, name: 'academies_index', handler: new HandlerReference(AcademyController::class, 'index'))];
                }
            }

            PHP);

        $probe = new ConstructionProbe();
        $res = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertArrayNotHasKey('unjudged', $res, 'numeric service id must never crash probe to unjudged');
        self::assertFalse($res['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Controllers\\AcademyController', $res['controller'] ?? null);
        self::assertSame(['GET /academies'], $res['routes'] ?? null);

        // A broken numeric alias (`'42' => TenantContextResolver::class`) also fails closed cleanly as string `'42'`.
        $this->writeAcademiasPlugin('$this->container->registerService(\'42\', \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');
        $brokenNum = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertArrayNotHasKey('unjudged', $brokenNum);
        self::assertFalse($brokenNum['built'] ?? null);
        self::assertSame('42', $brokenNum['service'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $brokenNum['target_class'] ?? null);
        self::assertFalse($brokenNum['service_failures'][0]['id_is_type'] ?? true);
    }

    /**
     * Regression Nit 2: `ContainerBuilder` definitions with `setAutowired(true)`, explicit `setArguments()`,
     * or `setFactory()` are NOT bare 0-arg definitions and must NOT be false-positived.
     */
    public function testAutowiredArgumentBearingAndFactoryContainerBuilderDefinitionsAreExcluded(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/ConfiguredService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class ConfiguredService
            {
                public function __construct(public readonly string $label) {}

                public static function make(): self
                {
                    return new self('factory');
                }
            }

            PHP);
        $this->writeAcademiasPlugin(<<<'PHP'
            $raw = $this->container->getContainer();
                    if ($raw instanceof \Symfony\Component\DependencyInjection\ContainerBuilder) {
                        $raw->register('App\\Plugins\\Academias\\Services\\AutowiredAlias', \App\Plugins\Academias\Services\ConfiguredService::class)
                            ->setAutowired(true)
                            ->setPublic(true);
                        $raw->register('App\\Plugins\\Academias\\Services\\ArgsAlias', \App\Plugins\Academias\Services\ConfiguredService::class)
                            ->setArguments(['configured'])
                            ->setPublic(true);
                        $raw->register('App\\Plugins\\Academias\\Services\\FactoryAlias', \App\Plugins\Academias\Services\ConfiguredService::class)
                            ->setFactory([\App\Plugins\Academias\Services\ConfiguredService::class, 'make'])
                            ->setPublic(true);
                    }
            PHP);

        $probe = new ConstructionProbe();
        self::assertSame(
            ['routes' => []],
            $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'),
            'autowired, argument-bearing, and factory-backed Symfony definitions must not be treated as bare 0-arg registrations',
        );
        self::assertSame(
            ['routes' => []],
            $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\ConfiguredService'),
        );
    }

    /**
     * Unique-owner attribution across booted plugins:
     * 1. When both `Demo/Registrar.php` and `Billing/Registrar.php` exist and only `Billing` registers a broken
     *    bare `App\Plugins\Billing\Services\Needs::class` (or an ambiguous alias), editing `Demo` lands cleanly
     *    while `Billing` is refused for its own namespaced service.
     * 2. A nested helper `Demo/Support/Registrar.php` registering `App\Plugins\Demo\Services\Needs::class` is
     *    caught when probing and editing `Demo`.
     * 3. A parent class `Demo/Support/BasePlugin.php` registering `App\Plugins\Demo\Services\Needs::class` is
     *    caught when probing and editing `Demo`.
     * 4. `replaceService()` replacing a broken bare registration with a lazy factory clears the refusal, and a
     *    foreign bare registration in `config/boot.php` does not blame innocent plugins.
     */
    public function testUniqueOwnerAttributionHandlesHelperBasenameCollisionsSubdirHelpersBasePluginsAndReplaceService(): void
    {
        foreach ([
            'src/Plugins/Billing/Services',
            'src/Plugins/Demo/Services',
            'src/Plugins/Demo/Support',
            'src/Shared',
        ] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }

        file_put_contents($this->root . '/src/Plugins/Billing/Services/Needs.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Billing\Services;

            final class Needs
            {
                public function __construct(private readonly int $x) {}
                public function x(): int { return $this->x; }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Demo/Services/Needs.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo\Services;

            final class Needs
            {
                public function __construct(private readonly int $x) {}
                public function x(): int { return $this->x; }
            }

            PHP);
        file_put_contents($this->root . '/src/Shared/ForeignNeeds.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Shared;

            final class ForeignNeeds
            {
                public function __construct(private readonly int $x) {}
                public function x(): int { return $this->x; }
            }

            PHP);

        // 1. Both Demo/Registrar.php and Billing/Registrar.php exist; only Billing registers broken Billing\Services\Needs.
        file_put_contents($this->root . '/src/Plugins/Demo/Registrar.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use Milpa\Interfaces\Di\DIContainerInterface;

            final class Registrar
            {
                public static function register(DIContainerInterface $container): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Billing/Registrar.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Billing;

            use App\Plugins\Billing\Services\Needs;
            use Milpa\Interfaces\Di\DIContainerInterface;

            final class Registrar
            {
                public static function register(DIContainerInterface $container): void
                {
                    $container->registerService(Needs::class, Needs::class);
                    $container->registerService('shared.ambiguous.alias', Needs::class);
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Demo/Demo.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Demo', type: 'Service')]
            final class Demo implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    Registrar::register($this->container);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Billing/Billing.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Billing;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Billing', type: 'Service')]
            final class Billing implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    Registrar::register($this->container);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
            <?php

            $container = new \Milpa\Container\DIContainer();
            $container->registerService('boot.foreign', \App\Shared\ForeignNeeds::class);

            return [
                'container' => $container,
                'plugins' => [\App\Plugins\Demo\Demo::class, \App\Plugins\Billing\Billing::class],
            ];

            PHP);

        $probe = new ConstructionProbe();

        // Innocent Demo must land cleanly despite Billing/Registrar.php sharing basename with Demo/Registrar.php and config/boot.php having a foreign bare entry.
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Demo\\Demo'));
        $demoEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Demo',
            'class' => 'Demo',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // innocent comment\n    }",
            ]],
        ]);
        self::assertTrue($demoEdit['ok'], 'innocent Demo must not be blamed when sibling Registrar.php basename collides: ' . (string) ($demoEdit['error'] ?? ''));

        // Billing must be refused for App\Plugins\Billing\Services\Needs (uniquely owned via namespace prefix) and cite Registrar.php:<line>.
        $billingProbe = $probe->probe($this->root, 'App\\Plugins\\Billing\\Billing');
        self::assertFalse($billingProbe['built'] ?? null);
        self::assertSame('App\\Plugins\\Billing\\Services\\Needs', $billingProbe['service'] ?? null);
        self::assertMatchesRegularExpression('/^Registrar\.php:\d+$/', (string) ($billingProbe['service_failures'][0]['origin'] ?? ''));

        $billingEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Billing',
            'class' => 'Billing',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // still broken\n    }",
            ]],
        ]);
        self::assertFalse($billingEdit['ok'], 'Billing must be refused for broken Billing\\Services\\Needs registered in Billing\\Registrar');
        self::assertSame('container', $billingEdit['diagnostic']['phase'] ?? null);
        self::assertMatchesRegularExpression('/at Registrar\.php:\d+/', (string) $billingEdit['error']);

        // 1b. A uniquely named sibling helper (`Billing/BillingHelper.php`) registering a non-namespaced alias is uniquely attributed to Billing via sibling-file match (step 3).
        file_put_contents($this->root . '/src/Plugins/Billing/BillingHelper.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Billing;

            use App\Plugins\Billing\Services\Needs;
            use Milpa\Interfaces\Di\DIContainerInterface;

            final class BillingHelper
            {
                public static function register(DIContainerInterface $container): void
                {
                    $container->registerService('billing.helper.alias', Needs::class);
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Billing/Billing.php', str_replace(
            'Registrar::register($this->container);',
            'BillingHelper::register($this->container);',
            (string) file_get_contents($this->root . '/src/Plugins/Billing/Billing.php'),
        ));
        $uniqueSiblingProbe = $probe->probe($this->root, 'App\\Plugins\\Billing\\Billing');
        self::assertFalse($uniqueSiblingProbe['built'] ?? null, 'unique sibling helper Billing/BillingHelper.php must attribute non-namespaced alias to Billing');
        self::assertSame('billing.helper.alias', $uniqueSiblingProbe['service'] ?? null);
        self::assertMatchesRegularExpression('/^BillingHelper\.php:\d+$/', (string) ($uniqueSiblingProbe['service_failures'][0]['origin'] ?? ''));
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Demo\\Demo'));

        // 2. Nested helper Demo/Support/Registrar.php registering App\Plugins\Demo\Services\Needs::class is caught on Demo.
        file_put_contents($this->root . '/src/Plugins/Demo/Support/Registrar.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo\Support;

            use App\Plugins\Demo\Services\Needs;
            use Milpa\Interfaces\Di\DIContainerInterface;

            final class Registrar
            {
                public static function register(DIContainerInterface $container): void
                {
                    $container->registerService(Needs::class, Needs::class);
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Demo/Demo.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use App\Plugins\Demo\Support\Registrar;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Demo', type: 'Service')]
            final class Demo implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    Registrar::register($this->container);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Demo\\Demo::class]];\n");

        $subdirProbe = $probe->probe($this->root, 'App\\Plugins\\Demo\\Demo');
        self::assertFalse($subdirProbe['built'] ?? null, 'subdir helper Demo/Support/Registrar.php must be caught on Demo');
        self::assertSame('App\\Plugins\\Demo\\Services\\Needs', $subdirProbe['service'] ?? null);
        self::assertMatchesRegularExpression('/^Registrar\.php:\d+$/', (string) ($subdirProbe['service_failures'][0]['origin'] ?? ''));

        $subdirEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Demo',
            'class' => 'Demo',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // blocked\n    }",
            ]],
        ]);
        self::assertFalse($subdirEdit['ok']);
        self::assertSame('container', $subdirEdit['diagnostic']['phase'] ?? null);

        // 3. Parent class Demo/Support/BasePlugin.php registering App\Plugins\Demo\Services\Needs::class is caught on Demo.
        file_put_contents($this->root . '/src/Plugins/Demo/Support/BasePlugin.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo\Support;

            use App\Plugins\Demo\Services\Needs;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            abstract class BasePlugin implements PluginInterface
            {
                public function __construct(protected readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(Needs::class, Needs::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Demo/Demo.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use App\Plugins\Demo\Support\BasePlugin;
            use Milpa\Attributes\PluginMetadata;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Demo', type: 'Service')]
            final class Demo extends BasePlugin
            {
                public function disable(): void {}
            }

            PHP);

        $baseProbe = $probe->probe($this->root, 'App\\Plugins\\Demo\\Demo');
        self::assertFalse($baseProbe['built'] ?? null, 'abstract parent Demo/Support/BasePlugin.php must be caught on Demo');
        self::assertSame('App\\Plugins\\Demo\\Services\\Needs', $baseProbe['service'] ?? null);
        self::assertMatchesRegularExpression('/^BasePlugin\.php:\d+$/', (string) ($baseProbe['service_failures'][0]['origin'] ?? ''));

        $baseEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Demo',
            'class' => 'Demo',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // blocked\n    }",
            ]],
        ]);
        self::assertFalse($baseEdit['ok']);
        self::assertSame('container', $baseEdit['diagnostic']['phase'] ?? null);
        self::assertMatchesRegularExpression('/at BasePlugin\.php:\d+/', (string) $baseEdit['error']);

        // 4. Replacing a bare registration with a lazy factory via replaceService() clears the refusal cleanly.
        file_put_contents($this->root . '/src/Plugins/Demo/Demo.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use App\Plugins\Demo\Services\Needs;
            use App\Plugins\Demo\Support\BasePlugin;
            use Milpa\Attributes\PluginMetadata;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Demo', type: 'Service')]
            final class Demo extends BasePlugin
            {
                public function boot(): void
                {
                    parent::boot();
                    if ($this->container instanceof \Milpa\Container\DIContainer) {
                        $this->container->replaceService(Needs::class, fn (): Needs => new Needs(7));
                    }
                }
            }

            PHP);
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Demo\\Demo'));
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Demo\\Services\\Needs'));
    }

    /**
     * Service-edit refusals include registration origin (`Registered at: Billing.php:<line>.`) and direct edits
     * to the actual registration file instead of blaming `<Plugin>::boot()` when another plugin registered the binding.
     */
    public function testServiceEditRefusalCitesActualRegistrationOriginInsteadOfBlamingTargetPluginBoot(): void
    {
        foreach (['src/Plugins/Billing', 'src/Plugins/Demo/Services'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        file_put_contents($this->root . '/src/Plugins/Demo/Services/Needs.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo\Services;

            final class Needs
            {
                public function __construct(private readonly int $x) {}
                public function x(): int { return $this->x; }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Demo/Demo.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Demo;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Demo', type: 'Service')]
            final class Demo implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Billing/Billing.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Billing;

            use App\Plugins\Demo\Services\Needs;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Billing', type: 'Service')]
            final class Billing implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService('billing.needs', Needs::class);
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Demo\\Demo::class, \\App\\Plugins\\Billing\\Billing::class]];\n");

        // 1. Single cross-plugin alias: editing Demo\Services\Needs reports origin Billing.php:<line> and NEVER blames Demo::boot().
        $singleEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Demo',
            'class' => 'Needs',
            'edits' => [['find' => 'return $this->x;', 'replace' => 'return $this->x + 1;']],
        ]);
        self::assertFalse($singleEdit['ok']);
        self::assertSame('container', $singleEdit['diagnostic']['phase'] ?? null);
        $origin = (string) ($singleEdit['diagnostic']['result']['service_failures'][0]['origin'] ?? '');
        self::assertMatchesRegularExpression('/^Billing\.php:\d+$/', $origin);
        $singleError = (string) $singleEdit['error'];
        self::assertStringContainsString("Registered at: {$origin}.", $singleError);
        self::assertStringContainsString("at {$origin}", $singleError);
        self::assertStringNotContainsString('Demo::boot()', $singleError);

        // 2. Multiple cross-plugin aliases targeting Demo\Services\Needs: cites Billing.php:<line> and NEVER blames Demo or Demo::boot().
        file_put_contents($this->root . '/src/Plugins/Billing/Billing.php', str_replace(
            "\$this->container->registerService('billing.needs', Needs::class);",
            "\$this->container->registerService('billing.needs', Needs::class);\n        \$this->container->registerService('billing.needs.alt', Needs::class);",
            (string) file_get_contents($this->root . '/src/Plugins/Billing/Billing.php'),
        ));
        $multiEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Demo',
            'class' => 'Needs',
            'edits' => [['find' => 'return $this->x;', 'replace' => 'return $this->x + 2;']],
        ]);
        self::assertFalse($multiEdit['ok']);
        self::assertCount(2, $multiEdit['diagnostic']['result']['service_failures'] ?? []);
        $multiError = (string) $multiEdit['error'];
        self::assertStringContainsString('registered service(s) targeting «Needs»', $multiError);
        self::assertMatchesRegularExpression('/registered at Billing\.php:\d+/', $multiError);
        self::assertMatchesRegularExpression('/at Billing\.php:\d+/', $multiError);
        self::assertStringNotContainsString('Demo::boot()', $multiError);
        self::assertStringNotContainsString('«Demo» registered service(s)', $multiError);
    }

    private function pluginFile(): string
    {
        return $this->root . '/src/Plugins/Academias/Academias.php';
    }

    private function export(string $value): string
    {
        return var_export($value, true);
    }

    private function writeAcademiasPlugin(string $boot): void
    {
        file_put_contents($this->pluginFile(), <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Academias;

            use Milpa\\Attributes\\PluginMetadata;
            use Milpa\\Interfaces\\Di\\DIContainerInterface;
            use Milpa\\Interfaces\\Plugin\\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Academias', type: 'Service')]
            final class Academias implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface \$container)
                {
                }

                public function boot(): void
                {
                    {$boot}
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
    }

    private function writeResolverService(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/TenantContextResolver.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            use Milpa\Interfaces\Di\DIContainerInterface;

            final class TenantContextResolver
            {
                public function __construct(private readonly DIContainerInterface $container)
                {
                }

                public function tenant(): string
                {
                    return 'default';
                }
            }

            PHP);
    }

    private function writeZeroArgService(): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Services/ZeroArgService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Academias\Services;

            final class ZeroArgService
            {
                public function ok(): bool
                {
                    return true;
                }
            }

            PHP);
    }

    private function writeEntity(string $name): void
    {
        file_put_contents($this->root . '/src/Plugins/Academias/Entities/' . $name . '.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Academias\\Entities;

            use Milpa\\Data\\EntityInterface;

            final readonly class {$name} implements EntityInterface
            {
                public function __construct(public int|string|null \$id, public string \$name) {}
                public function id(): int|string|null { return \$this->id; }
                public function toArray(): array { return ['id' => \$this->id, 'name' => \$this->name]; }
                public static function fromArray(array \$row): static { return new self(\$row['id'] ?? null, (string) (\$row['name'] ?? '')); }
            }

            PHP);
    }
}
