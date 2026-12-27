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

use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\Footprint;
use Milpa\DevTools\Tools\PreRelease\House;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** Files and bytes, never seconds: the same tree gives the same number on any machine. */
final class AFootprintHasABudgetTest extends TestCase
{
    use Workbench;

    /** The files the fake house loads to answer the probe: the watched router, its router, the entry and the configuration. */
    private const LOADED = 4;

    private function house(string $fault = ''): House
    {
        $house = FakeHouse::build($this->bench . '/house', $fault);
        Files::write($house->root . '/vendor/composer/installed.json', '{"packages":[],"dev":false}');
        Files::write($house->root . '/vendor/a', str_repeat('a', 973));
        self::assertSame(1000, Footprint::bytes($house->root . '/vendor'));

        return $house;
    }

    public function testTheBudgetsAreMetExactly(): void
    {
        $verdict = $this->verdict();
        Footprint::prove($this->house(), ['included_php_files' => self::LOADED, 'production_vendor_bytes' => 1000], $verdict);
        self::assertClean($verdict);
    }

    public function testOneFileMoreIsARegression(): void
    {
        $house = $this->house();
        Files::write($house->root . '/src/Loaded1.php', "<?php\n");
        $verdict = $this->verdict();
        Footprint::prove($house, ['included_php_files' => self::LOADED, 'production_vendor_bytes' => 1000], $verdict);
        self::assertOnlyBroke('one declared operation loads what it needs', $verdict);
    }

    public function testOneByteMoreIsARegression(): void
    {
        $house = $this->house();
        Files::write($house->root . '/vendor/b', 'b');
        $verdict = $this->verdict();
        Footprint::prove($house, ['included_php_files' => self::LOADED, 'production_vendor_bytes' => 1000], $verdict);
        self::assertOnlyBroke('a production vendor/ stays small', $verdict);
    }

    public function testAHouseWithItsDevelopmentPackagesIsNotMeasured(): void
    {
        $house = $this->house();
        Files::write($house->root . '/vendor/composer/installed.json', '{"packages":[],"dev":true} ');
        $verdict = $this->verdict();
        Footprint::prove($house, ['included_php_files' => self::LOADED, 'production_vendor_bytes' => 9999], $verdict);
        self::assertSame(['a production vendor/ stays small'], array_keys($verdict->gaps()));
        self::assertSame(2, $verdict->close());
    }

    public function testANumberThatMovesIsNotANumber(): void
    {
        $house = $this->house('loads change');
        Files::write($house->root . '/src/Sometimes.php', "<?php\n");
        // Six coins landing alike would pass for one number; the house is asked until they do not.
        for ($try = 0; $try < 8; ++$try) {
            $verdict = $this->verdict();
            Footprint::prove($house, ['included_php_files' => 99, 'production_vendor_bytes' => 9999], $verdict);
            if ($verdict->gaps() !== []) {
                break;
            }
        }
        self::assertSame(['one declared operation loads what it needs'], array_keys($verdict->gaps()));
        self::assertSame(2, $verdict->close());
    }

    public function testAnAnswerThatIsNotTheOneAskedIsNotMeasured(): void
    {
        $verdict = $this->verdict();
        Footprint::prove($this->house('the house is dark'), ['included_php_files' => 99, 'production_vendor_bytes' => 9999], $verdict);
        self::assertOnlyBroke('one declared operation loads what it needs', $verdict);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableBudgets(): iterable
    {
        yield 'one is missing' => ['{"included_php_files":222}'];
        yield 'one is not a number' => ['{"included_php_files":222,"production_vendor_bytes":"13 MB"}'];
        yield 'one is zero' => ['{"included_php_files":0,"production_vendor_bytes":1}'];
    }

    #[DataProvider('unusableBudgets')]
    public function testBudgetsThatSayNothingAreAGap(string $budgets): void
    {
        Files::write($this->bench . '/budgets.json', $budgets);
        $this->expectException(\Milpa\DevTools\Tools\PreRelease\Incomplete::class);
        Footprint::budgets($this->bench . '/budgets.json');
    }

    public function testTheBudgetsOfTheFamilyAreTheDecidedOnes(): void
    {
        self::assertSame(
            ['included_php_files' => 222, 'production_vendor_bytes' => 13_500_000],
            Footprint::budgets(\dirname(__DIR__, 3) . '/tools/pre-release/budgets.json'),
        );
    }
}
