<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Tools\PreRelease;

use Milpa\DevTools\Tools\PreRelease\Continuity;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\House;
use Milpa\DevTools\Tools\PreRelease\Incomplete;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** A house born earlier, on the packages of today: it answers, or it is stopped with a reason before it goes dark. */
final class AnOldHouseKeepsAnsweringTest extends TestCase
{
    use Workbench;

    /** The runtime's own answer about a template, reduced to the three it can give. */
    private const TEMPLATES = <<<'PHP'
        <?php
        namespace Milpa\AppRuntime\Framework;
        final class HttpTemplates {
            private static function says(string $root, string $what): bool { return is_file("$root/.says") && str_contains(file_get_contents("$root/.says"), $what); }
            public static function warnings(string $root): array {
                $warnings = [];
                if (self::says($root, 'old entry')) { $warnings[] = 'public/index.php and public/worker.php would answer 404 on every route'; }
                if (self::says($root, 'old plugin')) { $warnings[] = 'src/Plugins/OperationsHttpPlugin/OperationsHttpPlugin.php builds every operation'; }
                return $warnings;
            }
            public static function refuseWhatStopsAnswering(string $root): void {
                if (preg_match('~/var/boot-candidates/[0-9a-f]+$~', $root) !== 1) { throw new \LogicException('asked about another place'); }
                if (self::says($root, 'refused')) { throw new \RuntimeException('every route would answer 404'); }
            }
        }
        PHP;

    private function house(string $says = ''): House
    {
        $house = FakeHouse::build($this->bench . '/house');
        Files::write($house->root . '/vendor/autoload.php', self::TEMPLATES);
        Files::write($house->root . '/.says', $says);

        return $house;
    }

    private function template(string $version, string $says, string $fault = ''): string
    {
        $root = $this->bench . '/' . $version;
        FakeHouse::build($root, $fault);
        Files::remove($root . '/vendor');
        Files::write($root . '/.says', $says);

        return $root;
    }

    /** @return array<string, array{tree: string, http: string, named: string}> */
    private function templates(string $old = 'old entry, refused, old plugin', string $oldFault = 'the house is dark', string $recent = 'old plugin', string $recentFault = ''): array
    {
        return [
            '0.59.3' => ['tree' => $this->template('0.59.3', $old, $oldFault), 'http' => '0.6.2', 'named' => 'public/index.php'],
            '0.63.0' => ['tree' => $this->template('0.63.0', $recent, $recentFault), 'http' => '0.7.0', 'named' => 'OperationsHttpPlugin.php'],
        ];
    }

    public function testEachHouseAnswersOrIsStoppedInTime(): void
    {
        $verdict = $this->verdict();
        Continuity::prove($this->house(), $this->templates(), $verdict);
        self::assertClean($verdict);
        self::assertStringContainsString('stopped before it goes dark', implode("\n", $this->said));
    }

    public function testAHouseThatGoesDarkWithoutAWordIsARegression(): void
    {
        $verdict = $this->verdict();
        Continuity::prove($this->house(), $this->templates(old: 'old entry, old plugin'), $verdict);
        self::assertOnlyBroke('a house born with 0.59.3 is not left dark', $verdict);
    }

    public function testAHouseThatAnswersAndIsStoppedIsARegression(): void
    {
        $verdict = $this->verdict();
        Continuity::prove($this->house(), $this->templates(recent: 'old plugin, refused'), $verdict);
        self::assertOnlyBroke('a house born with 0.63.0 is not left dark', $verdict);
    }

    public function testAnOldFileNobodyNamesIsARegression(): void
    {
        $verdict = $this->verdict();
        Continuity::prove($this->house(), $this->templates(recent: ''), $verdict);
        self::assertOnlyBroke('a house born with 0.63.0 is told which file is old', $verdict);
    }

    public function testAnOldHouseThatWritesUnsignedIsARegression(): void
    {
        $verdict = $this->verdict();
        Continuity::prove($this->house(), $this->templates(recentFault: 'the web writes unsigned'), $verdict);
        self::assertOnlyBroke('a house born with 0.63.0 is not left dark', $verdict);
    }

    /** @return iterable<string, array{string}> */
    public static function whatANewHouseMustNotHear(): iterable
    {
        yield 'a warning' => ['old plugin'];
        yield 'a refusal' => ['refused'];
    }

    #[DataProvider('whatANewHouseMustNotHear')]
    public function testANewHouseIsToldNothing(string $says): void
    {
        $verdict = $this->verdict();
        Continuity::prove($this->house($says), $this->templates(), $verdict);
        self::assertOnlyBroke('a new house hears nothing about old files', $verdict);
    }

    public function testARuntimeThatNoLongerAsksIsARegression(): void
    {
        $house = $this->house();
        Files::write($house->root . '/vendor/autoload.php', "<?php\n");
        $verdict = $this->verdict();
        Continuity::prove($house, $this->templates(), $verdict);
        self::assertSame(1, $verdict->close());
        self::assertStringContainsString('HttpTemplates', implode($verdict->regressions()));
    }

    public function testARuntimeThatCrashesWhenAskedIsARegression(): void
    {
        $house = $this->house();
        Files::write($house->root . '/vendor/autoload.php', '<?php exit(255);');
        $verdict = $this->verdict();
        Continuity::prove($house, $this->templates(), $verdict);
        self::assertSame(1, $verdict->close());
        self::assertStringContainsString('did not answer', implode($verdict->regressions()));
    }

    public function testATemplateThatCannotBeFetchedIsAGap(): void
    {
        $composer = $this->bench . '/composer.php';
        Files::write($composer, '<?php exit(1);');
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('0.59.3');
        Continuity::fetch($this->bench . '/templates', [\PHP_BINARY, $composer]);
    }

    public function testTheTemplatesAreFetchedAtTheirVersions(): void
    {
        $composer = $this->bench . '/composer.php';
        Files::write($composer, '<?php [$version, $tree] = array_slice($argv, -2); mkdir($tree, 0777, true); file_put_contents("$tree/asked", implode(" ", $argv));');
        $templates = Continuity::fetch($this->bench . '/templates', [\PHP_BINARY, $composer]);
        self::assertSame(['0.59.3', '0.63.0'], array_map(strval(...), array_keys($templates)));
        foreach ($templates as $template) {
            self::assertStringContainsString('--no-install', (string) file_get_contents($template['tree'] . '/asked'));
        }
    }
}
