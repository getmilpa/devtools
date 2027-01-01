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
 * Editing or implementing a Plugin class probes every routed controller owned by that plugin
 * through the booted house's container (getmilpa/framework#298).
 *
 * @guards that breaking container wiring in a plugin's boot() is refused before landing, naming the failing controller and route
 *
 * @refuses to report a plugin edit with broken routed controller dependencies as passing construction
 *
 * @subject-in milpa/devtools
 */
final class ConstructionProbePluginRoutesTest extends TestCase
{
    private const REGISTER_POSTS = '$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class, new \\App\\Plugins\\Blog\\Services\\Posts());';
    private const REGISTER_COMMENTS = '$this->container->registerService(\\App\\Plugins\\Blog\\Services\\CommentsInterface::class, new \\App\\Plugins\\Blog\\Services\\Comments());';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-plugin-probe-' . bin2hex(random_bytes(4));
        foreach ([
            'vendor',
            'config',
            'src/Plugins/Blog/Controllers',
            'src/Plugins/Blog/Services',
            'src/Plugins/Worker',
            'src/Shared',
        ] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }

        $package = \dirname(__DIR__, 2);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export($package . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\n\nreturn ['app' => ['debug' => false]];\n");
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Blog\\Blog::class, \\App\\Plugins\\Worker\\Worker::class]];\n");

        file_put_contents($this->root . '/src/Plugins/Blog/Services/PostsInterface.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\ninterface PostsInterface\n{\n    /** @return list<string> */\n"
            . "    public function titles(): array;\n}\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Services/Posts.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\nfinal class Posts implements PostsInterface\n{\n"
            . "    public function titles(): array\n    {\n        return ['Fresh'];\n    }\n}\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Services/CommentsInterface.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\ninterface CommentsInterface\n{\n    public function count(): int;\n}\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Services/Comments.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\nfinal class Comments implements CommentsInterface\n{\n"
            . "    public function count(): int\n    {\n        return 0;\n    }\n}\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Services/Feed.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\nuse Milpa\\Interfaces\\Di\\DIContainerInterface;\n\nfinal class Feed\n{\n"
            . "    public function __construct(private readonly DIContainerInterface \$container)\n    {\n    }\n}\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Controllers/BlogController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Controllers;

            use App\Plugins\Blog\Services\PostsInterface;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class BlogController
            {
                public function __construct(private readonly PostsInterface $posts)
                {
                }

                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], implode(',', $this->posts->titles()));
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Blog/Controllers/CommentController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Controllers;

            use App\Plugins\Blog\Services\CommentsInterface;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class CommentController
            {
                public function __construct(private readonly CommentsInterface $comments)
                {
                }

                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], (string) $this->comments->count());
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Worker/Worker.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Worker;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Worker', type: 'System')]
            final class Worker implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container)
                {
                }

                public function boot(): void
                {
                }

                public function install(): void
                {
                }

                public function uninstall(): void
                {
                }

                public function enable(): void
                {
                }

                public function disable(): void
                {
                }
            }

            PHP);

        $this->writeBlogPlugin(self::REGISTER_POSTS);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function blogPluginFile(): string
    {
        return $this->root . '/src/Plugins/Blog/Blog.php';
    }

    private function writeBlogPlugin(string $boot, string $extraRoutes = ''): void
    {
        file_put_contents($this->blogPluginFile(), <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Blog;

            use App\\Plugins\\Blog\\Controllers\\BlogController;
            use Milpa\\Attributes\\PluginMetadata;
            use Milpa\\Http\\HttpMethod;
            use Milpa\\Http\\Routing\\HandlerReference;
            use Milpa\\Http\\Routing\\Route;
            use Milpa\\Interfaces\\Di\\DIContainerInterface;
            use Milpa\\Interfaces\\Plugin\\PluginInterface;
            use Milpa\\Runtime\\Http\\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Blog', type: 'Web')]
            final class Blog implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface \$container)
                {
                }

                public function boot(): void
                {
                    {$boot}
                }

                public function install(): void
                {
                }

                public function uninstall(): void
                {
                }

                public function enable(): void
                {
                }

                public function disable(): void
                {
                }

                /** @return list<Route> */
                public function routes(): array
                {
                    return [
                        new Route(path: '/blog', methods: HttpMethod::GET, name: 'blog_index', handler: new HandlerReference(BlogController::class, 'index')),
                        {$extraRoutes}
                    ];
                }
            }

            PHP);
    }

    /**
     * Negative control + end-to-end edit gate: dropping a required service in boot() breaks
     * the plugin's routed controller, so both ConstructionProbe and EditHandler refuse it.
     */
    public function testBrokenPluginBootDroppingDependencyCausesProbeAndEditToFail(): void
    {
        $probe = new ConstructionProbe();
        self::assertSame(
            ['routes' => ['GET /blog'], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog'),
        );

        $before = (string) file_get_contents($this->blogPluginFile());
        $result = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [[
                'find' => self::REGISTER_POSTS,
                'replace' => '// dropped PostsInterface registration',
            ]],
        ]);

        self::assertFalse($result['ok'], 'editing a plugin to drop a controller dependency must not land');
        $error = (string) $result['error'];
        self::assertStringContainsString('App\\Plugins\\Blog\\Controllers\\BlogController', $error);
        self::assertStringContainsString('GET /blog', $error);
        self::assertStringContainsString('controller construction failed', $error);
        self::assertStringContainsString('$posts', $error);
        self::assertStringContainsString('App\\Plugins\\Blog\\Services\\PostsInterface', $error);
        self::assertStringContainsString('Blog::boot()', $error);
        self::assertSame($before, (string) file_get_contents($this->blogPluginFile()), 'refused plugin edit must roll back byte-for-byte');
        self::assertSame('container', $result['diagnostic']['phase'] ?? null);
        self::assertTrue($result['diagnostic']['rolled_back'] ?? false);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $result['diagnostic']['result']['controller'] ?? null);
        self::assertSame(['GET /blog'], $result['diagnostic']['result']['routes'] ?? null);

        $this->writeBlogPlugin('');
        $probed = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertFalse($probed['built'] ?? null);
        self::assertSame(['GET /blog'], $probed['routes'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $probed['controller'] ?? null);
        self::assertSame('controller construction failed', $probed['error'] ?? null);
        self::assertSame([['parameter' => '$posts', 'type' => 'App\\Plugins\\Blog\\Services\\PostsInterface']], $probed['unresolvable'] ?? null);
        self::assertCount(1, $probed['failures'] ?? []);
    }

    /** Registering an incompatible dependency in boot() passes static analysis but is refused at construction probe time. */
    public function testBrokenPluginBootRegisteringIncompatibleServiceIsRefused(): void
    {
        $before = (string) file_get_contents($this->blogPluginFile());
        $result = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [[
                'find' => self::REGISTER_POSTS,
                'replace' => '$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class, new \\stdClass());',
            ]],
        ]);

        self::assertFalse($result['ok'], 'registering an incompatible service instance must be refused');
        $error = (string) $result['error'];
        self::assertStringContainsString('App\\Plugins\\Blog\\Controllers\\BlogController', $error);
        self::assertStringContainsString('GET /blog', $error);
        self::assertStringContainsString('$posts', $error);
        self::assertStringContainsString('App\\Plugins\\Blog\\Services\\PostsInterface', $error);
        self::assertSame($before, (string) file_get_contents($this->blogPluginFile()));
    }

    /** Editing a healthy plugin whose routed controllers build cleanly lands and reports built: true. */
    public function testHealthyPluginEditLandsWithRoutedControllersVerified(): void
    {
        $result = (new ImplementHandler(new RootResolver($this->root)))->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [[
                'find' => self::REGISTER_POSTS,
                'replace' => self::REGISTER_POSTS . "\n        " . self::REGISTER_COMMENTS,
            ]],
        ]);

        self::assertTrue($result['ok'], (string) ($result['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog builds it through the container)', (string) $result['verified']);
        self::assertSame(
            ['routes' => ['GET /blog'], 'built' => true],
            (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Blog'),
        );
    }

    /** A non-plugin, non-controller service class keeps returning routes: [] unchanged. */
    public function testNonPluginNonControllerServiceKeepsReturningEmptyRoutes(): void
    {
        self::assertSame(
            ['routes' => []],
            (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Services\\Feed'),
        );
    }

    /** Multi-controller plugins report only failing controllers and collect all failures when several break. */
    public function testPluginWithMultipleControllersReportsOnlyFailingOnesAndCollectsAllFailures(): void
    {
        $commentRoute = "new Route(path: '/blog/comments', methods: HttpMethod::GET, name: 'blog_comments', handler: new HandlerReference(\\App\\Plugins\\Blog\\Controllers\\CommentController::class, 'index')),";
        $probe = new ConstructionProbe();

        // Both healthy: built => true with both routes.
        $this->writeBlogPlugin(self::REGISTER_POSTS . "\n        " . self::REGISTER_COMMENTS, $commentRoute);
        self::assertSame(
            ['routes' => ['GET /blog', 'GET /blog/comments'], 'built' => true],
            $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog'),
        );

        // One healthy, one broken: only the failing controller and route are reported.
        $this->writeBlogPlugin(self::REGISTER_POSTS, $commentRoute);
        $partial = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertFalse($partial['built'] ?? null);
        self::assertSame(['GET /blog/comments'], $partial['routes'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\CommentController', $partial['controller'] ?? null);
        self::assertCount(1, $partial['failures'] ?? []);

        // Both broken: both failing controllers and routes are collected.
        $this->writeBlogPlugin('', $commentRoute);
        $both = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertFalse($both['built'] ?? null);
        self::assertSame(['GET /blog', 'GET /blog/comments'], $both['routes'] ?? null);
        self::assertCount(2, $both['failures'] ?? []);

        $message = ConstructionProbe::refusalFor('Blog', 'Blog', $both);
        self::assertStringContainsString('App\\Plugins\\Blog\\Controllers\\BlogController (GET /blog)', $message);
        self::assertStringContainsString('App\\Plugins\\Blog\\Controllers\\CommentController (GET /blog/comments)', $message);
        self::assertStringContainsString('PostsInterface', $message);
        self::assertStringContainsString('CommentsInterface', $message);
    }

    /** Public-reason hygiene: raw controller exception messages never leak; wrong direct controller binding is caught. */
    public function testControllerThrowPreservesPublicReasonHygieneAndIncompatibleDirectControllerFails(): void
    {
        file_put_contents($this->root . '/src/Plugins/Blog/Controllers/BlogController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Controllers;

            use App\Plugins\Blog\Services\PostsInterface;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class BlogController
            {
                public function __construct(private readonly PostsInterface $posts)
                {
                    throw new \RuntimeException('private_db_secret_canary');
                }

                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], implode(',', $this->posts->titles()));
                }
            }

            PHP);

        $probe = new ConstructionProbe();
        $thrown = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertFalse($thrown['built'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $thrown['controller'] ?? null);
        self::assertSame('controller construction failed', $thrown['error'] ?? null);
        self::assertSame([], $thrown['unresolvable'] ?? null);
        self::assertStringNotContainsString('private_db_secret_canary', (string) json_encode($thrown));

        $refusal = ConstructionProbe::refusalFor('Blog', 'Blog', $thrown);
        self::assertStringContainsString('App\\Plugins\\Blog\\Controllers\\BlogController (GET /blog)', $refusal);
        self::assertStringContainsString('Blog::boot() or the failing controller constructor', $refusal);
        self::assertStringNotContainsString('private_db_secret_canary', $refusal);

        // Registering an incompatible object directly under the controller FQCN is also refused.
        $this->writeBlogPlugin('$this->container->registerService(BlogController::class, new \\stdClass());');
        $wrongObject = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertFalse($wrongObject['built'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $wrongObject['controller'] ?? null);
    }

    /** A plugin with no routes returns routes: [], while a plugin mounting an external-namespace controller probes it. */
    public function testRoutelessPluginReturnsEmptyRoutesAndPluginRegisteredExternalControllerIsProbed(): void
    {
        $probe = new ConstructionProbe();
        self::assertSame(
            ['routes' => []],
            $probe->probe($this->root, 'App\\Plugins\\Worker\\Worker'),
        );

        file_put_contents($this->root . '/src/Shared/HealthCheckInterface.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Shared;\n\ninterface HealthCheckInterface {}\n");
        file_put_contents($this->root . '/src/Shared/HealthController.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Shared;\n\nuse Nyholm\\Psr7\\Response;\nuse Psr\\Http\\Message\\ResponseInterface;\n"
            . "use Psr\\Http\\Message\\ServerRequestInterface;\n\nfinal class HealthController\n{\n"
            . "    public function __construct(private readonly HealthCheckInterface \$check) {}\n"
            . "    public function index(ServerRequestInterface \$request): ResponseInterface { return new Response(200); }\n}\n");

        $healthRoute = "new Route(path: '/health', methods: HttpMethod::GET, name: 'health', handler: new HandlerReference(\\App\\Shared\\HealthController::class, 'index')),";
        $this->writeBlogPlugin(self::REGISTER_POSTS, $healthRoute);

        $probed = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertFalse($probed['built'] ?? null);
        self::assertSame(['GET /health'], $probed['routes'] ?? null);
        self::assertSame('App\\Shared\\HealthController', $probed['controller'] ?? null);
        self::assertSame([['parameter' => '$check', 'type' => 'App\\Shared\\HealthCheckInterface']], $probed['unresolvable'] ?? null);
    }

    /** pluginRefusal normalizes leading backslashes and emits container guidance instead of registerService(). */
    public function testPluginRefusalNeverSuggestsRegisteringContainerInterface(): void
    {
        $message = ConstructionProbe::pluginRefusal('Blog', [[
            'controller' => 'App\\Plugins\\Blog\\Controllers\\BlogController',
            'routes' => ['GET /blog'],
            'error' => 'controller construction failed',
            'unresolvable' => [['parameter' => '$container', 'type' => '\\Milpa\\Interfaces\\Di\\DIContainerInterface']],
        ]]);

        self::assertStringContainsString('Milpa\\Interfaces\\Di\\DIContainerInterface', $message);
        self::assertStringContainsString('Do not take the container:', $message);
        self::assertStringNotContainsString('registerService(\\Milpa\\Interfaces\\Di\\DIContainerInterface::class', $message);
        self::assertStringContainsString('Blog::boot() or the failing controller constructor', $message);

        $mixed = ConstructionProbe::pluginRefusal('Blog', [[
            'controller' => 'App\\Plugins\\Blog\\Controllers\\BlogController',
            'routes' => ['GET /blog'],
            'error' => 'controller construction failed',
            'unresolvable' => [
                ['parameter' => '$container', 'type' => '\\Milpa\\Interfaces\\Di\\DIContainerInterface'],
                ['parameter' => '$posts', 'type' => '\\App\\Plugins\\Blog\\Services\\PostsInterface'],
            ],
        ]]);
        self::assertStringContainsString('Do not take the container:', $mixed);
        self::assertStringContainsString('registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class,', $mixed);
        self::assertStringNotContainsString('\\\\App\\', $mixed);
    }

    /** Unregistered or vetoed plugins are never probed via prefix scan against routes mounted by other plugins. */
    public function testUnbootedAndVetoedPluginsReturnEmptyRoutesWithoutPrefixScan(): void
    {
        // Unregistered plugin sharing App\Plugins\Blog\ namespace while BlogController is broken.
        file_put_contents($this->root . '/src/Plugins/Blog/UnregisteredBlog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'UnregisteredBlog', type: 'Web')]
            final class UnregisteredBlog implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        $this->writeBlogPlugin('');

        $probe = new ConstructionProbe();
        self::assertSame(
            ['routes' => []],
            $probe->probe($this->root, 'App\\Plugins\\Blog\\UnregisteredBlog'),
            'an unregistered plugin must not scan routes belonging to other plugins in the same namespace',
        );

        // Vetoed plugin: VetoPlugin stops Blog during plugin.booting and mounts a broken BlogController route itself.
        file_put_contents($this->root . '/src/Plugins/Worker/VetoPlugin.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Worker;

            use App\Plugins\Blog\Controllers\BlogController;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Event\EventSubscriberInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Event\RuntimeEvents;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'VetoPlugin', type: 'System')]
            final class VetoPlugin implements PluginInterface, EventSubscriberInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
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
                    if (is_object($subject) && property_exists($subject, 'pluginName') && $subject->pluginName === 'Blog'
                        && $slot instanceof \Milpa\Events\InterceptionSlot) {
                        $slot->stop();
                    }
                }

                /** @return list<Route> */
                public function routes(): array
                {
                    return [new Route(path: '/blog', methods: HttpMethod::GET, name: 'veto_blog', handler: new HandlerReference(BlogController::class, 'index'))];
                }
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Worker\\VetoPlugin::class, \\App\\Plugins\\Blog\\Blog::class]];\n");

        self::assertSame(
            ['routes' => []],
            $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog'),
            'a vetoed plugin must not scan routes mounted by another plugin',
        );
    }

    /** A global-namespace plugin ($prefix === '') probes only its own registered routes and ignores other namespaces. */
    public function testGlobalNamespacePluginProbesOnlyItsOwnRegisteredControllers(): void
    {
        file_put_contents($this->root . '/src/GlobalBlogController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class GlobalBlogController
            {
                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], 'global');
                }
            }

            PHP);
        file_put_contents($this->root . '/src/GlobalBlog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'GlobalBlog', type: 'Web')]
            final class GlobalBlog implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<Route> */
                public function routes(): array
                {
                    return [new Route(path: '/global', methods: HttpMethod::GET, name: 'global_index', handler: new HandlerReference(GlobalBlogController::class, 'index'))];
                }
            }

            PHP);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n"
            . "require_once __DIR__ . '/../src/GlobalBlogController.php';\n"
            . "require_once __DIR__ . '/../src/GlobalBlog.php';\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Blog\\Blog::class, \\GlobalBlog::class]];\n");

        // Break Blog's PostsInterface registration: GlobalBlog must NOT accidentally fail over App\Plugins\Blog\Controllers\BlogController!
        $this->writeBlogPlugin('');
        $probe = new ConstructionProbe();
        self::assertSame(
            ['routes' => ['GET /global'], 'built' => true],
            $probe->probe($this->root, 'GlobalBlog'),
        );

        // Now break GlobalBlogController itself: GlobalBlog must report built: false for GET /global.
        file_put_contents($this->root . '/src/GlobalBlogController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Plugins\Blog\Services\PostsInterface;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class GlobalBlogController
            {
                public function __construct(private readonly PostsInterface $posts) {}
                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], implode(',', $this->posts->titles()));
                }
            }

            PHP);
        $broken = $probe->probe($this->root, 'GlobalBlog');
        self::assertFalse($broken['built'] ?? null);
        self::assertSame(['GET /global'], $broken['routes'] ?? null);
        self::assertSame('GlobalBlogController', $broken['controller'] ?? null);
        self::assertSame([['parameter' => '$posts', 'type' => 'App\\Plugins\\Blog\\Services\\PostsInterface']], $broken['unresolvable'] ?? null);
    }

    /** Routes with a null handler are skipped cleanly without crashing plugin route scanning. */
    public function testUnboundRouteWithNullHandlerIsSkippedCleanly(): void
    {
        $unbound = "new Route(path: '/unbound', methods: HttpMethod::GET, name: 'blog_unbound'),";
        $this->writeBlogPlugin(self::REGISTER_POSTS, $unbound);

        self::assertSame(
            ['routes' => ['GET /blog'], 'built' => true],
            (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Blog'),
        );
    }

    /** A ParseError in a routed controller or parameter type fails closed (built: false), never unjudged. */
    public function testControllerOrDependencyParseErrorReturnsBuiltFalseNotUnjudged(): void
    {
        $probe = new ConstructionProbe();

        // 1. ParseError in the routed controller file itself.
        $originalController = (string) file_get_contents($this->root . '/src/Plugins/Blog/Controllers/BlogController.php');
        file_put_contents($this->root . '/src/Plugins/Blog/Controllers/BlogController.php', "<?php\nnamespace App\\Plugins\\Blog\\Controllers;\nfinal class BlogController { public function (\n");

        $controllerError = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertArrayNotHasKey('unjudged', $controllerError, 'a ParseError in a routed controller must fail closed as built: false, not unjudged');
        self::assertFalse($controllerError['built'] ?? null);
        self::assertSame(['GET /blog'], $controllerError['routes'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $controllerError['controller'] ?? null);
        self::assertSame('controller construction failed', $controllerError['error'] ?? null);
        self::assertSame([], $controllerError['unresolvable'] ?? null);

        // 2. Restore controller, inject ParseError into a parameter type file (PostsInterface) when boot() does not load it.
        file_put_contents($this->root . '/src/Plugins/Blog/Controllers/BlogController.php', $originalController);
        $this->writeBlogPlugin('');
        file_put_contents($this->root . '/src/Plugins/Blog/Services/PostsInterface.php', "<?php\nnamespace App\\Plugins\\Blog\\Services;\ninterface PostsInterface { public function (\n");

        $paramError = $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertArrayNotHasKey('unjudged', $paramError, 'a ParseError in a parameter dependency must fail closed as built: false, not unjudged');
        self::assertFalse($paramError['built'] ?? null);
        self::assertSame(['GET /blog'], $paramError['routes'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $paramError['controller'] ?? null);
        self::assertSame([['parameter' => '$posts', 'type' => 'App\\Plugins\\Blog\\Services\\PostsInterface']], $paramError['unresolvable'] ?? null);
    }

    /** A non-idempotent routes() throwing on a second call does not abort to unjudged; prefix scan still catches broken controllers. */
    public function testNonIdempotentRoutesThrowingOnSecondCallStillProbesPrefixControllers(): void
    {
        file_put_contents($this->blogPluginFile(), <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog;

            use App\Plugins\Blog\Controllers\BlogController;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Blog', type: 'Web')]
            final class Blog implements PluginInterface, RouteProviderInterface
            {
                private bool $collected = false;

                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<Route> */
                public function routes(): array
                {
                    if ($this->collected) {
                        throw new \RuntimeException('routes_second_call_canary');
                    }
                    $this->collected = true;

                    return [new Route(path: '/blog', methods: HttpMethod::GET, name: 'blog_index', handler: new HandlerReference(BlogController::class, 'index'))];
                }
            }

            PHP);

        $probed = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Blog');
        self::assertArrayNotHasKey('unjudged', $probed, 'a throwing second routes() call must not abort to unjudged');
        self::assertFalse($probed['built'] ?? null);
        self::assertSame(['GET /blog'], $probed['routes'] ?? null);
        self::assertSame('App\\Plugins\\Blog\\Controllers\\BlogController', $probed['controller'] ?? null);
        self::assertSame([['parameter' => '$posts', 'type' => 'App\\Plugins\\Blog\\Services\\PostsInterface']], $probed['unresolvable'] ?? null);
        self::assertStringNotContainsString('routes_second_call_canary', (string) json_encode($probed));
    }

    /** `pluginRefusal()` never emits `registerService` for `RepositoryInterface` or `AtomicRepository`. */
    public function testPluginRefusalNeverSuggestsRegisteringSharedRepositoryInterfaces(): void
    {
        $reposOnly = ConstructionProbe::pluginRefusal('Panel', [[
            'controller' => 'App\\Plugins\\Panel\\Controllers\\PanelController',
            'routes' => ['GET /panel'],
            'error' => 'controller construction failed',
            'unresolvable' => [
                ['parameter' => '$organizations', 'type' => 'Milpa\\Data\\RepositoryInterface'],
                ['parameter' => '$athletes', 'type' => '\\Milpa\\Data\\AtomicRepository'],
            ],
        ]]);

        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', $reposOnly);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $reposOnly);
        self::assertStringContainsString("Entity::class . 'Repository'", $reposOnly);
        self::assertStringContainsString('ServiceRedefinitionException', $reposOnly);
        self::assertStringContainsString('lazy closure factory', $reposOnly);
        self::assertStringContainsString('Panel::boot() or the failing controller constructor', $reposOnly);

        $mixed = ConstructionProbe::pluginRefusal('Panel', [[
            'controller' => 'App\\Plugins\\Panel\\Controllers\\PanelController',
            'routes' => ['GET /panel'],
            'error' => 'controller construction failed',
            'unresolvable' => [
                ['parameter' => '$organizations', 'type' => 'Milpa\\Data\\RepositoryInterface'],
                ['parameter' => '$container', 'type' => '\\Milpa\\Interfaces\\Di\\DIContainerInterface'],
                ['parameter' => '$posts', 'type' => '\\App\\Plugins\\Blog\\Services\\PostsInterface'],
            ],
        ]]);
        self::assertStringContainsString('Do not take the container:', $mixed);
        self::assertStringContainsString('lazy closure factory', $mixed);
        self::assertStringContainsString('registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class,', $mixed);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', $mixed);
        self::assertStringNotContainsString('registerService(\\Milpa\\Interfaces\\Di\\DIContainerInterface::class', $mixed);
    }

    /** Editing or implementing a routed OR routeless plugin that registers `RepositoryInterface`/`AtomicRepository` fails closed. */
    public function testPluginEditAndImplementRegisteringSharedRepositoryInterfaceAreRefusedFailClosed(): void
    {
        mkdir($this->root . '/src/Plugins/Blog/Entities', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/Blog/Entities/Post.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Entities;

            use Milpa\Data\EntityInterface;

            final readonly class Post implements EntityInterface
            {
                public function __construct(public int|string|null $id, public string $title) {}
                public function id(): int|string|null { return $this->id; }
                public function toArray(): array { return ['id' => $this->id, 'title' => $this->title]; }
                public static function fromArray(array $row): static { return new self($row['id'] ?? null, (string) ($row['title'] ?? '')); }
            }

            PHP);

        $beforeBlog = (string) file_get_contents($this->blogPluginFile());
        foreach ([
            'edit routed plugin with RepositoryInterface' => [
                '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));',
                ['Milpa\\Data\\RepositoryInterface'],
            ],
            'edit routed plugin with lazy RepositoryInterface factory' => [
                '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, static fn (): \\Milpa\\Data\\RepositoryInterface => new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));',
                ['Milpa\\Data\\RepositoryInterface'],
            ],
            'edit routed plugin with AtomicRepository' => [
                '$this->container->registerService(\'Milpa\\\\Data\\\\AtomicRepository\', new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));',
                ['Milpa\\Data\\AtomicRepository'],
            ],
        ] as $case => [$line, $expectedShared]) {
            $edited = (new EditHandler(new RootResolver($this->root)))->handle([
                'plugin' => 'Blog',
                'class' => 'Blog',
                'edits' => [[
                    'find' => self::REGISTER_POSTS,
                    'replace' => self::REGISTER_POSTS . "\n        " . $line,
                ]],
            ]);
            self::assertFalse($edited['ok'], "{$case} must be refused fail-closed");
            self::assertSame('container', $edited['diagnostic']['phase'] ?? null, $case);
            self::assertSame($expectedShared, $edited['diagnostic']['result']['shared_repositories'] ?? null, $case);
            self::assertStringContainsString('lazy closure factory', (string) $edited['error'], $case);
            self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', (string) $edited['error'], $case);
            self::assertSame($beforeBlog, (string) file_get_contents($this->blogPluginFile()), $case);
        }

        // `implement` on a routed plugin adding RepositoryInterface::class fails closed too.
        $implemented = (new ImplementHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'content' => str_replace(
                self::REGISTER_POSTS,
                self::REGISTER_POSTS . "\n        \$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));",
                $beforeBlog,
            ),
        ]);
        self::assertFalse($implemented['ok'], 'implement on plugin registering RepositoryInterface must fail closed');
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $implemented['diagnostic']['result']['shared_repositories'] ?? null);
        self::assertSame($beforeBlog, (string) file_get_contents($this->blogPluginFile()));

        // Routeless plugin (`Worker`) registering RepositoryInterface::class in boot() is ALSO refused fail-closed.
        $workerFile = $this->root . '/src/Plugins/Worker/Worker.php';
        $beforeWorker = (string) file_get_contents($workerFile);
        $workerEdit = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Worker',
            'class' => 'Worker',
            'edits' => [[
                'find' => "public function boot(): void\n    {\n    }",
                'replace' => "public function boot(): void\n    {\n        \$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));\n    }",
            ]],
        ]);
        self::assertFalse($workerEdit['ok'], 'routeless plugin registering RepositoryInterface must fail closed');
        self::assertSame('container', $workerEdit['diagnostic']['phase'] ?? null);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $workerEdit['diagnostic']['result']['shared_repositories'] ?? null);
        self::assertMatchesRegularExpression('/^Worker\.php:\d+$/', (string) ($workerEdit['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''));
        self::assertSame($beforeWorker, (string) file_get_contents($workerFile));
    }

    /** Unregistered plugins, vetoed plugins, and non-plugin classes are not refused when another booted plugin registers a shared repository. */
    public function testUnbootedVetoedAndNonPluginClassesAreNotRefusedWhenAnotherPluginRegistersSharedRepository(): void
    {
        mkdir($this->root . '/src/Plugins/Blog/Entities', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/Blog/Entities/Post.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Entities;

            use Milpa\Data\EntityInterface;

            final readonly class Post implements EntityInterface
            {
                public function __construct(public int|string|null $id, public string $title) {}
                public function id(): int|string|null { return $this->id; }
                public function toArray(): array { return ['id' => $this->id, 'title' => $this->title]; }
                public static function fromArray(array $row): static { return new self($row['id'] ?? null, (string) ($row['title'] ?? '')); }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Blog/UnregisteredBlog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'UnregisteredBlog', type: 'Web')]
            final class UnregisteredBlog implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);

        $this->writeBlogPlugin(
            self::REGISTER_POSTS . "\n        \$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));",
        );

        $probe = new ConstructionProbe();
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Blog\\UnregisteredBlog'));
        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Blog\\Services\\Feed'));

        // Veto Blog while Worker registers RepositoryInterface::class: vetoed Blog must still return routes: [].
        file_put_contents($this->root . '/src/Plugins/Worker/VetoAndPoison.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Worker;

            use App\Plugins\Blog\Entities\Post;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Data\InMemoryRepository;
            use Milpa\Data\RepositoryInterface;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Event\EventSubscriberInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Event\RuntimeEvents;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'VetoAndPoison', type: 'System')]
            final class VetoAndPoison implements PluginInterface, EventSubscriberInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(RepositoryInterface::class, new InMemoryRepository(Post::class));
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
                    if (is_object($subject) && property_exists($subject, 'pluginName') && $subject->pluginName === 'Blog'
                        && $slot instanceof \Milpa\Events\InterceptionSlot) {
                        $slot->stop();
                    }
                }
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Worker\\VetoAndPoison::class, \\App\\Plugins\\Blog\\Blog::class]];\n");

        self::assertSame(['routes' => []], $probe->probe($this->root, 'App\\Plugins\\Blog\\Blog'));
    }

    /** A plugin with BOTH a shared repository registration AND a broken routed controller surfaces both defects. */
    public function testPluginWithSharedRepositoryAndBrokenControllerSurfacesBothDefects(): void
    {
        mkdir($this->root . '/src/Plugins/Blog/Entities', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/Blog/Entities/Post.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Entities;

            use Milpa\Data\EntityInterface;

            final readonly class Post implements EntityInterface
            {
                public function __construct(public int|string|null $id, public string $title) {}
                public function id(): int|string|null { return $this->id; }
                public function toArray(): array { return ['id' => $this->id, 'title' => $this->title]; }
                public static function fromArray(array $row): static { return new self($row['id'] ?? null, (string) ($row['title'] ?? '')); }
            }

            PHP);
        $commentRoute = "new Route(path: '/blog/comments', methods: HttpMethod::GET, name: 'blog_comments', handler: new HandlerReference(\\App\\Plugins\\Blog\\Controllers\\CommentController::class, 'index')),";
        $this->writeBlogPlugin(self::REGISTER_POSTS . "\n        " . self::REGISTER_COMMENTS, $commentRoute);

        $edited = (new EditHandler(new RootResolver($this->root)))->handle([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [[
                'find' => self::REGISTER_COMMENTS,
                'replace' => '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));',
            ]],
        ]);

        self::assertFalse($edited['ok']);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $edited['diagnostic']['result']['shared_repositories'] ?? null);
        self::assertMatchesRegularExpression('/^Blog\.php:\d+$/', (string) ($edited['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''));
        self::assertCount(1, $edited['diagnostic']['result']['failures'] ?? []);
        self::assertStringContainsString('Additional controller construction failure(s) observed:', (string) $edited['error']);
        self::assertStringContainsString('CommentController (GET /blog/comments)', (string) $edited['error']);
        self::assertStringContainsString('CommentsInterface', (string) $edited['error']);
    }

    /**
     * A fatal PHP error (incompatible interface signature, `exit(1)`, or OOM) inside a routed controller
     * must never open the shared-repository guard: the shutdown fallback still refuses fail-closed with
     * `shared_repositories` and `shared_repository_origins`.
     */
    public function testFatalControllerLinkExitAndOomErrorsStillRefuseSharedRepositoryRegistrationFailClosed(): void
    {
        mkdir($this->root . '/src/Plugins/Blog/Entities', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/Blog/Entities/Post.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Entities;

            use Milpa\Data\EntityInterface;

            final readonly class Post implements EntityInterface
            {
                public function __construct(public int|string|null $id, public string $title) {}
                public function id(): int|string|null { return $this->id; }
                public function toArray(): array { return ['id' => $this->id, 'title' => $this->title]; }
                public static function fromArray(array $row): static { return new self($row['id'] ?? null, (string) ($row['title'] ?? '')); }
            }

            PHP);

        $fatalRoute = "new Route(path: '/blog/fatal', methods: HttpMethod::GET, name: 'blog_fatal', handler: new HandlerReference(\\App\\Plugins\\Blog\\Controllers\\FatalController::class, 'index')),";
        $this->writeBlogPlugin(self::REGISTER_POSTS, $fatalRoute);
        $beforeBlog = (string) file_get_contents($this->blogPluginFile());
        $sharedLine = '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Post::class));';

        $cases = [
            'incompatible interface signature' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Blog\Controllers;

                use App\Plugins\Blog\Services\PostsInterface;
                use Nyholm\Psr7\Response;
                use Psr\Http\Message\ResponseInterface;
                use Psr\Http\Message\ServerRequestInterface;

                final class FatalController implements PostsInterface
                {
                    public function titles(int $extra): string
                    {
                        return (string) $extra;
                    }

                    public function index(ServerRequestInterface $request): ResponseInterface
                    {
                        return new Response(200);
                    }
                }

                PHP,
            'constructor exit(1)' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Blog\Controllers;

                use Nyholm\Psr7\Response;
                use Psr\Http\Message\ResponseInterface;
                use Psr\Http\Message\ServerRequestInterface;

                final class FatalController
                {
                    public function __construct()
                    {
                        exit(1);
                    }

                    public function index(ServerRequestInterface $request): ResponseInterface
                    {
                        return new Response(200);
                    }
                }

                PHP,
            'constructor OOM' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Plugins\Blog\Controllers;

                use Nyholm\Psr7\Response;
                use Psr\Http\Message\ResponseInterface;
                use Psr\Http\Message\ServerRequestInterface;

                final class FatalController
                {
                    public function __construct()
                    {
                        ini_set('memory_limit', '16M');
                        $exhaust = str_repeat('x', 32 * 1024 * 1024);
                        unset($exhaust);
                    }

                    public function index(ServerRequestInterface $request): ResponseInterface
                    {
                        return new Response(200);
                    }
                }

                PHP,
        ];

        foreach ($cases as $label => $fatalControllerCode) {
            file_put_contents($this->root . '/src/Plugins/Blog/Controllers/FatalController.php', $fatalControllerCode);
            $edited = (new EditHandler(new RootResolver($this->root)))->handle([
                'plugin' => 'Blog',
                'class' => 'Blog',
                'edits' => [[
                    'find' => self::REGISTER_POSTS,
                    'replace' => self::REGISTER_POSTS . "\n        " . $sharedLine,
                ]],
            ]);
            self::assertFalse($edited['ok'], "plugin edit adding RepositoryInterface must fail closed despite fatal controller ({$label})");
            self::assertSame('container', $edited['diagnostic']['phase'] ?? null, $label);
            self::assertSame(['Milpa\\Data\\RepositoryInterface'], $edited['diagnostic']['result']['shared_repositories'] ?? null, $label);
            self::assertMatchesRegularExpression('/^Blog\.php:\d+$/', (string) ($edited['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''), $label);
            self::assertSame($beforeBlog, (string) file_get_contents($this->blogPluginFile()), $label);
        }

        // Single-controller path: implementing FatalController with exit(1) while a shared repository is registered also fails closed.
        $this->writeBlogPlugin(self::REGISTER_POSTS . "\n        " . $sharedLine, $fatalRoute);
        $probedController = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Controllers\\FatalController');
        self::assertFalse($probedController['built'] ?? null);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $probedController['shared_repositories'] ?? null);
        self::assertMatchesRegularExpression('/^Blog\.php:\d+$/', (string) ($probedController['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''));
    }
}
