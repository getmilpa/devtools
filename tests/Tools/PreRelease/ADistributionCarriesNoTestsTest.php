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

use Milpa\DevTools\Tools\PreRelease\Candidate;
use Milpa\DevTools\Tools\PreRelease\DistHygiene;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\Incomplete;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** What is judged is the archive Composer would download, not the working tree. */
final class ADistributionCarriesNoTestsTest extends TestCase
{
    use Workbench;

    private const LIBRARY = [
        'composer.json' => '{"name":"milpa/sample","description":"A sample.","type":"library","license":"Apache-2.0","require":{"php":">=8.3"}}',
        'src/Sample.php' => "<?php\n",
        'tests/SampleTest.php' => "<?php\n",
        '.gitattributes' => "/tests export-ignore\n",
        '.github/.release-please-manifest.json' => '{".":"1.2.3"}',
    ];

    public function testACandidateIsItsArchiveAtTheVersionAboutToBeTagged(): void
    {
        $candidate = Candidate::fromCheckout('milpa/sample', $this->repository('sample', self::LIBRARY), $this->bench . '/dist');
        self::assertSame(['1.2.3', 'milpa/sample', false], [$candidate->version, $candidate->package, $candidate->isTemplate()]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $candidate->commit);
        self::assertSame(['.gitattributes', '.github/.release-please-manifest.json', 'composer.json', 'src/Sample.php'], array_keys(Files::hashes($candidate->tree)));
        self::assertSame(
            ['type' => 'path', 'url' => $candidate->tree, 'options' => ['symlink' => false, 'versions' => ['milpa/sample' => '1.2.3']]],
            json_decode($candidate->repository(), true),
        );

        $verdict = $this->verdict();
        DistHygiene::prove($candidate, $verdict);
        self::assertClean($verdict);
    }

    public function testTestsInTheArchiveAreARegression(): void
    {
        $files = self::LIBRARY;
        unset($files['.gitattributes']);
        $verdict = $this->verdict();
        DistHygiene::prove(Candidate::fromCheckout('milpa/sample', $this->repository('sample', $files), $this->bench . '/dist'), $verdict);
        self::assertOnlyBroke('the distribution leaves its tests at home', $verdict);
        self::assertStringContainsString('tests/SampleTest.php', implode($verdict->regressions()));
    }

    public function testAManifestComposerRefusesIsARegression(): void
    {
        $files = ['composer.json' => '{"name":"milpa/sample","type":"library","license":"Apache-2.0"}'] + self::LIBRARY;
        $verdict = $this->verdict();
        DistHygiene::prove(Candidate::fromCheckout('milpa/sample', $this->repository('sample', $files), $this->bench . '/dist'), $verdict);
        self::assertOnlyBroke('composer validate --strict', $verdict);
    }

    public function testATemplateShipsTheTestsOfTheHouseAndSaysSo(): void
    {
        $files = ['composer.json' => str_replace('"library"', '"project"', self::LIBRARY['composer.json']), '.gitattributes' => "/nothing export-ignore\n"] + self::LIBRARY;
        $verdict = $this->verdict();
        DistHygiene::prove(Candidate::fromCheckout('milpa/sample', $this->repository('sample', $files), $this->bench . '/dist'), $verdict);
        self::assertClean($verdict);
        self::assertStringContainsString('1 file under tests/ by design', implode("\n", $this->said));
    }

    /** @return iterable<string, array{array<string, string|null>, string}> */
    public static function unusableCheckouts(): iterable
    {
        yield 'another package' => [['composer.json' => '{"name":"milpa/other"}'], 'milpa/other'];
        yield 'no manifest of versions' => [['.github/.release-please-manifest.json' => null], '.release-please-manifest.json'];
        yield 'no version in it' => [['.github/.release-please-manifest.json' => '{"src":"1.2.3"}'], 'version'];
        yield 'a version that is not one' => [['.github/.release-please-manifest.json' => '{".":"next"}'], 'version'];
        yield 'no composer.json' => [['composer.json' => null], 'composer.json'];
    }

    /** @param array<string, string|null> $changes */
    #[DataProvider('unusableCheckouts')]
    public function testAnUnusableCheckoutIsAGap(array $changes, string $names): void
    {
        $root = $this->repository('sample', array_filter($changes + self::LIBRARY, \is_string(...)));
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage($names);
        Candidate::fromCheckout('milpa/sample', $root, $this->bench . '/dist');
    }

    public function testChangesOutsideTheCommitAreAGap(): void
    {
        $root = $this->repository('sample', self::LIBRARY);
        Files::write($root . '/src/Sample.php', "<?php // later\n");
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('not committed');
        Candidate::fromCheckout('milpa/sample', $root, $this->bench . '/dist');
    }

    public function testACheckoutThatIsNotThereIsAGap(): void
    {
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('There is no checkout');
        Candidate::fromCheckout('milpa/sample', $this->bench . '/nowhere', $this->bench . '/dist');
    }

    public function testADirectoryWithoutHistoryIsAGap(): void
    {
        mkdir($this->bench . '/plain');
        Files::write($this->bench . '/plain/composer.json', '{"name":"milpa/sample"}');
        $this->expectException(Incomplete::class);
        Candidate::fromCheckout('milpa/sample', $this->bench . '/plain', $this->bench . '/dist');
    }
}
