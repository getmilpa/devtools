<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Make;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Milpa\Data\EntityInterface;
use Milpa\Data\FileRepository;
use Milpa\Data\RepositoryFactory;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\PlannedFile;

/**
 * Covers the RUNTIME flavor of {@see EntityGenerator}: the plain `Milpa\Data\EntityInterface` stub
 * it renders, and — the load-bearing part (F3) — that generating an entity wires an actually usable
 * `Milpa\Data\FileRepository` instead of leaving an orphan class with nothing to persist it. Unlike
 * {@see EntityGeneratorTest} (legacy, which only ever composes `$root` into a path STRING),
 * repository-wiring genuinely inspects the filesystem under `$root` to decide "does a plugin already
 * exist here", so these tests use a REAL temp directory — mirroring
 * {@see ControllerGeneratorRuntimeTest} exactly.
 */
final class EntityGeneratorRuntimeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-entity-runtime-' . uniqid();
        mkdir($this->root, 0o775, true);
        file_put_contents(
            $this->root . '/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], JSON_PRETTY_PRINT),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testGeneratesAValidPlainEntityImplementingEntityInterface(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string:120, ?note:text, published:bool'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $entity = $this->fileNamed($result->files, 'Article.php');

        $this->assertStringEndsWith('/src/Plugins/BlogPlugin/Entities/Article.php', $entity->path);

        $code = $entity->contents;
        $this->assertStringContainsString('namespace App\\Plugins\\BlogPlugin\\Entities;', $code);
        $this->assertStringContainsString('use Milpa\\Data\\EntityInterface;', $code);
        $this->assertStringContainsString('final readonly class Article implements EntityInterface', $code);
        $this->assertStringContainsString('public int|string|null $id,', $code);
        $this->assertStringContainsString('public string $title,', $code);
        $this->assertStringContainsString('public ?string $note,', $code);
        $this->assertStringContainsString('public bool $published,', $code);
        $this->assertStringContainsString('public function id(): int|string|null', $code);
        $this->assertStringContainsString('public function toArray(): array', $code);
        $this->assertStringContainsString('public static function fromArray(array $row): static', $code);
        $this->assertStringContainsString('RepositoryInterface::find($id)` looks up by `$this->id`', $code);
        $this->assertStringNotContainsString('ORM\\', $code);
        $this->assertStringNotContainsString('Doctrine', $code);
        $this->assertStringNotContainsString('UuidGenerator', $code);

        $this->assertPhpLints($code);

        $this->assertSame(Flavor::Runtime, $result->flavor);
        $this->assertSame('entity', $result->verifyKind);
        $this->assertSame('App\\Plugins\\BlogPlugin\\Entities\\Article', $result->verifyTarget);
        $this->assertStringNotContainsString('WARNING:', $code);
    }

    public function testDuplicateKeyFieldSurfacesWarningInEntityDocblockAndGuidance(): void
    {
        $ctx = new GenerationContext(
            plugin: 'CatalogPlugin',
            name: 'Item',
            options: ['flavor' => 'runtime', 'fields' => 'codigo:string, nombre:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $code = $this->fileNamed($result->files, 'Item.php')->contents;

        $this->assertStringContainsString('WARNING: Item already has built-in $id', $code);
        $this->assertStringContainsString('pass $codigo as $id in new Item($codigo, ...) (NOT null)', $code);
        $this->assertStringContainsString('WARNING: Item already has built-in $id', (string) $result->guidance);
        $this->assertPhpLints($code);
    }

    public function testNoExistingPluginGeneratesABootingRepositoryPluginToo(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        $this->assertCount(2, $result->files, 'expected entity + plugin when no plugin exists yet');
        $plugin = $this->fileNamed($result->files, 'BlogPlugin.php');

        $this->assertStringEndsWith('/src/Plugins/BlogPlugin/BlogPlugin.php', $plugin->path);

        $code = $plugin->contents;
        $this->assertStringContainsString('namespace App\\Plugins\\BlogPlugin;', $code);
        $this->assertStringContainsString('use App\\Plugins\\BlogPlugin\\Entities\\Article;', $code);
        // Driver-aware storage (T4): boot() builds the repository from the app's `storage` config
        // through RepositoryFactory instead of hardcoding FileRepository — these pins replaced the
        // former `use Milpa\Data\FileRepository;` + `new FileRepository(...)` assertions.
        $this->assertStringContainsString('use Milpa\\Data\\RepositoryFactory;', $code);
        $this->assertStringContainsString('use Milpa\\Runtime\\Config;', $code);
        $this->assertStringContainsString('use Milpa\\Runtime\\Support\\RootResolver;', $code);
        $this->assertStringContainsString('use Milpa\\Support\\AbstractPlugin;', $code);
        $this->assertStringContainsString('extends AbstractPlugin', $code);
        $this->assertStringNotContainsString('RouteProviderInterface', $code);
        $this->assertStringContainsString("Article::class . 'Repository'", $code);
        // The config read follows the skeleton's HelloPlugin idiom: Config bag from the container,
        // dot-notation key, an inline default that keeps zero-config working (file driver, the
        // same var/<table>.json location the old hardcoded scaffold used).
        $this->assertStringContainsString("->get(Config::class)->get('storage', [", $code);
        $this->assertStringContainsString("'driver' => 'file',", $code);
        $this->assertStringContainsString("'path' => (new RootResolver())->resolve() . '/var/articles.json',", $code);
        $this->assertStringContainsString('RepositoryFactory::fromConfig($storage, Article::class)', $code);
        $this->assertStringNotContainsString('new FileRepository(', $code);

        $this->assertPhpLints($code);

        $this->assertNotNull($result->guidance);
        $this->assertStringContainsString('config/plugins.php', (string) $result->guidance);
        // The house registers by the SHORT name (greenhouse decisions/0514): the guidance never dictates the FQCN.
        $this->assertStringContainsString('`plugins.register` with name=BlogPlugin', (string) $result->guidance);
        $this->assertStringNotContainsString('App\\Plugins\\', (string) $result->guidance);
    }

    /**
     * The fail-closed control (P0.2): a plugin file the surgeon REFUSES — here, no class declaration
     * at all — is the only case left where wiring lands as guidance, and that guidance must NAME the
     * file and the reason, carrying the fully-qualified snippet so following it needs no import edits.
     */
    public function testAnUnwirablePluginFallsBackToGuidanceNamingTheFileAndReason(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BlogPlugin';
        mkdir($pluginDir, 0o775, true);
        $existing = "<?php\n// hand-written file with no class — nothing to wire into\n";
        file_put_contents($pluginDir . '/BlogPlugin.php', $existing);

        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        $this->assertCount(1, $result->files, 'the unwirable plugin file must not be (re)written');
        $this->assertSame('Article.php', basename($result->files[0]->path));
        $this->assertSame($existing, file_get_contents($pluginDir . '/BlogPlugin.php'), 'unwirable plugin file must be untouched on disk');

        $guidance = (string) $result->guidance;
        $this->assertStringContainsString('already exists', $guidance);
        $this->assertStringContainsString('could not be auto-wired', $guidance);
        $this->assertStringContainsString('no class declaration found', $guidance, 'the REASON is named, not implied');
        $this->assertStringContainsString($pluginDir . '/BlogPlugin.php', $guidance, 'the FILE is named');
        $this->assertStringContainsString("Article::class . 'Repository'", $guidance);
        $this->assertStringContainsString('RepositoryFactory::fromConfig', $guidance);
        $this->assertStringNotContainsString('new FileRepository(', $guidance);
    }

    /**
     * F1 parity closed: an EXISTING plugin carrying `// {coa:services}` gets the registration at the
     * anchor — EntityGenerator was the one composite still answering this case with prose.
     */
    public function testExistingMarkedPluginInsertsTheRegistrationAtTheAnchorNotDuplicated(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BlogPlugin';
        mkdir($pluginDir, 0o775, true);
        $marked = "<?php\n\nfinal class BlogPlugin\n{\n    public function boot(): void\n    {\n        // {coa:services}\n    }\n}\n";
        file_put_contents($pluginDir . '/BlogPlugin.php', $marked);

        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        $this->assertCount(2, $result->files, 'the entity + the MERGED plugin');
        $merged = $this->fileNamed($result->files, 'BlogPlugin.php');
        $this->assertTrue($merged->merge);
        $this->assertStringContainsString("\\App\\Plugins\\BlogPlugin\\Entities\\Article::class . 'Repository'", $merged->contents);
        $this->assertStringContainsString('\\Milpa\\Data\\RepositoryFactory::fromConfig', $merged->contents);
        $this->assertSame(1, substr_count($merged->contents, '// {coa:services}'), 'the anchor is preserved for a later run');
        $this->assertPhpLints($merged->contents);
        $this->assertStringContainsString('Auto-wired', (string) $result->guidance);

        // Idempotent re-run: with the merged plugin landed, the same make adds nothing.
        file_put_contents($pluginDir . '/BlogPlugin.php', $merged->contents);
        $again = (new EntityGenerator())->generate($ctx);
        $this->assertCount(1, $again->files, 'only the entity — the wired plugin is not re-planned');
        $this->assertStringContainsString('Already wired', (string) $again->guidance);
    }

    /**
     * P0.2 CLOSURE, the confession itself: an existing plugin with a boot() but NO marker used to
     * get the exact registration back as prose ("add this to its boot()") — now it is MATERIALIZED:
     * spliced structurally at the end of boot(), read back here from the planned file.
     */
    public function testExistingUnmarkedPluginGetsTheRegistrationSplicedIntoBoot(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BlogPlugin';
        mkdir($pluginDir, 0o775, true);
        $unmarked = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\BlogPlugin;\n\n"
            . "final class BlogPlugin\n{\n    public function boot(): void\n    {\n        \$this->ready = true;\n    }\n}\n";
        file_put_contents($pluginDir . '/BlogPlugin.php', $unmarked);

        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        $this->assertCount(2, $result->files, 'the entity + the MERGED plugin');
        $merged = $this->fileNamed($result->files, 'BlogPlugin.php');
        $this->assertTrue($merged->merge);
        $this->assertLessThan(
            strpos($merged->contents, 'registerService'),
            strpos($merged->contents, '$this->ready = true;'),
            'the registration lands at the END of boot(), after the existing statements',
        );
        $this->assertStringContainsString("\\App\\Plugins\\BlogPlugin\\Entities\\Article::class . 'Repository'", $merged->contents);
        $this->assertPhpLints($merged->contents);
        $this->assertStringContainsString('structurally', (string) $result->guidance);

        // Idempotency (P0.2): running make entity twice must not duplicate the registration.
        file_put_contents($pluginDir . '/BlogPlugin.php', $merged->contents);
        $again = (new EntityGenerator())->generate($ctx);
        $this->assertCount(1, $again->files);
        $this->assertStringContainsString('Already wired', (string) $again->guidance);
        $this->assertSame(
            1,
            substr_count((string) file_get_contents($pluginDir . '/BlogPlugin.php'), 'registerService'),
            'one registration on disk, not two',
        );
    }

    /** P0.2: boot() absent but the class parseable — a boot() carrying the registration is ADDED. */
    public function testExistingPluginWithoutBootGetsABootAdded(): void
    {
        $pluginDir = $this->root . '/src/Plugins/BlogPlugin';
        mkdir($pluginDir, 0o775, true);
        $bootless = "<?php\n\nfinal class BlogPlugin\n{\n    public function install(): void\n    {\n    }\n}\n";
        file_put_contents($pluginDir . '/BlogPlugin.php', $bootless);

        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $merged = $this->fileNamed($result->files, 'BlogPlugin.php');

        $this->assertStringContainsString('public function boot(): void', $merged->contents);
        $this->assertStringContainsString("\\App\\Plugins\\BlogPlugin\\Entities\\Article::class . 'Repository'", $merged->contents);
        $this->assertStringContainsString('public function install(): void', $merged->contents, 'the existing member survives');
        $this->assertPhpLints($merged->contents);
    }

    public function testDefaultTableIsDerivedFromTheEntityName(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $plugin = $this->fileNamed($result->files, 'BlogPlugin.php');

        $this->assertStringContainsString("/var/articles.json'", $plugin->contents);
    }

    /**
     * Cross-package drift guard: the default `storage` array the scaffold inlines (driver `file`,
     * path under var/) must be a shape the REAL `Milpa\Data\RepositoryFactory` accepts — if either
     * side ever renames a key or a driver, this fails here, in devtools, where the stub lives.
     */
    public function testTheScaffoldDefaultStorageConfigIsAcceptedByTheRealFactory(): void
    {
        $entity = new class (null) implements EntityInterface {
            public function __construct(public int|string|null $id)
            {
            }

            public function id(): int|string|null
            {
                return $this->id;
            }

            /** @return array{id: int|string|null} */
            public function toArray(): array
            {
                return ['id' => $this->id];
            }

            public static function fromArray(array $row): static
            {
                /** @var static */
                return new self($row['id'] ?? null); // @phpstan-ignore return.type (fixture: final-by-use anonymous class)
            }
        };

        // The same key names and driver value the generated boot() defaults to.
        $repo = RepositoryFactory::fromConfig(
            ['driver' => 'file', 'path' => $this->root . '/var/articles.json'],
            $entity::class,
        );

        $this->assertInstanceOf(FileRepository::class, $repo);
    }

    public function testRejectsReservedIdFieldName(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'id:int'],
            root: $this->root,
        );

        $this->expectException(\InvalidArgumentException::class);
        (new EntityGenerator())->generate($ctx);
    }

    /** An unknown runtime type names only types that runtime entities can actually store. */
    public function testUnknownRuntimeFieldTypeDoesNotAdvertiseBelongsTo(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'belongsTo:Lista'],
            root: $this->root,
        );

        try {
            (new EntityGenerator())->generate($ctx);
            $this->fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                "unknown field type 'Lista' for field 'belongsTo' — valid: string, text, int, bigint, bool, float, decimal, datetime, date, timestamp, uuid, json",
                $e->getMessage(),
            );
        }
    }

    /** An incomplete relation token must not teach runtime callers to finish unsupported syntax. */
    public function testIncompleteBelongsToUsesTheRuntimeScalarRefusal(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'lista:belongsTo'],
            root: $this->root,
        );

        try {
            (new EntityGenerator())->generate($ctx);
            $this->fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                "field 'lista': store the related id as a plain scalar field (e.g. 'lista:int'); "
                    . 'runtime entities do not support belongsTo relations yet because milpa/data has no relation concept. '
                    . 'Use --flavor=legacy for a Doctrine relation',
                $e->getMessage(),
            );
        }
    }

    /**
     * `milpa/data` has no relation concept (see the F1 report's Fricciones) — a `belongsTo` field
     * cannot be expressed by a flat `toArray()`/`fromArray()` round trip the way it can as a Doctrine
     * `#[ORM\ManyToOne]`, so the runtime path leads with the working scalar alternative and only then
     * names the unsupported relation and legacy escape hatch.
     */
    public function testRejectsBelongsToFieldsWithTheWorkingScalarAlternativeFirst(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'lista:belongsTo:Lista'],
            root: $this->root,
        );

        try {
            (new EntityGenerator())->generate($ctx);
            $this->fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                "field 'lista': store the related id as a plain scalar field (e.g. 'lista:int'); "
                    . 'runtime entities do not support belongsTo relations yet because milpa/data has no relation concept. '
                    . 'Use --flavor=legacy for a Doctrine relation',
                $e->getMessage(),
            );
        }
    }

    /** `uuid` is NOT reserved for the runtime stub — only legacy's Doctrine stub has a built-in `$uuid`. */
    public function testUuidIsNotAReservedFieldNameForRuntime(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'uuid:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        $this->assertStringContainsString('public string $uuid,', $result->files[0]->contents);
    }

    public function testEnumAndDateTimeFieldsRenderConvertingToArrayAndFromArray(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'status:enum:ArticleStatus, ?publishedAt:datetime'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $code = $result->files[0]->contents;

        $this->assertStringContainsString('use App\\Plugins\\BlogPlugin\\Enums\\ArticleStatus;', $code);
        $this->assertStringContainsString('public ArticleStatus $status,', $code);
        $this->assertStringContainsString("'status' => \$this->status->value,", $code);
        $this->assertStringContainsString("\$rawStatus = \$row['status'] ?? null;", $code);
        $this->assertStringContainsString("if (!array_key_exists('status', \$row)) {", $code);
        $this->assertStringContainsString('$hydratedStatus = ArticleStatus::cases()[0];', $code);
        $this->assertStringContainsString('ArticleStatus::from($rawStatus)', $code);
        $this->assertStringContainsString('status: $hydratedStatus,', $code);

        $this->assertStringContainsString('use DateTime;', $code);
        $this->assertStringContainsString('public ?DateTime $publishedAt,', $code);
        $this->assertStringContainsString("'publishedAt' => \$this->publishedAt?->format(DATE_ATOM),", $code);
        $this->assertStringContainsString("\$rawPublishedAt = \$row['publishedAt'] ?? null;", $code);
        $this->assertStringContainsString(
            "publishedAt: \$rawPublishedAt === null || \$rawPublishedAt === '' ? null : (\$rawPublishedAt instanceof \\DateTimeInterface ? DateTime::createFromInterface(\$rawPublishedAt) : (is_string(\$rawPublishedAt) ? new DateTime(\$rawPublishedAt) : throw new \\ValueError('Invalid datetime value for publishedAt'))),",
            $code,
        );

        $this->assertPhpLints($code);
    }

    /**
     * Option-A runtime `fromArray()` hydration for backed enums (string-backed, int-backed, and
     * referenced-before-creation) and DateTime fields: absent keys, `null`, and `''` fall back
     * defensively (`cases()[0]`, `new DateTime('now')`, or `null`), while invalid non-empty values
     * fail closed with `\ValueError` / `\DateMalformedStringException` on both nullable and
     * non-nullable fields. Generated code passes PHPStan Level 8 with 0 errors.
     */
    #[RunInSeparateProcess]
    public function testDefensiveEnumAndDateTimeHydrationHandlesEmptyAndInvalidRowsAndPassesPhpStanLevelEight(): void
    {
        $enumsDir = $this->root . '/src/Plugins/ShopPlugin/Enums';
        mkdir($enumsDir, 0o775, true);
        // Pre-existing int-backed enum with a decoy docblock mentioning `: string` to prove comments are ignored.
        file_put_contents(
            $enumsDir . '/OrderPriority.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\ShopPlugin\\Enums;\n\n/** Example: enum OrderPriority: string */\nenum OrderPriority: int\n{\n    case Low = 1;\n    case High = 2;\n}\n",
        );

        $ctx = new GenerationContext(
            plugin: 'ShopPlugin',
            name: 'Order',
            options: [
                'flavor' => 'runtime',
                'fields' => 'code:string, amount:int, ratio:float, paid:bool, '
                    . 'status:enum:OrderStatus(pending,shipped), ?cancelReason:enum:CancelReason(buyer,stock), '
                    . 'priority:enum:OrderPriority, ?backupPriority:enum:OrderPriority, '
                    . 'channel:enum:OrderChannel, ?optChannel:enum:OrderChannel, '
                    . 'tier:enum:CustomerTier, ?optTier:enum:CustomerTier, '
                    . 'createdAt:datetime, ?shippedAt:datetime',
            ],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        foreach ($result->files as $file) {
            @mkdir(\dirname($file->path), 0o775, true);
            file_put_contents($file->path, $file->contents);
        }

        // Referenced enums created AFTER entity generation (one string-backed, one int-backed).
        file_put_contents(
            $enumsDir . '/OrderChannel.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\ShopPlugin\\Enums;\n\nenum OrderChannel: string\n{\n    case Web = 'web';\n    case Pos = 'pos';\n}\n",
        );
        file_put_contents(
            $enumsDir . '/CustomerTier.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\ShopPlugin\\Enums;\n\nenum CustomerTier: int\n{\n    case Basic = 10;\n    case Vip = 20;\n}\n",
        );

        $entityCode = $this->fileNamed($result->files, 'Order.php')->contents;
        $this->assertStringContainsString('filter_var($rawPriority, FILTER_VALIDATE_INT)', $entityCode, 'docblock comment must not spoof OrderPriority as string-backed');

        // 1. PHPStan Level 8 passes with 0 errors across generated entity + all enums.
        $vendor = \dirname(__DIR__, 2) . '/vendor';
        $pluginDir = $this->root . '/src/Plugins/ShopPlugin';
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n    level: 8\n    tmpDir: {$this->root}/cache\n    paths:\n        - {$pluginDir}/Entities\n        - {$pluginDir}/Enums\n",
        );
        exec(implode(' ', array_map(escapeshellarg(...), [
            \PHP_BINARY, '-d', 'memory_limit=1G', $vendor . '/bin/phpstan', 'analyse',
            '--configuration=' . $this->root . '/phpstan.neon',
            '--autoload-file=' . $vendor . '/autoload.php',
            '--no-progress', '--error-format=json',
        ])) . ' 2>/dev/null', $stanOut, $stanExit);
        $report = json_decode(implode("\n", $stanOut), true);
        $this->assertIsArray($report);
        $this->assertSame(0, $stanExit, implode("\n", $stanOut));
        $this->assertSame([], $report['errors']);
        $this->assertSame([], $report['files']);

        // 2. Runtime behavior checks.
        foreach (['OrderPriority', 'OrderStatus', 'CancelReason', 'OrderChannel', 'CustomerTier'] as $enumClass) {
            require_once $enumsDir . '/' . $enumClass . '.php';
        }
        require_once $this->fileNamed($result->files, 'Order.php')->path;

        /** @var class-string<EntityInterface> $orderClass */
        $orderClass = $result->verifyTarget;

        // Absent keys hydrate defensively for every field; nullable enums and DateTime fields also tolerate null and ''.
        $empty = $orderClass::fromArray([]);
        $this->assertNull($empty->id());
        $this->assertSame('', $empty->code);
        $this->assertSame(0, $empty->amount);
        $this->assertSame(0.0, $empty->ratio);
        $this->assertFalse($empty->paid);
        $this->assertSame('pending', $empty->status->value);
        $this->assertNull($empty->cancelReason);
        $this->assertSame(1, $empty->priority->value);
        $this->assertNull($empty->backupPriority);
        $this->assertSame('web', $empty->channel->value);
        $this->assertNull($empty->optChannel);
        $this->assertSame(10, $empty->tier->value);
        $this->assertNull($empty->optTier);
        $this->assertInstanceOf(\DateTime::class, $empty->createdAt);
        $this->assertNull($empty->shippedAt);

        foreach ([
            'nulls' => [
                'cancelReason' => null, 'backupPriority' => null, 'optChannel' => null, 'optTier' => null,
                'createdAt' => null, 'shippedAt' => null,
            ],
            'empty-strings' => [
                'cancelReason' => '', 'backupPriority' => '', 'optChannel' => '', 'optTier' => '',
                'createdAt' => '', 'shippedAt' => '',
            ],
        ] as $label => $input) {
            $row = $orderClass::fromArray($input);
            $this->assertSame('pending', $row->status->value, $label);
            $this->assertNull($row->cancelReason, $label);
            $this->assertSame(1, $row->priority->value, $label);
            $this->assertNull($row->backupPriority, $label);
            $this->assertSame('web', $row->channel->value, $label);
            $this->assertNull($row->optChannel, $label);
            $this->assertSame(10, $row->tier->value, $label);
            $this->assertNull($row->optTier, $label);
            $this->assertInstanceOf(\DateTime::class, $row->createdAt, $label);
            $this->assertNull($row->shippedAt, $label);
        }

        // Invalid values — including explicit null or '' on non-nullable enums — MUST fail closed.
        $invalidCases = [
            'explicit null on required string enum' => [['status' => null], \ValueError::class],
            'empty string on required string enum' => [['status' => ''], \ValueError::class],
            'explicit null on required int enum' => [['priority' => null], \ValueError::class],
            'empty string on required int enum' => [['priority' => ''], \ValueError::class],
            'explicit null on required late string enum' => [['channel' => null], \ValueError::class],
            'empty string on required late string enum' => [['channel' => ''], \ValueError::class],
            'explicit null on required late int enum' => [['tier' => null], \ValueError::class],
            'empty string on required late int enum' => [['tier' => ''], \ValueError::class],
            'unknown required string enum' => [['status' => 'entregada'], \ValueError::class],
            'unknown nullable string enum' => [['cancelReason' => 'entregada'], \ValueError::class],
            'wrong type on string enum' => [['status' => ['bad']], \ValueError::class],
            'bool on string enum' => [['status' => true], \ValueError::class],
            'unknown required int enum' => [['priority' => 999], \ValueError::class],
            'unknown nullable int enum' => [['backupPriority' => 999], \ValueError::class],
            'trailing junk on int enum' => [['priority' => '2abc'], \ValueError::class],
            'trailing junk on nullable int enum' => [['backupPriority' => '2abc'], \ValueError::class],
            'unknown late string enum' => [['channel' => 'entregada'], \ValueError::class],
            'unknown nullable late string enum' => [['optChannel' => 'entregada'], \ValueError::class],
            'int on late string enum' => [['channel' => 42], \ValueError::class],
            'array on late string enum' => [['channel' => ['bad']], \ValueError::class],
            'unknown late int enum' => [['tier' => 999], \ValueError::class],
            'trailing junk on late int enum' => [['tier' => '20abc'], \ValueError::class],
            'non-numeric string on nullable late int enum' => [['optTier' => 'wrong_type'], \ValueError::class],
            'malformed required datetime' => [['createdAt' => '10/marzo/2026'], \DateMalformedStringException::class],
            'malformed nullable datetime' => [['shippedAt' => 'ayer no más'], \DateMalformedStringException::class],
            'non-string required datetime' => [['createdAt' => 12345], \ValueError::class],
            'array nullable datetime' => [['shippedAt' => ['bad']], \ValueError::class],
        ];
        foreach ($invalidCases as $label => [$rowInput, $expectedException]) {
            $thrown = null;
            try {
                $orderClass::fromArray($rowInput);
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf($expectedException, $thrown, "{$label} must fail closed with {$expectedException}");
        }

        // Valid values (including numeric string for late-created int enum and DateTimeImmutable) round-trip cleanly.
        $valid = $orderClass::fromArray([
            'id' => 'ord-9',
            'code' => 'ORD-9',
            'amount' => 3,
            'ratio' => 1.5,
            'paid' => true,
            'status' => 'shipped',
            'cancelReason' => 'stock',
            'priority' => 2,
            'backupPriority' => '2',
            'channel' => 'pos',
            'optChannel' => 'web',
            'tier' => '20',
            'optTier' => 10,
            'createdAt' => new \DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            'shippedAt' => '2026-03-11T15:30:00+00:00',
        ]);
        $this->assertSame('ord-9', $valid->id());
        $this->assertSame('shipped', $valid->status->value);
        $this->assertSame('stock', $valid->cancelReason?->value);
        $this->assertSame(2, $valid->priority->value);
        $this->assertSame(2, $valid->backupPriority?->value);
        $this->assertSame('pos', $valid->channel->value);
        $this->assertSame('web', $valid->optChannel?->value);
        $this->assertSame(20, $valid->tier->value);
        $this->assertSame(10, $valid->optTier?->value);
        $this->assertSame('2026-03-10T12:00:00+00:00', $valid->createdAt->format(\DATE_ATOM));
        $this->assertSame('2026-03-11T15:30:00+00:00', $valid->shippedAt?->format(\DATE_ATOM));
        $this->assertSame($valid->toArray(), $orderClass::fromArray($valid->toArray())->toArray());
    }

    public function testUnitEnumAndZeroCaseEnumAreRefusedFailClosed(): void
    {
        $enumsDir = $this->root . '/src/Plugins/ShopPlugin/Enums';
        mkdir($enumsDir, 0o775, true);

        file_put_contents(
            $enumsDir . '/UnitStatus.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\ShopPlugin\\Enums;\n\nenum UnitStatus\n{\n    case Open;\n}\n",
        );
        try {
            (new EntityGenerator())->generate(new GenerationContext(
                plugin: 'ShopPlugin',
                name: 'Ticket',
                options: ['flavor' => 'runtime', 'fields' => 'status:enum:UnitStatus'],
                root: $this->root,
            ));
            $this->fail('unit enum must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('unit enum without a scalar backing type', $e->getMessage());
        }

        // 0-case backed enum (even with commented case and switch case) must be refused.
        file_put_contents(
            $enumsDir . '/EmptyStatus.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\ShopPlugin\\Enums;\n\nenum EmptyStatus: string\n{\n    // case Fake = 'fake';\n    public static function helper(int \$x): int\n    {\n        switch (\$x) {\n            case 1:\n                return 1;\n            default:\n                return 0;\n        }\n    }\n}\n",
        );
        try {
            (new EntityGenerator())->generate(new GenerationContext(
                plugin: 'ShopPlugin',
                name: 'Ticket',
                options: ['flavor' => 'runtime', 'fields' => 'status:enum:EmptyStatus'],
                root: $this->root,
            ));
            $this->fail('0-case backed enum must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('declares no cases', $e->getMessage());
        }

        // UTF-8 PHP identifiers in enum case names are accepted as valid backed cases.
        file_put_contents(
            $enumsDir . '/Acento.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\ShopPlugin\\Enums;\n\nenum Acento: string\n{\n    case Único = 'unico';\n}\n",
        );
        $utf8Result = (new EntityGenerator())->generate(new GenerationContext(
            plugin: 'ShopPlugin',
            name: 'Etiqueta',
            options: ['flavor' => 'runtime', 'fields' => 'acento:enum:Acento'],
            root: $this->root,
        ));
        $this->assertStringContainsString('Acento::from($rawAcento)', $utf8Result->files[0]->contents);
        $this->assertPhpLints($utf8Result->files[0]->contents);
    }

    /**
     * The ENTITY path (runtime flavor) must never touch `doctrine/orm` — run in a fresh process so
     * "never loaded" is a real, order-independent claim, mirroring
     * {@see ControllerGeneratorRuntimeTest::testControllerGenerationNeverLoadsDoctrine()}.
     */
    #[RunInSeparateProcess]
    public function testEntityGenerationNeverLoadsDoctrine(): void
    {
        $this->assertFalse(
            class_exists('Doctrine\\ORM\\Mapping\\Entity', false),
            'precondition: Doctrine must not already be loaded in this fresh process',
        );

        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string'],
            root: $this->root,
        );
        (new EntityGenerator())->generate($ctx);

        $this->assertFalse(
            class_exists('Doctrine\\ORM\\Mapping\\Entity', false),
            'EntityGenerator runtime path must never trigger autoloading of a Doctrine class',
        );
    }

    /**
     * The load-bearing proof (F3 GOAL): the generated entity class actually round-trips
     * (construct -> toArray() -> fromArray()) AND actually persists through a real
     * `Milpa\Data\FileRepository` — save() assigns an id, and a FRESH repository instance pointed at
     * the same file rereads exactly what was saved. This is what "make:entity generates something
     * that persists" means in practice, not just a shape assertion on the generated source text.
     *
     * Run in a separate process: this test `require`s the generated file, which declares a real,
     * fixed-FQCN class (`App\Plugins\BlogPlugin\Entities\Article`) — isolating it avoids any
     * "class already declared" risk if the suite ever re-invokes this method in the same process.
     */
    #[RunInSeparateProcess]
    public function testGeneratedEntityRoundTripsAndPersistsThroughAFileRepository(): void
    {
        $ctx = new GenerationContext(
            plugin: 'BlogPlugin',
            name: 'Article',
            options: ['flavor' => 'runtime', 'fields' => 'title:string, views:int, published:bool, tags:json'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $entityFile = $this->fileNamed($result->files, 'Article.php');

        mkdir(\dirname($entityFile->path), 0o775, true);
        file_put_contents($entityFile->path, $entityFile->contents);
        require $entityFile->path;

        $fqcn = $result->verifyTarget;
        $this->assertTrue(class_exists($fqcn, false));

        // construct -> toArray() -> fromArray() round trip, no repository involved yet.
        $article = new $fqcn(id: null, title: 'Hello', views: 0, published: false, tags: ['a', 'b']);
        $row = $article->toArray();
        $this->assertSame(['id' => null, 'title' => 'Hello', 'views' => 0, 'published' => false, 'tags' => ['a', 'b']], $row);

        $rehydrated = $fqcn::fromArray($row);
        $this->assertSame($row, $rehydrated->toArray());
        $this->assertNull($rehydrated->id());

        // Immutable withers update one field via named arguments without positional cloning.
        $published = $article->withPublished(true)->withViews(7);
        $this->assertTrue($published->published);
        $this->assertSame(7, $published->views);
        $this->assertSame('Hello', $published->title);
        $this->assertFalse($article->published, 'original entity stays immutable');

        // Defensive fromArray() tolerates missing keys from older persisted rows (schema evolution).
        $legacy = $fqcn::fromArray(['id' => 'legacy-1', 'title' => 'Old Row']);
        $this->assertSame('legacy-1', $legacy->id());
        $this->assertSame('Old Row', $legacy->title);
        $this->assertSame(0, $legacy->views);
        $this->assertFalse($legacy->published);
        $this->assertSame([], $legacy->tags);

        // save() through a real FileRepository assigns an id and persists to disk.
        $dataFile = $this->root . '/var/articles.json';
        $repo = new FileRepository($dataFile, $fqcn);
        $id = $repo->save(new $fqcn(id: null, title: 'Persisted', views: 3, published: true, tags: []));

        $this->assertFileExists($dataFile);

        $found = $repo->find($id);
        $this->assertInstanceOf($fqcn, $found);
        $this->assertSame($id, $found->id());
        $this->assertSame('Persisted', $found->title);

        // A FRESH repository instance over the same file rereads exactly what was persisted —
        // durability, not an in-memory artifact of the same $repo object.
        $reread = (new FileRepository($dataFile, $fqcn))->find($id);
        $this->assertInstanceOf($fqcn, $reread);
        $this->assertSame('Persisted', $reread->title);
        $this->assertSame(3, $reread->views);
        $this->assertTrue($reread->published);
    }

    /** @param list<PlannedFile> $files */
    public function testAnEnumFieldWithDeclaredCasesMaterialisesTheEnumAlongsideTheEntity(): void
    {
        $ctx = new GenerationContext(
            plugin: 'Tareas',
            name: 'Tarea',
            options: ['flavor' => 'runtime', 'fields' => 'titulo:string, prioridad:enum:PrioridadTarea(baja,media,alta)'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        // The entity references the enum AND the enum is generated with its cases — no dangling
        // reference for the author to guess and static analysis to refuse.
        $entity = $this->fileNamed($result->files, 'Tarea.php');
        $this->assertStringContainsString('use App\\Plugins\\Tareas\\Enums\\PrioridadTarea;', $entity->contents);

        $enum = $this->fileNamed($result->files, 'PrioridadTarea.php');
        $this->assertStringEndsWith('/src/Plugins/Tareas/Enums/PrioridadTarea.php', $enum->path);
        $this->assertStringContainsString('enum PrioridadTarea: string', $enum->contents);
        $this->assertStringContainsString("case baja = 'baja';", $enum->contents);
        $this->assertStringContainsString("case media = 'media';", $enum->contents);
        $this->assertStringContainsString("case alta = 'alta';", $enum->contents);
    }

    public function testAnEnumFieldWithNoCasesIsReferencedNotGenerated(): void
    {
        $ctx = new GenerationContext(
            plugin: 'Tareas',
            name: 'Tarea',
            options: ['flavor' => 'runtime', 'fields' => 'titulo:string, estado:enum:EstadoTarea'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);

        // No cases declared → the enum is referenced, not made (backward compatible).
        foreach ($result->files as $file) {
            $this->assertNotSame('EstadoTarea.php', basename($file->path), 'a case-less enum must not be generated');
        }
    }

    private function fileNamed(array $files, string $basename): PlannedFile
    {
        foreach ($files as $file) {
            if (basename($file->path) === $basename) {
                return $file;
            }
        }

        $this->fail("no planned file named {$basename} among: " . implode(', ', array_map(
            static fn (PlannedFile $f): string => basename($f->path),
            $files,
        )));
    }

    public function testEntityMatchingPluginClassNameAliasesImportToAvoidFatalCollision(): void
    {
        $ctx = new GenerationContext(
            plugin: 'Catalog',
            name: 'Catalog',
            options: ['flavor' => 'runtime', 'fields' => 'code:string, title:string'],
            root: $this->root,
        );

        $result = (new EntityGenerator())->generate($ctx);
        $plugin = null;
        foreach ($result->files as $file) {
            if (str_ends_with($file->path, '/Plugins/Catalog/Catalog.php')) {
                $plugin = $file;
                break;
            }
        }
        $this->assertInstanceOf(PlannedFile::class, $plugin);

        $this->assertStringContainsString('use App\\Plugins\\Catalog\\Entities\\Catalog as CatalogEntity;', $plugin->contents);
        $this->assertStringContainsString('CatalogEntity::class . \'Repository\'', $plugin->contents);
        $this->assertStringContainsString('RepositoryFactory::fromConfig($storage, CatalogEntity::class)', $plugin->contents);
        $this->assertPhpLints($plugin->contents);
    }

    private function assertPhpLints(string $code): void
    {
        $tmp = $this->root . '/lint-' . uniqid() . '.php';
        file_put_contents($tmp, $code);
        exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $output, $exitCode);
        unlink($tmp);

        $this->assertSame(0, $exitCode, "php -l failed:\n" . implode("\n", $output));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
