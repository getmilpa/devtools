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

use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\PluginBehaviorBaseline;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/**
 * Breaks the two-file cyclic deadlock on plugin entry classes (`src/Plugins/<Plugin>/<Plugin>.php`)
 * without weakening behavioral judging on regressions or non-plugin classes.
 */
final class PluginBehaviorDeadlockTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-plugin-deadlock-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/Plugins/MyPlugin/Services', 0o775, true);
        mkdir($this->root . '/src/Plugins/MyPlugin/Operations', 0o775, true);
        mkdir($this->root . '/tests/Plugins/MyPlugin', 0o775, true);
        file_put_contents(
            $this->root . '/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]),
        );
        $this->writePlugin('v1', false, false);
        $this->writeBootstrap();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testPluginEntryWithTwoPreExistingFailuresLandsWhenSameOrFewerFailuresPersist(): void
    {
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testStableCheck(): void
    {
        self::assertTrue((new MyPlugin())->stable());
    }

    public function testFeatureA(): void
    {
        self::assertTrue((new MyPlugin())->featureA());
    }

    public function testFeatureB(): void
    {
        self::assertTrue((new MyPlugin())->featureB());
    }
}
PHP);

        // Same 2 pre-existing failures persist while wiring changes version from v1 to v2.
        $edit = new EditHandler(new RootResolver($this->root), $this->handlerWithPhpUnit());
        $sameTwo = $edit->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'edits' => [['find' => "return 'v1';", 'replace' => "return 'v2';"]],
        ]);

        self::assertTrue($sameTwo['ok'], (string) ($sameTwo['error'] ?? ''));
        self::assertStringContainsString(
            '; behavior unverified — MyPluginTest still has 2 pre-existing failure(s) remaining from pre-edit baseline; '
            . 'plugin wiring landed after static analysis and construction passed so dependent classes can be updated — '
            . 'make MyPluginTest green with `test` before promoting',
            (string) $sameTwo['verified'],
        );
        self::assertStringNotContainsString('behavior (MyPluginTest green)', (string) $sameTwo['verified']);
        self::assertStringContainsString("return 'v2';", (string) file_get_contents($this->pluginFile()));

        // Fixing 1 of the 2 pre-existing failures (1 remaining) also lands with unverified note.
        $oneLeft = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v3', true, false),
        ]);

        self::assertTrue($oneLeft['ok'], (string) ($oneLeft['error'] ?? ''));
        self::assertStringContainsString('MyPluginTest still has 1 pre-existing failure(s) remaining from pre-edit baseline', (string) $oneLeft['verified']);
        self::assertStringContainsString("return 'v3';", (string) file_get_contents($this->pluginFile()));

        // Fixing the last failure lands on the normal green path.
        $green = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v4', true, true),
        ]);

        self::assertTrue($green['ok'], (string) ($green['error'] ?? ''));
        self::assertStringContainsString(', behavior (MyPluginTest green)', (string) $green['verified']);
        self::assertStringNotContainsString('behavior unverified', (string) $green['verified']);
    }

    public function testPluginEntryWithGreenBaselineRefusesAnyRegressionAndRollsBack(): void
    {
        $this->writePlugin('v1', true, true);
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testFeatureA(): void
    {
        self::assertTrue((new MyPlugin())->featureA());
    }

    public function testFeatureB(): void
    {
        self::assertTrue((new MyPlugin())->featureB());
    }
}
PHP);

        $before = (string) file_get_contents($this->pluginFile());
        $refused = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, true),
        ]);

        self::assertFalse($refused['ok']);
        self::assertSame('behavior', $refused['diagnostic']['phase'] ?? null);
        self::assertTrue($refused['diagnostic']['rolled_back'] ?? false);
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryRefusesFailureSwapWhereNewTestBreaks(): void
    {
        // Pre-edit: testFeatureA fails, testFeatureB passes.
        $this->writePlugin('v1', false, true);
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testFeatureA(): void
    {
        self::assertTrue((new MyPlugin())->featureA());
    }

    public function testFeatureB(): void
    {
        self::assertTrue((new MyPlugin())->featureB());
    }
}
PHP);

        $before = (string) file_get_contents($this->pluginFile());
        // Post-edit: fixes testFeatureA but breaks testFeatureB (swap!).
        $refused = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', true, false),
        ]);

        self::assertFalse($refused['ok']);
        self::assertSame('behavior', $refused['diagnostic']['phase'] ?? null);
        self::assertTrue($refused['diagnostic']['rolled_back'] ?? false);
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryRefusesEscalatingPreExistingFailureIntoError(): void
    {
        $this->writePlugin('v1', false, true);
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testFeatureA(): void
    {
        self::assertTrue((new MyPlugin())->featureA());
    }

    public function testFeatureB(): void
    {
        self::assertTrue((new MyPlugin())->featureB());
    }
}
PHP);

        $before = (string) file_get_contents($this->pluginFile());
        $throwing = str_replace(
            'return false;',
            "throw new \\RuntimeException('boom');",
            $this->pluginSource('v2', false, true),
        );

        $refused = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $throwing,
        ]);

        self::assertFalse($refused['ok']);
        self::assertSame('behavior', $refused['diagnostic']['phase'] ?? null);
        self::assertSame(1, $refused['diagnostic']['result']['errors'] ?? null);
        self::assertTrue($refused['diagnostic']['rolled_back'] ?? false);
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryAllowsDeEscalatingErrorToFailureOnExactSameTest(): void
    {
        // Pre-edit: testFeatureA throws RuntimeException (Error), testFeatureB passes.
        $throwing = str_replace(
            'return false;',
            "throw new \\RuntimeException('missing binding');",
            $this->pluginSource('v1', false, true),
        );
        file_put_contents($this->pluginFile(), $throwing);
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testFeatureA(): void
    {
        self::assertTrue((new MyPlugin())->featureA());
    }

    public function testFeatureB(): void
    {
        self::assertTrue((new MyPlugin())->featureB());
    }
}
PHP);

        // Post-edit: testFeatureA stops throwing (Error -> Failure on same test); testFeatureB still passes.
        $landed = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, true),
        ]);

        self::assertTrue($landed['ok'], (string) ($landed['error'] ?? ''));
        self::assertStringContainsString('still has 1 pre-existing failure(s) remaining from pre-edit baseline', (string) $landed['verified']);
        self::assertStringContainsString("return 'v2';", (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryPartsModeStartAndFinishLandsWithBaselineAndCleansStaging(): void
    {
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testStableCheck(): void
    {
        self::assertTrue((new MyPlugin())->stable());
    }

    public function testFeatureA(): void
    {
        self::assertTrue((new MyPlugin())->featureA());
    }
}
PHP);

        $handler = $this->handlerWithPhpUnit();
        $next = $this->pluginSource('v2-parts', false, false);
        $start = $handler->handle(['plugin' => 'MyPlugin', 'class' => 'MyPlugin', 'mode' => 'start', 'content' => $next]);
        self::assertTrue($start['ok'], (string) ($start['error'] ?? ''));
        $staging = $this->pluginFile() . ImplementHandler::STAGING_SUFFIX;
        self::assertFileExists($staging);

        $finished = $handler->handle(['plugin' => 'MyPlugin', 'class' => 'MyPlugin', 'mode' => 'finish']);
        self::assertTrue($finished['ok'], (string) ($finished['error'] ?? ''));
        self::assertSame('consumed', $finished['staging_cleanup']['action'] ?? null);
        self::assertTrue($finished['staging_cleanup']['deleted'] ?? false);
        self::assertFileDoesNotExist($staging);
        self::assertStringContainsString('still has 1 pre-existing failure(s) remaining from pre-edit baseline', (string) $finished['verified']);
        self::assertStringContainsString("return 'v2-parts';", (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryRefusesWhenTestFileMutatesMidRun(): void
    {
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testA(): void { self::assertTrue(false); }
}
PHP);
        $before = (string) file_get_contents($this->pluginFile());
        $counter = $this->root . '/mutate-count.txt';
        $testPath = $this->root . '/tests/Plugins/MyPlugin/MyPluginTest.php';
        $runner = $this->root . '/mutating-runner.sh';
        file_put_contents($runner, <<<SH
#!/bin/sh
if [ ! -f {$counter} ]; then
    echo 1 > {$counter}
else
    printf "\n// mutated mid-run\n" >> {$testPath}
fi
printf "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 1, Assertions: 1, Failures: 1.\n"
exit 1
SH);
        chmod($runner, 0o755);

        $res = (new ImplementHandler(new RootResolver($this->root), behaviorRunner: $runner))->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, false),
        ]);

        self::assertFalse($res['ok'], 'mid-run mutation of the test selector must fail closed');
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryRefusesEmbeddedNumberedHeaderInFailureBodyWithRealPhpUnit(): void
    {
        $this->writePlugin('v1', false, true);
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testFeatureA(): void
    {
        if (!(new MyPlugin())->featureA()) {
            self::fail("mismatch\n2) Fake\\Class::method");
        }
        self::assertTrue(true);
    }

    public function testFeatureB(): void
    {
        self::assertTrue((new MyPlugin())->featureB());
    }
}
PHP);

        $before = (string) file_get_contents($this->pluginFile());
        // Post-edit breaks testFeatureB too while testFeatureA's body carries "2) Fake\Class::method".
        $refused = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, false),
        ]);

        self::assertFalse($refused['ok'], 'embedded numbered header inside failure body must fail closed');
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testPluginEntryHandlesDataProviderTestIdentifiersStrictly(): void
    {
        $this->writePlugin('v1', false, true);
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\MyPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    #[DataProvider('cases')]
    public function testFlag(string $flag): void
    {
        $plugin = new MyPlugin();
        self::assertTrue($flag === 'a' ? $plugin->featureA() : $plugin->featureB());
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        yield 'alpha' => ['a'];
        yield 'beta' => ['b'];
    }
}
PHP);

        // Same dataset ("alpha") stays failing -> lands with unverified note.
        $allowed = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, true),
        ]);
        self::assertTrue($allowed['ok'], (string) ($allowed['error'] ?? ''));
        self::assertStringContainsString('still has 1 pre-existing failure(s)', (string) $allowed['verified']);

        // Swapping to dataset "beta" failing -> refused!
        $before = (string) file_get_contents($this->pluginFile());
        $swapped = $this->handlerWithPhpUnit()->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v3', true, false),
        ]);
        self::assertFalse($swapped['ok']);
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testNonPluginClassesAreStillRefusedWithIdenticalPreExistingFailures(): void
    {
        $serviceFile = $this->root . '/src/Plugins/MyPlugin/Services/MyService.php';
        $operationFile = $this->root . '/src/Plugins/MyPlugin/Operations/CreateItem.php';
        $serviceSrc = static fn (string $v): string => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\MyPlugin\\Services;\n\nfinal class MyService\n{\n    public function tag(): string { return '{$v}'; }\n    public function ok(): bool { return false; }\n}\n";
        $opSrc = static fn (string $v): string => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\MyPlugin\\Operations;\n\nfinal class CreateItem\n{\n    public function tag(): string { return '{$v}'; }\n    public function ok(): bool { return false; }\n}\n";
        file_put_contents($serviceFile, $serviceSrc('v1'));
        file_put_contents($operationFile, $opSrc('v1'));

        file_put_contents($this->root . '/tests/Plugins/MyPlugin/MyServiceTest.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\Services\MyService;
use PHPUnit\Framework\TestCase;

final class MyServiceTest extends TestCase
{
    public function testOne(): void { self::assertTrue((new MyService())->ok()); }
    public function testTwo(): void { self::assertTrue((new MyService())->ok()); }
}
PHP);
        file_put_contents($this->root . '/tests/Plugins/MyPlugin/CreateItemTest.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use App\Plugins\MyPlugin\Operations\CreateItem;
use PHPUnit\Framework\TestCase;

final class CreateItemTest extends TestCase
{
    public function testOne(): void { self::assertTrue((new CreateItem())->ok()); }
    public function testTwo(): void { self::assertTrue((new CreateItem())->ok()); }
}
PHP);

        $handler = $this->handlerWithPhpUnit();

        $serviceRes = $handler->handle(['plugin' => 'MyPlugin', 'class' => 'MyService', 'content' => $serviceSrc('v2')]);
        self::assertFalse($serviceRes['ok'], 'non-plugin service must never get the plugin baseline exception');
        self::assertSame($serviceSrc('v1'), (string) file_get_contents($serviceFile));

        $opRes = $handler->handle(['plugin' => 'MyPlugin', 'class' => 'CreateItem', 'content' => $opSrc('v2')]);
        self::assertFalse($opRes['ok'], 'non-plugin operation must never get the plugin baseline exception');
        self::assertSame($opSrc('v1'), (string) file_get_contents($operationFile));

        // Even a subdirectory class sharing the plugin's exact short name is NOT the plugin entry class.
        $nestedSameName = $this->root . '/src/Plugins/MyPlugin/Services/MyPlugin.php';
        $nestedSrc = static fn (string $v): string => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\MyPlugin\\Services;\n\nfinal class MyPlugin\n{\n    public function tag(): string { return '{$v}'; }\n}\n";
        file_put_contents($nestedSameName, $nestedSrc('v1'));
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testAlwaysRed(): void { self::assertTrue(false); }
}
PHP);
        $nestedRes = $handler->handle(['plugin' => 'MyPlugin', 'class' => 'Services\\MyPlugin', 'content' => $nestedSrc('v2')]);
        self::assertFalse($nestedRes['ok'], 'Services\\MyPlugin is not src/Plugins/MyPlugin/MyPlugin.php');
        self::assertSame($nestedSrc('v1'), (string) file_get_contents($nestedSameName));
    }

    public function testUnparseableRunnerOutputAndDroppedTestCountFailClosed(): void
    {
        $this->writePluginTest(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests\Plugins\MyPlugin;

use PHPUnit\Framework\TestCase;

final class MyPluginTest extends TestCase
{
    public function testA(): void { self::assertTrue(false); }
}
PHP);

        $before = (string) file_get_contents($this->pluginFile());

        // 1. Unparseable / fatal runner output (no valid PHPUnit headers or counts).
        $fatalRunner = $this->root . '/fatal-runner.sh';
        file_put_contents($fatalRunner, "#!/bin/sh\necho 'PHP Fatal error: Uncaught Error in MyPlugin.php'\nexit 255\n");
        chmod($fatalRunner, 0o755);
        $fatalRes = (new ImplementHandler(new RootResolver($this->root), behaviorRunner: $fatalRunner))->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, false),
        ]);
        self::assertFalse($fatalRes['ok']);
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));

        // 2. Dropped test count (pre: 3 tests, 1 failure testA; post: 2 tests, 1 failure testA).
        $counterFile = $this->root . '/run-count.txt';
        $dropRunner = $this->root . '/drop-runner.sh';
        file_put_contents($dropRunner, <<<SH
#!/bin/sh
if [ ! -f {$counterFile} ]; then
    echo 1 > {$counterFile}
    printf "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 1.\n"
    exit 1
fi
printf "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 2, Assertions: 2, Failures: 1.\n"
exit 1
SH);
        chmod($dropRunner, 0o755);
        $dropRes = (new ImplementHandler(new RootResolver($this->root), behaviorRunner: $dropRunner))->handle([
            'plugin' => 'MyPlugin',
            'class' => 'MyPlugin',
            'content' => $this->pluginSource('v2', false, false),
        ]);
        self::assertFalse($dropRes['ok'], 'silently dropped tests must fail closed');
        self::assertSame($before, (string) file_get_contents($this->pluginFile()));
    }

    public function testBaselineParserEnforcesStrictParityAndIgnoresNonFailureSections(): void
    {
        $hash = str_repeat('a', 64);

        // Risky-only non-zero exit (0 errors, 0 failures) -> NOT parseable.
        $riskyOnly = PluginBehaviorBaseline::parse(1, "There was 1 risky test:\n\n1) MyPluginTest::testA\nNo assertions\n\nOK, but there were issues!\nTests: 1, Assertions: 0, Risky: 1.\n", $hash);
        self::assertFalse($riskyOnly->parseable);

        // Missing header (summary says 2 failures, only 1 numbered header parsed) -> NOT parseable.
        $truncated = PluginBehaviorBaseline::parse(1, "There were 2 failures:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 2, Assertions: 2, Failures: 2.\n", $hash);
        self::assertFalse($truncated->parseable);

        // Duplicate across error and failure sections (2 total, only 1 unique test id) -> NOT parseable.
        $dup = PluginBehaviorBaseline::parse(
            2,
            "There was 1 error:\n\n1) MyPluginTest::testA\nErr\n\n--\n\nThere was 1 failure:\n\n1) MyPluginTest::testA\nFail\n\nERRORS!\nTests: 2, Assertions: 1, Errors: 1, Failures: 1.\n",
            $hash,
        );
        self::assertFalse($dup->parseable);

        // Valid output with ANSI color codes + trailing risky section ignored cleanly.
        $validPre = PluginBehaviorBaseline::parse(
            1,
            "\x1B[31mThere was 1 failure:\x1B[0m\n\n1) App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testA\nFailed\n\n--\n\nThere was 1 risky test:\n\n1) App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testRisky\nNo assertions\n\nFAILURES!\nTests: 2, Assertions: 1, Failures: 1, Risky: 1.\n",
            $hash,
        );
        self::assertTrue($validPre->parseable);
        self::assertSame(['App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testA'], $validPre->failureTests);
        self::assertSame([], $validPre->errorTests);

        // Changed selector hash fails closed even on identical output.
        $differentSelector = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testA\nFailed\n\n--\n\nThere was 1 risky test:\n\n1) App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testRisky\nNo assertions\n\nFAILURES!\nTests: 2, Assertions: 1, Failures: 1, Risky: 1.\n",
            str_repeat('b', 64),
        );
        self::assertFalse($validPre->allowsNonRegressing($differentSelector));

        // New warning introduced in post fails closed.
        $addedWarning = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testA\nFailed\n\n--\n\nThere was 1 risky test:\n\n1) App\\Tests\\Plugins\\MyPlugin\\MyPluginTest::testRisky\nNo assertions\n\nFAILURES!\nTests: 2, Assertions: 1, Failures: 1, Warnings: 1, Risky: 1.\n",
            $hash,
        );
        self::assertFalse($validPre->allowsNonRegressing($addedWarning));

        // Blocker 1: Embedded numbered header inside failure #1's body (with or without blank line) fails closed.
        $preTwo = PluginBehaviorBaseline::parse(
            1,
            "There were 2 failures:\n\n1) MyPluginTest::testA\nFailed A\n\n2) MyPluginTest::testB\nFailed B\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 2.\n",
            $hash,
        );
        self::assertTrue($preTwo->parseable);

        $embeddedNoBlank = PluginBehaviorBaseline::parse(
            1,
            "There were 2 failures:\n\n1) MyPluginTest::testA\nExpected diff line\n2) MyPluginTest::testB\n/path/MyPluginTest.php:10\n\n2) MyPluginTest::testNewBroken\nFailed new\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 2.\n",
            $hash,
        );
        self::assertFalse($embeddedNoBlank->parseable, 'embedded numbered header without preceding blank line must fail closed');
        self::assertFalse($preTwo->allowsNonRegressing($embeddedNoBlank));

        $embeddedWithBlank = PluginBehaviorBaseline::parse(
            1,
            "There were 2 failures:\n\n1) MyPluginTest::testA\nExpected diff line\n\n2) MyPluginTest::testB\n/path/MyPluginTest.php:10\n\n2) MyPluginTest::testNewBroken\nFailed new\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 2.\n",
            $hash,
        );
        self::assertFalse($embeddedWithBlank->parseable, 'embedded numbered header causing out-of-sequence real header #2 must fail closed');
        self::assertFalse($preTwo->allowsNonRegressing($embeddedWithBlank));

        // Blocker 2a: PHPUnit Warnings vs Warnings exact-key separation (must not collide).
        $prePhpunitWarn = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 2, Assertions: 2, Failures: 1, PHPUnit Warnings: 1.\n",
            $hash,
        );
        $postAddedRealWarnings = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 2, Assertions: 2, Failures: 1, PHPUnit Warnings: 1, Warnings: 5.\n",
            $hash,
        );
        self::assertTrue($prePhpunitWarn->parseable);
        self::assertTrue($postAddedRealWarnings->parseable);
        self::assertSame(1, $prePhpunitWarn->issues['PHPUnit Warnings']);
        self::assertSame(0, $prePhpunitWarn->issues['Warnings']);
        self::assertSame(5, $postAddedRealWarnings->issues['Warnings']);
        self::assertFalse($prePhpunitWarn->allowsNonRegressing($postAddedRealWarnings));

        // Blocker 2b: Spoofed Tests/Warnings inside failure body cannot mask real dropped count or real warning.
        $preClean = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 1.\n",
            $hash,
        );
        $postSpoofedDrop = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) MyPluginTest::testA\nMessage quoting:\nTests: 99, Assertions: 99, Warnings: 10.\n\nFAILURES!\nTests: 2, Assertions: 2, Failures: 1.\n",
            $hash,
        );
        self::assertTrue($postSpoofedDrop->parseable);
        self::assertSame(2, $postSpoofedDrop->tests);
        self::assertFalse($preClean->allowsNonRegressing($postSpoofedDrop));

        $postSpoofedRealWarn = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) MyPluginTest::testA\nMessage quoting:\nTests: 99, Assertions: 99, Warnings: 10.\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 1, Warnings: 1.\n",
            $hash,
        );
        self::assertSame(1, $postSpoofedRealWarn->issues['Warnings']);
        self::assertFalse($preClean->allowsNonRegressing($postSpoofedRealWarn));

        // Blocker 2c: Newly introduced Deprecations or Notices fail closed.
        foreach (['Deprecations: 1', 'PHPUnit Deprecations: 1', 'Notices: 1'] as $extra) {
            $postExtra = PluginBehaviorBaseline::parse(
                1,
                "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 1, {$extra}.\n",
                $hash,
            );
            self::assertTrue($postExtra->parseable);
            self::assertFalse($preClean->allowsNonRegressing($postExtra), "newly introduced {$extra} must be refused");
        }

        // Trailing baseline-ignored notice after the final summary is accepted cleanly.
        $withIgnoredBaseline = PluginBehaviorBaseline::parse(
            1,
            "There was 1 failure:\n\n1) MyPluginTest::testA\nFailed\n\nFAILURES!\nTests: 3, Assertions: 3, Failures: 1.\n\n2 issues were ignored by baseline.\n",
            $hash,
        );
        self::assertTrue($withIgnoredBaseline->parseable);
        self::assertTrue($preClean->allowsNonRegressing($withIgnoredBaseline));
    }

    private function pluginFile(): string
    {
        return $this->root . '/src/Plugins/MyPlugin/MyPlugin.php';
    }

    private function pluginSource(string $version, bool $featureA, bool $featureB): string
    {
        $a = $featureA ? 'true' : 'false';
        $b = $featureB ? 'true' : 'false';

        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Plugins\MyPlugin;

final class MyPlugin
{
    public function version(): string
    {
        return '{$version}';
    }

    public function stable(): bool
    {
        return true;
    }

    public function featureA(): bool
    {
        return {$a};
    }

    public function featureB(): bool
    {
        return {$b};
    }
}

PHP;
    }

    private function writePlugin(string $version, bool $featureA, bool $featureB): void
    {
        file_put_contents($this->pluginFile(), $this->pluginSource($version, $featureA, $featureB));
    }

    private function writePluginTest(string $source): void
    {
        file_put_contents($this->root . '/tests/Plugins/MyPlugin/MyPluginTest.php', $source);
    }

    private function writeBootstrap(): void
    {
        file_put_contents(
            $this->root . '/tests/bootstrap.php',
            "<?php\nforeach ([\n"
            . "    __DIR__ . '/../src/Plugins/MyPlugin/MyPlugin.php',\n"
            . "    __DIR__ . '/../src/Plugins/MyPlugin/Services/MyService.php',\n"
            . "    __DIR__ . '/../src/Plugins/MyPlugin/Operations/CreateItem.php',\n"
            . "] as \$f) {\n    if (is_file(\$f)) { require_once \$f; }\n}\n",
        );
    }

    private function handlerWithPhpUnit(): ImplementHandler
    {
        $phpunit = \dirname(__DIR__, 2) . '/vendor/bin/phpunit';
        if (!is_file($phpunit)) {
            $phpunit = \dirname(__DIR__, 3) . '/../vendor/bin/phpunit';
        }
        $runner = $this->root . '/judge.sh';
        file_put_contents(
            $runner,
            "#!/bin/sh\n" . escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($phpunit)
            . ' --no-configuration --fail-on-empty-test-suite --bootstrap '
            . escapeshellarg($this->root . '/tests/bootstrap.php') . " \"\$1\" 2>&1\n",
        );
        chmod($runner, 0o755);

        return new ImplementHandler(new RootResolver($this->root), behaviorRunner: $runner);
    }
}
