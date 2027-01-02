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
 * Explicitly registered plugin services are probed through the booted container on both plugin edits
 * and service edits, refusing broken bare class-string registrations, throwing factories, and fatal
 * service constructors fail-closed with zero false positives (getmilpa/framework#307).
 *
 * @guards that broken explicitly registered services cannot land silently on routeless or routed plugins
 *
 * @refuses to allow bare class-string registrations with required constructor arguments, throwing factories, or fatal/OOM/exit service constructors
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
        self::assertStringContainsString('$container->registerService() accepts an already-built instance OR a lazy factory closure', $pluginError);
        self::assertStringContainsString('fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): TenantContextResolver => new TenantContextResolver(...)', $pluginError);
        self::assertSame($beforePlugin, (string) file_get_contents($this->pluginFile()), 'refused plugin edit must roll back byte-for-byte');

        // 2. When that broken bare class-string registration is on disk, implementing/editing TenantContextResolver itself -> refused!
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
        self::assertSame($beforeService, (string) file_get_contents($serviceFile), 'refused service edit must roll back byte-for-byte');
    }

    /**
     * Bare class-string registrations with custom collaborators (even already-registered ones), mandatory
     * scalars, interface-keyed bindings, or leading-backslash keys are all refused on plugin and service probes.
     */
    public function testBareClassStringWithCustomCollaboratorScalarInterfaceKeyAndLeadingBackslashIsRefused(): void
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

        $probe = new ConstructionProbe();

        // 1. Custom collaborator (even when ClockPort IS registered!): bare class string still throws ArgumentCountError.
        $this->writeAcademiasPlugin(
            '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\ClockPort::class, new \\App\\Plugins\\Academias\\Services\\SystemClockPort());'
            . "\n        \$this->container->registerService(\\App\\Plugins\\Academias\\Services\\AuditService::class, \\App\\Plugins\\Academias\\Services\\AuditService::class);",
        );
        $auditPlugin = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($auditPlugin['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\AuditService', $auditPlugin['service'] ?? null);
        self::assertSame([['parameter' => '$clock', 'type' => 'App\\Plugins\\Academias\\Services\\ClockPort']], $auditPlugin['unresolvable'] ?? null);

        $auditService = $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\AuditService');
        self::assertFalse($auditService['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\AuditService', $auditService['service'] ?? null);
        self::assertSame([['parameter' => '$clock', 'type' => 'App\\Plugins\\Academias\\Services\\ClockPort']], $auditService['unresolvable'] ?? null);

        // 2. Mandatory scalar without default.
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\HeaderParser::class, \\App\\Plugins\\Academias\\Services\\HeaderParser::class);');
        $scalarPlugin = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($scalarPlugin['built'] ?? null);
        self::assertSame([['parameter' => '$headerName', 'type' => 'string']], $scalarPlugin['unresolvable'] ?? null);

        $scalarService = $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\HeaderParser');
        self::assertFalse($scalarService['built'] ?? null);
        self::assertSame([['parameter' => '$headerName', 'type' => 'string']], $scalarService['unresolvable'] ?? null);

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

        // 4. Leading-backslash registration key caught on both plugin and service.
        $this->writeAcademiasPlugin('$this->container->registerService(\'\\\\App\\\\Plugins\\\\Academias\\\\Services\\\\TenantContextResolver\', \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');
        $leadPlugin = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertFalse($leadPlugin['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $leadPlugin['service'] ?? null);

        $leadService = $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\TenantContextResolver');
        self::assertFalse($leadService['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $leadService['service'] ?? null);
    }

    /** A throwing lazy factory closure fails closed on both plugin and service without leaking raw exception text. */
    public function testThrowingFactoryClosureFailsClosedWithPublicReasonHygiene(): void
    {
        $this->writeAcademiasPlugin(
            '$this->container->registerService(\\App\\Plugins\\Academias\\Services\\TenantContextResolver::class, static function (): \\App\\Plugins\\Academias\\Services\\TenantContextResolver { throw new \\RuntimeException(\'secret_tenant_dsn_canary\'); });',
        );

        $probe = new ConstructionProbe();
        foreach ([
            'plugin' => ['App\\Plugins\\Academias\\Academias', 'Academias'],
            'service' => ['App\\Plugins\\Academias\\Services\\TenantContextResolver', 'TenantContextResolver'],
        ] as $case => [$fqcn, $short]) {
            $probed = $probe->probe($this->root, $fqcn);
            self::assertFalse($probed['built'] ?? null, $case);
            self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $probed['service'] ?? null, $case);
            self::assertSame('registered service construction failed', $probed['error'] ?? null, $case);
            self::assertStringNotContainsString('secret_tenant_dsn_canary', (string) json_encode($probed), $case);

            $refusal = ConstructionProbe::refusalFor('Academias', $short, $probed);
            self::assertStringNotContainsString('secret_tenant_dsn_canary', $refusal, $case);
            self::assertStringContainsString('App\\Plugins\\Academias\\Services\\TenantContextResolver', $refusal, $case);
        }
    }

    /**
     * Fatal errors, `exit(1)`, and OOM inside a registered service constructor or lazy factory MUST NOT
     * bypass the probe as `unjudged`: the shutdown fallback catches them fail-closed (and preserves
     * `shared_repositories` when also present).
     */
    public function testFatalExitAndOomInsideRegisteredServiceFailClosedAndPreserveSharedRepository(): void
    {
        $probe = new ConstructionProbe();
        $fatalPath = $this->root . '/src/Plugins/Academias/Services/FatalService.php';
        $cases = [
            'constructor exit(1)' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Academias\Services;

                final class FatalService
                {
                    public function __construct()
                    {
                        exit(1);
                    }
                }

                PHP,
            'constructor OOM' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Academias\Services;

                final class FatalService
                {
                    public function __construct()
                    {
                        ini_set('memory_limit', '16M');
                        $exhaust = str_repeat('x', 32 * 1024 * 1024);
                        unset($exhaust);
                    }
                }

                PHP,
            'incompatible interface fatal' => <<<'PHP'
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

                PHP,
        ];

        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\FatalService::class, \\App\\Plugins\\Academias\\Services\\FatalService::class);');
        foreach ($cases as $label => $code) {
            file_put_contents($fatalPath, $code);
            foreach (['App\\Plugins\\Academias\\Academias', 'App\\Plugins\\Academias\\Services\\FatalService'] as $target) {
                $probed = $probe->probe($this->root, $target);
                self::assertArrayNotHasKey('unjudged', $probed, "{$label} on {$target} must not degrade to unjudged");
                self::assertFalse($probed['built'] ?? null, "{$label} on {$target} must return built: false");
                self::assertSame('App\\Plugins\\Academias\\Services\\FatalService', $probed['service'] ?? null, "{$label} on {$target}");
                self::assertCount(1, $probed['service_failures'] ?? [], "{$label} on {$target}");
            }
        }

        // Throwing/exiting inside a lazy factory closure ALSO fails closed via shutdown fallback.
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\ZeroArgService::class, static function (): \\App\\Plugins\\Academias\\Services\\ZeroArgService { exit(1); });');
        $factoryExit = $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias');
        self::assertArrayNotHasKey('unjudged', $factoryExit);
        self::assertFalse($factoryExit['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\ZeroArgService', $factoryExit['service'] ?? null);

        // Fatal service + shared repository registration preserves BOTH shared_repositories and service_failures.
        file_put_contents($fatalPath, $cases['constructor exit(1)']);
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
     * Positive controls: valid already-built instances, valid lazy factory closures (0-arg and container-arg),
     * valid zero-arg class strings, valid per-entity repositories, unrouted unregistered classes, and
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

        // 1. Routeless plugin with valid entity repo + 0-arg bare class + lazy factory closure -> built: true.
        self::assertSame(
            ['routes' => [], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'),
        );

        // 2. Directly editing the validly registered service lands cleanly and reports registered service construction.
        $serviceLand = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'TenantContextResolver',
            'edits' => [['find' => "return 'default';", 'replace' => "return 'tenant-a';"]],
        ]);
        self::assertTrue($serviceLand['ok'], (string) ($serviceLand['error'] ?? ''));
        self::assertStringContainsString('construction (registered service builds through the container)', (string) $serviceLand['verified']);

        // 3. Directly editing the routeless plugin with valid services lands cleanly.
        $pluginLand = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Academias',
            'class' => 'Academias',
            'edits' => [[
                'find' => 'public function disable(): void {}',
                'replace' => "public function disable(): void\n    {\n        // clean\n    }",
            ]],
        ]);
        self::assertTrue($pluginLand['ok'], (string) ($pluginLand['error'] ?? ''));
        self::assertStringContainsString('construction (registered services build through the container)', (string) $pluginLand['verified']);

        // 4. Valid already-built instance and 0-arg lazy factory closure both pass too.
        $this->writeAcademiasPlugin(<<<'PHP'
            $this->container->registerService(\App\Plugins\Academias\Services\ZeroArgService::class, new \App\Plugins\Academias\Services\ZeroArgService());
                    $this->container->registerService(\App\Plugins\Academias\Services\TenantContextResolver::class, fn (): \App\Plugins\Academias\Services\TenantContextResolver => new \App\Plugins\Academias\Services\TenantContextResolver($this->container));
            PHP);
        self::assertSame(['routes' => [], 'built' => true], $probe->probe($this->root, 'App\\Plugins\\Academias\\Academias'));
        self::assertSame(
            ['routes' => [], 'built' => true, 'service' => 'App\\Plugins\\Academias\\Services\\TenantContextResolver'],
            $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\TenantContextResolver'),
        );

        // 5. Unrouted, unregistered class with throwing 0-arg constructor MUST NOT be probed or blocked!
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

        // 6. Unregistered & vetoed plugins remain unblocked even while another plugin in the SAME namespace has a broken service!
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

    /** Custom `DIContainerInterface` without `DIContainer` internals falls back cleanly without crashing. */
    public function testCustomContainerWithoutListingMethodFallsBackCleanly(): void
    {
        file_put_contents($this->root . '/src/Plugins/Other/MinimalContainer.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Other;

            use Milpa\Exceptions\ServiceNotFoundException;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Psr\Container\ContainerInterface;

            final class MinimalContainer implements DIContainerInterface
            {
                /** @var array<string, string|object> */
                private array $entries = [];

                public function getContainer(): ContainerInterface { return $this; }
                public function registerService(string $id, string|object $classOrInstance): void { $this->entries[$id] = $classOrInstance; }
                public function compileContainer(): void {}
                public function has(string $id): bool { return array_key_exists($id, $this->entries); }
                public function get(string $id): mixed
                {
                    if (!array_key_exists($id, $this->entries)) {
                        throw ServiceNotFoundException::forId($id);
                    }
                    $entry = $this->entries[$id];

                    return \is_string($entry) ? new $entry() : $entry;
                }
                public function resolve(string $className, bool $singleton = true): mixed { return new $className(); }
                public function tryGet(string $id): mixed { return $this->has($id) ? $this->get($id) : null; }
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\App\\Plugins\\Other\\MinimalContainer(), "
            . "'plugins' => [\\App\\Plugins\\Academias\\Academias::class]];\n");
        $this->writeAcademiasPlugin('$this->container->registerService(\\App\\Plugins\\Academias\\Services\\TenantContextResolver::class, \\App\\Plugins\\Academias\\Services\\TenantContextResolver::class);');

        $probe = new ConstructionProbe();
        $broken = $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\TenantContextResolver');
        self::assertFalse($broken['built'] ?? null);
        self::assertSame('App\\Plugins\\Academias\\Services\\TenantContextResolver', $broken['service'] ?? null);
        self::assertSame([['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']], $broken['unresolvable'] ?? null);

        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Academias\\Services\\ZeroArgService'));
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
        self::assertStringContainsString('$container->registerService() accepts an already-built instance OR a lazy factory closure', $pluginMsg);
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

    /** A routed plugin whose routed controller builds cleanly STILL fails closed when it registers a broken service. */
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

    private function pluginFile(): string
    {
        return $this->root . '/src/Plugins/Academias/Academias.php';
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
