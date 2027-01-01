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
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/**
 * `implement` asks the container for a routed controller, the way serving the route does.
 *
 * Measured on Rod's first live run (greenhouse evidence/1071): `implement BlogController` landed GREEN a
 * controller whose constructor asked for `DIContainerInterface`, which nothing registers; the promotion
 * took `GET /blog` from 200 to 500 with `Cannot resolve parameter $container`. Syntax, strict types,
 * class, namespace and PHPStan all passed — none of them asks what the house does with a controller:
 * `$container->get()` at request time. So the judge is that act, executed in a booted copy of the house,
 * never a reading of the constructor (greenhouse decisions/0541).
 *
 * The fixture is a real `milpa/runtime` house: its `vendor/autoload.php` chains this package's own
 * autoloader, `config/boot.php` builds a real `DIContainer`, and the Blog plugin routes `GET /blog`.
 */
final class ImplementBuildsThroughTheContainerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-construction-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/vendor', 0o775, true);
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->root . '/src/Plugins/Blog/Controllers', 0o775, true);
        mkdir($this->root . '/src/Plugins/Blog/Services', 0o775, true);

        $package = \dirname(__DIR__, 2);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export($package . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\n\nreturn ['app' => ['debug' => false]];\n");
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Blog\\Blog::class]];\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Services/PostsInterface.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\ninterface PostsInterface\n{\n    /** @return list<string> */\n"
            . "    public function titles(): array;\n}\n");
        file_put_contents($this->root . '/src/Plugins/Blog/Services/Posts.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\nfinal class Posts implements PostsInterface\n{\n"
            . "    public function titles(): array\n    {\n        return ['The milpa that learned to write'];\n    }\n}\n");
        $this->plugin('');
        file_put_contents($this->controllerFile(), $this->scaffold());
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** The Blog plugin, routing `GET /blog` to BlogController, with `$boot` as the body of its boot(). */
    private function plugin(string $boot): void
    {
        file_put_contents($this->root . '/src/Plugins/Blog/Blog.php', <<<PHP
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
                    return [new Route(path: '/blog', methods: HttpMethod::GET, name: 'blog_index', handler: new HandlerReference(BlogController::class, 'index'))];
                }
            }

            PHP);
    }

    private function controllerFile(): string
    {
        return $this->root . '/src/Plugins/Blog/Controllers/BlogController.php';
    }

    /** The controller as `make controller` leaves it: dependency-free, so the container builds it. */
    private function scaffold(): string
    {
        return $this->controller('', '');
    }

    /** A BlogController whose constructor takes `$parameters`, with `$uses` imported. */
    private function controller(string $uses, string $parameters): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Controllers;\n\n{$uses}"
            . "use Nyholm\\Psr7\\Response;\nuse Psr\\Http\\Message\\ResponseInterface;\nuse Psr\\Http\\Message\\ServerRequestInterface;\n\n"
            . "final class BlogController\n{\n"
            . ($parameters === '' ? '' : "    public function __construct({$parameters})\n    {\n    }\n\n")
            . "    public function index(ServerRequestInterface \$request): ResponseInterface\n    {\n"
            . "        return new Response(200, [], 'blog');\n    }\n}\n";
    }

    /** @return array<string, mixed> */
    private function implement(string $content, string $class = 'BlogController'): array
    {
        return (new ImplementHandler(new RootResolver($this->root)))
            ->handle(['plugin' => 'Blog', 'class' => $class, 'content' => $content]);
    }

    /**
     * THE 1071 CONTROLLER: it asks for the container, nothing registers the container, and the landing is
     * refused naming the route, the parameter, its type, and the rule with the exact line that fixes it —
     * the original survives byte for byte, as with every other judge.
     */
    public function testAControllerThatAsksForTheContainerIsRefusedWithTheRegistrationRule(): void
    {
        $before = (string) file_get_contents($this->controllerFile());

        $r = $this->implement($this->controller(
            "use Milpa\\Interfaces\\Di\\DIContainerInterface;\n",
            'private readonly DIContainerInterface $container',
        ));

        self::assertFalse($r['ok'], 'a controller the house cannot build landed');
        $error = (string) $r['error'];
        self::assertStringContainsString('GET /blog', $error);
        self::assertStringContainsString('$container', $error);
        self::assertStringContainsString('Milpa\\Interfaces\\Di\\DIContainerInterface', $error);
        self::assertStringContainsString('boot()', $error);
        self::assertStringContainsString('not the container', $error);
        self::assertStringContainsString('take what BlogController would pull from it', $error);
        self::assertSame($before, (string) file_get_contents($this->controllerFile()), 'the refused body stayed on disk');
        self::assertSame('container', $r['diagnostic']['phase'] ?? null);
        self::assertTrue($r['diagnostic']['rolled_back'] ?? false);
        self::assertTrue($r['diagnostic']['stable_subject'] ?? false, 'the judged body was the submitted one');
        self::assertSame([['parameter' => '$container', 'type' => 'Milpa\\Interfaces\\Di\\DIContainerInterface']], $r['diagnostic']['result']['unresolvable'] ?? null);
    }

    /** Any interface nobody registered is the same defect — the rule is not about the container. */
    public function testAnUnregisteredInterfaceIsRefusedTheSameWay(): void
    {
        $r = $this->implement($this->controller(
            "use App\\Plugins\\Blog\\Services\\PostsInterface;\n",
            'private readonly PostsInterface $posts',
        ));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('$posts', (string) $r['error']);
        self::assertStringContainsString('App\\Plugins\\Blog\\Services\\PostsInterface', (string) $r['error']);
        // THE ORDER THAT LANDS (measured on a real resident, evidence/1075): registering the BUILT controller
        // in boot() cannot land first — the controller has no such constructor yet, and static analysis
        // refuses the plugin — nor second, because this very judge refuses the controller. Registering the
        // parameter's TYPE references no controller, so it lands alone, and then the controller builds.
        self::assertStringContainsString("1. In Blog::boot(), register what the parameter asks for under its type:", (string) $r['error']);
        self::assertStringContainsString('$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class, ', (string) $r['error']);
        self::assertStringContainsString('2. implement BlogController again', (string) $r['error']);
    }

    /** The positive control of the refusal: the SAME controller, registered in boot(), lands and says it was built. */
    public function testTheSameControllerRegisteredInBootLands(): void
    {
        $this->plugin('$this->container->registerService(BlogController::class, new BlogController(new \\App\\Plugins\\Blog\\Services\\Posts()));');

        $r = $this->implement($this->controller(
            "use App\\Plugins\\Blog\\Services\\PostsInterface;\n",
            'private readonly PostsInterface $posts',
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog builds it through the container)', (string) $r['verified']);
        self::assertStringContainsString('PostsInterface $posts', (string) file_get_contents($this->controllerFile()));
    }

    /**
     * The first step of the refusal, followed: the plugin registers the interface under its type (a line that
     * names no controller, so it lands on its own), and the same controller then builds and lands.
     */
    public function testRegisteringTheParameterTypeInBootLetsTheSameControllerLand(): void
    {
        $this->plugin('$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class, new \\App\\Plugins\\Blog\\Services\\Posts());');

        $r = $this->implement($this->controller(
            "use App\\Plugins\\Blog\\Services\\PostsInterface;\n",
            'private readonly PostsInterface $posts',
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog builds it through the container)', (string) $r['verified']);
    }

    /** A concrete class the container can build needs no registration: autowiring is not the defect. */
    public function testAConcreteDependencyIsAutowired(): void
    {
        $r = $this->implement($this->controller(
            "use App\\Plugins\\Blog\\Services\\Posts;\n",
            'private readonly Posts $posts',
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog', (string) $r['verified']);
    }

    /** A constructor failure names the stage and keeps the application message private. */
    public function testAConstructorThatThrowsIsRefusedWithoutExposingItsMessage(): void
    {
        $content = str_replace(
            "final class BlogController\n{\n",
            "final class BlogController\n{\n    public function __construct()\n    {\n        throw new \\RuntimeException('no posts table yet');\n    }\n\n",
            $this->scaffold(),
        );

        $r = $this->implement($content);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('controller construction failed', (string) $r['error']);
        self::assertStringNotContainsString('no posts table yet', (string) $r['error']);
        self::assertSame([], $r['diagnostic']['result']['unresolvable'] ?? null);
    }

    /**
     * A class no route names is never built: the house would not build it either, and a judge that
     * constructs what nothing constructs invents the use. It lands, claiming no construction.
     */
    public function testAClassNoRouteNamesIsNotBuilt(): void
    {
        file_put_contents($this->root . '/src/Plugins/Blog/Services/Feed.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Blog\\Services;\n\nfinal class Feed\n{\n}\n");

        $r = $this->implement("<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Services;\n\n"
            . "use Milpa\\Interfaces\\Di\\DIContainerInterface;\n\nfinal class Feed\n{\n"
            . "    public function __construct(private readonly DIContainerInterface \$container)\n    {\n    }\n}\n", 'Feed');

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringNotContainsString('construction', (string) $r['verified']);
    }

    /**
     * A house that does not boot is not this judge's to refuse — the boot witness refuses it at the
     * promotion (0512/0515). The landing goes through and SAYS construction went unjudged, and why.
     */
    public function testAHouseThatDoesNotBootLeavesConstructionUnjudgedAndSaysSo(): void
    {
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nthrow new \\RuntimeException('the store is not configured');\n");

        $r = $this->implement($this->controller(
            "use Milpa\\Interfaces\\Di\\DIContainerInterface;\n",
            'private readonly DIContainerInterface $container',
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction unjudged', (string) $r['verified']);
        self::assertStringContainsString('house boot failed', (string) $r['verified']);
        self::assertStringNotContainsString('the store is not configured', (string) $r['verified']);
        self::assertStringNotContainsString($this->root, (string) $r['verified'], 'an absolute path reached the answer');
    }

    /** An app with no autoloader cannot be booted; the answer says so rather than claiming a build. */
    public function testWithoutAnAutoloaderConstructionIsUnjudged(): void
    {
        unlink($this->root . '/vendor/autoload.php');

        $r = $this->implement($this->controller(
            "use Milpa\\Interfaces\\Di\\DIContainerInterface;\n",
            'private readonly DIContainerInterface $container',
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction unjudged — this app has no vendor/autoload.php', (string) $r['verified']);
    }

    /** A child that answers nothing (here, a PHP binary that cannot start) leaves construction unjudged, and says so. */
    public function testAProbeThatAnswersNothingIsUnjudgedNotBuilt(): void
    {
        $r = (new ImplementHandler(new RootResolver($this->root), construction: new ConstructionProbe('false')))
            ->handle(['plugin' => 'Blog', 'class' => 'BlogController', 'content' => $this->scaffold()]);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction unjudged — the house gave no answer when booted (exit 1)', (string) $r['verified']);
    }

    /** `edit` lands through the same gate, so it inherits the judge: an edit that adds the container is refused. */
    public function testAnEditThatAsksForTheContainerIsRefusedToo(): void
    {
        $r = (new ImplementHandler(new RootResolver($this->root)))->edit([
            'plugin' => 'Blog',
            'class' => 'BlogController',
            'edits' => [[
                'find' => "final class BlogController\n{\n",
                'replace' => "final class BlogController\n{\n    public function __construct(private readonly \\Milpa\\Interfaces\\Di\\DIContainerInterface \$container)\n    {\n    }\n\n",
            ]],
        ]);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('$container', (string) $r['error']);
        self::assertSame($this->scaffold(), (string) file_get_contents($this->controllerFile()));
    }

    /**
     * `ConstructionProbe::refusal()` must never suggest registering `RepositoryInterface::class` or
     * `AtomicRepository::class` in `boot()`, must explain lazy-factory typed collaborators instead, and
     * must deduplicate repeated custom interface types.
     */
    public function testRefusalNeverSuggestsRegisteringSharedRepositoryInterfacesAndDeduplicatesCustomTypes(): void
    {
        $singleRepo = ConstructionProbe::refusal('Panel', 'PanelController', ['GET /panel'], 'controller construction failed', [
            ['parameter' => '$organizations', 'type' => 'Milpa\\Data\\RepositoryInterface'],
        ]);
        $twoRepos = ConstructionProbe::refusal('Panel', 'PanelController', ['GET /panel'], 'controller construction failed', [
            ['parameter' => '$organizations', 'type' => 'Milpa\\Data\\RepositoryInterface'],
            ['parameter' => '$athletes', 'type' => 'Milpa\\Data\\RepositoryInterface'],
        ]);
        $atomic = ConstructionProbe::refusal('Panel', 'PanelController', ['GET /panel'], 'controller construction failed', [
            ['parameter' => '$organizations', 'type' => '\\Milpa\\Data\\AtomicRepository'],
        ]);
        $mixed = ConstructionProbe::refusal('Panel', 'PanelController', ['GET /panel'], 'controller construction failed', [
            ['parameter' => '$organizations', 'type' => 'Milpa\\Data\\RepositoryInterface'],
            ['parameter' => '$primary', 'type' => '\\App\\Plugins\\Blog\\Services\\PostsInterface'],
            ['parameter' => '$secondary', 'type' => 'App\\Plugins\\Blog\\Services\\PostsInterface'],
            ['parameter' => '$container', 'type' => '\\Milpa\\Interfaces\\Di\\DIContainerInterface'],
        ]);

        foreach (['single' => $singleRepo, 'two' => $twoRepos, 'atomic' => $atomic, 'mixed' => $mixed] as $case => $message) {
            self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', $message, $case);
            self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $message, $case);
            self::assertStringContainsString("Entity::class . 'Repository'", $message, $case);
            self::assertStringContainsString('ServiceRedefinitionException or is silently ignored', $message, $case);
            self::assertStringContainsString('create a dedicated typed collaborator/service class first', $message, $case);
            self::assertStringContainsString('lazy closure factory', $message, $case);
            self::assertStringContainsString('$this->container->get(Entity::class . \'Repository\')', $message, $case);
            self::assertStringContainsString('make crud', $message, $case);
        }

        foreach (['single' => $singleRepo, 'two' => $twoRepos, 'atomic' => $atomic] as $case => $message) {
            self::assertStringNotContainsString('SomeInterface::class', $message, $case);
            self::assertStringContainsString('1. Create your dedicated typed collaborator class', $message, $case);
        }

        self::assertStringContainsString('Do not take the container:', $mixed);
        self::assertStringNotContainsString('registerService(\\Milpa\\Interfaces\\Di\\DIContainerInterface::class', $mixed);
        self::assertSame(
            1,
            substr_count($mixed, '$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class,'),
            'repeated custom interface types must be deduplicated in registerService guidance',
        );
        self::assertStringContainsString('1. Create your dedicated typed collaborator class for the repository lookup(s)', $mixed);
        self::assertStringContainsString('register that typed collaborator with the lazy closure factory above AND register the non-repository interface(s)', $mixed);
        self::assertStringContainsString('fills $primary, $secondary.', $mixed);
        self::assertStringNotContainsString('fills $organizations', $mixed);

        $sharedUnknown = ConstructionProbe::refusalFor('Panel', 'Panel', [
            'routes' => ['GET /panel'],
            'shared_repositories' => ['\\Milpa\\Data\\RepositoryInterface', '\\Milpa\\Data\\AtomicRepository'],
        ]);
        self::assertStringContainsString('Milpa\\Data\\RepositoryInterface, Milpa\\Data\\AtomicRepository', $sharedUnknown);
        self::assertStringNotContainsString('\\\\Milpa\\', $sharedUnknown);
        self::assertStringContainsString('from the plugin or config/boot.php that registered it', $sharedUnknown);
        self::assertStringNotContainsString('from Panel::boot()', $sharedUnknown);
        self::assertStringContainsString('$this->container->registerService(MyController::class, fn (): MyController => new MyController(', $sharedUnknown);
        self::assertStringNotContainsString('registerService(Panel::class', $sharedUnknown);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', $sharedUnknown);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $sharedUnknown);

        $sharedInnocentController = ConstructionProbe::sharedRepositoryRefusal(
            'Panel',
            'PanelController',
            ['GET /panel'],
            ['Milpa\\Data\\RepositoryInterface'],
            ['Milpa\\Data\\RepositoryInterface' => 'Catalog.php:24'],
        );
        self::assertStringContainsString('Registered at: Milpa\\Data\\RepositoryInterface (Catalog.php:24).', $sharedInnocentController);
        self::assertStringContainsString('at Catalog.php:24:', $sharedInnocentController);
        self::assertStringNotContainsString('Panel::boot()', $sharedInnocentController);
        self::assertStringContainsString('$this->container->registerService(MyController::class, fn (): MyController => new MyController(', $sharedInnocentController);
        self::assertStringNotContainsString('new PanelController(', $sharedInnocentController);
        self::assertStringContainsString('already a valid final wiring', $sharedInnocentController);

        $sharedRepoController = ConstructionProbe::sharedRepositoryRefusal(
            'Panel',
            'PanelController',
            ['GET /panel'],
            ['Milpa\\Data\\RepositoryInterface'],
            ['Milpa\\Data\\RepositoryInterface' => 'Panel.php:24'],
            targetTakesRepository: true,
        );
        self::assertStringContainsString('$this->container->registerService(PanelController::class, fn (): PanelController => new PanelController(', $sharedRepoController);
    }

    /**
     * A controller asking for two `RepositoryInterface` parameters is refused without `registerService` advice,
     * and directly registering `RepositoryInterface::class` or `AtomicRepository::class` in `boot()` is refused
     * fail-closed (for both eager instances and lazy factories, and leading-backslash keys).
     */
    public function testControllerRepositoryParametersAndSharedRepositoryRegistrationsAreRefusedFailClosed(): void
    {
        $this->writeEntity('Blog', 'Organization');
        $this->writeEntity('Blog', 'Athlete');
        $twoRepoController = $this->controller(
            "use Milpa\\Data\\RepositoryInterface;\n",
            'private readonly RepositoryInterface $organizations, private readonly RepositoryInterface $athletes',
        );
        $before = (string) file_get_contents($this->controllerFile());

        // 1. Unregistered: refused without telling the author to register RepositoryInterface::class.
        $unregistered = $this->implement($twoRepoController);
        self::assertFalse($unregistered['ok']);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', (string) $unregistered['error']);
        self::assertStringContainsString('lazy closure factory', (string) $unregistered['error']);
        self::assertSame($before, (string) file_get_contents($this->controllerFile()));

        // 2. Directly registering RepositoryInterface::class in boot() (eager, lazy, or leading backslash) MUST fail closed.
        foreach ([
            'eager RepositoryInterface' => [
                '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));',
                ['Milpa\\Data\\RepositoryInterface'],
            ],
            'lazy RepositoryInterface' => [
                '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, static fn (): \\Milpa\\Data\\RepositoryInterface => new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));',
                ['Milpa\\Data\\RepositoryInterface'],
            ],
            'leading-backslash RepositoryInterface' => [
                '$this->container->registerService(\'\\\\Milpa\\\\Data\\\\RepositoryInterface\', new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));',
                ['Milpa\\Data\\RepositoryInterface'],
            ],
            'AtomicRepository' => [
                '$this->container->registerService(\'Milpa\\\\Data\\\\AtomicRepository\', new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));',
                ['Milpa\\Data\\AtomicRepository'],
            ],
        ] as $case => [$bootLine, $expectedShared]) {
            $this->plugin($bootLine);
            $shared = $this->implement($twoRepoController);
            self::assertFalse($shared['ok'], "{$case} must be refused fail-closed");
            self::assertSame('container', $shared['diagnostic']['phase'] ?? null, $case);
            self::assertSame($expectedShared, $shared['diagnostic']['result']['shared_repositories'] ?? null, $case);
            self::assertMatchesRegularExpression('/^Blog\.php:\d+$/', (string) ($shared['diagnostic']['result']['shared_repository_origins'][$expectedShared[0]] ?? ''), $case);
            self::assertStringContainsString($expectedShared[0], (string) $shared['error'], $case);
            self::assertStringContainsString("Entity::class . 'Repository'", (string) $shared['error'], $case);
            self::assertStringContainsString('lazy closure factory', (string) $shared['error'], $case);
            self::assertStringContainsString('$this->container->registerService(BlogController::class, fn (): BlogController => new BlogController(', (string) $shared['error'], $case);
            self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', (string) $shared['error'], $case);
            self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', (string) $shared['error'], $case);
            self::assertSame($before, (string) file_get_contents($this->controllerFile()), $case);
        }
    }

    /** The `make crud` pattern registers `Entity::class . 'Repository'` and `Controller::class` directly, never `RepositoryInterface::class`. */
    public function testMakeCrudDirectControllerRegistrationPasses(): void
    {
        $this->writeEntity('Blog', 'Organization');
        $this->plugin(<<<'PHP'
            $orgRepo = new \Milpa\Data\InMemoryRepository(\App\Plugins\Blog\Entities\Organization::class);
            $this->container->registerService(\App\Plugins\Blog\Entities\Organization::class . 'Repository', $orgRepo);
            $this->container->registerService(BlogController::class, new BlogController($orgRepo));
            PHP);

        $r = $this->implement($this->controller(
            "use Milpa\\Data\\RepositoryInterface;\n",
            'private readonly RepositoryInterface $organizations',
        ));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog builds it through the container)', (string) $r['verified']);
    }

    /**
     * Cross-plugin typed collaborator registered via a lazy closure factory in `boot()` passes regardless
     * of plugin boot order, throws no `ServiceRedefinitionException`, and hands distinct repositories.
     */
    public function testCrossPluginLazyFactoryTypedCollaboratorPassesAndHandsDistinctRepositories(): void
    {
        foreach (['Organizations/Entities', 'Athletes/Entities', 'Panel/Controllers', 'Panel/Services'] as $dir) {
            mkdir($this->root . '/src/Plugins/' . $dir, 0o775, true);
        }
        $this->writeEntity('Organizations', 'Organization');
        $this->writeEntity('Athletes', 'Athlete');

        file_put_contents($this->root . '/src/Plugins/Organizations/Organizations.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Organizations;

            use App\Plugins\Organizations\Entities\Organization;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Data\InMemoryRepository;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Organizations', type: 'Service')]
            final class Organizations implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container)
                {
                }

                public function boot(): void
                {
                    $repo = new InMemoryRepository(Organization::class);
                    $repo->save(new Organization(null, 'Club Norte'));
                    $this->container->registerService(Organization::class . 'Repository', $repo);
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Athletes/Athletes.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Athletes;

            use App\Plugins\Athletes\Entities\Athlete;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Data\InMemoryRepository;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Athletes', type: 'Service')]
            final class Athletes implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container)
                {
                }

                public function boot(): void
                {
                    $repo = new InMemoryRepository(Athlete::class);
                    $repo->save(new Athlete(null, 'Ana Perez'));
                    $this->container->registerService(Athlete::class . 'Repository', $repo);
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Panel/Services/PanelData.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel\Services;

            use App\Plugins\Athletes\Entities\Athlete;
            use App\Plugins\Organizations\Entities\Organization;
            use Milpa\Data\RepositoryInterface;

            final readonly class PanelData
            {
                /**
                 * @param RepositoryInterface<Organization> $organizations
                 * @param RepositoryInterface<Athlete>      $athletes
                 */
                public function __construct(
                    public RepositoryInterface $organizations,
                    public RepositoryInterface $athletes,
                ) {
                }
            }

            PHP);
        file_put_contents($this->root . '/src/Plugins/Panel/Panel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel;

            use App\Plugins\Athletes\Entities\Athlete;
            use App\Plugins\Organizations\Entities\Organization;
            use App\Plugins\Panel\Controllers\PanelController;
            use App\Plugins\Panel\Services\PanelData;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Http\HttpMethod;
            use Milpa\Http\Routing\HandlerReference;
            use Milpa\Http\Routing\Route;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Runtime\Http\RouteProviderInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Panel', type: 'Web')]
            final class Panel implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface $container)
                {
                }

                public function boot(): void
                {
                    $this->container->registerService(
                        PanelData::class,
                        fn (): PanelData => new PanelData(
                            $this->container->get(Organization::class . 'Repository'),
                            $this->container->get(Athlete::class . 'Repository'),
                        ),
                    );
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}

                /** @return list<Route> */
                public function routes(): array
                {
                    return [new Route(path: '/panel', methods: HttpMethod::GET, name: 'panel_index', handler: new HandlerReference(PanelController::class, 'index'))];
                }
            }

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
                    return new Response(200, [], 'scaffold');
                }
            }

            PHP);
        // Boot Panel FIRST (before Organizations and Athletes) to prove lazy factory immunity to boot order.
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Panel\\Panel::class, \\App\\Plugins\\Organizations\\Organizations::class, \\App\\Plugins\\Athletes\\Athletes::class]];\n");

        $panelController = <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Panel\Controllers;

            use App\Plugins\Panel\Services\PanelData;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;

            final class PanelController
            {
                public function __construct(private readonly PanelData $data)
                {
                }

                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    $payload = [
                        'organizations' => array_map(static fn (object $o): array => [$o::class, $o->name], $this->data->organizations->all()),
                        'athletes' => array_map(static fn (object $a): array => [$a::class, $a->name], $this->data->athletes->all()),
                    ];

                    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($payload));
                }
            }

            PHP;

        $r = (new ImplementHandler(new RootResolver($this->root)))
            ->handle(['plugin' => 'Panel', 'class' => 'PanelController', 'content' => $panelController]);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction (GET /panel builds it through the container)', (string) $r['verified']);

        exec(\PHP_BINARY . ' -r ' . escapeshellarg(
            'require ' . var_export($this->root . '/vendor/autoload.php', true) . ';'
            . '$boot = require ' . var_export($this->root . '/config/boot.php', true) . ';'
            . '$kernel = \Milpa\Runtime\Kernel::boot(["root" => ' . var_export($this->root, true) . ', "plugins" => $boot["plugins"], "config" => [], "container" => $boot["container"]]);'
            . '$controller = $kernel->container()->get(\App\Plugins\Panel\Controllers\PanelController::class);'
            . 'echo (string) $controller->index(new \Nyholm\Psr7\ServerRequest("GET", "/panel"))->getBody();',
        ) . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertSame(
            [
                'organizations' => [['App\\Plugins\\Organizations\\Entities\\Organization', 'Club Norte']],
                'athletes' => [['App\\Plugins\\Athletes\\Entities\\Athlete', 'Ana Perez']],
            ],
            json_decode(implode("\n", $out), true),
            'each typed repository field must receive its own entity rows with zero cross-contamination',
        );
    }

    /**
     * Escaping a house that ALREADY has a shared `RepositoryInterface::class` registration on disk alongside
     * a routed controller taking two `RepositoryInterface` parameters succeeds in ONE plugin edit by replacing
     * the shared binding with an explicit lazy factory for the controller, then unblocking controller edits.
     */
    public function testExistingHouseWithSharedRepositoryRegistrationEscapesDeadlockInOnePluginEdit(): void
    {
        $this->writeEntity('Blog', 'Organization');
        $this->writeEntity('Blog', 'Athlete');
        file_put_contents($this->root . '/src/Plugins/Blog/Services/PanelData.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Services;

            use App\Plugins\Blog\Entities\Athlete;
            use App\Plugins\Blog\Entities\Organization;
            use Milpa\Data\RepositoryInterface;

            final readonly class PanelData
            {
                /**
                 * @param RepositoryInterface<Organization> $organizations
                 * @param RepositoryInterface<Athlete>      $athletes
                 */
                public function __construct(
                    public RepositoryInterface $organizations,
                    public RepositoryInterface $athletes,
                ) {
                }
            }

            PHP);
        $sharedLine = '$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, $this->container->get(\\App\\Plugins\\Blog\\Entities\\Organization::class . \'Repository\'));';
        $this->plugin(<<<PHP
            \$this->container->registerService(\\App\\Plugins\\Blog\\Entities\\Organization::class . 'Repository', new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));
                    \$this->container->registerService(\\App\\Plugins\\Blog\\Entities\\Athlete::class . 'Repository', new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Athlete::class));
                    {$sharedLine}
            PHP);
        file_put_contents($this->controllerFile(), $this->controller(
            "use Milpa\\Data\\RepositoryInterface;\n",
            'private readonly RepositoryInterface $organizations, private readonly RepositoryInterface $athletes',
        ));

        $handler = new ImplementHandler(new RootResolver($this->root));

        // 1. Naive move A: keeping shared binding while adding PanelData -> refused with explicit single-edit escape.
        $panelDataLine = '$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PanelData::class, fn (): \\App\\Plugins\\Blog\\Services\\PanelData => new \\App\\Plugins\\Blog\\Services\\PanelData($this->container->get(\\App\\Plugins\\Blog\\Entities\\Organization::class . \'Repository\'), $this->container->get(\\App\\Plugins\\Blog\\Entities\\Athlete::class . \'Repository\')));';
        $naiveA = $handler->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [['find' => $sharedLine, 'replace' => $sharedLine . "\n        " . $panelDataLine]],
        ]);
        self::assertFalse($naiveA['ok']);
        self::assertStringContainsString('To escape an existing shared registration without a deadlock', (string) $naiveA['error']);
        self::assertStringContainsString('replace it in ONE edit', (string) $naiveA['error']);
        self::assertStringContainsString('already a valid final wiring', (string) $naiveA['error']);
        self::assertStringContainsString('1. Create the typed collaborator class file', (string) $naiveA['error']);
        self::assertStringContainsString('temporarily remove MyController\'s explicit factory and its route.', (string) $naiveA['error']);
        self::assertStringContainsString('4. Restore MyController\'s route in the plugin.', (string) $naiveA['error']);

        // 2. Naive move B: editing controller to take PanelData while shared binding still exists -> refused.
        $panelDataController = $this->controller(
            "use App\\Plugins\\Blog\\Services\\PanelData;\n",
            'private readonly PanelData $data',
        );
        self::assertFalse($handler->handle(['plugin' => 'Blog', 'class' => 'BlogController', 'content' => $panelDataController])['ok']);

        // 3. Naive move C: removing shared binding and adding PanelData while controller still expects RepositoryInterface -> refused.
        self::assertFalse($handler->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [['find' => $sharedLine, 'replace' => $panelDataLine]],
        ])['ok']);

        // 4. Documented single-edit escape: replace shared binding with explicit lazy controller factory (already valid final wiring).
        $controllerFactory = '$this->container->registerService(BlogController::class, fn (): BlogController => new BlogController($this->container->get(\\App\\Plugins\\Blog\\Entities\\Organization::class . \'Repository\'), $this->container->get(\\App\\Plugins\\Blog\\Entities\\Athlete::class . \'Repository\')));';
        $escaped = $handler->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [['find' => $sharedLine, 'replace' => $controllerFactory]],
        ]);
        self::assertTrue($escaped['ok'], (string) ($escaped['error'] ?? ''));

        // 5. Once escaped, editing the controller body lands cleanly right away.
        $controllerEdit = $handler->edit([
            'plugin' => 'Blog',
            'class' => 'BlogController',
            'edits' => [['find' => "return new Response(200, [], 'blog');", 'replace' => "return new Response(200, [], 'escaped');"]],
        ]);
        self::assertTrue($controllerEdit['ok'], (string) ($controllerEdit['error'] ?? ''));

        // 6. Optional 4-step refactor to PanelData lands green at EVERY step:
        //    Step 1: PanelData class file already created above.
        //    Step 2: In one plugin edit, register PanelData lazy factory and temporarily remove controller factory + route.
        $routeLine = "new Route(path: '/blog', methods: HttpMethod::GET, name: 'blog_index', handler: new HandlerReference(BlogController::class, 'index'))";
        $step2 = $handler->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [
                ['find' => $controllerFactory, 'replace' => $panelDataLine],
                ['find' => "return [{$routeLine}];", 'replace' => 'return [];'],
            ],
        ]);
        self::assertTrue($step2['ok'], (string) ($step2['error'] ?? ''));

        //    Step 3: Update BlogController::__construct(...) to accept PanelData.
        $step3 = $handler->handle(['plugin' => 'Blog', 'class' => 'BlogController', 'content' => $panelDataController]);
        self::assertTrue($step3['ok'], (string) ($step3['error'] ?? ''));

        //    Step 4: Restore BlogController's route in Blog::routes() — container autowires PanelData cleanly.
        $step4 = $handler->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [['find' => 'return [];', 'replace' => "return [{$routeLine}];"]],
        ]);
        self::assertTrue($step4['ok'], (string) ($step4['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog builds it through the container)', (string) $step4['verified']);
        self::assertSame(
            ['routes' => ['GET /blog'], 'built' => true],
            (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Controllers\\BlogController'),
        );

        // 7. Controller two-defect surface: shared repository + unregistered custom interface surfaces both defects.
        $this->plugin(<<<PHP
            \$this->container->registerService(\\App\\Plugins\\Blog\\Entities\\Organization::class . 'Repository', new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));
                    {$sharedLine}
            PHP);
        $twoDefects = $this->implement($this->controller(
            "use App\\Plugins\\Blog\\Services\\PostsInterface;\nuse Milpa\\Data\\RepositoryInterface;\n",
            'private readonly RepositoryInterface $organizations, private readonly PostsInterface $posts',
        ));
        self::assertFalse($twoDefects['ok']);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $twoDefects['diagnostic']['result']['shared_repositories'] ?? null);
        self::assertSame(
            [['parameter' => '$posts', 'type' => 'App\\Plugins\\Blog\\Services\\PostsInterface']],
            $twoDefects['diagnostic']['result']['unresolvable'] ?? null,
        );
        self::assertStringContainsString('Additional unresolvable dependency on «BlogController»:', (string) $twoDefects['error']);
        self::assertStringContainsString('$posts (App\\Plugins\\Blog\\Services\\PostsInterface)', (string) $twoDefects['error']);
    }

    /**
     * Shared repository refusals report the true registration origin (another plugin, `config/boot.php`,
     * or neutral fallback for raw underlying container writes) and never falsely blame an innocent plugin.
     */
    public function testSharedRepositoryRefusalNamesTrueRegistrationOriginWithoutFalseBlame(): void
    {
        mkdir($this->root . '/src/Plugins/Catalog/Entities', 0o775, true);
        $this->writeEntity('Catalog', 'Item');
        file_put_contents($this->root . '/src/Plugins/Catalog/Catalog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Catalog;

            use App\Plugins\Catalog\Entities\Item;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Data\InMemoryRepository;
            use Milpa\Data\RepositoryInterface;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Catalog', type: 'Service')]
            final class Catalog implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}

                public function boot(): void
                {
                    $this->container->registerService(RepositoryInterface::class, new InMemoryRepository(Item::class));
                }

                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Catalog\\Catalog::class, \\App\\Plugins\\Blog\\Blog::class]];\n");

        // 1. Cross-plugin blame: Catalog registered RepositoryInterface; implementing clean BlogController names Catalog.php:<line>, never Blog::boot().
        $crossController = $this->implement($this->scaffold());
        self::assertFalse($crossController['ok']);
        self::assertMatchesRegularExpression('/^Catalog\.php:\d+$/', (string) ($crossController['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''));
        self::assertMatchesRegularExpression('/Registered at: Milpa\\\\Data\\\\RepositoryInterface \(Catalog\.php:\d+\)\./', (string) $crossController['error']);
        self::assertMatchesRegularExpression('/at Catalog\.php:\d+:/', (string) $crossController['error']);
        self::assertStringNotContainsString('Blog::boot()', (string) $crossController['error']);
        self::assertStringContainsString('$this->container->registerService(MyController::class, fn (): MyController => new MyController(', (string) $crossController['error']);
        self::assertStringNotContainsString('new BlogController(', (string) $crossController['error']);

        // Editing clean Blog plugin also names Catalog.php:<line>, never Blog::boot().
        $crossPlugin = (new ImplementHandler(new RootResolver($this->root)))->edit([
            'plugin' => 'Blog',
            'class' => 'Blog',
            'edits' => [['find' => "public function disable(): void\n    {\n    }", 'replace' => "public function disable(): void\n    {\n        // clean edit\n    }"]],
        ]);
        self::assertFalse($crossPlugin['ok']);
        self::assertMatchesRegularExpression('/at Catalog\.php:\d+:/', (string) $crossPlugin['error']);
        self::assertStringNotContainsString('Blog::boot()', (string) $crossPlugin['error']);

        // 2. config/boot.php origin: names boot.php:<line>, never Blog::boot().
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
            <?php

            $container = new \Milpa\Container\DIContainer();
            $container->registerService(\Milpa\Data\RepositoryInterface::class, new \Milpa\Data\InMemoryRepository(\App\Plugins\Catalog\Entities\Item::class));

            return ['container' => $container, 'plugins' => [\App\Plugins\Blog\Blog::class]];
            PHP);
        $fromBoot = $this->implement($this->scaffold());
        self::assertFalse($fromBoot['ok']);
        self::assertSame('boot.php:4', $fromBoot['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? null);
        self::assertStringContainsString('Registered at: Milpa\\Data\\RepositoryInterface (boot.php:4).', (string) $fromBoot['error']);
        self::assertStringContainsString('at boot.php:4:', (string) $fromBoot['error']);
        self::assertStringNotContainsString('Blog::boot()', (string) $fromBoot['error']);

        // 3. Unknown origin via raw underlying container set(): neutral fallback, never blames Blog::boot().
        file_put_contents($this->root . '/config/boot.php', <<<'PHP'
            <?php

            $container = new \Milpa\Container\DIContainer();
            $container->getContainer()->set(\Milpa\Data\RepositoryInterface::class, new \Milpa\Data\InMemoryRepository(\App\Plugins\Catalog\Entities\Item::class));

            return ['container' => $container, 'plugins' => [\App\Plugins\Blog\Blog::class]];
            PHP);
        $unknownOrigin = $this->implement($this->scaffold());
        self::assertFalse($unknownOrigin['ok']);
        self::assertArrayNotHasKey('shared_repository_origins', $unknownOrigin['diagnostic']['result'] ?? []);
        self::assertStringContainsString('from the plugin or config/boot.php that registered it', (string) $unknownOrigin['error']);
        self::assertStringNotContainsString('Blog::boot()', (string) $unknownOrigin['error']);
    }

    /** An unrouted plain helper/collaborator class lands cleanly even when a shared repository exists in the container. */
    public function testUnroutedCollaboratorClassLandsCleanlyEvenWhenSharedRepositoryExists(): void
    {
        $this->writeEntity('Blog', 'Organization');
        $this->plugin('$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Blog\\Entities\\Organization::class));');
        file_put_contents($this->root . '/src/Plugins/Blog/Services/PanelData.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Blog\\Services;\n\nfinal class PanelData {}\n");

        $r = $this->implement(<<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Services;

            use App\Plugins\Blog\Entities\Organization;
            use Milpa\Data\RepositoryInterface;

            final readonly class PanelData
            {
                /** @param RepositoryInterface<Organization> $organizations */
                public function __construct(public RepositoryInterface $organizations) {}
            }
            PHP, 'PanelData');

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame(['routes' => []], (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Blog\\Services\\PanelData'));
    }

    /** A controller taking both a `RepositoryInterface` and a custom interface lands in one pass when following the ordered steps. */
    public function testMixedControllerWithRepositoryAndCustomInterfaceLandsFollowingOrderedSteps(): void
    {
        $this->writeEntity('Blog', 'Organization');
        $mixedController = $this->controller(
            "use App\\Plugins\\Blog\\Services\\PostsInterface;\nuse Milpa\\Data\\RepositoryInterface;\n",
            'private readonly RepositoryInterface $organizations, private readonly PostsInterface $posts',
        );

        $refused = $this->implement($mixedController);
        self::assertFalse($refused['ok']);
        $error = (string) $refused['error'];
        self::assertStringContainsString('1. Create your dedicated typed collaborator class for the repository lookup(s)', $error);
        self::assertStringContainsString('register that typed collaborator with the lazy closure factory above AND register the non-repository interface(s)', $error);
        self::assertStringContainsString('$this->container->registerService(\\App\\Plugins\\Blog\\Services\\PostsInterface::class,', $error);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\RepositoryInterface::class', $error);

        // Step 1: create typed collaborator class first.
        file_put_contents($this->root . '/src/Plugins/Blog/Services/OrgStore.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Blog\Services;

            use App\Plugins\Blog\Entities\Organization;
            use Milpa\Data\RepositoryInterface;

            final readonly class OrgStore
            {
                /** @param RepositoryInterface<Organization> $organizations */
                public function __construct(public RepositoryInterface $organizations) {}
            }
            PHP);

        // Step 2: register BOTH OrgStore lazy factory AND PostsInterface in Blog::boot().
        $this->plugin(<<<'PHP'
            $this->container->registerService(\App\Plugins\Blog\Entities\Organization::class . 'Repository', new \Milpa\Data\InMemoryRepository(\App\Plugins\Blog\Entities\Organization::class));
                    $this->container->registerService(\App\Plugins\Blog\Services\OrgStore::class, fn (): \App\Plugins\Blog\Services\OrgStore => new \App\Plugins\Blog\Services\OrgStore($this->container->get(\App\Plugins\Blog\Entities\Organization::class . 'Repository')));
                    $this->container->registerService(\App\Plugins\Blog\Services\PostsInterface::class, new \App\Plugins\Blog\Services\Posts());
            PHP);

        // Step 3: update controller constructor to take OrgStore + PostsInterface and implement again.
        $landed = $this->implement($this->controller(
            "use App\\Plugins\\Blog\\Services\\OrgStore;\nuse App\\Plugins\\Blog\\Services\\PostsInterface;\n",
            'private readonly OrgStore $organizations, private readonly PostsInterface $posts',
        ));
        self::assertTrue($landed['ok'], (string) ($landed['error'] ?? ''));
        self::assertStringContainsString('construction (GET /blog builds it through the container)', (string) $landed['verified']);
    }

    /** Writes a minimal `EntityInterface` class under `src/Plugins/<plugin>/Entities/<name>.php`. */
    private function writeEntity(string $plugin, string $name): void
    {
        $dir = $this->root . '/src/Plugins/' . $plugin . '/Entities';
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        file_put_contents($dir . '/' . $name . '.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\{$plugin}\\Entities;

            use Milpa\\Data\\EntityInterface;

            final readonly class {$name} implements EntityInterface
            {
                public function __construct(public int|string|null \$id, public string \$name)
                {
                }

                public function id(): int|string|null
                {
                    return \$this->id;
                }

                public function toArray(): array
                {
                    return ['id' => \$this->id, 'name' => \$this->name];
                }

                public static function fromArray(array \$row): static
                {
                    return new self(\$row['id'] ?? null, (string) (\$row['name'] ?? ''));
                }
            }

            PHP);
    }
}
