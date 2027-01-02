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
        self::assertSame($before, (string) file_get_contents($this->panelPluginFile()));

        // 2. Direct ConstructionProbe check on the routed plugin with eager boot on disk.
        $this->writePanelPlugin($eagerBoot, routed: true);
        $routedProbe = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Panel\\Panel');
        self::assertFalse($routedProbe['built'] ?? null);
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
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);

        $probe = new ConstructionProbe();

        // 1. Panel reads CoreToken (from Milpa\StubCore\CorePlugin) and HelloPlugin::designPrefix() with NO earlier domain siblings -> passes.
        $this->writeBoot([
            '\\Milpa\\StubCore\\CorePlugin::class',
            '\\App\\Plugins\\HelloPlugin\\HelloPlugin::class',
            '\\App\\Plugins\\Panel\\Panel::class',
        ]);
        $this->writePanelPlugin(
            '$this->container->get(\\Milpa\\StubCore\\CoreToken::class); $prefix = \\App\\Plugins\\HelloPlugin\\HelloPlugin::designPrefix();',
            routed: true,
        );
        self::assertSame(['routes' => ['GET /panel'], 'built' => true], $probe->probe($this->root, 'App\\Plugins\\Panel\\Panel'));

        // 2. With Organizations inserted between HelloPlugin and Panel, reading CoreToken + HelloPlugin STILL passes.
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
