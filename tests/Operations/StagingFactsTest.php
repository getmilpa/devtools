<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\Generators\TestGenerator;
use Milpa\DevTools\Operations\ConstructionProbe;
use Milpa\DevTools\Operations\DevToolsOperations;
use Milpa\DevTools\Operations\ImplementBehavior;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\ImplementStaging;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Operations\StagingAmendment;
use Milpa\DevTools\Operations\TestHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The producer can attest its bytes. Only the host knows the trial (0661).
 *
 * @guards local staging facts and an exact, deliberately red generated test
 *
 * @refuses host workflow instructions and warnings attributed by name alone
 *
 * @subject-in milpa/devtools
 *
 * @internal
 */
final class StagingFactsTest extends TestCase
{
    private const HOST_FLOW = '~\b(?:sandbox[:_]promote|promote(?:d)?|host[\s_-]+promotion[\s_-]+flow)\b~i';
    private const LIVE = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Owned;\nclass Probe {}\n";
    private string $root;
    private string $previous;

    protected function setUp(): void
    {
        $previous = getcwd();
        self::assertIsString($previous);
        $this->previous = $previous;
        $this->root = sys_get_temp_dir() . '/staging-facts-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Plugins/Owned', 0o700, true);
        chdir($this->root);
        file_put_contents('composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], JSON_THROW_ON_ERROR));
        file_put_contents('src/Plugins/Owned/Probe.php', self::LIVE);
    }

    protected function tearDown(): void
    {
        chdir($this->previous);
        $entries = new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /** The check covers the rendered catalogue and literal branches outside a successful run. */
    public function testProducerCannotDirectTheHost(): void
    {
        $operations = (new DevToolsOperations())->operations();
        self::assertContains('implement', array_column($operations, 'name'));
        foreach ($operations as $op) {
            self::assertDoesNotMatchRegularExpression(self::HOST_FLOW, json_encode([$op->description, $op->inputSchema], JSON_THROW_ON_ERROR));
        }
        foreach ([DevToolsOperations::class, ImplementStaging::class, StagingAmendment::class, ImplementHandler::class,
            ImplementBehavior::class, ConstructionProbe::class, TestHandler::class] as $class) {
            $source = (new \ReflectionClass($class))->getFileName();
            self::assertIsString($source);
            foreach (\PhpToken::tokenize((string) file_get_contents($source)) as $token) {
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                    self::assertDoesNotMatchRegularExpression(self::HOST_FLOW, $token->text, $class . ' line ' . $token->line);
                }
            }
        }
    }

    public function testTheContractDetectsBothTheOldInstructionAndAnExplicitToolName(): void
    {
        foreach (['promote before finish', 'call sandbox:promote', 'host promotion flow', 'SANDBOX_PROMOTE'] as $instruction) {
            self::assertMatchesRegularExpression(self::HOST_FLOW, $instruction);
        }
    }

    public function testEveryPartialReportsLocalFactsWithoutClaimingVerification(): void
    {
        $handler = new ImplementHandler(new RootResolver($this->root));
        $input = ['plugin' => 'Owned', 'class' => 'Probe'];
        $file = 'src/Plugins/Owned/Probe.php';
        $hash = '';
        foreach (['start', 'append', 'amend', 'reset'] as $mode) {
            $args = match ($mode) {
                'start' => ['content' => '<?php'],
                'append' => ['content' => ' // next'],
                'amend' => ['expected_sha256' => $hash, 'edits' => [['find' => 'next', 'replace' => 'fixed']]],
                default => [],
            };
            $result = $handler->handle($input + ['mode' => $mode] + $args);
            self::assertTrue($result['ok'], $result['error'] ?? '');
            self::assertDoesNotMatchRegularExpression(self::HOST_FLOW, json_encode($result, JSON_THROW_ON_ERROR));
            self::assertSame($file, $result['file']);
            self::assertSame($file . '.milpa-part', $result['staging']);
            self::assertSame($mode, $result['phase']);
            self::assertTrue($result['staged']);
            self::assertFalse($result['verified']);
            self::assertSame(ImplementHandler::MAX_INLINE_BYTES, $result['max_inline_bytes']);
            self::assertSame(self::LIVE, file_get_contents($file));
            self::assertSame(hash_file('sha256', $result['staging']), $result['sha256']);
            self::assertArrayNotHasKey('to_apply', $result);
            self::assertArrayNotHasKey('allowed_next', $result);
            $hash = $result['sha256'];
        }
        $landed = $handler->handle($input + ['mode' => 'finish']);
        self::assertTrue($landed['ok'], $landed['error'] ?? '');
        self::assertIsString($landed['verified']);
        self::assertArrayNotHasKey('partial', $landed);
        self::assertFileDoesNotExist($file . '.milpa-part');

        $started = $handler->handle($input + ['mode' => 'start', 'content' => '<?php // draft']);
        self::assertTrue($started['ok'], $started['error'] ?? '');
        $discarded = $handler->handle($input + ['mode' => 'discard']);
        self::assertSame([
            'ok' => true,
            'file' => $file,
            'staging' => $file . '.milpa-part',
            'staged' => false,
            'discarded' => true,
            'verified' => false,
            'phase' => 'discard',
        ], $discarded);
        self::assertDoesNotMatchRegularExpression(self::HOST_FLOW, json_encode($discarded, JSON_THROW_ON_ERROR));
        self::assertFileDoesNotExist($file . '.milpa-part');
        self::assertSame(self::LIVE, file_get_contents($file));
    }

    /** @return iterable<string, array{string, string}> */
    public static function judges(): iterable
    {
        yield 'O4' => ['Packages', 'PackageApiTest'];
        yield 'O6' => ['Invoicing', 'ProjectsApiTest'];
        yield 'O7' => ['LotTraceability', 'LotLedgerTest'];
    }

    #[DataProvider('judges')]
    public function testOnlyAnIntactGeneratedTestGetsTheWarning(string $plugin, string $name): void
    {
        $make = new MakeHandler(new RootResolver($this->root), static fn (): null => null);
        $args = ['what' => 'test', 'plugin' => $plugin, 'name' => $name];
        $file = 'tests/Plugins/' . $plugin . '/' . $name . '.php';
        $dry = $make->handle($args + ['dry_run' => true]);
        self::assertTrue($dry['ok'], $dry['error'] ?? '');
        self::assertArrayNotHasKey('generated_test_warning', $dry);
        self::assertFileDoesNotExist($file);
        $made = $make->handle($args);
        self::assertTrue($made['ok'], $made['error'] ?? '');
        $bytes = file_get_contents($file);
        self::assertIsString($bytes);
        self::assertStringContainsString('self::fail(', $bytes);
        self::assertStringContainsString('testDeclareWhatItMustDo', $bytes);
        self::assertNull($made['verify']);
        $warning = $made['generated_test_warning'] ?? null;
        self::assertNotNull($warning);
        self::assertSame('untouched_test_scaffold', $warning['code']);
        self::assertSame($file, $warning['file']);
        self::assertSame(hash('sha256', $bytes), $warning['sha256']);
        self::assertStringContainsString('self::fail', $warning['message']);
        self::assertStringContainsString('behavioral assertions', $warning['message']);

        $plan = (new TestGenerator())->generate(new GenerationContext($plugin, $name, [], $this->root))->files[0];
        self::assertSame($warning, TestGenerator::warning($plan, $file));
        file_put_contents($file, $bytes . "\n");
        self::assertNull(TestGenerator::warning($plan, $file), 'Even a changed file retaining both tokens is a different artifact.');
        if ($name === 'LotLedgerTest') {
            file_put_contents($file, $bytes);
            mkdir('src/Plugins/LotTraceability', 0o700, true);
            file_put_contents('src/Plugins/LotTraceability/LotLedger.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Plugins\LotTraceability;

final class LotLedger
{
    /** @param list<int> $movements */
    public function balance(array $movements): int
    {
        return array_sum($movements);
    }
}
PHP);
            $replacement = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Tests\Plugins\LotTraceability;

final class LotLedgerTest extends \PHPUnit\Framework\TestCase
{
    public function testBalanceIncludesAllMovements(): void
    {
        $ledger = new \App\Plugins\LotTraceability\LotLedger();
        self::assertSame(7, $ledger->balance([10, -3]));
    }
}
PHP;
            $landed = (new ImplementHandler(new RootResolver($this->root)))->handle([
                'plugin' => $plugin, 'class' => $name, 'content' => $replacement,
            ]);
            self::assertTrue($landed['ok'], $landed['error'] ?? '');
            self::assertArrayNotHasKey('generated_test_warning', $landed);
            self::assertStringNotContainsString('self::fail', (string) file_get_contents($file));
            self::assertNull(TestGenerator::warning($plan, $file));
        }
        self::assertArrayNotHasKey('generated_test_warning', $make->handle($args));
    }
}
