<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Make;

use PHPUnit\Framework\TestCase;
use Milpa\DevTools\Make\StubRenderer;

final class StubRendererTest extends TestCase
{
    private string $stub;

    protected function setUp(): void
    {
        $this->stub = sys_get_temp_dir() . '/milpa-stub-' . uniqid() . '.stub';
        file_put_contents($this->stub, "class {{class}} extends {{base}} {}\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->stub);
    }

    public function testReplacesPlaceholders(): void
    {
        $out = (new StubRenderer())->render($this->stub, ['class' => 'Post', 'base' => 'BaseController']);

        $this->assertSame("class Post extends BaseController {}\n", $out);
    }

    public function testUnreplacedPlaceholderThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unreplaced placeholder {{base}}');
        (new StubRenderer())->render($this->stub, ['class' => 'Post']);
    }

    /** What somebody wrote is not a template: braces in a value stay as they are, known to the stub or not. */
    public function testAValueIsNotReadAsATemplate(): void
    {
        $out = (new StubRenderer())->render($this->stub, ['class' => '{{base}}{{currency}}', 'base' => '{{class}}']);

        $this->assertSame("class {{base}}{{currency}} extends {{class}} {}\n", $out);
    }
}
