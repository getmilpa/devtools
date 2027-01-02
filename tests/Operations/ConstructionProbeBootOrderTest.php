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
 * Booted domain plugins are probed for boot-order independence by re-booting a fresh kernel with the
 * target plugin placed ahead of earlier non-framework app sibling plugins (getmilpa/framework#309).
 *
 * @guards that eager `$container->get(...)` lookups for sibling plugin services inside `boot()` are
 *         caught fail-closed while lazy factory closures, declared metadata dependencies, and
 *         core/starter plugins remain unaffected with zero lazy-factory execution
 *
 * @refuses to let a plugin land when moving it ahead of earlier app sibling plugins crashes its own
 *          `boot()` with a missing container service lookup
 *
 * @subject-in milpa/devtools
 */
final class ConstructionProbeBootOrderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-boot-order-' . bin2hex(random_bytes(6));
        foreach ([
            'vendor',
            'config',
            'src/Plugins/Organizations/Entities',
            'src/Plugins/Organizations/Services',
            'src/Plugins/Panel/Controllers',
            'src/Plugins/Panel/Services',
        ] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }

        $package = \dirname(__DIR__, 2);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export($package . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\n\nreturn ['app' => ['debug' => false]];\n");

        $this->writeOrganizationFixtures();
        $this->writePanelFixtures('');
        $this->writeBoot([
            '\\App\\Plugins\\Organizations\\Organizations::class',
            '\\App\\Plugins\\Panel\\Panel::class',
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * Positive control: a domain plugin eagerly calling `$container->get(Organization::class . 'Repository')`
     * inside `boot()` passes normal boot order but fails closed with `boot_order_failure` on both
     * `ConstructionProbe` and `EditHandler`/`ImplementHandler` — for both routed and routeless plugins.
     */
    public function testEagerSiblingRepositoryLookupInBootIsRefusedOnRoutedAndRoutelessPlugins(): void
    {
        $eagerBoot = <<<'PHP'
            $repo = $this->container->get(\App\Plugins\Organizations\Entities\Organization::class . 'Repository');
                    $this->container->registerService(\App\Plugins\Panel\Services\PanelData::class, new \App\Plugins\Panel\Services\PanelData($repo));
            PHP;

        // 1. EditHandler refuses introducing eager sibling lookup in a routed plugin and restores live bytes.
        $before = (string) file_get_contents($this->panelPluginFile());
        $edited = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Panel',
            'class' => 'Panel',
            'edits' => [[
                'find' => "public function boot(): void\n    {\n        \n    }",
                'replace' => "public function boot(): void\n    {\n        {$eagerBoot}\n    }",
            ]],
        ]);

        self::assertFalse($edited['ok'], 'eager sibling $container->get() in boot() must be refused');
        self::assertSame('container', $edited['diagnostic']['phase'] ?? null);
        self::assertTrue($edited['diagnostic']['rolled_back'] ?? false);
        self::assertSame(['GET /panel'], $edited['diagnostic']['result']['routes'] ?? null);
        self::assertSame([
            'plugin' => 'App\\Plugins\\Panel\\Panel',
            'service' => 'App\\Plugins\\Organizations\\Entities\\OrganizationRepository',
            'error' => 'plugin boot failed when booted before earlier sibling plugins',
        ], $edited['diagnostic']['result']['boot_order_failure'] ?? null);
        $error = (string) $edited['error'];
        self::assertStringContainsString('App\\Plugins\\Panel\\Panel', $error);
        self::assertStringContainsString('App\\Plugins\\Organizations\\Entities\\OrganizationRepository', $error);
        self::assertStringContainsString(
            'resolve sibling plugin services lazily inside a container factory closure or route/operation handler instead of calling $container->get() eagerly in boot()',
            $error,
        );
        self::assertStringContainsString('#[PluginMetadata]', $error);
        self::assertSame($before, (string) file_get_contents($this->panelPluginFile()));

        // 2. Direct ConstructionProbe check on the routed plugin preserves route identities (O2).
        $this->writePanelPlugin($eagerBoot, routed: true);
        $routedProbe = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($routedProbe['built'] ?? null);
        self::assertSame(['GET /panel'], $routedProbe['routes'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Entities\\OrganizationRepository', $routedProbe['boot_order_failure']['service'] ?? null);

        // 3. Routeless plugin with eager boot is also caught (even with zero routes and zero bare class-string defs).
        $this->writePanelPlugin($eagerBoot, routed: false);
        $routelessProbe = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($routelessProbe['built'] ?? null);
        self::assertSame('App\\Plugins\\Panel\\Panel', $routelessProbe['boot_order_failure']['plugin'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Entities\\OrganizationRepository', $routelessProbe['boot_order_failure']['service'] ?? null);
    }

    /**
     * Positive control: eager `$container->get(...)` for a sibling interface, a concrete sibling service
     * requiring constructor arguments, or via a helper method called from `boot()` are all caught.
     */
    public function testEagerSiblingInterfaceConcreteServiceAndHelperCalledFromBootAreRefused(): void
    {
        $probe = new ConstructionProbe();

        // 1. Sibling interface lookup via private helper called from boot().
        $this->writePanelPlugin('$this->wireEagerInterface();', routed: false, extraMethods: <<<'PHP'
            private function wireEagerInterface(): void
                {
                    $this->container->get(\App\Plugins\Organizations\Services\DirectoryPort::class);
                }
            PHP);
        $ifaceProbe = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($ifaceProbe['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryPort', $ifaceProbe['boot_order_failure']['service'] ?? null);

        // 2. Concrete sibling service needing constructor args (ContainerResolutionException when Organizations has not booted yet).
        $this->writePanelPlugin('$this->container->get(\App\Plugins\Organizations\Services\DirectoryClient::class);', routed: false);
        $concreteProbe = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($concreteProbe['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryClient', $concreteProbe['boot_order_failure']['service'] ?? null);
    }

    /**
     * Negative controls: lazy factory closures pass cleanly and are NEVER executed during normal or
     * reordered boots — even when a lazy factory would throw and write a sentinel file if invoked.
     */
    public function testLazyFactoryClosurePassesAndIsNeverInvokedDuringBootOrderProbe(): void
    {
        $sentinel = $this->root . '/lazy-factory-ran.txt';
        $orgSentinel = $this->root . '/org-lazy-ran.txt';
        $this->writeOrganizationsPlugin(
            '$this->container->registerService(\\App\\Plugins\\Organizations\\Services\\SentinelPort::class, '
            . 'static function () use (&$sentinel): object { file_put_contents(' . var_export($orgSentinel, true) . ", 'ran'); throw new \\RuntimeException('org factory must never execute'); });",
        );

        $lazyBoot = '$this->container->registerService(\\App\\Plugins\\Panel\\Services\\PanelData::class, '
            . 'fn (\\Milpa\\Interfaces\\Di\\DIContainerInterface $c): \\App\\Plugins\\Panel\\Services\\PanelData => '
            . 'new \\App\\Plugins\\Panel\\Services\\PanelData($c->get(\\App\\Plugins\\Organizations\\Entities\\Organization::class . \'Repository\')));'
            . "\n        "
            . '$this->container->registerService(\\App\\Plugins\\Panel\\Services\\BoomService::class, '
            . 'static function (): \\App\\Plugins\\Panel\\Services\\BoomService { file_put_contents(' . var_export($sentinel, true) . ", 'ran'); throw new \\RuntimeException('panel factory must never execute'); });";

        // 1. Routeless plugin with lazy factories passes without executing either factory.
        $this->writePanelPlugin($lazyBoot, routed: false);
        $probe = new ConstructionProbe();
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));
        self::assertFileDoesNotExist($sentinel, 'panel lazy factory must never execute during boot-order probe');
        self::assertFileDoesNotExist($orgSentinel, 'sibling lazy factory must never execute during boot-order probe');

        // 2. Routed plugin landing via ImplementHandler passes cleanly with PanelData lazy factory (BoomService still never runs).
        $routedContent = $this->panelPluginSource($lazyBoot, routed: true);
        $landed = (new ImplementHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Panel',
            'class' => 'Panel',
            'content' => $routedContent,
        ]);
        self::assertTrue($landed['ok'], (string) ($landed['error'] ?? ''));
        self::assertFileDoesNotExist($sentinel, 'unused lazy factory must remain uninvoked even on routed plugin');
        self::assertFileDoesNotExist($orgSentinel);
    }

    /**
     * Negative controls: core (`Milpa\*`) plugins and `HelloPlugin` stay ahead of domain plugins,
     * a plugin with no earlier domain siblings passes, and formally declared `#[PluginMetadata(requires: ...)]`
     * dependencies are respected by `GraphResolver`.
     */
    public function testCorePluginsHelloPluginNoEarlierSiblingsAndDeclaredRequiresPassCleanly(): void
    {
        mkdir($this->root . '/src/Plugins/HelloPlugin', 0o775, true);
        mkdir($this->root . '/vendor/milpa/stub-core/src', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n"
            . "\$loader->addPsr4('Milpa\\\\StubCore\\\\', __DIR__ . '/milpa/stub-core/src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/vendor/milpa/stub-core/src/CoreToken.php', "<?php\ndeclare(strict_types=1);\nnamespace Milpa\\StubCore;\ninterface CoreToken {}\n");
        file_put_contents($this->root . '/vendor/milpa/stub-core/src/CorePlugin.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Milpa\StubCore;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'StubCore', type: 'System')]
            final class CorePlugin implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(CoreToken::class, new class () implements CoreToken {});
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/HelloPlugin/HelloPlugin.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\HelloPlugin;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'HelloPlugin', type: 'Web')]
            final class HelloPlugin implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public static function designPrefix(): string { return '/design'; }
                public function boot(): void
                {
                    $this->container->registerService('hello.design.config', new \stdClass());
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. Panel reads CoreToken (from Milpa\StubCore\CorePlugin), HelloPlugin::designPrefix(), and HelloPlugin's container service with NO earlier domain siblings -> passes.
        $this->writeBoot([
            '\\Milpa\\StubCore\\CorePlugin::class',
            '\\App\\Plugins\\HelloPlugin\\HelloPlugin::class',
            '\\App\\Plugins\\Panel\\Panel::class',
        ]);
        $this->writePanelPlugin(
            '$this->container->get(\\Milpa\\StubCore\\CoreToken::class); $this->container->get(\'hello.design.config\'); $prefix = \\App\\Plugins\\HelloPlugin\\HelloPlugin::designPrefix();',
            routed: true,
        );
        self::assertSame(['routes' => ['GET /panel'], 'built' => true], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));

        // 2. With Organizations inserted between HelloPlugin and Panel, HelloPlugin stays ahead so reading HelloPlugin's container service STILL passes.
        $this->writeBoot([
            '\\Milpa\\StubCore\\CorePlugin::class',
            '\\App\\Plugins\\HelloPlugin\\HelloPlugin::class',
            '\\App\\Plugins\\Organizations\\Organizations::class',
            '\\App\\Plugins\\Panel\\Panel::class',
        ]);
        self::assertSame(['routes' => ['GET /panel'], 'built' => true], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));

        // 3. Formally declaring `requires` in #[PluginMetadata] lets GraphResolver guarantee boot order -> passes.
        $this->writeOrganizationsPlugin('', provides: "['org.directory']");
        $this->writePanelPlugin(
            '$this->container->get(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class);',
            routed: false,
            requires: "['org.directory']",
        );
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));
    }

    /**
     * Negative control: when an unrelated sibling plugin fails during the reordered boot, the target
     * plugin is NOT falsely blamed for a boot-order failure.
     */
    public function testUnrelatedSiblingThrowingDuringReorderedBootDoesNotFalsePositive(): void
    {
        mkdir($this->root . '/src/Plugins/Fragile', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/Fragile/Fragile.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Fragile;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Fragile', type: 'Service')]
            final class Fragile implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    if ($this->container->has('panel.marker')) {
                        // Simulate an unrelated sibling throwing NotFoundException when Panel ran earlier.
                        $this->container->get('fragile.unrelated.missing');
                    }
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        $this->writePanelPlugin('$this->container->registerService(\'panel.marker\', new \stdClass());', routed: true);
        $this->writeBoot([
            '\\App\\Plugins\\Organizations\\Organizations::class',
            '\\App\\Plugins\\Fragile\\Fragile::class',
            '\\App\\Plugins\\Panel\\Panel::class',
        ]);

        self::assertSame(
            ['routes' => ['GET /panel'], 'built' => true],
            (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Panel\\Panel'),
        );
    }

    /**
     * AppKernel safety: host defaults registered by `AppKernel::boot()` never trigger a false positive,
     * while eager sibling plugin lookups in the same `AppKernel` house are still caught.
     */
    public function testAppKernelHostDefaultsNeverFalsePositiveWhileSiblingLookupsStillFailClosed(): void
    {
        mkdir($this->root . '/vendor/milpa/app-runtime/src/Support', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n"
            . "\$loader->addPsr4('Milpa\\\\AppRuntime\\\\', __DIR__ . '/milpa/app-runtime/src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/HostDefaultPort.php', "<?php\ndeclare(strict_types=1);\nnamespace Milpa\\AppRuntime\\Support;\ninterface HostDefaultPort {}\n");
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/AppKernel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Milpa\AppRuntime\Support;

            final class AppKernel
            {
                public static function boot(string $root): \Milpa\Runtime\Kernel
                {
                    $boot = require $root . '/config/boot.php';
                    $boot['container']->registerService(HostDefaultPort::class, new class () implements HostDefaultPort {});

                    return \Milpa\Runtime\Kernel::boot([
                        'root' => $root,
                        'plugins' => $boot['plugins'],
                        'config' => [],
                        'container' => $boot['container'],
                    ]);
                }
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. Eager lookup of AppKernel's own HostDefaultPort -> must NOT false-positive.
        $this->writePanelPlugin('$this->container->get(\\Milpa\\AppRuntime\\Support\\HostDefaultPort::class);', routed: false);
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));

        // 2. Eager lookup of Organizations's OrganizationRepository in the same AppKernel house -> caught!
        $this->writePanelPlugin('$this->container->get(\\App\\Plugins\\Organizations\\Entities\\Organization::class . \'Repository\');', routed: false);
        $caught = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($caught['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Entities\\OrganizationRepository', $caught['boot_order_failure']['service'] ?? null);
    }

    /**
     * Public-reason hygiene: a custom PSR-11 NotFoundExceptionInterface carrying secret text never leaks
     * raw exception bytes into the probe payload or formatted refusal.
     */
    public function testCustomNotFoundExceptionMessageNeverLeaksSecretText(): void
    {
        mkdir($this->root . '/src/Shared', 0o775, true);
        file_put_contents($this->root . '/src/Shared/LeakyNotFound.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Shared;

            use Psr\Container\NotFoundExceptionInterface;

            final class LeakyNotFound extends \RuntimeException implements NotFoundExceptionInterface {}

            PHP);
        file_put_contents($this->root . '/src/Shared/SecretThrowingContainer.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Shared;

            use Milpa\Container\DIContainer;

            final class SecretThrowingContainer extends DIContainer
            {
                public function get(string $id): mixed
                {
                    if (!$this->has($id) && str_contains($id, 'OrganizationRepository')) {
                        throw new LeakyNotFound('CANARY_SECRET_TOKEN_XYZ');
                    }

                    return parent::get($id);
                }
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\App\\Shared\\SecretThrowingContainer(), "
            . "'plugins' => [\\App\\Plugins\\Organizations\\Organizations::class, \\App\\Plugins\\Panel\\Panel::class]];\n");
        $this->writePanelPlugin('$this->container->get(\\App\\Plugins\\Organizations\\Entities\\Organization::class . \'Repository\');', routed: false);

        $probed = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($probed['built'] ?? null);
        self::assertStringNotContainsString('CANARY_SECRET_TOKEN_XYZ', json_encode($probed, \JSON_THROW_ON_ERROR));
        $refusal = ConstructionProbe::refusalFor('Panel', 'Panel', $probed);
        self::assertStringNotContainsString('CANARY_SECRET_TOKEN_XYZ', $refusal);
        self::assertStringContainsString('resolve sibling plugin services lazily', $refusal);
    }

    /**
     * Unit coverage for `ConstructionProbe::bootOrderRefusal()` and `ContainerRefusal::refusalFor()`
     * standalone (known + unknown service IDs) and combined with controller/service/shared-repo failures.
     */
    public function testBootOrderRefusalFormattingStandaloneAndCombined(): void
    {
        $failure = [
            'plugin' => 'App\\Plugins\\Panel\\Panel',
            'service' => 'App\\Plugins\\Organizations\\Entities\\OrganizationRepository',
            'error' => 'plugin boot failed when booted before earlier sibling plugins',
        ];

        $standalone = ConstructionProbe::bootOrderRefusal('Panel', $failure);
        self::assertStringStartsWith('refused: «App\\Plugins\\Panel\\Panel» depends on plugin boot order', $standalone);
        self::assertStringContainsString('Panel::boot() failed to resolve «App\\Plugins\\Organizations\\Entities\\OrganizationRepository»', $standalone);
        self::assertStringContainsString('resolve sibling plugin services lazily inside a container factory closure or route/operation handler instead of calling $container->get() eagerly in boot()', $standalone);
        self::assertStringContainsString('provides`/`requires` in #[PluginMetadata]', $standalone);

        $unknownService = ConstructionProbe::bootOrderRefusal('Panel', [
            'plugin' => '',
            'service' => '',
            'error' => 'plugin boot failed when booted before earlier sibling plugins',
        ]);
        self::assertStringContainsString('«Panel» depends on plugin boot order', $unknownService);
        self::assertStringContainsString('failed to resolve a sibling plugin service', $unknownService);
        self::assertStringContainsString('$c->get(SiblingService::class)', $unknownService);

        $combined = ConstructionProbe::refusalFor('Panel', 'Panel', [
            'routes' => ['GET /panel'],
            'built' => false,
            'error' => 'controller construction failed',
            'unresolvable' => [],
            'failures' => [[
                'controller' => 'App\\Plugins\\Panel\\Controllers\\PanelController',
                'routes' => ['GET /panel'],
                'error' => 'controller construction failed',
                'unresolvable' => [],
            ]],
            'boot_order_failure' => $failure,
        ]);
        self::assertStringContainsString('broke construction of its routed controller(s)', $combined);
        self::assertStringContainsString('Additional plugin boot-order failure observed:', $combined);
        self::assertStringContainsString('App\\Plugins\\Organizations\\Entities\\OrganizationRepository', $combined);
    }

    /**
     * Isolation guard: `require` of helper files declaring global functions inside target `boot()`,
     * sibling `boot()`, and `config/boot.php`, plus `exit(1)` during a second boot, never redeclare
     * functions, never turn a healthy plugin into `unjudged`, and never wipe out first-boot refusals.
     */
    public function testIsolatedWorkerHandlesNonGuardedRequireHelpersAndSecondBootExit(): void
    {
        file_put_contents($this->root . '/config/boot_helpers.php', "<?php\ndeclare(strict_types=1);\nfunction boot_config_helper_fn(): string { return 'boot'; }\n");
        file_put_contents($this->root . '/src/Plugins/Organizations/org_helpers.php', "<?php\ndeclare(strict_types=1);\nfunction org_boot_helper_fn(): string { return 'org'; }\n");
        file_put_contents($this->root . '/src/Plugins/Panel/panel_helpers.php', "<?php\ndeclare(strict_types=1);\nfunction panel_boot_helper_fn(): string { return 'panel'; }\n");

        // config/boot.php requires boot_helpers.php AND sets local $container/$plugins/$config variables.
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
            <?php

            require __DIR__ . '/boot_helpers.php';
            $config = ['shadow' => boot_config_helper_fn()];
            $container = new \Milpa\Container\DIContainer();
            $plugins = [\App\Plugins\Organizations\Organizations::class, \App\Plugins\Panel\Panel::class];

            return ['container' => $container, 'plugins' => $plugins];

            PHP);
        $this->writeOrganizationsPlugin("require __DIR__ . '/org_helpers.php'; \$_ = org_boot_helper_fn();");

        // 1. Healthy routed plugin requiring panel_helpers.php in boot() stays built: true.
        $this->writePanelPlugin("require __DIR__ . '/panel_helpers.php'; \$_ = panel_boot_helper_fn();", routed: true);
        $probe = new ConstructionProbe();
        self::assertSame(
            ['routes' => ['GET /panel'], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'),
            'non-guarded require helpers in target/sibling/config must stay built: true in isolated worker',
        );

        // 2. Broken bare class-string service alongside require helpers MUST still fail closed (built: false), not unjudged.
        $before = (string) file_get_contents($this->panelPluginFile());
        $brokenEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Panel',
            'class' => 'Panel',
            'edits' => [[
                'find' => '$_ = panel_boot_helper_fn();',
                'replace' => "\$_ = panel_boot_helper_fn();\n        \$this->container->registerService(\\App\\Plugins\\Panel\\Services\\PanelData::class, \\App\\Plugins\\Panel\\Services\\PanelData::class);",
            ]],
        ]);
        self::assertFalse($brokenEdit['ok'], 'broken bare class-string service with require helpers must still be refused');
        self::assertSame('container', $brokenEdit['diagnostic']['phase'] ?? null);
        self::assertSame('App\\Plugins\\Panel\\Services\\PanelData', $brokenEdit['diagnostic']['result']['service'] ?? null);
        self::assertSame($before, (string) file_get_contents($this->panelPluginFile()));

        // 3. exit(1) on second boot never erases first-boot healthy or broken verdicts.
        $marker = $this->root . '/second-boot-exit.flag';
        $exitOnSecondBoot = 'if (is_file(' . var_export($marker, true) . ')) { exit(1); } file_put_contents(' . var_export($marker, true) . ", '1');";

        $this->writePanelPlugin($exitOnSecondBoot, routed: true);
        self::assertSame(
            ['routes' => ['GET /panel'], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'),
            'exit(1) during second boot must preserve first-boot built: true',
        );

        @unlink($marker);
        $this->writePanelPlugin(
            $exitOnSecondBoot . "\n        "
            . '$this->container->registerService(\\App\\Plugins\\Panel\\Services\\PanelData::class, \\App\\Plugins\\Panel\\Services\\PanelData::class);',
            routed: true,
        );
        $brokenWithExit = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($brokenWithExit['built'] ?? null, 'exit(1) during second boot must preserve first-boot service failure');
        self::assertSame('App\\Plugins\\Panel\\Services\\PanelData', $brokenWithExit['service'] ?? null);
    }

    /**
     * PSR-17 CapabilityDefaults, ToolRegistryInterface, and same-service control veto:
     * `boot()` calling ResponseFactoryInterface or ToolRegistryInterface alongside a sibling service
     * (in either order) is caught as `boot_order_failure`, and a different missing host default in the
     * original-order control never silences a real sibling failure.
     */
    public function testBootReadingPsr17AndToolRegistryAlongsideSiblingStillFailsClosed(): void
    {
        mkdir($this->root . '/vendor/milpa/app-runtime/src/Support', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n"
            . "\$loader->addPsr4('Milpa\\\\AppRuntime\\\\', __DIR__ . '/milpa/app-runtime/src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/HostExtraPort.php', "<?php\ndeclare(strict_types=1);\nnamespace Milpa\\AppRuntime\\Support;\ninterface HostExtraPort {}\n");
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/CapabilityDefaults.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Milpa\AppRuntime\Support;

            use Milpa\Interfaces\Di\DIContainerInterface;
            use Nyholm\Psr7\Factory\Psr17Factory;
            use Psr\Http\Message\ResponseFactoryInterface;

            final class CapabilityDefaults
            {
                public static function beforePlugins(DIContainerInterface $container): void
                {
                    if (!$container->has(ResponseFactoryInterface::class)) {
                        $container->registerService(ResponseFactoryInterface::class, new Psr17Factory());
                    }
                }
            }

            PHP);
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/AppKernel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Milpa\AppRuntime\Support;

            use Milpa\Interfaces\Tooling\ToolRegistryInterface;
            use Milpa\ToolRuntime\ToolRegistry;
            use Psr\Log\NullLogger;

            final class AppKernel
            {
                public static function boot(string $root): \Milpa\Runtime\Kernel
                {
                    $boot = require $root . '/config/boot.php';
                    CapabilityDefaults::beforePlugins($boot['container']);
                    $registry = new ToolRegistry(new NullLogger());
                    $boot['container']->registerService(ToolRegistry::class, $registry);
                    $boot['container']->registerService(ToolRegistryInterface::class, $registry);
                    $boot['container']->registerService(HostExtraPort::class, new class () implements HostExtraPort {});

                    return \Milpa\Runtime\Kernel::boot([
                        'root' => $root,
                        'plugins' => $boot['plugins'],
                        'config' => [],
                        'container' => $boot['container'],
                    ]);
                }
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. ResponseFactoryInterface FIRST, then sibling DirectoryPort -> caught.
        $this->writePanelPlugin(
            '$this->container->get(\\Psr\\Http\\Message\\ResponseFactoryInterface::class);'
            . "\n        "
            . '$this->container->get(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class);',
            routed: true,
        );
        $psrFirst = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($psrFirst['built'] ?? null);
        self::assertSame(['GET /panel'], $psrFirst['routes'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryPort', $psrFirst['boot_order_failure']['service'] ?? null);

        // 2. Sibling DirectoryPort FIRST, then ResponseFactoryInterface -> caught.
        $this->writePanelPlugin(
            '$this->container->get(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class);'
            . "\n        "
            . '$this->container->get(\\Psr\\Http\\Message\\ResponseFactoryInterface::class);',
            routed: true,
        );
        $siblingFirst = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($siblingFirst['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryPort', $siblingFirst['boot_order_failure']['service'] ?? null);

        // 3. ToolRegistryInterface FIRST, then sibling DirectoryPort -> caught.
        $this->writePanelPlugin(
            '$this->container->get(\\Milpa\\Interfaces\\Tooling\\ToolRegistryInterface::class);'
            . "\n        "
            . '$this->container->get(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class);',
            routed: true,
        );
        $toolFirst = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($toolFirst['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryPort', $toolFirst['boot_order_failure']['service'] ?? null);

        // 4. Sibling DirectoryPort FIRST, then AppKernel-only HostExtraPort -> original-order control fails on
        //    a DIFFERENT service (HostExtraPort), so DirectoryPort is NOT silenced.
        $this->writePanelPlugin(
            '$this->container->get(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class);'
            . "\n        "
            . '$this->container->get(\\Milpa\\AppRuntime\\Support\\HostExtraPort::class);',
            routed: false,
        );
        $differentControlService = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($differentControlService['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryPort', $differentControlService['boot_order_failure']['service'] ?? null);
    }

    /**
     * Trusted exception origin, ContainerInterface-only trace fallback, and strict service-ID sanitizer:
     * untrusted app exceptions mimicking container message format, direct app calls to ServiceNotFoundException::forId(),
     * non-container helper `get()` frames, and unsafe service IDs never leak secrets into `service`.
     */
    public function testUntrustedExceptionsNonContainerGetFramesAndUnsafeServiceIdsNeverLeak(): void
    {
        mkdir($this->root . '/src/Shared', 0o775, true);
        file_put_contents($this->root . '/src/Shared/AppSpoofNotFound.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Shared;

            use Psr\Container\NotFoundExceptionInterface;

            final class AppSpoofNotFound extends \RuntimeException implements NotFoundExceptionInterface {}

            PHP);
        file_put_contents($this->root . '/src/Shared/FakeLookupHelper.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Shared;

            final class FakeLookupHelper
            {
                public static function get(string $secretArg): never
                {
                    throw new AppSpoofNotFound('Service "FAKE-tenant-acme/FAKE-PASSWORD-hunter2" is not registered in the container.');
                }
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. Custom app exception mimicking container wording AND non-container FakeLookupHelper::get('FAKE-HELPER-ARG') -> completely redacted.
        $this->writePanelPlugin(
            'if (!$this->container->has(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class)) { \\App\\Shared\\FakeLookupHelper::get(\'FAKE-HELPER-ARG\'); }',
            routed: false,
        );
        $spoofed = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($spoofed['built'] ?? null);
        self::assertSame('', $spoofed['boot_order_failure']['service'] ?? null);
        $spoofJson = json_encode($spoofed, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('FAKE-tenant-acme', $spoofJson);
        self::assertStringNotContainsString('FAKE-PASSWORD-hunter2', $spoofJson);
        self::assertStringNotContainsString('FAKE-HELPER-ARG', $spoofJson);

        // 2. Direct app call to ServiceNotFoundException::forId('FAKE-DIRECT-SECRET') -> untrusted call site, never parsed.
        $this->writePanelPlugin(
            'if (!$this->container->has(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class)) { throw \\Milpa\\Exceptions\\ServiceNotFoundException::forId(\'FAKE-DIRECT-SECRET\'); }',
            routed: false,
        );
        $directForId = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($directForId['built'] ?? null);
        self::assertSame('', $directForId['boot_order_failure']['service'] ?? null);
        self::assertStringNotContainsString('FAKE-DIRECT-SECRET', json_encode($directForId, \JSON_THROW_ON_ERROR));

        // 3. Trusted DIContainer lookup of an unsafe/overlong service ID -> sanitizer drops it to '' cleanly.
        $unsafeId = 'tenant/secret with spaces';
        $overlongId = str_repeat('A', 260);
        $this->writeOrganizationsPlugin(
            '$this->container->registerService(' . var_export($unsafeId, true) . ', new \\stdClass());'
            . "\n        "
            . '$this->container->registerService(' . var_export($overlongId, true) . ', new \\stdClass());',
        );
        foreach ([$unsafeId, $overlongId] as $badId) {
            $this->writePanelPlugin('$this->container->get(' . var_export($badId, true) . ');', routed: false);
            $sanitized = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
            self::assertFalse($sanitized['built'] ?? null);
            self::assertSame('', $sanitized['boot_order_failure']['service'] ?? null);
            self::assertStringNotContainsString($badId, json_encode($sanitized, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Mutant-killing controls:
     * 1. Under AppKernel when original-order manual control exits as `other` (sibling route requires AppKernel default),
     *    origin verification vetoes AppKernel-owned services and confirms sibling-owned services.
     * 2. A non-container `\RuntimeException` in target `boot()` never produces a `boot_order_failure`.
     */
    public function testAppKernelOriginVetoAndNonContainerRuntimeExceptionControls(): void
    {
        $probe = new ConstructionProbe();

        // Non-NotFoundExceptionInterface \RuntimeException in target boot() must NOT produce boot_order_failure.
        $this->writePanelPlugin(
            'if (!$this->container->has(\\App\\Plugins\\Organizations\\Services\\DirectoryPort::class)) { throw new \\RuntimeException(\'order-sensitive non-container error\'); }',
            routed: true,
        );
        self::assertSame(
            ['routes' => ['GET /panel'], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'),
        );

        // AppKernel house where earlier sibling StrictRoutes throws LogicException in routes() without AppKernel default
        // (forcing original-order manual control into status='other' so $confirmAppKernelSiblingOrigin decides).
        mkdir($this->root . '/vendor/milpa/app-runtime/src/Support', 0o775, true);
        mkdir($this->root . '/src/Plugins/StrictRoutes', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n"
            . "\$loader->addPsr4('Milpa\\\\AppRuntime\\\\', __DIR__ . '/milpa/app-runtime/src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/KernelOnlyPort.php', "<?php\ndeclare(strict_types=1);\nnamespace Milpa\\AppRuntime\\Support;\ninterface KernelOnlyPort {}\n");
        file_put_contents($this->root . '/vendor/milpa/app-runtime/src/Support/AppKernel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Milpa\AppRuntime\Support;

            final class AppKernel
            {
                public static function boot(string $root): \Milpa\Runtime\Kernel
                {
                    $boot = require $root . '/config/boot.php';
                    $boot['container']->registerService(KernelOnlyPort::class, new class () implements KernelOnlyPort {});

                    return \Milpa\Runtime\Kernel::boot([
                        'root' => $root,
                        'plugins' => $boot['plugins'],
                        'config' => [],
                        'container' => $boot['container'],
                    ]);
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/StrictRoutes/StrictRoutes.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\StrictRoutes;

            use Milpa\AppRuntime\Support\KernelOnlyPort;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'StrictRoutes', type: 'Web')]
            final class StrictRoutes implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<\Milpa\Http\Routing\Route> */
                public function routes(): array
                {
                    if (!$this->container->has(KernelOnlyPort::class)) {
                        throw new \LogicException('routes require AppKernel default');
                    }

                    return [];
                }
            }

            PHP);
        $this->writeBoot([
            '\\App\\Plugins\\StrictRoutes\\StrictRoutes::class',
            '\\App\\Plugins\\Organizations\\Organizations::class',
            '\\App\\Plugins\\Panel\\Panel::class',
        ]);

        // 1. Veto side: Panel reads KernelOnlyPort (owned by AppKernel, not any sibling) -> control exits 'other', origin check VETOES.
        $this->writePanelPlugin('$this->container->get(\\Milpa\\AppRuntime\\Support\\KernelOnlyPort::class);', routed: false);
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));

        // 2. Confirm side: Panel reads OrganizationRepository (owned by Organizations) -> control exits 'other', origin check CONFIRMS.
        $this->writePanelPlugin('$this->container->get(\\App\\Plugins\\Organizations\\Entities\\Organization::class . \'Repository\');', routed: false);
        $confirmed = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($confirmed['built'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Entities\\OrganizationRepository', $confirmed['boot_order_failure']['service'] ?? null);
    }

    /**
     * Native PHP config values (`Closure`, backed `enum`) are loaded directly in-process inside the
     * boot-order worker instead of round-tripping through JSON over IPC: healthy plugins see exact
     * PHP types, and broken plugins depending on typed config before a sibling lookup stay caught.
     */
    public function testWorkerPreservesNativePhpClosuresAndEnumsFromConfig(): void
    {
        file_put_contents($this->root . '/src/Plugins/Panel/Services/DisplayMode.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel\Services;

            enum DisplayMode: string
            {
                case Compact = 'compact';
            }

            PHP);
        file_put_contents($this->root . '/config/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'panel' => [
                    'formatter' => static fn (string $value): string => strtoupper($value),
                    'mode' => \App\Plugins\Panel\Services\DisplayMode::Compact,
                ],
            ];

            PHP);

        $probe = new ConstructionProbe();

        // 1. Healthy plugin: falls back to sibling DirectoryPort ONLY if config Closure/enum was corrupted.
        $this->writePanelPlugin(<<<'PHP'
            $cfg = $this->container->get(\Milpa\Runtime\Config::class);
                    $formatter = $cfg->get('panel.formatter');
                    $mode = $cfg->get('panel.mode');
                    if (!$formatter instanceof \Closure || !$mode instanceof \App\Plugins\Panel\Services\DisplayMode) {
                        $this->container->get(\App\Plugins\Organizations\Services\DirectoryPort::class);
                    }
            PHP, routed: true);
        self::assertSame(
            ['routes' => ['GET /panel'], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'),
            'worker must load native PHP Closure and enum values directly from config/app.php',
        );

        // 2. Broken plugin: asserts typed Closure and enum first, then eagerly fetches sibling DirectoryPort -> caught.
        $this->writePanelPlugin(<<<'PHP'
            $cfg = $this->container->get(\Milpa\Runtime\Config::class);
                    $formatter = $cfg->get('panel.formatter');
                    $mode = $cfg->get('panel.mode');
                    if (!$formatter instanceof \Closure || !$mode instanceof \App\Plugins\Panel\Services\DisplayMode) {
                        throw new \LogicException('typed config missing');
                    }
                    $this->container->get(\App\Plugins\Organizations\Services\DirectoryPort::class);
            PHP, routed: true);
        $broken = $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($broken['built'] ?? null);
        self::assertSame(['GET /panel'], $broken['routes'] ?? null);
        self::assertSame('App\\Plugins\\Organizations\\Services\\DirectoryPort', $broken['boot_order_failure']['service'] ?? null);
    }

    /** @param list<string> $plugins */
    private function writeBoot(array $plugins): void
    {
        file_put_contents(
            $this->root . '/config/boot.php',
            "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [" . implode(', ', $plugins) . "]];\n",
        );
    }

    private function writeOrganizationFixtures(): void
    {
        file_put_contents($this->root . '/src/Plugins/Organizations/Entities/Organization.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Organizations\Entities;

            use Milpa\Data\EntityInterface;

            final readonly class Organization implements EntityInterface
            {
                public function __construct(public int|string|null $id, public string $name) {}
                public function id(): int|string|null { return $this->id; }
                public function toArray(): array { return ['id' => $this->id, 'name' => $this->name]; }
                public static function fromArray(array $row): static { return new self($row['id'] ?? null, (string) ($row['name'] ?? '')); }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Organizations/Services/DirectoryPort.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Organizations\Services;

            interface DirectoryPort
            {
                public function label(): string;
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Organizations/Services/DirectoryClient.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Organizations\Services;

            final class DirectoryClient implements DirectoryPort
            {
                public function __construct(private readonly string $label) {}
                public function label(): string { return $this->label; }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Organizations/Services/SentinelPort.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Organizations\Services;

            interface SentinelPort {}

            PHP);
        $this->writeOrganizationsPlugin('');
    }

    private function writeOrganizationsPlugin(string $extraBoot, string $provides = '[]'): void
    {
        file_put_contents($this->root . '/src/Plugins/Organizations/Organizations.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Organizations;

            use App\\Plugins\\Organizations\\Entities\\Organization;
            use App\\Plugins\\Organizations\\Services\\DirectoryClient;
            use App\\Plugins\\Organizations\\Services\\DirectoryPort;
            use Milpa\\Attributes\\PluginMetadata;
            use Milpa\\Data\\InMemoryRepository;
            use Milpa\\Interfaces\\Di\\DIContainerInterface;
            use Milpa\\Interfaces\\Plugin\\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Organizations', type: 'Service', provides: {$provides})]
            final class Organizations implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface \$container) {}

                public function boot(): void
                {
                    \$this->container->registerService(Organization::class . 'Repository', new InMemoryRepository(Organization::class));
                    \$client = new DirectoryClient('orgs');
                    \$this->container->registerService(DirectoryPort::class, \$client);
                    \$this->container->registerService(DirectoryClient::class, \$client);
                    {$extraBoot}
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
    }

    private function writePanelFixtures(string $boot): void
    {
        file_put_contents($this->root . '/src/Plugins/Panel/Services/PanelData.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel\Services;

            use Milpa\Data\RepositoryInterface;

            final class PanelData
            {
                public function __construct(private readonly RepositoryInterface $organizations) {}
                public function count(): int { return \count($this->organizations->all()); }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Panel/Services/BoomService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel\Services;

            final class BoomService {}

            PHP);
        file_put_contents($this->root . '/src/Plugins/Panel/Controllers/PanelController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel\Controllers;

            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class PanelController
            {
                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], 'panel');
                }
            }

            PHP);
        $this->writePanelPlugin($boot, routed: true);
    }

    private function panelPluginFile(): string
    {
        return $this->root . '/src/Plugins/Panel/Panel.php';
    }

    private function writePanelPlugin(string $boot, bool $routed, string $requires = '[]', string $extraMethods = ''): void
    {
        file_put_contents($this->panelPluginFile(), $this->panelPluginSource($boot, $routed, $requires, $extraMethods));
    }

    private function panelPluginSource(string $boot, bool $routed, string $requires = '[]', string $extraMethods = ''): string
    {
        $implements = $routed ? 'PluginInterface, RouteProviderInterface' : 'PluginInterface';
        $routeImports = $routed
            ? "use App\\Plugins\\Panel\\Controllers\\PanelController;\nuse Milpa\\Http\\HttpMethod;\nuse Milpa\\Http\\Routing\\HandlerReference;\nuse Milpa\\Http\\Routing\\Route;\nuse Milpa\\Runtime\\Http\\RouteProviderInterface;\n"
            : '';
        $routesMethod = $routed
            ? "\n    /** @return list<Route> */\n    public function routes(): array\n    {\n        return [new Route(path: '/panel', methods: HttpMethod::GET, name: 'panel_index', handler: new HandlerReference(PanelController::class, 'index'))];\n    }\n"
            : '';
        $extraBlock = $extraMethods !== '' ? "\n    {$extraMethods}\n" : '';

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Panel;

            {$routeImports}use Milpa\\Attributes\\PluginMetadata;
            use Milpa\\Interfaces\\Di\\DIContainerInterface;
            use Milpa\\Interfaces\\Plugin\\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Panel', type: 'Web', requires: {$requires})]
            final class Panel implements {$implements}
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
            {$routesMethod}{$extraBlock}}

            PHP;
    }
}
