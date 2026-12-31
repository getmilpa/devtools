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
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Operations\ServedRoutes;
use Milpa\DevTools\Support\RootResolver;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\TestCase;

/**
 * `make what=page` (and `what=controller` with `returns=page`) reports the LivePlugin activation prerequisite when
 * a booted house does not offer `screen:declare` (greenhouse 1316 autopsy, R1-cloud-r1).
 *
 * @guards booted houses offering `screen:declare` keep the direct `next` flow unchanged; booted houses missing it
 *         name the exact LivePlugin activation prerequisite before `screen:declare` with a single surface probe
 *
 * @refuses silent recommendations of an unavailable `screen:declare` operation on a booted house without LivePlugin,
 *          and crashing or trusting non-zero probe exits
 *
 * @subject-in milpa/devtools
 */
final class MakePageReportsLivePluginPrerequisiteTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-page-prereq-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        $this->root = (string) realpath($this->root);
        $base = new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null, static fn (): array => []);
        self::assertTrue($base->handle(['what' => 'plugin', 'plugin' => 'Academies', 'name' => 'Academies', 'no_verify' => true])['ok']);
        self::assertTrue($base->handle([
            'what' => 'entity',
            'plugin' => 'Academies',
            'name' => 'Card',
            'fields' => 'title:string, summary:text, published:bool',
            'public_when' => 'published',
            'no_verify' => true,
        ])['ok']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testBootedHouseWithoutLivePluginReportsActivationPrerequisiteWithSingleProbe(): void
    {
        $calls = 0;
        $handler = new MakeHandler(
            new RootResolver($this->root),
            static fn (): ?BootWitnessInterface => null,
            null,
            static function () use (&$calls): array {
                ++$calls;

                return [
                    'booted' => true,
                    'served' => [['method' => 'GET', 'path' => '/', 'name' => 'home']],
                    'commands' => ['plugins:list', 'validate'],
                    'livePluginAvailable' => true,
                ];
            },
        );

        $made = $handler->handle($this->pageInput());

        self::assertSame(1, $calls);
        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame('screen:declare', $made['next']['operation']);
        self::assertSame([
            'missing_operation' => 'screen:declare',
            'reason' => 'live_plugin_not_enabled',
            'plugin' => 'Milpa\\AppRuntime\\Web\\LivePlugin',
            'config_file' => 'config/plugins.php',
            'action' => 'Add Milpa\\AppRuntime\\Web\\LivePlugin::class to config/plugins.php (and configure live.secret for live HTTP routes) so this house offers screen:declare.',
        ], $made['prerequisite'] ?? null);
        self::assertStringContainsString('NOT currently offered by this house (live_plugin_not_enabled)', (string) $made['guidance']);
        self::assertStringContainsString('Milpa\\AppRuntime\\Web\\LivePlugin::class', (string) $made['guidance']);
    }

    public function testControllerReturnsPageAndPageWithInlineFieldsAlsoReportPrerequisite(): void
    {
        $handler = $this->handlerWithSurface([
            'booted' => true,
            'served' => [],
            'commands' => ['validate'],
            'livePluginAvailable' => true,
        ]);

        // Without screen:declare, a controller with returns=page is scaffolded as a page controller and reports the prerequisite.
        $fromController = $handler->handle([
            'what' => 'controller',
            'plugin' => 'Academies',
            'name' => 'DashboardController',
            'route' => '/dashboard',
            'returns' => 'page',
            'entity' => 'Card',
            'columns' => 'title, summary',
            'no_verify' => true,
        ]);
        self::assertTrue($fromController['ok'], json_encode($fromController) ?: '');
        self::assertSame('live_plugin_not_enabled', $fromController['prerequisite']['reason'] ?? null);

        // Page with inline fields= scaffolds the new entity and still reports the prerequisite.
        $fromFields = $handler->handle([
            'what' => 'page',
            'plugin' => 'Academies',
            'name' => 'catalog',
            'route' => '/catalog',
            'entity' => 'Course',
            'fields' => 'name:string, summary:text, published:bool',
            'public_when' => 'published',
            'no_verify' => true,
        ]);
        self::assertTrue($fromFields['ok'], json_encode($fromFields) ?: '');
        self::assertSame('live_plugin_not_enabled', $fromFields['prerequisite']['reason'] ?? null);
        self::assertSame('screen:declare', $fromFields['next']['operation']);
    }

    public function testBootedHouseWithoutInstalledLivePluginNamesMissingPackages(): void
    {
        $handler = $this->handlerWithSurface([
            'booted' => true,
            'served' => [],
            'commands' => ['validate'],
            'livePluginAvailable' => false,
        ]);

        $made = $handler->handle($this->pageInput());

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertSame('live_plugin_not_installed', $made['prerequisite']['reason'] ?? null);
        self::assertStringContainsString('milpa/app-runtime and milpa/live-web', (string) ($made['prerequisite']['action'] ?? ''));
    }

    /** Single-fault negative control: when the booted house offers `screen:declare`, no prerequisite is emitted. */
    public function testBootedHouseWithScreenDeclareActiveEmitsNoPrerequisite(): void
    {
        $handler = $this->handlerWithSurface([
            'booted' => true,
            'served' => [],
            'commands' => ['screen:declare', 'validate'],
            'livePluginAvailable' => true,
        ]);

        $made = $handler->handle($this->pageInput());

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertArrayNotHasKey('prerequisite', $made);
        self::assertStringNotContainsString('NOT currently offered', (string) $made['guidance']);
        self::assertStringContainsString('Once what this call scaffolded has landed in the house', (string) $made['guidance']);
    }

    public function testUnbootedHouseKeepsDefaultNextGuidanceWithoutGuessing(): void
    {
        $handler = $this->handlerWithSurface([
            'booted' => false,
            'served' => [],
            'commands' => [],
            'livePluginAvailable' => false,
        ]);

        $made = $handler->handle($this->pageInput());

        self::assertTrue($made['ok'], json_encode($made) ?: '');
        self::assertArrayNotHasKey('prerequisite', $made);
        self::assertSame('screen:declare', $made['next']['operation']);
    }

    /** End-to-end subprocess check through `ServedRoutes::houseSurface()` against a real bootable house and a failing probe. */
    public function testSubprocessHouseSurfaceDetectsMissingPresentAndThrowingCommands(): void
    {
        mkdir($this->root . '/vendor', 0o775, true);
        mkdir($this->root . '/src/Plugins/Probe', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($this->root . '/src/Plugins/Probe/Probe.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Plugins\Probe;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Command\CommandProvider;
            use Milpa\Command\Operation;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Probe', type: 'Web')]
            final class Probe implements PluginInterface, CommandProvider
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
                public function operations(): array
                {
                    return [new Operation(name: 'screen:declare', description: 'Declare a screen', handler: static fn (): array => ['ok' => true])];
                }
            }
            PHP);

        // First boot WITHOUT Probe registered -> booted=true, screen:declare absent -> prerequisite emitted.
        file_put_contents($this->root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");
        $surfaceWithout = (new ServedRoutes())->houseSurface($this->root);
        self::assertTrue($surfaceWithout['booted']);
        self::assertNotContains('screen:declare', $surfaceWithout['commands']);
        $without = (new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null))->handle($this->pageInput());
        self::assertTrue($without['ok']);
        self::assertArrayHasKey('prerequisite', $without);

        // Single-fault control: register Probe offering screen:declare -> prerequisite disappears.
        file_put_contents($this->root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\App\\Plugins\\Probe\\Probe::class]];\n");
        $surfaceWith = (new ServedRoutes())->houseSurface($this->root);
        self::assertTrue($surfaceWith['booted']);
        self::assertContains('screen:declare', $surfaceWith['commands']);
        $with = (new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null))->handle($this->pageInput());
        self::assertTrue($with['ok']);
        self::assertArrayNotHasKey('prerequisite', $with);

        // Non-zero exit from a crashing probe binary fails closed even if JSON prints booted:true.
        $fakePhp = $this->root . '/fake-php.sh';
        file_put_contents($fakePhp, "#!/bin/sh\necho '{\"booted\":true,\"served\":[],\"commands\":[]}'\nexit 1\n");
        chmod($fakePhp, 0o755);
        $nonZero = (new ServedRoutes($fakePhp))->houseSurface($this->root);
        self::assertFalse($nonZero['booted']);
        self::assertStringContainsString('exited non-zero', (string) $nonZero['reason']);
    }

    /**
     * @param array{booted: bool, served: list<array{method: string, path: string, name: string}>, commands: list<string>, livePluginAvailable: bool} $surface
     */
    private function handlerWithSurface(array $surface): MakeHandler
    {
        return new MakeHandler(
            new RootResolver($this->root),
            static fn (): ?BootWitnessInterface => null,
            null,
            static fn (string $root): array => $surface,
        );
    }

    /** @return array<string, mixed> */
    private function pageInput(): array
    {
        return [
            'what' => 'page',
            'plugin' => 'Academies',
            'name' => 'panel',
            'route' => '/panel',
            'entity' => 'Card',
            'columns' => 'title, summary',
            'no_verify' => true,
        ];
    }

    public function testIdentifiersMustEndAtTheLastByte(): void
    {
        $make = new MakeHandler(new RootResolver($this->root), static fn () => null, static fn (): array => []);
        foreach (['name', 'plugin'] as $key) {
            $input = ['what' => 'controller', 'plugin' => 'Academies', 'name' => 'PanelController', 'returns' => 'data', 'dry_run' => true];
            $input[$key] .= "\n";
            $result = $make->handle($input);
            self::assertFalse($result['ok']);
            self::assertStringContainsString('no slashes, no dots', $result['error']);
        }
    }

    public function testCaughtAndFatalBootFailuresHaveTheSameBoundedPublicReason(): void
    {
        mkdir($this->root . '/vendor', 0o775, true);
        $loader = $this->root . '/vendor/autoload.php';
        foreach (['throw new RuntimeException($detail);', 'trigger_error($detail, E_USER_ERROR);'] as $failure) {
            file_put_contents($loader, '<?php $detail = "privateMarker\n" . __FILE__ . str_repeat("a", 300); ' . $failure);
            $output = [];
            exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg(ConstructionProbe::SCRIPT) . ' '
                . escapeshellarg($this->root) . " '' 2>/dev/null", $output);
            self::assertSame(['booted' => false, 'reason' => 'house boot failed'], json_decode(implode("\n", $output), true));
            $state = (new ServedRoutes())->houseSurface($this->root);
            self::assertFalse($state['booted']);
            self::assertSame('house boot failed', $state['reason']);
            self::assertSame([], $state['served']);
        }
    }

    public function testInspectingABootedHouseHasItsOwnBoundedReason(): void
    {
        mkdir($this->root . '/vendor', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', <<<'PHP'
            <?php
            namespace Milpa\Runtime;
            final class Kernel {
                public static function boot(array $options): self { return new self(); }
                public function router(): never { throw new \RuntimeException("privateMarker\n" . __FILE__); }
            }
            PHP);
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
            <?php
            return ['plugins' => [], 'container' => new class {
                public function registerService(string $name, object $instance): void {}
            }];
            PHP);
        $state = (new ServedRoutes())->houseSurface($this->root);

        self::assertFalse($state['booted']);
        self::assertSame('route and command inspection failed', $state['reason']);
        self::assertSame([], $state['served']);
        self::assertSame([], $state['commands']);
    }

    public function testAnIncompleteChildReplyDoesNotImplyMissingLivePlugin(): void
    {
        mkdir($this->root . '/vendor', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', '<?php');
        $binary = $this->root . '/child';
        foreach ([['booted' => true], ['booted' => true, 'commands' => [], 'served' => [null]]] as $response) {
            file_put_contents($binary, "#!/bin/sh\necho '" . json_encode($response, JSON_THROW_ON_ERROR) . "'\n");
            chmod($binary, 0o755);
            $state = (new ServedRoutes($binary))->houseSurface($this->root);
            self::assertFalse($state['booted']);
            self::assertArrayNotHasKey('prerequisite', $this->handlerWithSurface($state)->handle($this->pageInput()));
        }
    }
}
