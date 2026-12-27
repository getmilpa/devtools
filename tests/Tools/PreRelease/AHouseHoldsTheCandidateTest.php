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
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\FreshHouse;
use Milpa\DevTools\Tools\PreRelease\House;
use Milpa\DevTools\Tools\PreRelease\Incomplete;
use Milpa\DevTools\Tools\PreRelease\Regression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** The house is built by the real Composer, with no registry to fall back on. */
final class AHouseHoldsTheCandidateTest extends TestCase
{
    use Workbench;

    /** @param array<string, mixed> $manifest */
    private function candidate(string $package, string $version, array $manifest = []): Candidate
    {
        $name = basename($package);
        $root = $this->repository($name . '-' . $version, [
            'composer.json' => (string) json_encode(['name' => $package, 'description' => 'x', 'type' => $package === 'milpa/framework' ? 'project' : 'library', 'license' => 'Apache-2.0'] + $manifest),
            'bin/coa' => "<?php\n",
            'config/http.php' => "<?php\n",
            'config/operations.php' => "<?php\n",
            '.github/.release-please-manifest.json' => (string) json_encode(['.' => $version]),
        ]);

        return Candidate::fromCheckout($package, $root, $this->bench . '/dist');
    }

    /** @return array<string, string> */
    private function offline(): array
    {
        if (!is_dir($this->bench . '/composer')) {
            mkdir($this->bench . '/composer');
            Files::write($this->bench . '/composer/config.json', '{"repositories":{"packagist.org":false}}');
        }

        return ['COMPOSER_HOME' => $this->bench . '/composer'];
    }

    public function testAHouseIsBuiltWithTheCandidateCopiedIn(): void
    {
        $runtime = $this->candidate('milpa/app-runtime', '0.2.0');
        $framework = $this->candidate('milpa/framework', '0.3.0', ['require' => ['milpa/app-runtime' => '>=0.1 <1.0']]);
        $house = FreshHouse::build($this->bench . '/house', [$framework, $runtime], true, $this->offline());

        self::assertSame('0.2.0', $house->holds('milpa/app-runtime'));
        self::assertSame('0.3.0', $house->holds('milpa/framework'));
        self::assertFalse(is_link($house->root . '/vendor/milpa/app-runtime'));

        Files::write($house->root . '/vendor/milpa/app-runtime/bin/coa', "<?php // changed\n");
        Files::write($house->root . '/bin/coa', "<?php // changed\n");
        foreach (['milpa/app-runtime', 'milpa/framework'] as $package) {
            try {
                $house->holds($package);
                self::fail($package);
            } catch (Incomplete $gap) {
                self::assertStringContainsString('is not the one of the archive', $gap->getMessage());
            }
        }
    }

    public function testAVersionTheTemplateDoesNotAcceptIsARegression(): void
    {
        $runtime = $this->candidate('milpa/app-runtime', '1.0.0');
        $framework = $this->candidate('milpa/framework', '0.3.0', ['require' => ['milpa/app-runtime' => '>=0.1 <1.0']]);
        $this->expectException(Regression::class);
        $this->expectExceptionMessage('milpa/app-runtime');
        FreshHouse::build($this->bench . '/house', [$framework, $runtime], true, $this->offline());
    }

    public function testAHouseIsNeverBuiltOverAnother(): void
    {
        mkdir($this->bench . '/house');
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('already exists');
        FreshHouse::build($this->bench . '/house', [], true, $this->offline());
    }

    public function testARegistryThatDoesNotAnswerIsAGap(): void
    {
        $composer = $this->bench . '/composer.php';
        Files::write($composer, '<?php echo "curl error 6"; exit(100);');
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('curl error 6');
        FreshHouse::build($this->bench . '/house', [], true, [], [\PHP_BINARY, $composer]);
    }

    public function testACandidateOutsideTheTemplateIsRequiredByItsVersion(): void
    {
        $house = FakeHouse::build($this->bench . '/house', '', ['milpa/forms' => '1.4.0']);
        FreshHouse::install($house, 'milpa/forms');
        self::assertSame('1.4.0', $house->holds('milpa/forms'));
    }

    public function testACandidateThatCannotBeRequiredIsARegression(): void
    {
        $house = FakeHouse::build($this->bench . '/house', '', ['milpa/forms' => '1.4.0']);
        Files::write($house->root . '/composer', '<?php echo "conflict"; exit(2);');
        $this->expectException(Regression::class);
        $this->expectExceptionMessage('conflict');
        FreshHouse::install($house, 'milpa/forms');
    }

    /** @return iterable<string, array{string}> */
    public static function suites(): iterable
    {
        yield 'tests' => ['composer test'];
        yield 'static analysis' => ['composer phpstan'];
    }

    #[DataProvider('suites')]
    public function testASuiteThatFailsInTheHouseIsARegression(string $suite): void
    {
        $house = FakeHouse::build($this->bench . '/house');
        $verdict = $this->verdict();
        FreshHouse::suites($house, $verdict);
        self::assertClean($verdict);

        FakeHouse::breakIt($house->root, "$suite fails");
        $verdict = $this->verdict();
        FreshHouse::suites($house, $verdict);
        self::assertOnlyBroke("$suite in the house", $verdict);
    }

    /** @return iterable<string, array{string, bool, bool}> the profile, whether every house has the package, and whether it is accepted */
    public static function profiles(): iterable
    {
        yield 'a core package as core' => ['core', true, true];
        yield 'a capability as capability' => ['capability', false, true];
        yield 'a core package as less' => ['capability', true, false];
        yield 'a capability as core' => ['core', false, false];
        yield 'another word' => ['Core', true, false];
    }

    #[DataProvider('profiles')]
    public function testTheProfileIsTheOneOfThePackage(string $profile, bool $everywhere, bool $accepted): void
    {
        $house = FakeHouse::build($this->bench . '/house');
        if (!$accepted) {
            $this->expectException(Incomplete::class);
            $this->expectExceptionMessage('profile');
        }
        self::assertSame($profile, FreshHouse::profile($house, $everywhere ? 'psr/log' : 'milpa/forms', $profile));
    }

    public function testADirectoryThatIsNotAHouseIsAGap(): void
    {
        $this->expectException(Incomplete::class);
        new House($this->bench);
    }

    public function testAHouseWithoutTheCandidateIsAGap(): void
    {
        $house = FakeHouse::build($this->bench . '/house', '', ['milpa/forms' => '1.4.0']);
        foreach (['milpa/http' => 'was not built', 'milpa/forms' => 'is not installed'] as $package => $why) {
            try {
                $house->holds($package);
                self::fail($package);
            } catch (Incomplete $gap) {
                self::assertStringContainsString($why, $gap->getMessage());
            }
        }
    }

    public function testATemplateThatMovedDoesNotTakeTheProbe(): void
    {
        $house = FakeHouse::build($this->bench . '/house');
        Files::write($house->root . '/config/http.php', "<?php\nreturn ['expose' => ['x']];\n");
        $this->expectException(Incomplete::class);
        $this->expectExceptionMessage('config/http.php');
        $house->sowProbe();
    }

    public function testTheProbeIsSownOnce(): void
    {
        $house = FakeHouse::build($this->bench . '/house');
        $house->sowProbe();
        $once = Files::hashes($house->root);
        $house->sowProbe();
        self::assertSame($once, Files::hashes($house->root));
        self::assertSame(['rcread', 'rcwrite'], (require $house->root . '/config/http.php')['expose']);
    }
}
