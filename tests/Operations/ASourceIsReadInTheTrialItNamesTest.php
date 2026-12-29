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

use Milpa\DevTools\Operations\DevToolsOperations;
use Milpa\DevTools\Operations\SourcePageHandler;
use Milpa\DevTools\Operations\SourceReadHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `workspace` names the trial a path is read in, for `source:read` and `source:page` alike.
 *
 * Every operation that writes in a trial takes `workspace` and a path as the house spells it; the two that read did
 * not. Measured on real runs: a resident asked for `src/Plugins/…`, was told to read `var/trials/<workspace>/copy/…`,
 * put a slash in front of it, and was refused without a reason, over and over.
 */
final class ASourceIsReadInTheTrialItNamesTest extends TestCase
{
    private const TRIAL = 'w00112233445566aa';
    private const OTHER = 'wffeeddccbbaa9988';
    private const COPY = 'var/trials/' . self::TRIAL . '/copy/';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-trial-source-' . bin2hex(random_bytes(6));
        $this->file('src/A.php', "<?php // the house\n");
        $this->file(self::COPY . 'src/A.php', "<?php // the trial\n");
        $this->file(self::COPY . 'src/OnlyHere.php', "<?php // born in the trial\n");
        $this->file('var/trials/' . self::OTHER . '/copy/src/A.php', "<?php // another trial\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '-outside'));
    }

    #[DataProvider('readers')]
    public function testAPathIsReadInTheCopyOfTheTrialItNames(string $reader): void
    {
        $trial = $this->read($reader, 'src/A.php', self::TRIAL);
        $house = $this->read($reader, 'src/A.php');

        self::assertTrue($trial['ok'], (string) ($trial['error'] ?? ''));
        self::assertSame("<?php // the trial\n", $trial['content']);
        self::assertSame(self::COPY . 'src/A.php', $trial['path'], 'the name that is unique in the house, and that is taken back');
        self::assertSame("<?php // the house\n", $house['content']);
        self::assertSame('src/A.php', $house['path']);
    }

    /** What an answer gives back as `path` is what the next call sends, with or without the trial beside it. */
    #[DataProvider('readers')]
    public function testAPathThatAlreadyNamesThatCopyIsNotPrefixedTwice(string $reader): void
    {
        $named = $this->read($reader, self::COPY . 'src/OnlyHere.php', self::TRIAL);

        self::assertTrue($named['ok'], (string) ($named['error'] ?? ''));
        self::assertSame($this->read($reader, 'src/OnlyHere.php', self::TRIAL), $named);
        self::assertSame($this->read($reader, self::COPY . 'src/OnlyHere.php'), $named);
    }

    public function testACursorGoesOnUnderEitherSpellingAndNeverIntoTheHousesOwnFile(): void
    {
        $long = "<?php\n" . str_repeat("// a line of the trial\n", 60);
        $this->file(self::COPY . 'src/Long.php', $long);
        $this->file('src/Long.php', $long);
        $pages = new SourcePageHandler(new RootResolver($this->root));

        $first = $pages->handle(['path' => 'src/Long.php', 'workspace' => self::TRIAL, 'max_chars' => 900]);
        $next = ['cursor' => $first['next_cursor'], 'max_chars' => 900];
        $same = $pages->handle(['path' => 'src/Long.php', 'workspace' => self::TRIAL] + $next);

        self::assertTrue($same['ok'], (string) ($same['error'] ?? ''));
        self::assertSame($first['next_offset'], $same['offset']);
        self::assertSame($same, $pages->handle(['path' => self::COPY . 'src/Long.php'] + $next));
        self::assertFalse($pages->handle(['path' => 'src/Long.php'] + $next)['ok'], 'the same bytes, and not the same file');
    }

    #[DataProvider('notATrial')]
    public function testWhatIsNotTheIdOfATrialIsRefused(mixed $workspace): void
    {
        foreach (['read', 'page'] as $reader) {
            $answer = $this->read($reader, 'src/A.php', $workspace);

            self::assertFalse($answer['ok']);
            self::assertStringContainsString('sandbox:list', $answer['error']);
            self::assertStringContainsString('omit it', $answer['error']);
            self::assertArrayNotHasKey('content', $answer);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function notATrial(): iterable
    {
        yield 'empty' => [''];
        yield 'what opens a new one' => ['new'];
        yield 'too short' => ['w00112233445'];
        yield 'too long' => ['w' . str_repeat('a', 33)];
        yield 'in capitals' => [strtoupper(self::TRIAL)];
        yield 'with a line break behind' => [self::TRIAL . "\n"];
        yield 'with a space' => [' ' . self::TRIAL];
        yield 'a way out' => ['../' . self::TRIAL];
        yield 'a path' => [self::TRIAL . '/copy'];
        yield 'a number' => [12];
        yield 'a list' => [[self::TRIAL]];
        yield 'a yes' => [true];
    }

    #[DataProvider('readers')]
    public function testATrialThatIsNotThereIsSaidToBeGone(string $reader): void
    {
        $answer = $this->read($reader, 'src/A.php', 'waaaaaaaaaaaa');

        self::assertFalse($answer['ok']);
        self::assertStringContainsString('waaaaaaaaaaaa', $answer['error']);
        self::assertStringContainsString('promoted or discarded', $answer['error']);
        self::assertStringContainsString('omit workspace', $answer['error']);
    }

    /** A copy is a directory of its own: one reached through a link is some other place under a trial's name. */
    #[DataProvider('copiesThatAreNot')]
    public function testACopyThatIsNotADirectoryOfItsOwnIsRefused(\Closure $arrange): void
    {
        $arrange($this->root);
        $house = file_get_contents($this->root . '/src/A.php');

        foreach (['read', 'page'] as $reader) {
            $answer = $this->read($reader, 'src/A.php', 'wabcabcabcabc');

            self::assertFalse($answer['ok']);
            self::assertStringContainsString('has no copy', $answer['error']);
            self::assertStringNotContainsString((string) $house, (string) json_encode($answer, \JSON_UNESCAPED_SLASHES));
        }
    }

    /** @return iterable<string, array{\Closure}> */
    public static function copiesThatAreNot(): iterable
    {
        yield 'the copy is a link to the house' => [static function (string $root): void {
            mkdir($root . '/var/trials/wabcabcabcabc');
            symlink($root, $root . '/var/trials/wabcabcabcabc/copy');
        }];
        yield 'the trial is a link to another' => [static function (string $root): void {
            symlink($root . '/var/trials/' . self::TRIAL, $root . '/var/trials/wabcabcabcabc');
        }];
        yield 'the trials are elsewhere' => [static function (string $root): void {
            mkdir($root . '/elsewhere/wabcabcabcabc/copy/src', 0o775, true);
            file_put_contents($root . '/elsewhere/wabcabcabcabc/copy/src/A.php', "<?php\n");
            exec('rm -rf ' . escapeshellarg($root . '/var/trials'));
            symlink($root . '/elsewhere', $root . '/var/trials');
        }];
        yield 'the copy is a file' => [static function (string $root): void {
            mkdir($root . '/var/trials/wabcabcabcabc');
            file_put_contents($root . '/var/trials/wabcabcabcabc/copy', '');
        }];
        yield 'there is no copy' => [static function (string $root): void {
            mkdir($root . '/var/trials/wabcabcabcabc');
        }];
    }

    #[DataProvider('waysOut')]
    public function testAPathThatLeavesTheCopyIsRefused(string $path): void
    {
        $this->file('../' . basename($this->root) . '-outside/O.php', "<?php // outside\n");
        $this->file(self::COPY . 'var/trials/' . self::OTHER . '/copy/src/A.php', "<?php // a copy in a copy\n");
        symlink($this->root . '/src/A.php', $this->root . '/' . self::COPY . 'src/ToTheHouse.php');
        symlink($this->root . '/src', $this->root . '/' . self::COPY . 'linked');
        symlink('../../../' . self::OTHER . '/copy/src/A.php', $this->root . '/' . self::COPY . 'src/ToAnother.php');
        symlink($this->root . '-outside/O.php', $this->root . '/' . self::COPY . 'src/ToOutside.php');
        $path = str_replace('{root}', $this->root, $path);

        foreach (['read', 'page'] as $reader) {
            $answer = $this->read($reader, $path, self::TRIAL);

            self::assertFalse($answer['ok'], $path);
            self::assertArrayNotHasKey('content', $answer);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function waysOut(): iterable
    {
        yield 'from the top of the disk' => ['/src/A.php'];
        yield 'the copy, from the top of the disk' => ['/' . self::COPY . 'src/A.php'];
        yield 'the house, by its whole name' => ['{root}/src/A.php'];
        yield 'the copy, by its whole name' => ['{root}/' . self::COPY . 'src/A.php'];
        yield 'up to the house' => ['../../../../src/A.php'];
        yield 'up to another trial' => ['../../' . self::OTHER . '/copy/src/A.php'];
        yield 'out and back in' => ['src/../src/A.php'];
        yield 'out after the prefix' => [self::COPY . '../copy/src/A.php'];
        yield 'another trial by its name' => ['var/trials/' . self::OTHER . '/copy/src/A.php'];
        yield 'with a byte that ends a name' => ["src/A.php\0/B.php"];
        yield 'a directory' => ['src'];
        yield 'the copy itself' => [self::COPY];
        yield 'a link to the house' => ['src/ToTheHouse.php'];
        yield 'through a linked directory' => ['linked/A.php'];
        yield 'a link to another trial' => ['src/ToAnother.php'];
        yield 'a link to outside' => ['src/ToOutside.php'];
    }

    /** The two walls of a read stand around a copy as they stand around the house (greenhouse decisions/0618). */
    #[DataProvider('withheld')]
    public function testTheSecretsAndTheStateOfACopyAreNotRead(string $path, string $why): void
    {
        $this->file(self::COPY . $path, "canary\n");

        foreach (['read', 'page'] as $reader) {
            foreach ([$path, self::COPY . $path] as $spelled) {
                $answer = $this->read($reader, $spelled, self::TRIAL);

                self::assertFalse($answer['ok'], $spelled);
                self::assertStringContainsString($why, $answer['error']);
                self::assertStringNotContainsString('canary', (string) json_encode($answer));
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function withheld(): iterable
    {
        yield 'the environment' => ['.env', 'a secret'];
        yield 'an environment further in' => ['config/.env.local', 'a secret'];
        yield 'the envelope' => ['.milpa/secrets.json', 'a secret'];
        yield 'the credentials of Composer' => ['auth.json', 'a secret'];
        yield 'who is signed in' => ['var/passkey/sessions.json', 'a secret'];
        yield 'what confirms a call' => ['storage/confirm-tokens.json', 'a secret'];
        yield 'a log' => ['var/coa-tui.log', "the running house's state"];
        yield 'what it stores' => ['storage/cache.json', "the running house's state"];
        yield 'its history' => ['.git/config', "the running house's state"];
    }

    /** A secret is known by the file it is, whatever it is called and whoever's it is. */
    #[DataProvider('secretsByAnotherName')]
    public function testASecretUnderAnotherNameIsNotReadInACopy(string $secret, bool $linked): void
    {
        $this->file($secret, "canary\n");
        $name = $this->root . '/' . self::COPY . 'src/innocent.php';
        $linked ? symlink($this->root . '/' . $secret, $name) : link($this->root . '/' . $secret, $name);

        foreach (['read', 'page'] as $reader) {
            $answer = $this->read($reader, 'src/innocent.php', self::TRIAL);

            self::assertFalse($answer['ok']);
            self::assertStringContainsString('a secret', $answer['error']);
            self::assertStringNotContainsString('canary', (string) json_encode($answer));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function secretsByAnotherName(): iterable
    {
        yield 'the envelope of the house' => ['.milpa/secrets.json', false];
        yield 'the envelope of the copy' => [self::COPY . '.milpa/secrets.json', false];
        yield 'a link to the envelope of the copy' => [self::COPY . '.milpa/secrets.json', true];
        yield 'the environment of another trial' => ['var/trials/' . self::OTHER . '/copy/.env', false];
    }

    /** Absent in the trial is not absent in the house, and the answer says which one it asked. */
    #[DataProvider('readers')]
    public function testAFileTheTrialDoesNotHaveIsSaidToBeMissingInIt(string $reader): void
    {
        $this->file('src/OnlyInTheHouse.php', "<?php\n");

        $answer = $this->read($reader, 'src/OnlyInTheHouse.php', self::TRIAL);

        self::assertFalse($answer['ok']);
        self::assertStringContainsString('file not found in trial ' . self::TRIAL . ': src/OnlyInTheHouse.php', $answer['error']);
        self::assertStringContainsString('omit workspace', $answer['error']);
    }

    /** Only a proven absence of source is said: about anything else a refusal gives nothing away. */
    #[DataProvider('neverSaidToBeMissing')]
    public function testWhatIsNotAMissingSourceFileOfTheTrialIsNotSaidToBe(string $path): void
    {
        symlink($this->root . '-outside/nope', $this->root . '/' . self::COPY . 'src/dangling.php');
        symlink($this->root . '/src', $this->root . '/' . self::COPY . 'linked');
        mkdir($this->root . '/' . self::COPY . 'var/trials/' . self::OTHER . '/copy/src', 0o775, true);

        foreach (['read', 'page'] as $reader) {
            $answer = $this->read($reader, $path, self::TRIAL);

            self::assertFalse($answer['ok']);
            self::assertStringNotContainsString('not found', $answer['error']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function neverSaidToBeMissing(): iterable
    {
        yield 'a secret that is not there' => ['.env'];
        yield 'state that is not there' => ['var/nope.log'];
        yield 'a link to nowhere' => ['src/dangling.php'];
        yield 'above the copy' => ['../nope.php'];
        yield 'through a link to the house' => ['linked/Nope.php'];
        yield 'in a copy the copy holds' => ['var/trials/' . self::OTHER . '/copy/src/Nope.php'];
    }

    /** Leaving it out is leaving it out, however it is left out. */
    #[DataProvider('readers')]
    public function testNoTrialIsTheHouse(string $reader): void
    {
        $answer = $this->reader($reader)->handle(['path' => 'src/A.php', 'workspace' => null, 'max_chars' => 900]);

        self::assertTrue($answer['ok']);
        self::assertSame("<?php // the house\n", $answer['content']);
    }

    /** The spelling every one of those runs tried: refused as before, and now with the way to say it. */
    #[DataProvider('trialsFromTheTopOfTheDisk')]
    public function testATrialsPathWithASlashInFrontIsRefusedWithTheWay(string $path): void
    {
        foreach (['read', 'page'] as $reader) {
            $answer = $this->read($reader, $path);

            self::assertFalse($answer['ok']);
            self::assertStringStartsWith(
                $reader === 'read' ? "`path` has to be a file inside {$this->root} — got: {$path}. " : 'path must name a file inside the app root. ',
                $answer['error'],
                'the same words whatever is there, and then the way',
            );
            self::assertStringContainsString('without the leading /', $answer['error']);
            self::assertStringContainsString('workspace', $answer['error']);
            self::assertStringContainsString('src/Plugins/', $answer['error']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function trialsFromTheTopOfTheDisk(): iterable
    {
        yield 'a file that is there' => ['/' . self::COPY . 'src/A.php'];
        yield 'one that is not' => ['/' . self::COPY . 'src/Nope.php'];
        yield 'a secret' => ['/' . self::COPY . '.env'];
        yield 'a trial that is not' => ['/var/trials/waaaaaaaaaaaa/copy/src/A.php'];
    }

    /** The way is said about that spelling and no other: every other refusal stays word for word. */
    public function testNoOtherRefusalSaysTheWay(): void
    {
        foreach (['/etc/hostname', '/var/lib/x', '../../var/trials/x', '/var/trialsx/a.php', $this->root . '-outside'] as $path) {
            self::assertSame("`path` has to be a file inside {$this->root} — got: {$path}", $this->read('read', $path)['error']);
            self::assertSame('path must name a file inside the app root', $this->read('page', $path)['error']);
        }
    }

    /** A source that is only in a trial is reached by naming the trial: that is what the answer has to say. */
    #[DataProvider('readers')]
    public function testAFileMissingInTheHousePointsToTheTrialByItsName(string $reader): void
    {
        self::assertStringContainsString('pass its id as workspace with path=src/OnlyHere.php', $this->read($reader, 'src/OnlyHere.php')['error']);
    }

    public function testBothOperationsDeclareItAndNeitherAsksForIt(): void
    {
        $declared = [];
        foreach ((new DevToolsOperations())->operations() as $operation) {
            $declared[$operation->name] = $operation->inputSchema;
        }

        foreach (['source:read', 'source:page'] as $name) {
            self::assertSame('string', $declared[$name]['properties']['workspace']['type'] ?? null);
            self::assertStringContainsString('src/Plugins/', $declared[$name]['properties']['workspace']['description']);
            self::assertSame(['path'], $declared[$name]['required']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function readers(): iterable
    {
        yield 'source:read' => ['read'];
        yield 'source:page' => ['page'];
    }

    /** @return array<string, mixed> */
    private function read(string $reader, string $path, mixed $workspace = null): array
    {
        return $this->reader($reader)->handle(['path' => $path, 'max_chars' => 900] + ($workspace === null ? [] : ['workspace' => $workspace]));
    }

    private function reader(string $reader): SourceReadHandler|SourcePageHandler
    {
        $roots = new RootResolver($this->root);

        return $reader === 'read' ? new SourceReadHandler($roots) : new SourcePageHandler($roots);
    }

    private function file(string $relative, string $contents): void
    {
        $file = $this->root . '/' . $relative;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o775, true);
        }
        file_put_contents($file, $contents);
    }
}
