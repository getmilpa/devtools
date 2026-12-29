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

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\ConstructionProbe;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\ServedRoutes;
use Milpa\DevTools\Operations\StaticAnalysisFindings;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An operation whose declaration the house cannot derive does not land.
 *
 * Measured on a real run: `PartnerSync` took `Milpa\Runtime\Config` in its constructor, which is the input an operation
 * crosses a wire with. It landed as «construction unjudged — house boot failed», everything written after it landed the
 * same way, and the promotion of the whole trial was the first to say what was wrong. The contract knows it from the
 * class alone, so the landing asks it there — in the house as it boots, and of a class no plugin lists yet.
 */
final class ImplementRefusesWhatNoContractDeclaresTest extends TestCase
{
    private const NAMESPACE = 'App\\Plugins\\Partners\\Operations\\';
    private const NOT_AN_INPUT = 'Operation ' . self::NAMESPACE . 'PartnerSync: parameter $config is typed Milpa\\Runtime\\Config, which is not a scalar, '
        . 'an array or an enum, so no schema describes it. Input crosses a wire — pass an identifier the operation resolves, or inject the collaborator into run().';
    private const SECRET = 'sk_live_canary';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-declared-' . bin2hex(random_bytes(4));
        foreach (['vendor', 'config', 'src/Plugins/Partners/Operations', 'src/Plugins/Partners/Services'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\n\nreturn ['app' => ['debug' => false]];\n");
        $this->registered(true);
        $this->operation('PartnerSync', '', '');
        $this->operation('PartnerSyncAll', '', '');
        $this->plugin(['PartnerSync', 'PartnerSyncAll']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** The run this comes from, with its plugin registered and before it is. */
    #[DataProvider('registeredOrNot')]
    public function testACollaboratorAmongTheInputsIsRefusedInTheWordsOfTheContract(bool $registered): void
    {
        $this->registered($registered);
        $before = $this->sourceOf('PartnerSync');

        $r = $this->implement('PartnerSync', $this->body('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', ''));

        self::assertFalse($r['ok'], 'an operation no house can boot with landed');
        self::assertStringStartsWith('refused: ', $r['error']);
        self::assertStringEndsWith("\n" . self::NOT_AN_INPUT, $r['error']);
        self::assertStringNotContainsString('unjudged', $r['error']);
        self::assertStringNotContainsString($this->root, $r['error']);
        self::assertSame($before, $this->sourceOf('PartnerSync'), 'the refused body stayed on disk');
        self::assertTrue($r['diagnostic']['rolled_back'] ?? null);
    }

    /** @return iterable<string, array{bool}> */
    public static function registeredOrNot(): iterable
    {
        yield 'in the house as it boots' => [true];
        yield 'in a plugin nobody registered yet' => [false];
    }

    /**
     * The receipt is the one a static finding leaves, whole: what reads it lets the recorded proposal be repaired in
     * place, and counts the same finding on the same files as no news.
     */
    public function testTheReceiptIsThatOfAStaticFinding(): void
    {
        $r = $this->implement('PartnerSync', $this->body('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', ''));

        $findings = [['message' => self::NOT_AN_INPUT, 'identifier' => 'milpa.operationDeclaration', 'line' => null]];
        self::assertSame('static-analysis', $r['diagnostic']['phase'] ?? null);
        self::assertSame(
            ['exit' => 1, 'errors' => 1, 'findings' => $findings, 'fingerprint' => StaticAnalysisFindings::fingerprint($findings)],
            $r['diagnostic']['result'] ?? null,
        );
    }

    #[DataProvider('declarationsWithoutAContract')]
    public function testWhateverTheContractRefusesIsRefusedBeforeAnyPluginListsIt(string $content, string $said): void
    {
        $this->registered(false);

        $r = $this->implement('PartnerSync', $content);

        self::assertFalse($r['ok']);
        self::assertStringContainsString($said, $r['error']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function declarationsWithoutAContract(): iterable
    {
        $sound = self::body('PartnerSync', '', '');
        yield 'neither a read nor a write' => [str_replace("#[Reads]\n", '', $sound), 'declares neither #[Mutates] nor #[Reads]'];
        yield 'nothing to run' => [str_replace('public function run(', 'public function doIt(', $sound), 'has no public run() method'];
        yield 'an input handed to run()' => [self::body('PartnerSync', '', 'string $cursor'), 'run() takes $cursor, which is not a collaborator'];
        yield 'an input of two types' => [self::body('PartnerSync', 'public readonly int|string $id', ''), 'parameter $id has no single type'];
        yield 'two targets' => [
            self::body('PartnerSync', '#[\\Milpa\\Command\\Declaration\\Target] public readonly string $a, #[\\Milpa\\Command\\Declaration\\Target] public readonly string $b', ''),
            'marks two parameters with #[Target]',
        ];
    }

    /** What run() works through is not the constructor's business, and nothing of the house is asked for it here. */
    public function testTheSameCollaboratorInRunLands(): void
    {
        $this->registered(false);

        $r = $this->implement('PartnerSync', $this->body('PartnerSync', 'public readonly string $since', '\\Milpa\\Runtime\\Config $config'));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringNotContainsString('did not boot', $r['verified']);
    }

    /** A declaration can be sound alone and not where it is listed: what the house said names this class, so it is refused. */
    public function testAnOperationItsEntryCannotDeclareIsRefused(): void
    {
        $this->plugin(['PartnerSync' => '', 'PartnerSyncAll']);

        $r = $this->implement('PartnerSync', $this->body('PartnerSync', '', '\\Milpa\\Runtime\\Config $config'));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('no resolver was given to DeclaredOperation::from()', $r['error']);
    }

    public function testAPluginThatListsWhatIsNotAnOperationIsRefused(): void
    {
        file_put_contents($this->root . '/src/Plugins/Partners/Services/Clock.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Partners\\Services;\n\nfinal class Clock\n{\n}\n");
        $before = $this->sourceOf('Partners');

        $r = $this->implement('Partners', str_replace('Operations\\PartnerSync::class', 'Services\\Clock::class', $before));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('App\\Plugins\\Partners\\Services\\Clock is not a declared operation', $r['error']);
        self::assertSame($before, $this->sourceOf('Partners'));
    }

    /** Nothing else lands over an operation that cannot be declared: it would be written on a house nobody can boot. */
    public function testAnotherClassDoesNotLandOverABrokenDeclaration(): void
    {
        $this->operation('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', '');
        file_put_contents($this->root . '/src/Plugins/Partners/Services/Clock.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Partners\\Services;\n\nfinal class Clock\n{\n}\n");

        $r = $this->implement('Clock', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Partners\\Services;\n\nfinal class Clock\n{\n    public function now(): int\n    {\n        return 1;\n    }\n}\n");

        self::assertFalse($r['ok']);
        self::assertStringContainsString(self::NOT_AN_INPUT, $r['error']);
    }

    /**
     * TWO BROKEN DECLARATIONS ARE MENDED ONE AT A TIME. Refusing the first for what is wrong with the second, and the
     * second for the first, would leave no way in. The one that is sound lands, and says what still keeps the house down.
     */
    public function testAMendedOperationLandsWhileAnotherIsStillBroken(): void
    {
        $this->operation('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', '');
        $this->operation('PartnerSyncAll', 'public readonly \\Milpa\\Runtime\\Config $config', '');

        $first = $this->implement('PartnerSync', $this->body('PartnerSync', '', ''));
        $second = $this->implement('PartnerSyncAll', $this->body('PartnerSyncAll', '', ''));

        self::assertTrue($first['ok'], (string) ($first['error'] ?? ''));
        self::assertStringContainsString('construction unjudged — the house did not boot: Operation ' . self::NAMESPACE . 'PartnerSyncAll: parameter $config', $first['verified']);
        self::assertTrue($second['ok'], (string) ($second['error'] ?? ''));
        self::assertStringContainsString('partners:partner-sync-all: run() is handed what it works through', $second['verified']);
    }

    /** While one is still broken, the defect of the one being written is what is said. */
    public function testItsOwnDefectIsSaidBeforeThatOfAnother(): void
    {
        $this->operation('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', '');

        $r = $this->implement('PartnerSyncAll', $this->body('PartnerSyncAll', '', 'string $cursor'));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('PartnerSyncAll: run() takes $cursor', $r['error']);
        self::assertStringNotContainsString('$config', $r['error']);
    }

    /**
     * ONLY THE CONTRACT'S OWN SENTENCE IS REPEATED: it is made of class, parameter and type names. What anything else
     * throws can carry data of the app, under any class, and stays a stage without a message.
     */
    #[DataProvider('whatAnAppThrows')]
    public function testWhatTheAppThrowsIsNotRepeated(string $boot, string $attribute, string $stage): void
    {
        $this->plugin(['PartnerSync'], $boot);
        $this->registered($boot !== '');

        $r = $this->implement('PartnerSync', str_replace("description: 'Sync.'", "description: 'Sync.'" . $attribute, $this->body('PartnerSync', '', '')));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('construction unjudged — the house did not boot: ' . $stage, $r['verified']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($r));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function whatAnAppThrows(): iterable
    {
        yield 'an error of its own' => ["throw new \\RuntimeException('" . self::SECRET . "');", '', 'house boot failed'];
        yield 'an error dressed as the contract\'s' => ["throw new \\Milpa\\Command\\Declaration\\DeclarationException('" . self::SECRET . "');", '', 'house boot failed'];
        yield 'an attribute that cannot be read' => ['', ', ' . self::SECRET . ': 1', 'operation declaration inspection failed'];
    }

    public function testTheProbeSaysItAsAFactOfItsOwn(): void
    {
        $this->operation('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', '');

        self::assertSame(['declaration' => self::NOT_AN_INPUT], (new ConstructionProbe())->probe($this->root, self::NAMESPACE . 'PartnerSync'));
        $this->registered(false);
        self::assertSame(['declaration' => self::NOT_AN_INPUT], (new ConstructionProbe())->probe($this->root, self::NAMESPACE . 'PartnerSync'));
    }

    /** Whoever asks the same child for the routes of the house gets the answer it always got. */
    public function testTheRouteTableOfThatHouseIsStillSaidToBeUnavailable(): void
    {
        $this->operation('PartnerSync', 'public readonly \\Milpa\\Runtime\\Config $config', '');

        $surface = (new ServedRoutes())->houseSurface($this->root);

        self::assertFalse($surface['booted']);
        self::assertSame('house boot failed', $surface['reason']);
    }

    /** @return array<string, mixed> */
    private function implement(string $class, string $content): array
    {
        return (new ImplementHandler(new RootResolver($this->root)))->handle(['plugin' => 'Partners', 'class' => $class, 'content' => $content]);
    }

    private function sourceOf(string $class): string
    {
        return (string) file_get_contents($this->root . '/src/Plugins/Partners/' . ($class === 'Partners' ? '' : 'Operations/') . $class . '.php');
    }

    private function operation(string $class, string $inputs, string $collaborators): void
    {
        file_put_contents($this->root . '/src/Plugins/Partners/Operations/' . $class . '.php', self::body($class, $inputs, $collaborators));
    }

    private static function body(string $class, string $inputs, string $collaborators): string
    {
        $name = 'partners:' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $class));

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Partners\\Operations;\n\n"
            . "use Milpa\\Command\\Declaration\\Needs;\nuse Milpa\\Command\\Declaration\\Operation;\nuse Milpa\\Command\\Declaration\\Reads;\n\n"
            . "#[Operation(name: '{$name}', description: 'Sync.')]\n#[Reads]\n#[Needs(scopes: ['partners:read'])]\nfinal class {$class}\n{\n"
            . "    public function __construct({$inputs})\n    {\n    }\n\n"
            . "    /** @return array<string, mixed> */\n    public function run({$collaborators}): array\n    {\n        return ['ok' => true];\n    }\n}\n";
    }

    private function registered(bool $registered): void
    {
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => ["
            . ($registered ? '\\App\\Plugins\\Partners\\Partners::class' : '') . "]];\n");
    }

    /** @param array<int|string, string> $operations each class to list, or class => the resolver its entry has */
    private function plugin(array $operations, string $boot = ''): void
    {
        $entries = '';
        foreach ($operations as $class => $resolver) {
            [$class, $resolver] = \is_int($class) ? [$resolver, ', fn (string $type): object => $this->container->get($type)'] : [$class, $resolver];
            $entries .= "            \\Milpa\\Command\\Declaration\\DeclaredOperation::from(\\App\\Plugins\\Partners\\Operations\\{$class}::class{$resolver}),\n";
        }
        file_put_contents($this->root . '/src/Plugins/Partners/Partners.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Partners;\n\n"
            . "use Milpa\\Attributes\\PluginMetadata;\nuse Milpa\\Interfaces\\Di\\DIContainerInterface;\nuse Milpa\\Interfaces\\Plugin\\PluginInterface;\n\n"
            . "#[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Partners', type: 'Service')]\n"
            . "final class Partners implements PluginInterface, \\Milpa\\Command\\CommandProvider\n{\n"
            . "    public function __construct(private readonly DIContainerInterface \$container)\n    {\n    }\n\n"
            . "    public function boot(): void\n    {\n        {$boot}\n    }\n\n"
            . implode("\n", array_map(static fn (string $act): string => "    public function {$act}(): void\n    {\n    }\n", ['install', 'uninstall', 'enable', 'disable']))
            . "\n    /** @return list<\\Milpa\\Command\\Operation> */\n    public function operations(): array\n    {\n        return [\n{$entries}        ];\n    }\n}\n");
    }
}
