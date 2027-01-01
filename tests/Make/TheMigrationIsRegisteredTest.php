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

use Milpa\Container\DIContainer;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\PostconditionVerifier;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\Sql\MigrationInterface;
use Milpa\Sql\MigrationProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `db:status` reads the migrations of the plugins that provide them. `make migration` wrote the class and left its
 * registration as a sentence, so the house answered that it had none. The plugin lists it now, and a run whose plugin
 * could not list it is incomplete.
 */
final class TheMigrationIsRegisteredTest extends TestCase
{
    private const NEXT = '`php bin/coa db:status` and `php bin/coa db:migrate`. This SQL table is queried through `ConnectionInterface` '
        . '(`PdoConnection`); never give it the name of one a `TransactionalRepository` keeps, which it creates itself to hold '
        . 'JSON documents (`seq`, `id`, `doc`).';

    private string $root;

    /** @var non-empty-string A plugin of its own per test: what a test loads, it loads for good. */
    private string $plugin;

    protected function setUp(): void
    {
        $this->plugin = 'Stock' . bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/milpa-migration-' . $this->plugin;
        mkdir($this->root . '/src/Plugins', 0o775, true);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testANewPluginProvidesTheMigrationAndTheNextOneJoinsIt(): void
    {
        $made = $this->make('CreateItemsTable');

        self::assertTrue($made['ok']);
        self::assertSame(['created', 'created'], array_column($made['files'], 'action'));
        self::assertSame(
            "New plugin — register it so the kernel boots it: run `plugins.register` with name={$this->plugin} "
                . "(it lists {$this->plugin}::class in config/plugins.php). Run " . self::NEXT,
            $made['guidance'],
        );
        self::assertSame(['migration_file' => true, 'migration_registered' => true, 'plugin_registered' => false], $this->checks($made));

        $second = $this->make('AddStockIndex');

        self::assertTrue($second['ok']);
        self::assertSame(['created', 'merged'], array_column($second['files'], 'action'));
        self::assertSame("Wired into {$this->path()}. Run " . self::NEXT, $second['guidance']);
        self::assertSame(['0001_create_items_table', '0002_add_stock_index'], $this->provided());
        self::assertSame(1, substr_count($this->source(), '{coa:services}'), 'the plugin is the one make plugin writes');
    }

    /** @return iterable<string, array{string}> a plugin somebody wrote, with none of the anchors make leaves */
    public static function plugins(): iterable
    {
        yield 'with no migrations()' => ["final class %s extends \\Milpa\\Support\\AbstractPlugin\n{\n    public function boot(): void\n    {\n    }\n}\n"];
        yield 'with its own list' => ["use Milpa\\Sql\\MigrationProviderInterface;\n\nfinal class %s extends \\Milpa\\Support\\AbstractPlugin implements MigrationProviderInterface\n{\n    public function boot(): void\n    {\n    }\n\n    public function migrations(): array\n    {\n        return [];\n    }\n}\n"];
        yield 'with a list nobody reads' => ["final class %s extends \\Milpa\\Support\\AbstractPlugin implements \\Countable\n{\n    public function boot(): void\n    {\n    }\n\n    public function count(): int\n    {\n        return 0;\n    }\n\n    public function migrations(): array\n    {\n        return [\n            // {coa:migrations}\n        ];\n    }\n}\n"];
    }

    #[DataProvider('plugins')]
    public function testAPluginThatExistsKeepsWhatItHasAndProvidesTheMigration(string $body): void
    {
        $this->plugin($body);
        $made = $this->make('CreateItemsTable');

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertSame(['created', 'merged'], array_column($made['files'], 'action'));
        self::assertStringContainsString('public function boot(): void', $this->source());
        self::assertTrue($this->checks($made)['migration_registered']);
        self::assertSame(['0001_create_items_table'], $this->provided());
    }

    public function testAMigrationThePluginListsIsNotListedAgain(): void
    {
        $this->make('CreateItemsTable');
        $before = $this->source();

        $again = $this->make('CreateItemsTable', ['force' => true]);

        self::assertTrue($again['ok']);
        self::assertSame(['overwritten'], array_column($again['files'], 'action'));
        self::assertSame($before, $this->source());
        self::assertStringContainsString('already lists CreateItemsTable', $again['guidance']);
    }

    /** What is written about a migration, an import of it, or a name that only ends like it, registers nothing. */
    public function testAMentionIsNotARegistration(): void
    {
        $this->plugin("use App\\Plugins\\Shop\\Migrations\\CreateItemsTable;\n\n/** Lists CreateItemsTable() some day. */\nfinal class %s extends \\Milpa\\Support\\AbstractPlugin implements \\Milpa\\Sql\\MigrationProviderInterface\n{\n    public function boot(): void\n    {\n    }\n\n    public function migrations(): array\n    {\n        // new CreateItemsTable(),\n        return [];\n    }\n\n    public function recreateItemsTable(): void\n    {\n    }\n}\n");
        self::assertFalse($this->report('CreateItemsTable')['migration_registered']);

        self::assertTrue($this->make('CreateItemsTable')['ok']);
        self::assertSame(['0001_create_items_table'], $this->provided());
    }

    /** @return iterable<string, array{string}> what a plugin says that has the name of the migration and is not it, with an empty list */
    public static function namesakes(): iterable
    {
        yield 'a class boot() builds' => ['', "new Migrations\\CreateItemsTable();"];
        yield 'a class boot() asks for' => ['', "\$this->container->has(Migrations\\CreateItemsTable::class);"];
        yield 'a method the list calls' => ['...$this->createItemsTable(), ...$this?->createItemsTable()', ''];
        yield 'a constant the list reads' => ['...self::CreateItemsTable', ''];
        yield 'a type the list names' => ['...array_filter([], static fn (Migrations\CreateItemsTable $one): bool => $one instanceof Migrations\CreateItemsTable)', ''];
        yield 'a class of somebody else' => ['...(false ? [new \App\Old\CreateItemsTable()] : [])', ''];
    }

    #[DataProvider('namesakes')]
    public function testANamesakeIsNotTheMigration(string $listed, string $booted): void
    {
        $this->plugin("final class %s extends \\Milpa\\Support\\AbstractPlugin implements \\Milpa\\Sql\\MigrationProviderInterface\n{\n    private const array CreateItemsTable = [];\n\n    public function boot(): void\n    {\n        {$booted}\n    }\n\n    public function migrations(): array\n    {\n        return [{$listed}];\n    }\n\n    private function createItemsTable(): array\n    {\n        return [];\n    }\n}\n");
        self::assertFalse($this->report('CreateItemsTable')['migration_registered'], 'the control: nothing lists it');

        $made = $this->make('CreateItemsTable');

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertSame(['created', 'merged'], array_column($made['files'], 'action'));
        self::assertSame(['0001_create_items_table'], $this->provided());
    }

    /** The folder of the migrations is the last one of that name, not the first. */
    public function testAPluginMayBeCalledMigrations(): void
    {
        $this->plugin = 'Migrations';
        $made = $this->make('Init');

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertStringContainsString("\nnamespace App\\Plugins\\Migrations;\n", $this->source());
        self::assertSame(['0001_init'], $this->provided());
    }

    /** @return iterable<string, array{string, string}> a plugin make cannot edit, and what it says about it */
    public static function closed(): iterable
    {
        yield 'a list that is computed' => ["final class %s implements \\Milpa\\Sql\\MigrationProviderInterface\n{\n    public function migrations(): array\n    {\n        return array_map(static fn (string \$c): object => new \$c(), []);\n    }\n}\n", 'migrations() does not return a literal array'];
        yield 'no class' => ["// nothing here yet: %s\n", 'no class declaration found'];
        yield 'not PHP' => ["final class %s {\n", 'PHP parse error'];
    }

    #[DataProvider('closed')]
    public function testAPluginThatCannotBeEditedIsLeftAloneAndTheRunIsIncomplete(string $body, string $reason): void
    {
        $this->plugin($body);
        $before = $this->source();

        $made = $this->make('CreateItemsTable');

        self::assertFalse($made['ok']);
        self::assertTrue($made['incomplete']);
        self::assertSame(['migration_registered'], $made['postconditions']['missing']);
        self::assertSame($before, $this->source());
        foreach ([$reason, $this->path(), "new \\App\\Plugins\\{$this->plugin}\\Migrations\\CreateItemsTable(),", 'Milpa\\Sql\\MigrationProviderInterface'] as $said) {
            self::assertStringContainsString($said, $made['guidance']);
        }
    }

    /** Each half of the registration is asked for: the file, the list and the interface the house looks for. */
    public function testEachMissingHalfTurnsTheRunRed(): void
    {
        $listed = "final class %s implements \\Milpa\\Sql\\MigrationProviderInterface\n{\n    public function migrations(): array\n    {\n        return [new Migrations\\CreateItemsTable()];\n    }\n}\n";
        $this->plugin($listed);
        self::assertSame(['migration_file' => false, 'migration_registered' => true, 'plugin_registered' => false], $this->report('CreateItemsTable'));

        mkdir(\dirname($this->path()) . '/Migrations');
        touch(\dirname($this->path()) . '/Migrations/CreateItemsTable.php');
        self::assertSame(['migration_file' => true, 'migration_registered' => true, 'plugin_registered' => false], $this->report('CreateItemsTable'));

        $this->plugin(str_replace(' implements \\Milpa\\Sql\\MigrationProviderInterface', '', $listed));
        self::assertFalse($this->report('CreateItemsTable')['migration_registered'], 'the house asks the plugins that say they provide');
        $this->plugin(str_replace('function migrations', 'function later', $listed));
        self::assertFalse($this->report('CreateItemsTable')['migration_registered'], 'listed by a method nobody calls');
        unlink($this->path());
        self::assertFalse($this->report('CreateItemsTable')['migration_registered']);
    }

    private function plugin(string $body): void
    {
        @mkdir(\dirname($this->path()), 0o775, true);
        file_put_contents($this->path(), "<?php\n\nnamespace App\\Plugins\\{$this->plugin};\n\n" . \sprintf($body, $this->plugin));
    }

    private function path(): string
    {
        return "{$this->root}/src/Plugins/{$this->plugin}/{$this->plugin}.php";
    }

    private function source(): string
    {
        return (string) file_get_contents($this->path());
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function make(string $name, array $more = []): array
    {
        return (new MakeHandler(new RootResolver($this->root), static fn (): null => null))
            ->handle(['what' => 'migration', 'plugin' => $this->plugin, 'name' => $name, ...$more]);
    }

    /**
     * @param array<string, mixed> $made
     *
     * @return array<string, bool>
     */
    private function checks(array $made): array
    {
        return array_column($made['postconditions']['checks'], 'ok', 'name');
    }

    /** @return array<string, bool> */
    private function report(string $name): array
    {
        $context = new GenerationContext($this->plugin, $name, [], $this->root);

        return $this->checks(['postconditions' => (new PostconditionVerifier())->verify('migration', $context, Flavor::Runtime)->toArray()]);
    }

    /** @return list<string> the versions a house reads from the plugin, loaded as it loads it */
    private function provided(): array
    {
        foreach (glob(\dirname($this->path()) . '/Migrations/*.php') ?: [] as $file) {
            require_once $file;
        }
        require_once $this->path();
        $plugin = new ("App\\Plugins\\{$this->plugin}\\{$this->plugin}")(new DIContainer());
        self::assertInstanceOf(MigrationProviderInterface::class, $plugin);

        return array_map(static fn (MigrationInterface $migration): string => $migration->version(), $plugin->migrations());
    }
}
