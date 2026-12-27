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

namespace Milpa\DevTools\Tests\Doctor;

use Milpa\DevTools\Doctor\AppDoctor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An app created before milpa/http 0.7 answers 404 on every route once it is updated, and the doctor says why.
 *
 * Its front controller builds the request with Nyholm's creator alone, which leaves two `Host` values on it, and
 * the router refuses a request whose host is ambiguous (greenhouse decisions/0663). Nothing in a 404 says so.
 */
final class AFrontControllerTheRouterRefusesIsNamedTest extends TestCase
{
    /** The request line milpa/framework 0.55.3 and 0.58.1 shipped. */
    private const RAW = <<<'PHP'
        <?php

        use Nyholm\Psr7\Factory\Psr17Factory;
        use Nyholm\Psr7Server\ServerRequestCreator;

        $psr17 = new Psr17Factory();
        $request = (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals();
        PHP;

    private const MIGRATED = <<<'PHP'
        <?php

        use App\Http\IncomingRequestFactory;
        use Nyholm\Psr7\Factory\Psr17Factory;

        // It used to be a bare ServerRequestCreator.
        $request = IncomingRequestFactory::creator(new Psr17Factory())->fromGlobals();
        PHP;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-doctor-host-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0o777, true);
        mkdir($this->root . '/vendor/composer', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (['public/index.php', 'public/worker.php', 'vendor/composer/installed.json'] as $file) {
            @unlink($this->root . '/' . $file);
        }
        foreach (['public', 'vendor/composer', 'vendor', ''] as $directory) {
            rmdir(rtrim($this->root . '/' . $directory, '/'));
        }
    }

    public function testARawFrontControllerOnAStrictRouterIsNamedWithItsWayOut(): void
    {
        $warnings = $this->warnings('0.7.0', self::RAW);

        self::assertCount(1, $warnings);
        foreach (['public/index.php', 'ServerRequestCreator', 'Host', '404', '0.7.0', 'IncomingRequestFactory', 'framework:apply'] as $needed) {
            self::assertStringContainsString($needed, $warnings[0]);
        }
    }

    public function testItIsAWarningAndNotAnAppThatCannotBoot(): void
    {
        $this->app('0.7.0', self::RAW);

        self::assertTrue((new AppDoctor())->diagnose([], $this->root)->ok());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield 'the last one before' => ['0.6.0', false];
        yield 'the last one before, tagged' => ['v0.6.9', false];
        yield 'two digits are not a small number' => ['v0.10.0', true];
        yield 'the first one, tagged' => ['v0.7.0', true];
        yield 'a branch of that line' => ['0.7.x-dev', true];
        yield 'a branch of the line before' => ['0.6.x-dev', false];
        yield 'a stable major' => ['1.0.0', true];
        yield 'a major that is not a minor' => ['v1.2.0', true];
        yield 'the main branch' => ['dev-main', true];
    }

    #[DataProvider('versions')]
    public function testOnlyARouterThatRefusesTheRequestIsWarnedAbout(string $version, bool $warned): void
    {
        self::assertCount($warned ? 1 : 0, $this->warnings($version, self::RAW));
    }

    /** @return iterable<string, array{string}> */
    public static function controllersWithNothingToSay(): iterable
    {
        yield 'migrated' => [self::MIGRATED];
        yield 'both, one built on the other' => [self::RAW . "\n" . '$request = \App\Http\IncomingRequestFactory::creator($psr17)->fromGlobals();'];
        yield 'another request factory' => ["<?php\n\$request = \\Laminas\\Diactoros\\ServerRequestFactory::fromGlobals();\n"];
        yield 'only a comment names it' => ["<?php\n// ServerRequestCreator is not used here\n/** @see ServerRequestCreator */\nrequire 'x.php';\n"];
        yield 'a comment that is only the name' => ["<?php\n//ServerRequestCreator\nrequire 'x.php';\n"];
        yield 'only a string names it' => ["<?php\necho 'ServerRequestCreator';\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('controllersWithNothingToSay')]
    public function testAControllerThatDoesNotBuildARawRequestIsNotNamed(string $source): void
    {
        self::assertSame([], $this->warnings('0.7.0', $source));
    }

    /** A comment is not a migration: what builds the request is still the raw creator. */
    public function testACommentAboutTheFactoryDoesNotSilenceTheWarning(): void
    {
        $source = str_replace('<?php', "<?php\n// TODO: move to IncomingRequestFactory", self::RAW);

        self::assertCount(1, $this->warnings('0.7.0', $source));
    }

    /** @return iterable<string, array{string}> */
    public static function otherWaysToNameTheCreator(): iterable
    {
        yield 'fully qualified' => ['<?php $r = (new \Nyholm\Psr7Server\ServerRequestCreator($f, $f, $f, $f))->fromGlobals();'];
        yield 'from a grouped import' => ['<?php use Nyholm\Psr7Server\{ServerRequestCreator}; $r = (new ServerRequestCreator($f, $f, $f, $f))->fromGlobals();'];
    }

    #[DataProvider('otherWaysToNameTheCreator')]
    public function testHoweverTheCreatorIsNamedItCounts(string $source): void
    {
        self::assertCount(1, $this->warnings('0.7.0', $source));
    }

    /** The worker entry point shipped with the same line, and fails the same way. */
    public function testTheWorkerIsReadAsWellAsTheIndex(): void
    {
        $this->app('0.7.0', self::MIGRATED);
        file_put_contents($this->root . '/public/worker.php', self::RAW);

        $warnings = (new AppDoctor())->diagnose([], $this->root)->warnings;

        self::assertCount(1, $warnings);
        self::assertStringContainsString('public/worker.php', $warnings[0]);
    }

    public function testAnAppWithoutTheRouterOrWithoutAFrontControllerIsNotWarned(): void
    {
        self::assertSame([], $this->warnings(null, self::RAW), 'milpa/http is not installed');
        self::assertSame([], $this->warnings('0.7.0', null), 'there is no public/index.php');
    }

    /** @return iterable<string, array{string}> */
    public static function entriesThatMayWellAnswer(): iterable
    {
        yield 'the Host is taken off afterwards' => [self::RAW . "\n" . '$request = $request->withoutHeader("Host");'];
        yield 'one Host is written over both' => [str_replace('->fromGlobals();', '->fromGlobals()->withHeader("Host", $_SERVER["HTTP_HOST"]);', self::RAW)];
        yield 'another factory builds the request' => [str_replace('Creator($psr17,', 'Creator(new OneHost($psr17),', self::RAW)];
        yield 'the four are a factory of the house' => [str_replace('new Psr17Factory()', 'new OurFactory()', self::RAW)];
    }

    /** A warning is a question to a person. A service issue stops an integration, so it is only given for what cannot answer. */
    #[DataProvider('entriesThatMayWellAnswer')]
    public function testAnEntryTheAppAdaptedIsWarnedOfAndIsNoServiceIssue(string $source): void
    {
        self::assertNotSame(self::RAW, $source);
        self::assertCount(1, $this->warnings('0.7.0', $source));
        self::assertSame([], (new AppDoctor())->diagnose([], $this->root)->serviceIssues);
    }

    /** @return iterable<string, array{string}> */
    public static function otherWaysToWriteTheSameEntry(): iterable
    {
        yield 'as it was shipped' => [self::RAW];
        yield 'fully qualified, with a last comma' => ['<?php $f = new \Nyholm\Psr7\Factory\Psr17Factory(); $r = (new \Nyholm\Psr7Server\ServerRequestCreator($f, $f, $f, $f,))->fromGlobals();'];
        yield 'over a comment that names withoutHeader' => [self::RAW . "\n// withoutHeader() would do"];
    }

    #[DataProvider('otherWaysToWriteTheSameEntry')]
    public function testAnEntryThatCannotAnswerIsOneHoweverItIsWritten(string $source): void
    {
        self::assertCount(1, $this->warnings('0.7.0', $source));
        self::assertCount(1, (new AppDoctor())->diagnose([], $this->root)->serviceIssues);
    }

    /** What a machine reads is the same finding as the warning a person reads: which file, what is wrong, what to do. */
    public function testTheEntryIsAlsoAServiceIssueAMachineCanRead(): void
    {
        $this->app('v0.7.0', self::RAW);
        file_put_contents($this->root . '/public/worker.php', self::RAW);
        $report = (new AppDoctor())->diagnose([], $this->root);

        self::assertSame(['public/index.php', 'public/worker.php'], array_column($report->serviceIssues, 'file'));
        foreach ($report->serviceIssues as $at => $issue) {
            self::assertSame(['code', 'severity', 'file', 'message', 'action'], array_keys($issue));
            self::assertSame(['http_entry_mismatch', 'unavailable'], [$issue['code'], $issue['severity']]);
            self::assertSame("{$issue['message']}. {$issue['action']}", $report->warnings[$at]);
            self::assertStringContainsString('every route answers 404', $issue['message']);
            self::assertStringContainsString('framework:apply', $issue['action']);
        }
        self::assertTrue($report->ok(), 'the kernel boots: what is lost is the service');
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function servicesThatAnswer(): iterable
    {
        yield 'the raw line under a router that takes it' => ['0.6.9', self::RAW];
        yield 'the migrated line' => ['0.7.0', self::MIGRATED];
        yield 'no router' => [null, self::RAW];
        yield 'no entry' => ['0.7.0', null];
    }

    #[DataProvider('servicesThatAnswer')]
    public function testAServiceThatAnswersHasNoIssue(?string $version, ?string $index): void
    {
        $this->app($version, $index);

        self::assertSame([], (new AppDoctor())->diagnose([], $this->root)->serviceIssues);
    }

    /** @return list<string> */
    private function warnings(?string $version, ?string $index): array
    {
        $this->app($version, $index);

        return (new AppDoctor())->diagnose([], $this->root)->warnings;
    }

    private function app(?string $version, ?string $index): void
    {
        $packages = $version === null ? [] : [['name' => 'milpa/http', 'version' => $version]];
        file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode(['packages' => $packages]));
        @unlink($this->root . '/public/index.php');
        if ($index !== null) {
            file_put_contents($this->root . '/public/index.php', $index);
        }
    }
}
