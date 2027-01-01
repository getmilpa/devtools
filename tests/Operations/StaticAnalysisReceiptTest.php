<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\ImplementationBody;
use Milpa\DevTools\Operations\StaticAnalysisFindings;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/** The actual landing gate must restore rejected proposals before attributing their analysis. */
final class StaticAnalysisReceiptTest extends TestCase
{
    private string $root;
    private const SUBJECT = 'src/Plugins/Demo/Services/Sample.php';
    private const SCAFFOLD = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Demo\\Services;\nfinal class Sample {}\n";
    private const BODY = "<?php\ndeclare(strict_types=1);\nnamespace Wrong;\nfinal class Sample { public function run(): void { unavailable_probe_0786(); } }\n";

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-static-receipt-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/' . dirname(self::SUBJECT), 0o700, true);
        file_put_contents($this->root . '/' . self::SUBJECT, self::SCAFFOLD);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array<string, mixed> */
    private function call(ImplementHandler $handler, string $body = self::BODY): array
    {
        return $handler->handle(['plugin' => 'Demo', 'class' => 'Sample', 'content' => $body]);
    }

    /** A trusted analyzer seam that emits one complete report, optionally damaging its subject. */
    private function analyzer(int $exit = 1, string $mutation = '', string $output = ''): ImplementHandler
    {
        $script = $this->root . '/analyze.php';
        file_put_contents($script, '<?php $file = $argv[1]; ' . $mutation . "\n"
            . ($output !== '' ? $output : <<<'PHP'
            echo json_encode(['totals' => ['errors' => 0, 'file_errors' => 1], 'files' => [$file => [
                'errors' => 1, 'messages' => [['message' => 'Unknown function.', 'identifier' => 'function.notFound', 'line' => 4, 'ignorable' => true]],
            ]], 'errors' => []]);
            fwrite(STDERR, "Note: using configuration.\n");
            PHP)
            . '; exit(' . $exit . ');');
        return new ImplementHandler(new RootResolver($this->root), 'php ' . escapeshellarg($script));
    }

    public function testInstalledPhpStanProducesAttributedFindingsAndCommentChangesDoNotRenewThem(): void
    {
        symlink(dirname(__DIR__, 2) . '/vendor', $this->root . '/vendor');
        $handler = new ImplementHandler(new RootResolver($this->root));
        $first = $this->call($handler);
        self::assertFalse($first['ok']);
        self::assertArrayHasKey('diagnostic', $first, $first['error']);
        $receipt = $first['diagnostic'];
        self::assertSame('static-analysis', $receipt['phase']);
        self::assertSame(self::SUBJECT, $receipt['subject']);
        self::assertSame(hash('sha256', self::BODY), $receipt['submitted_sha256']);
        self::assertSame(hash('sha256', ImplementationBody::normalize(self::BODY, self::SUBJECT)), $receipt['judged_sha256']);
        self::assertTrue($receipt['stable_subject']);
        self::assertTrue($receipt['rolled_back']);
        self::assertSame(hash('sha256', self::SCAFFOLD), $receipt['restored_sha256']);
        self::assertSame(1, $receipt['result']['errors']);
        self::assertSame('function.notFound', $receipt['result']['findings'][0]['identifier']);
        $comment = $this->call($handler, str_replace('final class', "// A comment changes lines, not the finding.\nfinal class", self::BODY));
        self::assertArrayHasKey('diagnostic', $comment, $comment['error']);
        self::assertNotSame($receipt['judged_sha256'], $comment['diagnostic']['judged_sha256']);
        self::assertNotSame($receipt['result']['findings'][0]['line'], $comment['diagnostic']['result']['findings'][0]['line']);
        self::assertSame($receipt['result']['fingerprint'], $comment['diagnostic']['result']['fingerprint']);
        self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
    }

    public function testNonIgnorableRuleFindingsAlongsideIgnorableFindingsProduceFormattedReceipt(): void
    {
        $output = <<<'PHP'
            echo json_encode([
                'totals' => ['errors' => 0, 'file_errors' => 4],
                'files' => [$file => [
                    'errors' => 4,
                    'messages' => [
                        ['message' => 'Non-abstract class Sample contains abstract method missingMethod().', 'identifier' => 'method.abstract', 'line' => 5, 'ignorable' => false],
                        ['message' => 'Return type string of method Sample::handle() is not covariant with return type int.', 'identifier' => 'method.childReturnType', 'line' => 6, 'ignorable' => false],
                        ['message' => 'Parameter #1 $id (int) of method Sample::handle() is not contravariant with parameter #1 $id (string).', 'identifier' => 'method.childParameterType', 'line' => 6, 'ignorable' => false],
                        ['message' => 'Unknown function.', 'identifier' => 'function.notFound', 'line' => 8, 'ignorable' => true],
                    ],
                ]],
                'errors' => [],
            ]);
            PHP;
        $handler = $this->analyzer(output: $output);
        $result = $this->call($handler);

        self::assertFalse($result['ok']);
        self::assertStringContainsString(self::SUBJECT . ':5: Non-abstract class Sample contains abstract method missingMethod().', $result['error']);
        self::assertStringContainsString(self::SUBJECT . ':6: Return type string of method Sample::handle() is not covariant with return type int.', $result['error']);
        self::assertStringContainsString(self::SUBJECT . ':6: Parameter #1 $id (int) of method Sample::handle() is not contravariant with parameter #1 $id (string).', $result['error']);
        self::assertStringContainsString(self::SUBJECT . ':8: Unknown function.', $result['error']);
        self::assertStringNotContainsString('"totals"', $result['error']);
        self::assertArrayHasKey('diagnostic', $result, $result['error']);

        $receipt = $result['diagnostic'];
        self::assertSame('milpa.authoring-diagnostic/v1', $receipt['schema']);
        self::assertSame('static-analysis', $receipt['phase']);
        self::assertSame(self::SUBJECT, $receipt['subject']);
        self::assertTrue($receipt['stable_subject']);
        self::assertTrue($receipt['rolled_back']);
        self::assertSame(hash('sha256', self::SCAFFOLD), $receipt['restored_sha256']);
        self::assertSame(1, $receipt['result']['exit']);
        self::assertSame(4, $receipt['result']['errors']);
        self::assertSame(
            ['method.abstract', 'method.childReturnType', 'method.childParameterType', 'function.notFound'],
            array_column($receipt['result']['findings'], 'identifier'),
        );
        self::assertSame(
            StaticAnalysisFindings::fingerprint($receipt['result']['findings']),
            $receipt['result']['fingerprint'],
        );
        self::assertNotNull($receipt['result']['fingerprint']);
        self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
    }

    public function testInstalledPhpStanNonIgnorableTypeSystemFindingsProduceAttributedReceipt(): void
    {
        symlink(dirname(__DIR__, 2) . '/vendor', $this->root . '/vendor');
        $handler = new ImplementHandler(new RootResolver($this->root));
        $body = <<<'PHP'
<?php
declare(strict_types=1);
namespace Wrong;
interface SampleContract {
    public function handle(string $id): int;
    public function missingMethod(): void;
}
final class Sample implements SampleContract {
    public function handle(int $id): string {
        missing_helper_call();
        return 'x';
    }
}
PHP;
        $first = $this->call($handler, $body);

        self::assertFalse($first['ok']);
        self::assertStringNotContainsString('"totals"', $first['error']);
        self::assertArrayHasKey('diagnostic', $first, $first['error']);

        $receipt = $first['diagnostic'];
        self::assertSame('static-analysis', $receipt['phase']);
        self::assertSame(self::SUBJECT, $receipt['subject']);
        self::assertTrue($receipt['stable_subject']);
        self::assertTrue($receipt['rolled_back']);
        self::assertSame(hash('sha256', self::SCAFFOLD), $receipt['restored_sha256']);

        $identifiers = array_column($receipt['result']['findings'], 'identifier');
        self::assertContains('method.abstract', $identifiers);
        self::assertContains('method.childReturnType', $identifiers);
        self::assertContains('method.childParameterType', $identifiers);
        self::assertContains('function.notFound', $identifiers);
        self::assertSame(\count($receipt['result']['findings']), $receipt['result']['errors']);
        self::assertNotNull($receipt['result']['fingerprint']);
        self::assertStringContainsString(self::SUBJECT . ':', $first['error']);

        $comment = $this->call($handler, str_replace('final class Sample', "// Shift line numbers without changing findings.\nfinal class Sample", $body));
        self::assertArrayHasKey('diagnostic', $comment, $comment['error']);
        self::assertNotSame($receipt['judged_sha256'], $comment['diagnostic']['judged_sha256']);
        self::assertNotSame(
            array_column($receipt['result']['findings'], 'line'),
            array_column($comment['diagnostic']['result']['findings'], 'line'),
        );
        self::assertSame($receipt['result']['fingerprint'], $comment['diagnostic']['result']['fingerprint']);
        self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
    }

    public function testSeverePhpStanEngineIdentifiersAndIncompleteStderrEmitNoReceipt(): void
    {
        foreach (['phpstan.reflection', 'phpstan.internal', 'phpstan.parse', 'phpstan.php', 'phpstan.path'] as $identifier) {
            $output = 'echo json_encode(["totals" => ["errors" => 0, "file_errors" => 1], "files" => [$file => ["errors" => 1, "messages" => [["message" => "Severe engine failure.", "identifier" => '
                . var_export($identifier, true)
                . ', "line" => null, "ignorable" => false]]]], "errors" => []]); '
                . 'fwrite(STDERR, "Severe stderr note for ' . $identifier . '.\n");';
            $result = $this->call($this->analyzer(output: $output));

            self::assertFalse($result['ok']);
            self::assertArrayNotHasKey('diagnostic', $result);
            self::assertStringContainsString('Severe stderr note for ' . $identifier . '.', $result['error']);
            self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
        }

        foreach ([
            ['identifier' => 'class.notFound', 'ignorable' => true],
            ['identifier' => 'method.abstract', 'ignorable' => false],
        ] as $case) {
            $output = 'echo json_encode(["totals" => ["errors" => 0, "file_errors" => 1], "files" => [$file => ["errors" => 1, "messages" => [["message" => "Ordinary finding.", "identifier" => '
                . var_export($case['identifier'], true)
                . ', "line" => 4, "ignorable" => ' . ($case['ignorable'] ? 'true' : 'false')
                . ']]]], "errors" => []]); '
                . 'fwrite(STDERR, "Result is incomplete because of severe errors.\n");';
            $result = $this->call($this->analyzer(output: $output));

            self::assertFalse($result['ok']);
            self::assertArrayNotHasKey('diagnostic', $result);
            self::assertStringContainsString('Result is incomplete because of severe errors.', $result['error']);
            self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
        }
    }

    public function testInstalledPhpStanSevereReflectionAndDebugDiagnosticsEmitNoReceipt(): void
    {
        symlink(dirname(__DIR__, 2) . '/vendor', $this->root . '/vendor');
        $handler = new ImplementHandler(new RootResolver($this->root));

        $circularBody = <<<'PHP'
<?php
declare(strict_types=1);
namespace Wrong;
interface CircularContract extends Sample {}
final class Sample implements CircularContract {
    public function run(): void {
        missing_helper_call();
    }
}
PHP;
        $circular = $this->call($handler, $circularBody);

        self::assertFalse($circular['ok']);
        self::assertArrayNotHasKey('diagnostic', $circular);
        self::assertStringContainsString('Result is incomplete because of severe errors', $circular['error']);
        self::assertStringContainsString('phpstan.reflection', $circular['error']);
        self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));

        $dumpBody = <<<'PHP'
<?php
declare(strict_types=1);
namespace Wrong;
final class Sample {
    public function run(int $value): void {
        \PHPStan\dumpType($value);
    }
}
PHP;
        $dump = $this->call($handler, $dumpBody);

        self::assertFalse($dump['ok']);
        self::assertArrayNotHasKey('diagnostic', $dump);
        self::assertStringContainsString('phpstan.dumpType', $dump['error']);
        self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
    }

    public function testInlineAndFinishShareTheSameReceiptAndRollback(): void
    {
        $handler = $this->analyzer();
        $inline = $this->call($handler);
        self::assertArrayHasKey('diagnostic', $inline, $inline['error']);
        $start = $handler->handle(['plugin' => 'Demo', 'class' => 'Sample', 'mode' => 'start', 'content' => self::BODY]);
        self::assertTrue($start['ok']);
        $finish = $handler->handle(['plugin' => 'Demo', 'class' => 'Sample', 'mode' => 'finish']);
        self::assertSame($inline['diagnostic'], $finish['diagnostic']);
        self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
    }

    public function testInfrastructureMalformedAndUnstableReportsRestoreWithoutDiagnosticCredit(): void
    {
        foreach ([2, 77, 124] as $exit) {
            $result = $this->call($this->analyzer($exit));
            self::assertFalse($result['ok']);
            self::assertArrayNotHasKey('diagnostic', $result);
            self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
        }
        foreach ([
            'echo "malformed";',
            'echo "{}";',
            'fwrite(STDERR, "infrastructure failure");',
            'echo json_encode(["totals" => ["errors" => 1, "file_errors" => 1], "files" => [$file => ["errors" => 1, "messages" => [["message" => "Unknown.", "identifier" => "class.notFound", "line" => 4, "ignorable" => false]]]], "errors" => ["Internal error"]]);',
            'echo json_encode(["totals" => ["errors" => 0, "file_errors" => 1], "files" => [$file => ["errors" => 1, "messages" => [["message" => "Unknown.", "identifier" => "class.notFound", "line" => 4, "ignorable" => "true"]]]], "errors" => []]);',
            'echo json_encode(["totals" => ["errors" => 0, "file_errors" => 1], "files" => [$file => ["errors" => 1, "messages" => [["message" => "Unknown.", "identifier" => "class.notFound", "line" => 4, "ignorable" => 1]]]], "errors" => []]);',
            'echo json_encode(["totals" => ["errors" => 0, "file_errors" => 1], "files" => [$file => ["errors" => 1, "messages" => [["message" => "Unknown.", "identifier" => "class.notFound", "line" => 4, "ignorable" => null]]]], "errors" => []]);',
        ] as $output) {
            $result = $this->call($this->analyzer(output: $output));
            self::assertArrayNotHasKey('diagnostic', $result);
            self::assertSame(self::SCAFFOLD, file_get_contents($this->root . '/' . self::SUBJECT));
        }
        $result = $this->call($this->analyzer(mutation: 'file_put_contents($file, "changed during analysis");'));
        self::assertFalse($result['ok']);
        self::assertArrayNotHasKey('diagnostic', $result);
        self::assertTrue($result['restoration_incomplete']);
        self::assertSame('changed during analysis', file_get_contents($this->root . '/' . self::SUBJECT));
    }

    public function testAnObstructedRestoreIsExplicitAndCannotEmitAReceipt(): void
    {
        $result = $this->call($this->analyzer(mutation: 'unlink($file); mkdir($file); file_put_contents($file . "/obstruction", "preserve");'));
        self::assertFalse($result['ok']);
        self::assertArrayNotHasKey('diagnostic', $result);
        self::assertStringContainsString('could not be restored', $result['error']);
        self::assertDirectoryExists($this->root . '/' . self::SUBJECT);
        self::assertSame('preserve', file_get_contents($this->root . '/' . self::SUBJECT . '/obstruction'));
    }
}
