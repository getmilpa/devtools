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

namespace Milpa\DevTools\Tests\Make;

use Milpa\Data\InMemoryRepository;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Generators\PluginGenerator;
use Milpa\DevTools\Make\Generators\TestGenerator;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Tests\Fixtures\ResolverToldTheName;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cross-plugin `entity=<Plugin>/<Entity>` resolution and fail-closed `--needs` validation for
 * {@see OperationGenerator}.
 */
final class CrossPluginEntityAndNeedsTest extends TestCase
{
    private static int $n = 0;

    private string $root;
    private string $outside;
    private string $plugin;
    private string $otherPlugin;

    protected function setUp(): void
    {
        $suffix = (++self::$n) . 'x' . getmypid();
        $this->root = sys_get_temp_dir() . '/milpa-devtools-cross-' . bin2hex(random_bytes(4));
        $this->outside = sys_get_temp_dir() . '/milpa-devtools-outside-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->outside, 0o775, true);
        file_put_contents($this->root . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
        file_put_contents($this->root . '/config/plugins.php', "<?php\nreturn [];\n");

        $this->plugin = 'Enrollment' . $suffix;
        $this->otherPlugin = 'Academias' . $suffix;

        $this->write((new PluginGenerator())->generate(new GenerationContext($this->plugin, $this->plugin, ['flavor' => 'runtime'], $this->root)));
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Athlete', ['flavor' => 'runtime', 'fields' => 'full_name:string'], $this->root)));
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Item', ['flavor' => 'runtime', 'fields' => 'label:string'], $this->root)));

        $this->write((new PluginGenerator())->generate(new GenerationContext($this->otherPlugin, $this->otherPlugin, ['flavor' => 'runtime'], $this->root)));
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->otherPlugin, 'Organization', ['flavor' => 'runtime', 'fields' => 'slug:string'], $this->root)));
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->otherPlugin, 'Item', ['flavor' => 'runtime', 'fields' => 'code:string'], $this->root)));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->outside));
    }

    public function testCrossPluginAndLocalEntitiesGenerateImportsContractsAndTwoArgResolver(): void
    {
        $result = $this->make('RegisterAthlete', [
            'operation' => 'enrollment:register-athlete',
            'entity' => "Athlete, {$this->otherPlugin}/Organization",
            'fields' => 'full_name:string, slug:string',
        ]);
        $this->write($result);

        $op = (string) file_get_contents("{$this->root}/src/Plugins/{$this->plugin}/Operations/RegisterAthlete.php");
        $plugin = (string) file_get_contents("{$this->root}/src/Plugins/{$this->plugin}/{$this->plugin}.php");

        self::assertStringContainsString("use App\\Plugins\\{$this->plugin}\\Entities\\Athlete;\n", $op);
        self::assertStringContainsString("use App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization;\n", $op);
        self::assertSame(1, substr_count($op, "use Milpa\\Data\\RepositoryInterface;\n"));
        self::assertStringContainsString('Entity contract: new Athlete(int|string|null $id, string $full_name).', $op);
        self::assertStringContainsString('Entity contract: new Organization(int|string|null $id, string $slug).', $op);
        self::assertStringContainsString(
            "    /**\n     * @param RepositoryInterface<Athlete> \$athletes\n     * @param RepositoryInterface<Organization> \$organizations\n     *\n     * @return array<string, mixed>\n     */\n"
            . '    public function run(RepositoryInterface $athletes, RepositoryInterface $organizations): array',
            $op,
        );
        self::assertStringContainsString(
            "fn (string \$type, string \$name): object => (\$type === \\Milpa\\Data\\RepositoryInterface::class || \$type === 'Milpa\\\\Data\\\\AtomicRepository') "
            . "? \$this->container->get(match (\$name) { 'athletes' => \\App\\Plugins\\{$this->plugin}\\Entities\\Athlete::class . 'Repository', "
            . "'organizations' => \\App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization::class . 'Repository', default => \$type }) "
            . ': $this->container->get($type)',
            $plugin,
        );
        self::assertStringContainsString(
            "Its run() receives the repositories of Athlete (\$athletes) and {$this->otherPlugin}/Organization (\$organizations).",
            (string) $result->guidance,
        );
        $this->assertPhpLints($op);
        $this->assertPhpLints($plugin);

        $judge = (new TestGenerator())->generate(new GenerationContext($this->plugin, 'RegisterAthlete', [], $this->root))->files[0]->contents;
        self::assertStringContainsString("use App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization;", $judge);
        self::assertStringContainsString('$this->organizations = new InMemoryRepository(Organization::class);', $judge);
    }

    public function testCrossPluginMultiEntityOperationExecutesEndToEndWithSeparateRepositories(): void
    {
        if (!ResolverToldTheName::byTheInstalledCommand()) {
            self::markTestSkipped(ResolverToldTheName::OTHERWISE);
        }

        $result = $this->make('EnrollMember', [
            'operation' => 'enrollment:enroll-member',
            'entity' => "Athlete,{$this->otherPlugin}/Organization",
            'fields' => 'full_name:string',
        ]);
        $this->write($result);

        $opFile = "{$this->root}/src/Plugins/{$this->plugin}/Operations/EnrollMember.php";
        file_put_contents($opFile, (string) preg_replace(
            "/return \\['ok' => false.*?\\];/s",
            "return ['ok' => true, 'athletes' => \\count(\$athletes->all()), 'orgs' => array_map(static fn (Organization \$o): string => \$o->slug, \$organizations->all())];",
            (string) file_get_contents($opFile),
        ));

        foreach ([
            "{$this->root}/src/Plugins/{$this->plugin}/Entities/Athlete.php",
            "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/Organization.php",
            $opFile,
            "{$this->root}/src/Plugins/{$this->plugin}/{$this->plugin}.php",
        ] as $file) {
            require_once $file;
        }

        $athleteClass = "App\\Plugins\\{$this->plugin}\\Entities\\Athlete";
        $orgClass = "App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization";
        $athletesRepo = new InMemoryRepository($athleteClass);
        $athletesRepo->save($athleteClass::fromArray(['full_name' => 'Ana']));
        $orgsRepo = new InMemoryRepository($orgClass);
        $orgsRepo->save($orgClass::fromArray(['slug' => 'teamx-academy']));

        $repositories = [
            $athleteClass . 'Repository' => $athletesRepo,
            $orgClass . 'Repository' => $orgsRepo,
        ];
        $container = $this->createStub(DIContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id): object => $repositories[$id]);
        $pluginClass = "App\\Plugins\\{$this->plugin}\\{$this->plugin}";

        $answer = ((new $pluginClass($container))->operations()[0]->handler)(['full_name' => 'Ana']);

        self::assertSame(['ok' => true, 'athletes' => 1, 'orgs' => ['teamx-academy']], $answer);
    }

    public function testSingleCrossPluginEntityWiresBrandNewPluginAndMakeHandlerEndToEnd(): void
    {
        $brandNew = 'Reports' . self::$n . 'x' . getmypid();
        $handler = new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null);

        $made = $handler->handle([
            'what' => 'operation',
            'plugin' => $brandNew,
            'name' => 'CountOrganizations',
            'operation' => 'reports:count-organizations',
            'reads' => true,
            'entity' => "{$this->otherPlugin}/Organization",
        ]);

        self::assertTrue($made['ok'], (string) ($made['error'] ?? json_encode($made['postconditions'] ?? null)));
        $op = (string) file_get_contents("{$this->root}/src/Plugins/{$brandNew}/Operations/CountOrganizations.php");
        $plugin = (string) file_get_contents("{$this->root}/src/Plugins/{$brandNew}/{$brandNew}.php");

        self::assertStringContainsString("use App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization;\n", $op);
        self::assertStringContainsString('@param RepositoryInterface<Organization> $organizations', $op);
        self::assertStringContainsString('public function run(RepositoryInterface $organizations): array', $op);
        self::assertStringContainsString(
            "\\App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization::class . 'Repository'",
            $plugin,
        );
        self::assertStringContainsString("Its run() receives the repository of {$this->otherPlugin}/Organization.", (string) $made['guidance']);
        $this->assertPhpLints($op);
        $this->assertPhpLints($plugin);

        require_once "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/Organization.php";
        require_once "{$this->root}/src/Plugins/{$brandNew}/Operations/CountOrganizations.php";
        require_once "{$this->root}/src/Plugins/{$brandNew}/{$brandNew}.php";
        $asked = [];
        $container = $this->createStub(DIContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id) use (&$asked): object {
            $asked[] = $id;

            return new InMemoryRepository("App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization");
        });
        $pluginClass = "App\\Plugins\\{$brandNew}\\{$brandNew}";
        $derived = (new $pluginClass($container))->operations()[0];
        self::assertSame('reports:count-organizations', $derived->name);
        ($derived->handler)([]);
        self::assertSame(["App\\Plugins\\{$this->otherPlugin}\\Entities\\OrganizationRepository"], $asked);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidCrossPluginEntities(): iterable
    {
        yield 'parent traversal in plugin' => ['../Other/Organization', 'is not an entity of plugin'];
        yield 'parent traversal in entity' => ['Other/../Organization', 'is not an entity of plugin'];
        yield 'deep traversal' => ['Other/../../etc/passwd', 'is not an entity of plugin'];
        yield 'extra slash' => ['A/B/C', 'is not an entity of plugin'];
        yield 'leading slash' => ['/Organization', 'is not an entity of plugin'];
        yield 'trailing slash' => ['Other/', 'is not an entity of plugin'];
        yield 'extension in name' => ['Other/Organization.php', 'is not an entity of plugin'];
        yield 'nonexistent plugin' => ['GhostPlugin/Organization', '«Organization» is not an entity of plugin «GhostPlugin»'];
        yield 'digit-starting plugin' => ['123Plugin/Organization', 'is not an entity of plugin'];
        yield 'space in entity' => ['Other/Org Name', 'is not an entity of plugin'];
    }

    #[DataProvider('invalidCrossPluginEntities')]
    public function testInvalidCrossPluginEntityReferenceIsRefusedFailClosed(string $entity, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        $this->make('BadCross', ['entity' => $entity]);
    }

    public function testNonexistentEntityInExistingOtherPluginIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("«MissingEntity» is not an entity of plugin «{$this->otherPlugin}»");

        $this->make('BadCross', ['entity' => "{$this->otherPlugin}/MissingEntity"]);
    }

    public function testEnumStringLiteralAndHelperMapperClassInEntitiesAreRefused(): void
    {
        file_put_contents(
            "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/StatusEnum.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->otherPlugin}\\Entities;\n\n// Not an EntityInterface\nenum StatusEnum: string\n{\n    case Note = 'EntityInterface';\n}\n",
        );
        file_put_contents(
            "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/EntityMapper.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->otherPlugin}\\Entities;\n\nuse Milpa\\Data\\EntityInterface;\n\nfinal class EntityMapper\n{\n    /** @return array<string, mixed> */\n    public function map(EntityInterface \$entity): array\n    {\n        return \$entity->toArray();\n    }\n}\n",
        );
        file_put_contents(
            "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/BaseEntity.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->otherPlugin}\\Entities;\n\nuse Milpa\\Data\\EntityInterface;\n\nabstract class BaseEntity implements EntityInterface {}\n",
        );

        foreach (['StatusEnum', 'EntityMapper', 'BaseEntity'] as $nonEntity) {
            try {
                $this->make('UseNonEntity', ['entity' => "{$this->otherPlugin}/{$nonEntity}"]);
                self::fail("{$nonEntity} must be refused as an entity");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString("«{$nonEntity}» is not an entity of plugin «{$this->otherPlugin}»", $e->getMessage());
            }
        }

        // EntityMapper uses EntityInterface as a parameter type without implementing it -> accepted in --needs.
        $needsMapper = $this->make('UsesMapper', [
            'operation' => 'enrollment:uses-mapper',
            'needs' => "App\\Plugins\\{$this->otherPlugin}\\Entities\\EntityMapper",
        ]);
        self::assertStringContainsString(
            "\\App\\Plugins\\{$this->otherPlugin}\\Entities\\EntityMapper \$entityMapper",
            $needsMapper->files[0]->contents,
        );
        $this->assertPhpLints($needsMapper->files[0]->contents);

        // Aliased and fully-qualified EntityInterface implementations ARE accepted as entities.
        file_put_contents(
            "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/AliasedEntity.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->otherPlugin}\\Entities;\n\nuse Milpa\\Data\\EntityInterface as DomainEntity;\n\nfinal readonly class AliasedEntity implements DomainEntity {}\n",
        );
        $aliased = $this->make('UsesAliased', ['entity' => "{$this->otherPlugin}/AliasedEntity"]);
        self::assertStringContainsString('RepositoryInterface $aliasedEntitys', $aliased->files[0]->contents);
    }

    public function testSymlinkEscapingPluginTreeIsRefusedFailClosed(): void
    {
        $outsideEntity = $this->outside . '/Escaped.php';
        file_put_contents(
            $outsideEntity,
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->otherPlugin}\\Entities;\n\nuse Milpa\\Data\\EntityInterface;\n\nfinal readonly class Escaped implements EntityInterface {}\n",
        );
        symlink($outsideEntity, "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/Escaped.php");

        try {
            $this->make('EscapeFile', ['entity' => "{$this->otherPlugin}/Escaped"]);
            self::fail('symlinked entity file must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString("«Escaped» is not an entity of plugin «{$this->otherPlugin}»", $e->getMessage());
        }

        $outsidePlugin = $this->outside . '/LinkedPlugin';
        mkdir($outsidePlugin . '/Entities', 0o775, true);
        copy($outsideEntity, $outsidePlugin . '/Entities/Escaped.php');
        symlink($outsidePlugin, "{$this->root}/src/Plugins/LinkedPlugin");

        try {
            $this->make('EscapePlugin', ['entity' => 'LinkedPlugin/Escaped']);
            self::fail('symlinked plugin directory must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('«Escaped» is not an entity of plugin «LinkedPlugin»', $e->getMessage());
        }

        // Symlinked Plugins/ directory escaping root must be refused.
        $rootWithLinkedPlugins = $this->outside . '/app-linked-plugins';
        mkdir($rootWithLinkedPlugins . '/src', 0o775, true);
        file_put_contents($rootWithLinkedPlugins . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
        $outsidePluginsDir = $this->outside . '/real-plugins';
        mkdir($outsidePluginsDir . '/Other/Entities', 0o775, true);
        copy($outsideEntity, $outsidePluginsDir . '/Other/Entities/Escaped.php');
        symlink($outsidePluginsDir, $rootWithLinkedPlugins . '/src/Plugins');

        try {
            (new OperationGenerator())->generate(new GenerationContext(
                'Home',
                'EscapePluginsDir',
                ['flavor' => 'runtime', 'entity' => 'Other/Escaped'],
                $rootWithLinkedPlugins,
            ));
            self::fail('symlinked Plugins/ directory escaping root must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('«Escaped» is not an entity of plugin «Other»', $e->getMessage());
        }

        // Symlinked src/ (<appDir>) escaping root must be refused.
        $rootWithLinkedSrc = $this->outside . '/app-linked-src';
        mkdir($rootWithLinkedSrc, 0o775, true);
        file_put_contents($rootWithLinkedSrc . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
        $outsideSrcDir = $this->outside . '/real-src';
        mkdir($outsideSrcDir . '/Plugins/Other/Entities', 0o775, true);
        copy($outsideEntity, $outsideSrcDir . '/Plugins/Other/Entities/Escaped.php');
        symlink($outsideSrcDir, $rootWithLinkedSrc . '/src');

        try {
            (new OperationGenerator())->generate(new GenerationContext(
                'Home',
                'EscapeSrcDir',
                ['flavor' => 'runtime', 'entity' => 'Other/Escaped'],
                $rootWithLinkedSrc,
            ));
            self::fail('symlinked src/ directory escaping root must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('«Escaped» is not an entity of plugin «Other»', $e->getMessage());
        }
    }

    public function testShortNameCollisionAcrossDifferentPluginsIsRefusedFailClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('entity short-name collision');

        $this->make('CollideItems', ['entity' => "Item,{$this->otherPlugin}/Item"]);
    }

    public function testQualifiedDuplicateOfCurrentPluginEntityIsRefusedAsDuplicate(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is named twice in entity');

        $this->make('DupSelf', ['entity' => "Athlete,{$this->plugin}/Athlete"]);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNeedsTokens(): iterable
    {
        yield 'name:Type syntax' => ['organizationRepository:Milpa\\Data\\RepositoryInterface'];
        yield 'simple colon' => ['foo:Bar'];
        yield 'dollar variable' => ['$foo'];
        yield 'space in type' => ['App\\Services\\My Service'];
        yield 'trailing backslash' => ['App\\Services\\Mailer\\'];
        yield 'double leading backslash' => ['\\\\ArrayObject'];
        yield 'bare backslash' => ['\\'];
        yield 'double internal backslash' => ['App\\\\Services\\\\Mailer'];
        yield 'forward slash' => ['App/Services/Mailer'];
        yield 'leading digit segment' => ['App\\123Service'];
        yield 'trailing comma empty segment' => ['ArrayObject,'];
        yield 'leading comma empty segment' => [',ArrayObject'];
        yield 'php scalar string' => ['string'];
        yield 'php scalar int' => ['int'];
        yield 'php pseudo mixed' => ['mixed'];
        yield 'namespaced reserved string' => ['App\\Plugins\\Foo\\string'];
        yield 'namespaced reserved mixed' => ['App\\Plugins\\Foo\\mixed'];
        yield 'namespaced reserved self' => ['App\\Plugins\\Foo\\self'];
        yield 'namespaced reserved void' => ['App\\Plugins\\Foo\\Void'];
    }

    public function testNeedsShortNameThisAvoidsFatalDollarThisParameter(): void
    {
        $result = $this->make('UsesThisClass', [
            'operation' => 'enrollment:uses-this',
            'needs' => 'App\\Foo\\This',
        ]);
        $op = $result->files[0]->contents;

        self::assertStringContainsString('public function run(\\App\\Foo\\This $this2): array', $op);
        self::assertStringNotContainsString('$this)', $op);
        $this->assertPhpLints($op);
    }

    #[DataProvider('invalidNeedsTokens')]
    public function testInvalidNeedsSyntaxIsRefusedFailClosed(string $needs): void
    {
        try {
            $this->make('BadNeeds', ['operation' => 'enrollment:bad-needs', 'needs' => $needs]);
            self::fail("invalid needs «{$needs}» must be refused");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('fully-qualified PHP class/interface names', $e->getMessage());
            self::assertStringContainsString('not name:Type', $e->getMessage());
            self::assertStringContainsString('entity=<Entity> or entity=<Plugin>/<Entity>', $e->getMessage());
        }
    }

    public function testEntityFqcnInNeedsIsRefusedWithActionableEntityHint(): void
    {
        try {
            $this->make('NeedsOtherEntity', [
                'operation' => 'enrollment:needs-other-entity',
                'needs' => "App\\Plugins\\{$this->otherPlugin}\\Entities\\Organization",
            ]);
            self::fail('cross-plugin entity FQCN in needs must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('is an entity, not a container service', $e->getMessage());
            self::assertStringContainsString("entity={$this->otherPlugin}/Organization", $e->getMessage());
            self::assertStringContainsString('RepositoryInterface', $e->getMessage());
        }

        try {
            $this->make('NeedsLocalEntity', [
                'operation' => 'enrollment:needs-local-entity',
                'needs' => "\\App\\Plugins\\{$this->plugin}\\Entities\\Athlete",
            ]);
            self::fail('same-plugin entity FQCN in needs must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('is an entity, not a container service', $e->getMessage());
            self::assertStringContainsString('entity=Athlete', $e->getMessage());
        }
    }

    public function testNonEntityEnumFqcnInNeedsIsNotMistakenForEntity(): void
    {
        file_put_contents(
            "{$this->root}/src/Plugins/{$this->otherPlugin}/Entities/StatusEnum.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->otherPlugin}\\Entities;\n\nenum StatusEnum: string\n{\n    case Active = 'active';\n}\n",
        );

        $result = $this->make('UsesNonEntity', [
            'operation' => 'enrollment:uses-non-entity',
            'needs' => "App\\Plugins\\{$this->otherPlugin}\\Entities\\StatusEnum",
        ]);
        $op = $result->files[0]->contents;

        self::assertStringContainsString("\\App\\Plugins\\{$this->otherPlugin}\\Entities\\StatusEnum \$statusEnum", $op);
        $this->assertPhpLints($op);
    }

    public function testRepositoryInterfaceInNeedsWithZeroEntitiesIsRefusedFailClosed(): void
    {
        // Plugin has 2 entities (Athlete, Item) and none named -> $repositories === [].
        foreach ([
            'Milpa\\Data\\RepositoryInterface',
            '\\Milpa\\Data\\RepositoryInterface',
            'Milpa\\Data\\AtomicRepository',
            '\\Milpa\\Data\\AtomicRepository',
            'milpa\\data\\atomicrepository',
        ] as $needs) {
            try {
                $this->make('NeedsRepoAlone', [
                    'operation' => 'enrollment:needs-repo',
                    'needs' => $needs,
                ]);
                self::fail("repository interface in needs («{$needs}») must be refused even with 0 entities");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('never registered by class alone', $e->getMessage());
                self::assertStringContainsString('entity=<Entity>', $e->getMessage());
                self::assertStringContainsString('entity=<Plugin>/<Entity>', $e->getMessage());
            }
        }
    }

    /** @param array<string, mixed> $options */
    private function make(string $name, array $options = []): GenerationResult
    {
        return (new OperationGenerator())->generate(new GenerationContext(
            $this->plugin,
            $name,
            ['flavor' => 'runtime'] + $options,
            $this->root,
        ));
    }

    private function write(GenerationResult $result): void
    {
        foreach ($result->files as $file) {
            @mkdir(\dirname($file->path), 0o775, true);
            file_put_contents($file->path, $file->contents);
        }
    }

    private function assertPhpLints(string $php): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'milpa-lint-');
        self::assertIsString($tmp);
        file_put_contents($tmp, $php);
        try {
            exec(escapeshellarg(\PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $exit);
            self::assertSame(0, $exit, implode("\n", $out));
        } finally {
            @unlink($tmp);
        }
    }
}
