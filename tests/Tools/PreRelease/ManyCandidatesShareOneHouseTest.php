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
use Milpa\DevTools\Tools\PreRelease\Outcome;
use Milpa\DevTools\Tools\PreRelease\Process;
use Milpa\DevTools\Tools\PreRelease\Workbench as FreshCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** Real git archives and an offline Composer resolver exercise the published command line. */
final class ManyCandidatesShareOneHouseTest extends TestCase
{
    use Workbench;

    /** @param array<string, mixed> $extra */
    private function package(string $name, array $extra = []): string
    {
        $template = $name === 'framework';

        return $this->repository($name, [
            'composer.json' => json_encode([
                'name' => "milpa/$name",
                'type' => $template ? 'project' : 'library',
                'license' => 'MIT',
            ] + $extra, \JSON_THROW_ON_ERROR),
            '.github/.release-please-manifest.json' => '{".":"1.0.0"}',
            '.gitattributes' => "/.github export-ignore\n",
            'src/Entry.php' => "<?php\n",
        ] + ($template ? [
            'bin/coa' => "<?php\n",
            'public/index.php' => "<?php\n",
            'config/http.php' => "<?php\nreturn [\n    'expose' => [],\n];\n",
            'config/operations.php' => "<?php\nreturn [\n];\n",
        ] : []));
    }

    /** @return array<string, string> */
    private function offline(): array
    {
        $home = $this->bench . '/composer';
        if (!is_dir($home)) {
            mkdir($home);
            Files::write("$home/config.json", '{"repositories":{"packagist.org":false}}');
        }

        return ['COMPOSER_HOME' => $home, 'COMPOSER_DISABLE_NETWORK' => '1'];
    }

    private function runHouse(string ...$options): Outcome
    {
        $cli = \dirname(__DIR__, 3) . '/tools/pre-release/fresh-house.php';

        return Process::run([\PHP_BINARY, $cli, ...$options], $this->bench, $this->offline());
    }

    private function inProcess(string ...$options): Outcome
    {
        $directory = getcwd();
        $previous = [];
        foreach ($this->offline() as $key => $value) {
            $previous[$key] = getenv($key);
            putenv("$key=$value");
        }
        try {
            chdir($this->bench);
            $lines = [];
            $exit = FreshCommand::main(['fresh-house', ...$options], static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

            return new Outcome($exit, implode("\n", $lines), '');
        } finally {
            chdir($directory);
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : "$key=$value");
            }
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function divergences(): iterable
    {
        yield 'config edited' => ['config/http.php', false];
        yield 'source edited' => ['src/Entry.php', false];
        yield 'extra source' => ['src/Unexpected.php', true];
        yield 'altered probe' => ['src/ReleaseProbe.php', true];
        yield 'probe configuration' => ['config/operations.php', true];
    }

    #[DataProvider('divergences')]
    public function testOnlyTheExactProbeMayTransformTheTemplate(string $file, bool $probe): void
    {
        $candidate = Candidate::fromCheckout('milpa/framework', $this->package('framework'), "$this->bench/dist");
        $house = FreshHouse::build("$this->bench/house", [$candidate], true, $this->offline());
        if ($probe) {
            $house->sowProbe();
        }
        $verdict = $this->verdict();
        $verdict->check('template', static fn (): string => $house->holds('milpa/framework', $candidate));
        self::assertClean($verdict);
        self::assertSame(['ok    template: 1.0.0', 'PASS: 1 proven.'], $this->said);
        Files::write("$house->root/$file", "<?php // drift\n");
        $changed = $this->verdict();
        $changed->check('template', static fn (): string => $house->holds('milpa/framework', $candidate));
        self::assertSame(2, $changed->close());
        self::assertSame([], $changed->regressions());
        self::assertSame(['template'], array_keys($changed->gaps()));
    }

    public function testOneInvocationStillWorksAndAnotherCanAddSeveralCandidates(): void
    {
        $this->package('framework', ['require' => ['milpa/http' => '^1']]);
        $this->package('http');
        $this->package('alpha', ['require' => ['milpa/beta' => '^1']]);
        $this->package('beta');
        $old = $this->runHouse('--package=milpa/http', '--profile=core', '--checkout=http', '--framework=framework', '--house=old');
        self::assertSame(0, $old->exit, $old->out . $old->err);
        $all = $this->runHouse(
            '--candidate',
            'milpa/framework=framework',
            '--candidate=milpa/http=http',
            '--candidate',
            'milpa/alpha=alpha',
            '--candidate=milpa/beta=beta',
            '--house=new',
        );
        self::assertSame(0, $all->exit, $all->out . $all->err);
        $house = new House("$this->bench/new");
        foreach (['framework', 'http', 'alpha', 'beta'] as $name) {
            self::assertStringContainsString("milpa/$name 1.0.0", $all->out);
            self::assertSame('1.0.0', $house->holds("milpa/$name"));
            self::assertFalse(is_link("$house->root/vendor/milpa/$name"));
        }
    }

    private function floorFixture(string $onLow): void
    {
        $package = static fn (string $v): array => ['name' => 'fixture/floor', 'type' => 'metapackage', 'version' => $v];
        $this->package('framework', [
            'repositories' => [['type' => 'package', 'package' => [$package('1.0.0'), $package('1.1.0')]]],
            'scripts' => [
                'test' => '@php -r "require \'vendor/autoload.php\'; if (Composer\InstalledVersions::isInstalled(\'fixture/floor\') && Composer\InstalledVersions::getPrettyVersion(\'fixture/floor\') === \'1.0.0\') { ' . $onLow . ' }"',
                'phpstan' => '@php -r "exit(0);"',
            ],
        ]);
        $this->package('addon', ['require' => ['fixture/floor' => '^1']]);
    }

    public function testOnlyTheLowestOfTwoInstallableVersionsBreaksTheCandidate(): void
    {
        $this->floorFixture("echo 'incompatible floor'; exit(1);");
        $pair = ['--candidate=milpa/addon=addon', '--framework=framework', '--suites'];
        $normal = $this->runHouse('--house=normal', ...$pair);
        self::assertSame(0, $normal->exit, $normal->out . $normal->err);
        self::assertSame('1.1.0', (new House("$this->bench/normal"))->locked()['fixture/floor']);
        $low = $this->runHouse('--house=minimum', '--prefer-lowest', ...$pair);
        self::assertSame(1, $low->exit, $low->out . $low->err);
        self::assertStringContainsString('incompatible floor', $low->out);
        self::assertStringContainsString('built without the candidate', $low->out);
        $house = new House("$this->bench/minimum");
        self::assertSame('1.0.0', $house->locked()['fixture/floor']);
        self::assertSame('1.0.0', $house->holds('milpa/addon'));
        $lock = Files::json("$house->root/composer.lock");
        self::assertTrue($lock['prefer-lowest']);
        self::assertTrue($lock['prefer-stable']);
    }

    public function testDeprecationsAtTheFloorDoNotPassWithExitZero(): void
    {
        $this->floorFixture("echo 'Deprecated: floor';");
        $low = $this->inProcess('--house=minimum', '--prefer-lowest', '--suites', '--package=milpa/addon', '--checkout=addon', '--profile=capability', '--framework=framework');
        self::assertSame(1, $low->exit, $low->out . $low->err);
        self::assertStringContainsString('deprecations at the minimum', $low->out);
    }

    public function testProductionModeKeepsDevelopmentDependenciesOutAfterAddingCandidates(): void
    {
        $this->floorFixture('exit(0);');
        foreach ([[], ['--prefer-lowest']] as $index => $flags) {
            $result = $this->inProcess("--house=deploy$index", '--no-dev', '--framework=framework', '--candidate', 'milpa/addon=addon', ...$flags);
            self::assertSame(0, $result->exit, $result->out . $result->err);
            self::assertFalse(Files::json("$this->bench/deploy$index/vendor/composer/installed.json")['dev']);
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badInputs(): iterable
    {
        yield 'missing checkout' => [['--candidate=milpa/forms=absent'], 'no checkout'];
        yield 'two paths' => [['--candidate=milpa/forms=first', '--candidate=milpa/forms=second'], 'Duplicate'];
        yield 'duplicate template' => [['--candidate=milpa/framework=first', '--framework=other'], 'template once'];
        yield 'empty directory' => [['--candidate=milpa/forms='], 'milpa/name=directory'];
        yield 'empty package' => [['--candidate==forms'], 'milpa/name=directory'];
        yield 'empty old package' => [['--package=', '--candidate=milpa/forms=forms'], '--package is required'];
        yield 'duplicate flag' => [['--prefer-lowest', '--prefer-lowest'], 'given twice'];
        yield 'mixed duplicate' => [['--package=milpa/forms', '--profile=capability', '--checkout=forms', '--candidate=milpa/forms=other'], 'Duplicate'];
        yield 'no argument' => [['--candidate'], 'needs a value'];
        yield 'option as value' => [['--candidate', '--suites'], 'needs a value'];
        yield 'typo' => [['--prefer-lowes'], 'no option'];
        yield 'bad package' => [['--candidate=invalid/name=here'], 'milpa/<name>'];
        yield 'suites without dependencies' => [['--suites', '--no-dev'], 'development packages'];
    }

    /** @param list<string> $options */
    #[DataProvider('badInputs')]
    public function testAnUnusableCandidateIsAGap(array $options, string $why): void
    {
        $result = $this->inProcess('--house=attempt', ...$options);
        self::assertSame(2, $result->exit, $result->out);
        self::assertStringContainsString($why, $result->out);
        self::assertDirectoryDoesNotExist("$this->bench/attempt");
    }

    public function testConcurrentHousesDoNotShareTheStaticAnalysisCache(): void
    {
        $this->package('framework', ['scripts' => [
            'test' => '@php -r "exit(0);"',
            'phpstan' => '@php -r "file_put_contents(\'tmp-used\', sys_get_temp_dir());"',
        ]]);
        $paths = [];
        foreach (['left', 'right'] as $root) {
            $result = $this->runHouse("--house=$root", '--candidate=milpa/framework=framework', '--suites');
            self::assertSame(0, $result->exit, $result->out . $result->err);
            $paths[] = file_get_contents("$this->bench/$root/tmp-used");
        }
        self::assertNotSame($paths[0], $paths[1]);
        self::assertDirectoryDoesNotExist($paths[0]);
        self::assertDirectoryDoesNotExist($paths[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function wrongSources(): iterable
    {
        foreach (['lock path', 'vendor link', 'template link', 'different archive'] as $fault) {
            yield $fault => [$fault];
        }
    }

    #[DataProvider('wrongSources')]
    public function testMatchingBytesCannotSubstituteAnotherSource(string $fault): void
    {
        $http = Candidate::fromCheckout('milpa/http', $this->package('http'), "$this->bench/dist");
        $template = Candidate::fromCheckout('milpa/framework', $this->package('framework', ['require' => ['milpa/http' => '*']]), "$this->bench/dist");
        $house = FreshHouse::build("$this->bench/source", [$template, $http], true, $this->offline());
        $target = $http;
        $expected = $http;
        switch ($fault) {
            case 'lock path':
                $lock = Files::json("$house->root/composer.lock");
                $lock['packages'][0]['dist']['url'] = $template->tree;
                Files::write("$house->root/composer.lock", json_encode($lock, \JSON_THROW_ON_ERROR));
                break;
            case 'vendor link':
                Files::remove("$house->root/vendor/milpa/http");
                symlink($http->tree, "$house->root/vendor/milpa/http");
                break;
            case 'template link':
                Files::remove("$house->root/config");
                symlink("$template->tree/config", "$house->root/config");
                $target = $expected = $template;
                break;
            case 'different archive':
                $expected = Candidate::fromCheckout('milpa/http', $http->checkout, "$this->bench/dist");
                break;
        }
        $this->expectException(Incomplete::class);
        $house->holds($target->package, $expected);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function narrower(): iterable
    {
        yield 'positive requirement' => ['require', '1.0.0', true];
        yield 'conflict only' => ['conflict', '>=1.1.0', true];
        yield 'one sibling' => ['conflict', '>=1.1.0', false];
    }

    #[DataProvider('narrower')]
    public function testMissingSiblingsCanTogetherSelectANarrowerDirectDependency(string $kind, string $constraint, bool $both): void
    {
        $package = static fn (string $v): array => ['name' => 'fixture/contract', 'type' => 'metapackage', 'version' => $v];
        $this->package('framework', [
            'require' => ['fixture/contract' => '^1'],
            'repositories' => [['type' => 'package', 'package' => [$package('1.0.0'), $package('1.1.0')]]],
        ]);
        $this->package('a', ['require' => ['milpa/b' => '*']]);
        $this->package('b', [$kind => ['fixture/contract' => $constraint]]);
        $extra = $both ? ['--candidate=milpa/a=a'] : [];
        $outcome = $this->inProcess('--candidate=milpa/b=b', '--framework=framework', '--house=narrow', ...$extra);
        self::assertSame(0, $outcome->exit, $outcome->out);
        $house = new House("$this->bench/narrow");
        self::assertSame('1.0.0', $house->locked()['fixture/contract']);
        if ($both) {
            self::assertSame('1.0.0', $house->holds('milpa/a'));
        }
        self::assertSame('1.0.0', $house->holds('milpa/b'));
    }
}
