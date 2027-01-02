<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\{DevToolsOperations, ImplementHandler, StagingAmendment};
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercise the public writers and the direct amendment entry on the same real files. */
final class VerifiedStagingLandingTest extends TestCase
{
    private const INPUT = ['plugin' => 'Demo', 'class' => 'Sample'];
    private const RELATIVE = 'src/Plugins/Demo/Services/Sample.php';
    private const PART = self::RELATIVE . '.milpa-part';
    private const LIVE = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Demo\\Services;\nfinal class Sample { /* old */ }\n";
    private const BODY = "<?php\ndeclare(strict_types=1);\nnamespace Wrong;\nfinal class Sample {}";
    private const FINAL = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Demo\\Services;\nfinal class Sample {}\n";
    private const WRITERS = ['inline', 'finish', 'start', 'append', 'amend', 'direct', 'reset', 'discard', 'edit'];
    private string $root;
    private string $file;
    private string $part;
    private string $lock;
    private string|false $trial;
    private ImplementHandler $handler;

    protected function setUp(): void
    {
        $this->trial = getenv('MILPA_TRIAL');
        putenv('MILPA_TRIAL');
        $this->root = realpath(sys_get_temp_dir()) . '/milpa-landing-' . bin2hex(random_bytes(6));
        $this->file = $this->root . '/' . self::RELATIVE;
        $this->part = $this->root . '/' . self::PART;
        $this->lock = realpath(sys_get_temp_dir()) . '/milpa-implement-' . hash('sha256', $this->file) . '.lock';
        mkdir(dirname($this->file), 0o700, true);
        file_put_contents($this->file, self::LIVE);
        file_put_contents($this->part, self::BODY);
        chmod($this->file, 0o640);
        $this->handler = new ImplementHandler(new RootResolver($this->root));
    }

    protected function tearDown(): void
    {
        putenv($this->trial === false ? 'MILPA_TRIAL' : 'MILPA_TRIAL=' . $this->trial);
        if (file_exists($this->lock) || is_link($this->lock)) {
            unlink($this->lock);
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return array<string,mixed> */
    private function write(string $writer, array $extra = []): array
    {
        $args = $extra + self::INPUT;
        if ($writer === 'edit') {
            return $this->handler->edit($args + ['edits' => [['find' => 'old', 'replace' => 'new']]]);
        }
        if ($writer === 'inline') {
            return $this->handler->handle($args + ['content' => self::BODY]);
        }
        if ($writer === 'direct' || $writer === 'amend') {
            $args += ['mode' => 'amend', 'edits' => [['find' => 'Wrong', 'replace' => 'Amended']], 'expected_sha256' => hash('sha256', self::BODY)];
            return $writer === 'direct' ? StagingAmendment::apply($this->root, $this->file, $args) : $this->handler->handle($args);
        }
        $args['mode'] = $writer;
        if ($writer === 'start' || $writer === 'append') {
            $args['content'] = 'section';
        }
        return $this->handler->handle($args);
    }

    public function testDirectReplacementRequiresTheCurrentStagingHashAndNamesIt(): void
    {
        $schema = array_column((new DevToolsOperations())->operations(), null, 'name')['implement']->inputSchema;
        self::assertSame('^[a-f0-9]{64}$', $schema['properties']['replace_staging_sha256']['pattern']);
        self::assertNotContains('replace_staging_sha256', $schema['required']);
        foreach (['', 'true', '0', '01'] as $flag) {
            putenv('MILPA_TRIAL=' . $flag);
            $result = $this->write('inline');
            self::assertStringContainsString(self::PART, $result['error']);
            self::assertStringContainsString(hash('sha256', self::BODY), $result['error']);
            self::assertSame(hash('sha256', self::BODY), $result['sha256']);
            $this->assertRefused($result);
        }
    }

    public function testExplicitNullIsNotAnOmittedPrecondition(): void
    {
        $this->assertRefused($this->write('inline', ['replace_staging_sha256' => null]));
        putenv('MILPA_TRIAL=1');
        $this->assertRefused($this->write('inline', ['replace_staging_sha256' => null]));
    }

    public function testAMismatchNeverAuthorizesReplacementEvenInATrial(): void
    {
        foreach (['0', '1'] as $flag) {
            putenv('MILPA_TRIAL=' . $flag);
            foreach ([hash('sha256', 'other'), strtoupper(hash('sha256', self::BODY)), '', false, []] as $digest) {
                $this->assertRefused($this->write('inline', ['replace_staging_sha256' => $digest]));
            }
        }
    }

    public function testGuardWithoutStagingFailsAndUnguardedSuccessHasExactlyFourKeys(): void
    {
        unlink($this->part);
        foreach (['0', '1'] as $flag) {
            putenv('MILPA_TRIAL=' . $flag);
            self::assertFalse($this->write('inline', ['replace_staging_sha256' => hash('sha256', self::BODY)])['ok']);
            self::assertSame(self::LIVE, file_get_contents($this->file));
            self::assertFileDoesNotExist($this->part);
        }
        $result = $this->write('inline');
        self::assertTrue($result['ok'], $result['error'] ?? '');
        self::assertSame(['ok', 'file', 'class', 'verified'], array_keys($result));
    }

    public function testGuardIsExclusiveToInlineImplement(): void
    {
        putenv('MILPA_TRIAL=1');
        foreach (array_diff(self::WRITERS, ['inline']) as $writer) {
            $result = $this->write($writer, ['replace_staging_sha256' => hash('sha256', self::BODY)]);
            $this->assertRefused($result);
            self::assertStringContainsString('replace_staging_sha256', $result['error']);
        }
    }

    /** @return iterable<string,array{string,bool,bool,bool}> */
    public static function successes(): iterable
    {
        foreach (['inline', 'finish'] as $writer) {
            foreach ([false, true] as $unchanged) {
                foreach ([false, true] as $trial) {
                    $name = $writer . ($unchanged ? ' identical' : ' changed') . ($trial ? ' trial' : ' direct');
                    yield $name => [$writer, $unchanged, $trial, false];
                    if ($trial && $writer === 'inline') {
                        yield $name . ' guarded' => [$writer, $unchanged, true, true];
                    }
                }
            }
        }
    }

    #[DataProvider('successes')]
    public function testOnlyExactNormalizedLandingsCanAttestCleanup(string $writer, bool $unchanged, bool $trial, bool $guard): void
    {
        if ($unchanged) {
            file_put_contents($this->file, self::FINAL);
        }
        $inode = fileinode($this->file);
        putenv('MILPA_TRIAL=' . (int) $trial);
        $before = hash_file('sha256', $this->part);
        $extra = $writer === 'inline' && (!$trial || $guard) ? ['replace_staging_sha256' => $before] : [];
        $result = $this->write($writer, $extra);
        self::assertTrue($result['ok'], $result['error'] ?? '');
        self::assertSame(['ok', 'file', 'class', 'verified', 'staging_cleanup'], array_keys($result));
        self::assertSame(self::FINAL, file_get_contents($this->file));
        self::assertSame($unchanged, $inode === fileinode($this->file));
        self::assertSame(0o640, fileperms($this->file) & 0o777);
        self::assertFileDoesNotExist($this->part);
        self::assertSame([
            'schema' => 'milpa.staging-cleanup/v1',
            'action' => $writer === 'inline' ? 'replaced' : 'consumed',
            'staging' => self::PART,
            'before_sha256' => $before,
            'landed_sha256' => hash('sha256', self::FINAL),
            'deleted' => true,
        ], $result['staging_cleanup']);
        self::assertNotSame($before, $result['staging_cleanup']['landed_sha256']);
    }

    /** @return iterable<string,array{string,string}> */
    public static function unsafeFiles(): iterable
    {
        foreach (['live', 'part', 'lock'] as $file) {
            foreach (['symlink', 'link', 'directory', 'dangling'] as $kind) {
                yield "$kind $file" => [$file, $kind];
            }
        }
    }

    #[DataProvider('unsafeFiles')]
    public function testEveryWriterRefusesRedirectionAndMultipleLinks(string $file, string $kind): void
    {
        $path = match ($file) {
            'live' => $this->file, 'part' => $this->part, 'lock' => $this->lock,
        };
        $outside = $this->root . '/outside';
        $original = $file === 'live' ? self::LIVE : self::BODY;
        file_put_contents($outside, $original);
        if (file_exists($path)) {
            unlink($path);
        }
        match ($kind) {
            'symlink' => symlink($outside, $path),
            'link' => link($outside, $path),
            'dangling' => symlink($outside . '-absent', $path),
            'directory' => mkdir($path),
        };
        $identity = lstat($path)['ino'];
        putenv('MILPA_TRIAL=1');
        foreach (self::WRITERS as $writer) {
            $result = $this->write($writer);
            self::assertFalse($result['ok'], $writer);
            self::assertArrayNotHasKey('verified', $result);
            self::assertSame($identity, lstat($path)['ino']);
            self::assertFileDoesNotExist($outside . '-absent');
            self::assertSame($original, file_get_contents($outside));
            if ($file !== 'live') {
                self::assertSame(self::LIVE, file_get_contents($this->file));
            }
            if ($file !== 'part') {
                self::assertSame(self::BODY, file_get_contents($this->part));
            }
        }
        if ($file === 'lock' && $kind === 'directory') {
            rmdir($path);
        }
    }

    public function testAllWritersShareTheSamePersistentNonblockingDestinationLock(): void
    {
        putenv('MILPA_TRIAL=1');
        $handle = fopen($this->lock, 'x+b');
        self::assertTrue(flock($handle, LOCK_EX));
        $ino = fstat($handle)['ino'];
        try {
            foreach (self::WRITERS as $writer) {
                $result = $this->write($writer, ['class' => 'Services\\Sample']);
                $this->assertRefused($result);
                self::assertStringContainsString('busy', $result['error'], $writer);
            }
        } finally {
            fclose($handle);
        }
        self::assertTrue($this->write('direct')['ok']);
        self::assertSame($ino, fileinode($this->lock));
        self::assertSame(str_replace('Wrong', 'Amended', self::BODY), file_get_contents($this->part));
        self::assertSame(self::LIVE, file_get_contents($this->file));
    }

    public function testDirectAmendmentAlsoRequiresTheInnerLockAndTheSelectedPlugin(): void
    {
        $handle = fopen($this->part, 'rb');
        self::assertTrue(flock($handle, LOCK_EX));
        try {
            $result = $this->write('direct');
            self::assertStringContainsString('busy', $result['error']);
            $this->assertRefused($result);
        } finally {
            fclose($handle);
        }
        $this->assertRefused($this->write('direct', ['plugin' => 'Other']));
        $this->assertRefused($this->write('direct', ['expected_sha256' => hash('sha256', 'wrong')]));
        $args = ['edits' => [['find' => 'Wrong', 'replace' => 'New']], 'expected_sha256' => hash('sha256', self::BODY)];
        foreach ([$this->root . '/src/Plugins/Demo/../Demo/Services/Sample.php', $this->file . "\0", $this->file . '.milpa-part'] as $path) {
            $this->assertRefused(StagingAmendment::apply($this->root, $path, $args));
        }
        self::assertTrue(StagingAmendment::apply($this->root, $this->file, $args)['ok']);
    }

    public function testRedirectedPluginRootCannotBeSearchedOrWritten(): void
    {
        $plugin = $this->root . '/src/Plugins/Demo';
        rename($plugin, $this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $plugin);
        putenv('MILPA_TRIAL=1');
        self::assertNull(ImplementHandler::scaffold($this->root, 'Demo', 'Sample'));
        foreach (self::WRITERS as $writer) {
            $this->assertRefused($this->write($writer));
        }
    }

    public function testEditingLeavesStagingUnconsumedAndSyntaxFailureKeepsTheAssembly(): void
    {
        $inode = fileinode($this->part);
        $edit = $this->write('edit');
        self::assertTrue($edit['ok'], $edit['error'] ?? '');
        self::assertArrayNotHasKey('staging_cleanup', $edit);
        self::assertSame(str_replace('old', 'new', self::LIVE), file_get_contents($this->file));
        self::assertSame($inode, fileinode($this->part));
        self::assertSame(self::BODY, file_get_contents($this->part));
        file_put_contents($this->file, self::LIVE);
        putenv('MILPA_TRIAL=1');
        $this->assertRefused($this->write('inline', ['content' => self::BODY . ' {']));
        self::assertSame($inode, fileinode($this->part));
    }

    /** @param array<string,mixed> $result */
    private function assertRefused(array $result): void
    {
        self::assertFalse($result['ok']);
        self::assertArrayNotHasKey('verified', $result);
        self::assertArrayNotHasKey('staging_cleanup', $result);
        self::assertSame(self::LIVE, file_get_contents($this->file));
        self::assertSame(self::BODY, file_get_contents($this->part));
    }
}
