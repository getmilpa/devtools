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

use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `make` registers a scaffold as `new Ledger()`. A body that then asks for a collaborator lands
 * clean, and the plugin fatals at the next boot. The landing says so while it is still one edit away.
 */
final class ConstructorWiringTest extends TestCase
{
    private const string PLUGIN = 'src/Plugins/Pay/Pay.php';
    private const string NEEDS_ONE = 'public function __construct(private \Countable $store) {}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-wiring-' . bin2hex(random_bytes(4));
        foreach (['src/Plugins/Pay/Services/Deep', 'src/Plugins/Pay/Controllers', 'src/Plugins/Pay/Entities', 'tests/Plugins/Pay'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        $this->plugin('$this->container->registerService(\App\Plugins\Pay\Services\Ledger::class, new \App\Plugins\Pay\Services\Ledger());');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function plugin(string $boot, string $imports = ''): void
    {
        file_put_contents($this->root . '/' . self::PLUGIN, "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Pay;\n\n{$imports}\n"
            . "final class Pay\n{\n    public function boot(): void\n    {\n        {$boot}\n    }\n}\n");
    }

    private static function body(string $members, string $dir = 'Services', string $class = 'Ledger', string $head = ''): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Pay\\" . strtr($dir, '/', '\\') . ";\n\n{$head}\n"
            . "final class {$class}\n{\n    {$members}\n}\n";
    }

    /** @return array<string, mixed> */
    private function land(string $members, string $dir = 'Services', string $class = 'Ledger', string $base = 'src', string $head = ''): array
    {
        $file = "{$this->root}/{$base}/Plugins/Pay/" . ($dir === '' ? '' : $dir . '/') . $class . '.php';
        file_put_contents($file, self::body('// Fill me.', $dir, $class));

        return $this->implement(self::body($members, $dir, $class, $head), $class);
    }

    /** @return array<string, mixed> */
    private function implement(string $content, string $class = 'Ledger', ?string $mode = null): array
    {
        return (new ImplementHandler(new RootResolver($this->root)))->handle(
            ['plugin' => 'Pay', 'class' => $class] + ($mode === 'finish' ? [] : ['content' => $content]) + ($mode === null ? [] : ['mode' => $mode]),
        );
    }

    /** @param array<string, mixed> $result */
    private static function assertSilent(array $result): void
    {
        self::assertTrue($result['ok'], $result['error'] ?? '');
        self::assertArrayNotHasKey('wiring_warning', $result);
        self::assertArrayNotHasKey('next', $result);
    }

    /** The landing stays good news. The notice names the call, its line, what is missing and the way to fix it. */
    public function testALandedConstructorNamesTheCallThatStillPassesNothing(): void
    {
        $result = $this->land(self::NEEDS_ONE);

        self::assertTrue($result['ok'], $result['error'] ?? '');
        self::assertSame('src/Plugins/Pay/Services/Ledger.php', $result['file']);
        self::assertStringContainsString(self::PLUGIN . ':12', $result['wiring_warning']);
        self::assertStringContainsString('new Ledger()', $result['wiring_warning']);
        self::assertStringContainsString('$store', $result['wiring_warning']);
        self::assertStringContainsString('`new Ledger(...)`', $result['next']);
        self::assertStringContainsString('`edit`', $result['next']);
        self::assertStringContainsString(self::PLUGIN, $result['next']);
        self::assertMatchesRegularExpression('/before.+`make`.+`test`/', $result['next']);
        self::assertStringNotContainsString($this->root, $result['wiring_warning'] . $result['next']);
    }

    /** The three ways to land the same bytes share one gate, so they share its notice. */
    public function testEditAndFinishCarryTheSameNotice(): void
    {
        $this->land('// Fill me.');
        $edited = (new EditHandler(new RootResolver($this->root)))->handle(['plugin' => 'Pay', 'class' => 'Ledger',
            'edits' => [['find' => '// Fill me.', 'replace' => self::NEEDS_ONE]]]);
        self::assertTrue($edited['ok'], $edited['error'] ?? '');
        self::assertSame(1, $edited['edits_applied']);
        self::assertStringContainsString('new Ledger()', $edited['wiring_warning']);

        $this->land('// Fill me.');
        self::assertArrayNotHasKey('wiring_warning', $this->implement(self::body(self::NEEDS_ONE), 'Ledger', 'start'));
        $finished = $this->implement('', 'Ledger', 'finish');
        self::assertTrue($finished['ok'], $finished['error'] ?? '');
        self::assertSame($edited['wiring_warning'], $finished['wiring_warning']);
        self::assertSame('consumed', $finished['staging_cleanup']['action']);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function emptyCalls(): iterable
    {
        yield 'fully qualified' => ['$x = new \App\Plugins\Pay\Services\Ledger();'];
        yield 'imported' => ['$x = new Ledger();', 'use App\Plugins\Pay\Services\Ledger;'];
        yield 'aliased' => ['$x = new Book();', 'use App\Plugins\Pay\Services\Ledger as Book;'];
        yield 'group import' => ['$x = new Ledger();', 'use App\Plugins\Pay\Services\{Ledger, Other};'];
        yield 'relative' => ['$x = new Services\Ledger();'];
        yield 'no parentheses' => ['$x = new Services\Ledger;'];
        yield 'spread over lines' => ["\$x = new Services\\Ledger(\n            // nothing yet\n        );"];
        yield 'inside a factory' => ['$x = fn () => new Services\Ledger();'];
        yield 'one of two calls' => ['$x = new Services\Ledger($a); $y = new Services\Ledger();'];
    }

    #[DataProvider('emptyCalls')]
    public function testEverySpellingOfAnEmptyCallIsSeen(string $boot, string $imports = ''): void
    {
        $this->plugin($boot, $imports);
        self::assertArrayHasKey('wiring_warning', $this->land(self::NEEDS_ONE));
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function callsThatNeedNothing(): iterable
    {
        yield 'already passes an argument' => ['$x = new Services\Ledger($store);'];
        yield 'passes a spread' => ['$x = new Services\Ledger(...$all);'];
        yield 'only names the class' => ['$x = Services\Ledger::class; $y = Services\Ledger::make();'];
        yield 'another class of that name' => ['$x = new Ledger();', 'use App\Plugins\Other\Ledger;'];
        yield 'a comment' => ['// new Services\Ledger()'];
        yield 'a string' => ['$x = "new Services\Ledger()";'];
        yield 'does not parse' => ['$x = new Services\Ledger( ;'];
    }

    #[DataProvider('callsThatNeedNothing')]
    public function testACallThatIsNotEmptyIsNotReported(string $boot, string $imports = ''): void
    {
        $this->plugin($boot, $imports);
        self::assertSilent($this->land(self::NEEDS_ONE));
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> */
    public static function demandingConstructors(): iterable
    {
        yield 'after an optional one' => ['public function __construct(private ?\Countable $a = null, private \Countable $b) {}', '$b'];
        yield 'a default with commas' => ['public function __construct(array $a = [1, 2], int $b, int ...$c) {}', '$b'];
        yield 'an attribute with a default-looking argument' => ['public function __construct(#[\SensitiveParameter(a: 1, b: [2])] string $key) {}', '$key'];
        yield 'by reference, typed as a union' => ['public function __construct(int|(\Countable&\Traversable) &$b) {}', '$b'];
        yield 'mixed case' => ['public function __CONSTRUCT(int $b) {}', '$b'];
        yield 'after another method' => ['public function run(): \Closure { return function (int $z) { return $z; }; } private function __construct(int $b) {}', '$b'];
        yield 'two of them' => ['public function __construct(int $a, int $b, int $c = 3) {}', '$a, $b'];
        yield 'a helper class first' => [self::NEEDS_ONE, '$store', 'final class Helper { public function __construct() {} }'];
    }

    #[DataProvider('demandingConstructors')]
    public function testOnlyParametersWithoutADefaultAreRequired(string $members, string $named, string $head = ''): void
    {
        $result = $this->land($members, head: $head);
        self::assertTrue($result['ok'], $result['error'] ?? '');
        self::assertStringContainsString('requires ' . $named . '.', $result['wiring_warning'] ?? 'silent');
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function constructorsAnEmptyCallSatisfies(): iterable
    {
        yield 'no constructor' => ['public function run(int $a): int { return $a; }'];
        yield 'no parameters' => ['public function __construct() {}'];
        yield 'all optional' => ['public function __construct(private ?\Countable $a = null, private int $b = (1 + 2)) {}'];
        yield 'variadic' => ['public function __construct(\Countable ...$all) {}'];
        yield 'a nested class asks for one' => ['public function run(): object { return new class (1) { public function __construct(public int $a) {} }; }'];
        yield 'a helper class asks for one' => ['// nothing', 'final class Helper { public function __construct(int $a) {} }'];
    }

    #[DataProvider('constructorsAnEmptyCallSatisfies')]
    public function testAConstructorThatAnEmptyCallSatisfiesIsNotReported(string $members, string $head = ''): void
    {
        self::assertSilent($this->land($members, head: $head));
    }

    /** A property hook opens a brace inside the parameter list, before the body. */
    public function testAPromotedHookDoesNotHideTheParametersAfterIt(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Property hooks need PHP 8.4.');
        }
        $result = $this->land('public function __construct(public int $a = 1 { set => $value; }, int $b) {}');
        self::assertStringContainsString('requires $b.', $result['wiring_warning'] ?? $result['error'] ?? 'silent');
    }

    public function testControllersAndNestedServicesAreWiredByThePluginToo(): void
    {
        $this->plugin('$x = [new Controllers\Show(), new Services\Deep\Ledger()];');
        self::assertArrayHasKey('wiring_warning', $this->land(self::NEEDS_ONE, 'Controllers', 'Show'));
        self::assertArrayHasKey('wiring_warning', $this->land(self::NEEDS_ONE, 'Services/Deep'));
    }

    /** Entities are built by whoever holds the data, and a judge is never registered. */
    public function testOtherClassesOfThePluginAreNotJudgedByThisNotice(): void
    {
        $this->plugin('$x = [new Entities\Entry(), new \App\Tests\Plugins\Pay\LedgerTest()];');
        self::assertSilent($this->land(self::NEEDS_ONE, 'Entities', 'Entry'));
        self::assertSilent($this->land(self::NEEDS_ONE, '', 'LedgerTest', 'tests'));
    }

    public function testAnAbsentOrLinkedPluginFileSaysNothing(): void
    {
        rename($this->root . '/' . self::PLUGIN, $this->root . '/elsewhere.php');
        self::assertSilent($this->land(self::NEEDS_ONE));
        symlink($this->root . '/elsewhere.php', $this->root . '/' . self::PLUGIN);
        self::assertSilent($this->land(self::NEEDS_ONE));
    }

    /** A refused body never reaches the plugin, so it has nothing to warn about. */
    public function testARefusalCarriesNoWiringNotice(): void
    {
        $result = $this->land('public function __construct(private \Countable $store) { return; ');
        self::assertFalse($result['ok']);
        self::assertArrayNotHasKey('wiring_warning', $result);
        self::assertArrayNotHasKey('next', $result);
    }

    /** Reading the notice never runs the plugin or the class it is about. */
    public function testNothingIsExecutedToFindIt(): void
    {
        $this->plugin("file_put_contents('{$this->root}/ran', 'x'); \$x = new Services\\Ledger();");
        file_put_contents($this->root . '/' . self::PLUGIN, "\nfile_put_contents('{$this->root}/ran', 'x');\n", FILE_APPEND);
        self::assertArrayHasKey('wiring_warning', $this->land(self::NEEDS_ONE . " }\nfile_put_contents('{$this->root}/ran', 'x');\nif (true) {"));
        self::assertFileDoesNotExist($this->root . '/ran');
    }
}
