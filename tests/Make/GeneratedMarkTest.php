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

namespace Milpa\DevTools\Tests\Make;

use Milpa\DevTools\Make\GeneratedMark;
use Milpa\DevTools\Make\WriteGuard;
use PHPUnit\Framework\TestCase;

/** A second run replaces what it generated, and never what somebody edited. */
final class GeneratedMarkTest extends TestCase
{
    private const string FILE = "<?php\n\n/**\n * @generated sha256:" . '0000000000000000000000000000000000000000000000000000000000000000' . "\n */\nfinal class A\n{\n}\n";

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/milpa-mark-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testAStampedFileIsIntactUntilOneByteOfItChanges(): void
    {
        $stamped = GeneratedMark::stamp(self::FILE);

        self::assertNotSame(self::FILE, $stamped);
        self::assertSame($stamped, GeneratedMark::stamp($stamped), 'stamping again changes nothing');
        self::assertTrue(GeneratedMark::intact($stamped));
        self::assertFalse(GeneratedMark::intact(self::FILE), 'the template itself carries no mark of its own');
        self::assertFalse(GeneratedMark::intact($stamped . "\n"));
        self::assertFalse(GeneratedMark::intact(str_replace('class A', 'class B', $stamped)));
        self::assertFalse(GeneratedMark::intact("<?php\nfinal class A {}\n"), 'a file without a mark is a person\'s');
    }

    public function testACheckoutWithOtherLineEndingsWasNotEditedByAnybody(): void
    {
        self::assertTrue(GeneratedMark::intact(str_replace("\n", "\r\n", GeneratedMark::stamp(self::FILE))));
    }

    public function testATextWithNoPlaceForAMarkComesBackAsItWas(): void
    {
        self::assertSame("<?php\n", GeneratedMark::stamp("<?php\n"));
    }

    public function testTheGuardLetsAGeneratedFileReplaceOnlyItsOwn(): void
    {
        $guard = new WriteGuard();
        $guard->assertWritable($this->path, force: false, generated: true);

        file_put_contents($this->path, GeneratedMark::stamp(self::FILE));
        $guard->assertWritable($this->path, force: false, generated: true);
        $this->assertRefused('already exists', fn () => $guard->assertWritable($this->path, force: false));

        file_put_contents($this->path, "\n", \FILE_APPEND);
        $this->assertRefused('somebody edited it', fn () => $guard->assertWritable($this->path, force: false, generated: true));
        $guard->assertWritable($this->path, force: true, generated: true);
    }

    private function assertRefused(string $why, \Closure $act): void
    {
        try {
            $act();
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($why, $e->getMessage());

            return;
        }
        self::fail("it was not refused: {$why}");
    }
}
