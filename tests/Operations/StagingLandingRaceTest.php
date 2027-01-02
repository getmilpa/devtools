<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\{ImplementHandler, ImplementStaging, LandingFile, VerifiedStagingLanding};
use Milpa\DevTools\Support\{ProcessRunner, RootResolver};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercise failures during judgment, at replacement and on both sides of unlink. */
final class StagingLandingRaceTest extends TestCase
{
    private const LIVE = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Demo;\nfinal class Sample { /* old */ }\n";
    private const FINAL = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Demo;\nfinal class Sample {}\n";
    private const FINISH = ['plugin' => 'Demo', 'class' => 'Sample', 'mode' => 'finish'];
    private string $root;
    private string $file;
    private string $part;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/milpa-landing-race-' . bin2hex(random_bytes(6));
        $this->file = $this->root . '/src/Plugins/Demo/Sample.php';
        $this->part = $this->file . '.milpa-part';
        mkdir(dirname($this->file), 0o700, true);
        file_put_contents($this->file, self::LIVE);
        file_put_contents($this->part, self::FINAL);
        chmod($this->file, 0o640);
        chmod($this->part, 0o600);
    }

    protected function tearDown(): void
    {
        $lock = realpath(sys_get_temp_dir()) . '/milpa-implement-' . hash('sha256', $this->file) . '.lock';
        if (is_file($lock)) {
            unlink($lock);
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string,array{string,string,bool}> */
    public static function changes(): iterable
    {
        foreach (['live', 'staging'] as $subject) {
            foreach (['bytes', 'inode', 'mode', 'hardlink', 'symlink', 'absent'] as $kind) {
                foreach ([false, true] as $red) {
                    yield "$subject $kind " . ($red ? 'red' : 'green') => [$subject, $kind, $red];
                }
            }
        }
    }

    /** The analyzer subprocess simulates a non-cooperating writer. Changing only the inode must be observable. */
    #[DataProvider('changes')]
    public function testNoJudgeCanCertifyOrOverwriteAForeignFile(string $subject, string $kind, bool $red): void
    {
        $file = $subject === 'live' ? $this->file : $this->part;
        $mutation = $subject === 'live' ? '$p = $file;' : '$p = $part;';
        $mutation .= match ($kind) {
            'bytes' => 'file_put_contents($p, "foreign");',
            'inode' => 'copy($p, $p . ".peer"); chmod($p . ".peer", fileperms($p) & 0777); rename($p . ".peer", $p);',
            'mode' => 'chmod($p, 0644);',
            'hardlink' => 'link($p, $p . ".peer");',
            'symlink' => 'rename($p, $p . ".peer"); symlink($p . ".peer", $p);',
            'absent' => 'unlink($p);',
        };
        $mutation .= 'clearstatcache(); if (file_exists($p)) file_put_contents(__DIR__ . "/identity", lstat($p)["ino"]);';
        $result = $this->analyze($mutation, $red);
        $this->assertNotVerified($result);
        if ($kind === 'absent') {
            self::assertFileDoesNotExist($file);
        } else {
            self::assertSame(file_get_contents($this->root . '/identity'), (string) lstat($file)['ino']);
            self::assertSame($kind === 'bytes' ? 'foreign' : self::FINAL, file_get_contents($file));
        }
        if ($subject === 'live') {
            self::assertTrue($result['restoration_incomplete']);
            self::assertSame(self::FINAL, file_get_contents($this->part));
        } else {
            self::assertArrayNotHasKey('restoration_incomplete', $result);
            self::assertSame(self::LIVE, file_get_contents($this->file));
            self::assertSame(0o640, fileperms($this->file) & 0o777);
        }
    }

    public function testEvenIdenticalPhpMustSurviveTheJudge(): void
    {
        file_put_contents($this->file, self::FINAL);
        $result = $this->analyze('file_put_contents($file, "peer");');
        $this->assertNotVerified($result);
        self::assertTrue($result['restoration_incomplete']);
        self::assertSame('peer', file_get_contents($this->file));
        self::assertSame(self::FINAL, file_get_contents($this->part));
    }

    public function testAnUnexpectedNewSiblingIsPreservedAndCannotReceiveCredit(): void
    {
        unlink($this->part);
        $result = $this->analyze('file_put_contents($part, "new");', false, ['plugin' => 'Demo', 'class' => 'Sample', 'content' => self::FINAL]);
        $this->assertNotVerified($result);
        self::assertSame('new', file_get_contents($this->part));
        self::assertSame(self::LIVE, file_get_contents($this->file));
    }

    public function testDestinationLockSpansTheJudgeAndRefusesAnIndependentWriter(): void
    {
        $body = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';' . <<<'PHP'
            $handler = new Milpa\DevTools\Operations\ImplementHandler(new Milpa\DevTools\Support\RootResolver(__DIR__));
            $result = $handler->handle(['plugin' => 'Demo', 'class' => 'Sample', 'mode' => 'start', 'content' => 'foreign']);
            file_put_contents(__DIR__ . '/attempt', json_encode($result, JSON_THROW_ON_ERROR));
            PHP;
        $result = $this->analyze($body);
        $contender = json_decode(file_get_contents($this->root . '/attempt'), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($contender['ok']);
        self::assertStringContainsString('busy', $contender['error']);
        self::assertTrue($result['ok'], $result['error'] ?? '');
        self::assertFileDoesNotExist($this->part);
        self::assertSame(self::FINAL, file_get_contents($this->file));
    }

    public function testTheLastCheckPrecedesRenameEvenWhenTheCompetitorHasTheSameBytes(): void
    {
        $before = LandingFile::read($this->part);
        self::assertNotNull($before);
        $checks = 0;
        $current = function () use ($before, &$checks): bool {
            if (++$checks === 2) {
                copy($this->part, $this->part . '.other');
                chmod($this->part . '.other', 0o600);
                rename($this->part . '.other', $this->part);
            }
            return $before->current($this->part);
        };
        self::assertNull(LandingFile::replace($this->part, 'not mine', 0o600, $current));
        self::assertSame(2, $checks);
        self::assertSame(self::FINAL, file_get_contents($this->part));
        self::assertSame([], glob(dirname($this->file) . '/.milpa-land-*'));
    }

    /** @return iterable<string,array{string}> */
    public static function cleanupFaults(): iterable
    {
        foreach (['false', 'warning', 'pretend', 'reappear', 'lost-php', 'lock-replaced'] as $fault) {
            yield $fault => [$fault];
        }
    }

    /** A process-local filesystem seam exercises warning, false, and a true result with no deletion. */
    #[DataProvider('cleanupFaults')]
    public function testCleanupIsCheckedAndRollbackNeverOverwritesTheWinner(string $fault): void
    {
        $result = $this->child(<<<'PHP'
            namespace Milpa\DevTools\Operations;
            function unlink(string $path): bool {
                if (!str_ends_with($path, '.milpa-part')) {
                    return \unlink($path);
                }
                $file = substr($path, 0, -strlen('.milpa-part'));
                switch ($GLOBALS['argv'][3]) {
                    case 'false': return false;
                    case 'warning': return \unlink($path . '.missing');
                    case 'pretend': return true;
                    case 'reappear':
                        \unlink($path);
                        file_put_contents($path, 'new sibling');
                        return true;
                    case 'lost-php':
                        \unlink($path);
                        file_put_contents($file, 'external PHP');
                        return true;
                    case 'lock-replaced':
                        $lock = realpath(sys_get_temp_dir()) . '/milpa-implement-' . hash('sha256', $file) . '.lock';
                        \unlink($lock);
                        touch($lock);
                        return false;
                }
                throw new \LogicException('unknown fixture');
            }
            PHP, $fault);
        $this->assertNotVerified($result);
        self::assertSame($fault === 'reappear' ? 'new sibling' : self::FINAL, file_get_contents($this->part));
        self::assertSame([], glob(dirname($this->file) . '/.milpa-land-*'));
        if ($fault === 'lost-php' || $fault === 'lock-replaced') {
            self::assertTrue($result['restoration_incomplete']);
            self::assertSame($fault === 'lost-php' ? 'external PHP' : self::FINAL, file_get_contents($this->file));
            self::assertSame(0o600, fileperms($this->part) & 0o777);
            self::assertSame(1, lstat($this->part)['nlink']);
        } else {
            self::assertArrayNotHasKey('restoration_incomplete', $result);
            self::assertSame(self::LIVE, file_get_contents($this->file));
            self::assertSame(0o640, fileperms($this->file) & 0o777);
        }
    }

    #[DataProvider('cleanupFaults')]
    public function testDiscardFailsClosedWhenUnlinkFailsOrDestinationChanges(string $fault): void
    {
        $result = $this->child(<<<'PHP'
            namespace Milpa\DevTools\Operations;
            function unlink(string $path): bool {
                if (!str_ends_with($path, '.milpa-part')) {
                    return \unlink($path);
                }
                $file = substr($path, 0, -strlen('.milpa-part'));
                switch ($GLOBALS['argv'][3]) {
                    case 'false': return false;
                    case 'warning': return \unlink($path . '.missing');
                    case 'pretend': return true;
                    case 'reappear':
                        \unlink($path);
                        file_put_contents($path, 'new sibling');
                        return true;
                    case 'lost-php':
                        \unlink($path);
                        file_put_contents($file, 'external PHP');
                        return true;
                    case 'lock-replaced':
                        $lock = realpath(sys_get_temp_dir()) . '/milpa-implement-' . hash('sha256', $file) . '.lock';
                        \unlink($lock);
                        touch($lock);
                        return false;
                }
                throw new \LogicException('unknown fixture');
            }
            PHP, $fault, null, 'discard');
        $this->assertNotVerified($result);
        self::assertSame($fault === 'reappear' ? 'new sibling' : self::FINAL, file_get_contents($this->part));
        self::assertSame([], glob(dirname($this->file) . '/.milpa-land-*'));
        if ($fault === 'lost-php') {
            self::assertSame('destination changed during staging cleanup', $result['error']);
            self::assertTrue($result['restoration_incomplete']);
            self::assertSame('external PHP', file_get_contents($this->file));
            self::assertSame(0o600, fileperms($this->part) & 0o777);
            self::assertSame(1, lstat($this->part)['nlink']);
        } elseif ($fault === 'lock-replaced') {
            self::assertStringContainsString('could not discard staging', $result['error']);
            self::assertTrue($result['restoration_incomplete']);
            self::assertSame(self::LIVE, file_get_contents($this->file));
            self::assertSame(0o640, fileperms($this->file) & 0o777);
        } else {
            self::assertStringContainsString('could not discard staging', $result['error']);
            self::assertArrayNotHasKey('restoration_incomplete', $result);
            self::assertSame(self::LIVE, file_get_contents($this->file));
            self::assertSame(0o640, fileperms($this->file) & 0o777);
        }
    }

    /** During cleanup recovery, the unlinked staging sibling is restored before live PHP is rolled back. */
    public function testRecoveryRestoresStagingBeforeRollingBackLivePhp(): void
    {
        $eventsFile = $this->root . '/recovery-order.json';
        $result = $this->child(<<<'PHP'
            namespace Milpa\DevTools\Operations;
            $GLOBALS['milpa_events'] = [];
            $GLOBALS['milpa_part_exists_calls'] = 0;
            function file_exists(string $path): bool {
                if (str_ends_with($path, '.milpa-part')) {
                    if (++$GLOBALS['milpa_part_exists_calls'] === 2) {
                        return true;
                    }
                }
                return \file_exists($path);
            }
            function link(string $target, string $link): bool {
                if (str_ends_with($link, '.milpa-part')) {
                    $GLOBALS['milpa_events'][] = 'recover-staging';
                }
                return \link($target, $link);
            }
            function rename(string $from, string $to): bool {
                if (str_ends_with($to, '.php') && \file_get_contents($from) !== null && str_contains((string) \file_get_contents($from), '/* old */')) {
                    $GLOBALS['milpa_events'][] = 'restore-live';
                }
                return \rename($from, $to);
            }
            register_shutdown_function(static function () use ($argv): void {
                \file_put_contents($argv[2] . '/recovery-order.json', json_encode($GLOBALS['milpa_events'], JSON_THROW_ON_ERROR));
            });
            PHP, 'order', null, 'finish');
        $this->assertNotVerified($result);
        self::assertSame('destination changed during staging cleanup', $result['error']);
        self::assertArrayNotHasKey('restoration_incomplete', $result);
        self::assertSame(self::LIVE, file_get_contents($this->file));
        self::assertSame(self::FINAL, file_get_contents($this->part));
        self::assertSame(
            ['recover-staging', 'restore-live'],
            json_decode((string) file_get_contents($eventsFile), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /** Discard rechecks both live PHP and staging snapshots before unlinking anything. */
    public function testDiscardRefusesBeforeUnlinkingIfLiveOrStagingChangesAfterSnapshot(): void
    {
        $target = ImplementStaging::forFile($this->root, $this->file, 'Demo');
        self::assertInstanceOf(ImplementStaging::class, $target);

        // 1. Staging replaced with a symlink after snapshot -> refused before unlink, symlink untouched.
        $outside = $this->root . '/outside-target';
        file_put_contents($outside, 'keep');
        $stagingChanged = VerifiedStagingLanding::run($target, 'discard', [], function (VerifiedStagingLanding $step) use ($target, $outside): array {
            unlink($this->part);
            symlink($outside, $this->part);
            return $target->discard($step);
        });
        $this->assertNotVerified($stagingChanged);
        self::assertStringContainsString('could not discard staging', $stagingChanged['error']);
        self::assertArrayNotHasKey('restoration_incomplete', $stagingChanged);
        self::assertTrue(is_link($this->part));
        self::assertSame('keep', file_get_contents($outside));
        self::assertSame(self::LIVE, file_get_contents($this->file));

        // Restore regular staging for case 2.
        unlink($this->part);
        file_put_contents($this->part, self::FINAL);
        chmod($this->part, 0o600);
        $partInode = fileinode($this->part);

        // 2. Live PHP modified after snapshot -> refused before unlink, original staging inode preserved.
        $liveChanged = VerifiedStagingLanding::run($target, 'discard', [], function (VerifiedStagingLanding $step) use ($target): array {
            file_put_contents($this->file, 'external PHP');
            return $target->discard($step);
        });
        $this->assertNotVerified($liveChanged);
        self::assertStringContainsString('could not discard staging', $liveChanged['error']);
        self::assertTrue($liveChanged['restoration_incomplete']);
        self::assertSame('external PHP', file_get_contents($this->file));
        self::assertFileExists($this->part);
        self::assertSame($partInode, fileinode($this->part));
        self::assertSame(self::FINAL, file_get_contents($this->part));
    }

    public function testTemporaryDirectoryInsideEitherPluginTreeIsRefused(): void
    {
        foreach (['src', 'tests'] as $tree) {
            $temporary = $this->root . '/' . $tree . '/Plugins/Demo/scratch';
            mkdir($temporary, 0o700, true);
            $result = $this->child('', '', $temporary);
            $this->assertNotVerified($result);
            self::assertStringContainsString('outside', $result['error']);
            self::assertSame([], glob($temporary . '/*'));
            self::assertSame(self::LIVE, file_get_contents($this->file));
            self::assertSame(self::FINAL, file_get_contents($this->part));
        }
    }

    /** Keep the namespace-local unlink override in one child process, never in the PHPUnit runtime.
     * @return array<string,mixed>
     */
    private function child(string $setup, string $fault, ?string $temporary = null, string $mode = 'finish'): array
    {
        $code = $setup . <<<'PHP'

            require $argv[1];
            $handler = new \Milpa\DevTools\Operations\ImplementHandler(new \Milpa\DevTools\Support\RootResolver($argv[2]));
            echo json_encode($handler->handle(['plugin' => 'Demo', 'class' => 'Sample', 'mode' => $argv[4]]), JSON_THROW_ON_ERROR);
            PHP;
        $run = (new ProcessRunner())->run([
            PHP_BINARY, '-d', 'sys_temp_dir=' . ($temporary ?? sys_get_temp_dir()), '-r', $code,
            dirname(__DIR__, 2) . '/vendor/autoload.php', $this->root, $fault, $mode,
        ], $this->root, 15);
        self::assertSame(0, $run['exit'], $run['output']);
        return json_decode($run['output'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function analyze(string $mutation, bool $red = false, array $input = self::FINISH): array
    {
        $script = $this->root . '/analyze.php';
        file_put_contents($script, '<?php $file = $argv[1]; $part = $file . ".milpa-part"; ' . $mutation . "\nexit(" . (int) $red . ');');
        return (new ImplementHandler(new RootResolver($this->root), escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)))->handle($input);
    }

    /** @param array<string,mixed> $result */
    private function assertNotVerified(array $result): void
    {
        self::assertFalse($result['ok']);
        self::assertArrayNotHasKey('verified', $result);
        self::assertArrayNotHasKey('staging_cleanup', $result);
        self::assertArrayNotHasKey('diagnostic', $result);
    }
}
