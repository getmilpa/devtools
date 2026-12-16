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

namespace Milpa\DevTools\Tests\Support;

use Milpa\DevTools\Make\Support\GeneratorSupport;
use Milpa\DevTools\Operations\StubsPublishHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Support\SecretFiles;
use PHPUnit\Framework\TestCase;

final class WaveDSecurityAndSupportTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-waved-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src', 0o700, true);
        mkdir($this->root . '/var/passkey', 0o700, true);
        mkdir($this->root . '/storage', 0o700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testSecretFilesRefusesHardlinksToBearerAndAuthorityStores(): void
    {
        $passkey = $this->root . '/var/passkey/sessions.json';
        $confirm = $this->root . '/storage/confirm-tokens.json';
        $tokens = $this->root . '/storage/tokens.json';
        file_put_contents($passkey, '{"sid":"secret"}');
        file_put_contents($confirm, '{"tok":"secret"}');
        file_put_contents($tokens, '{"hash":"abc"}');

        $linkPasskey = $this->root . '/src/innocent_a.php';
        $linkConfirm = $this->root . '/src/innocent_b.php';
        $linkTokens = $this->root . '/src/innocent_c.php';
        link($passkey, $linkPasskey);
        link($confirm, $linkConfirm);
        link($tokens, $linkTokens);

        $normal = $this->root . '/src/Normal.php';
        file_put_contents($normal, "<?php\n");

        self::assertTrue(SecretFiles::holds($linkPasskey, $this->root));
        self::assertTrue(SecretFiles::holds($linkConfirm, $this->root));
        self::assertTrue(SecretFiles::holds($linkTokens, $this->root));
        self::assertFalse(SecretFiles::holds($normal, $this->root));
    }

    public function testGeneratorSupportEscapesSingleQuotesWithoutManglingDoubleQuotes(): void
    {
        self::assertSame('say "hi" & don\\\'t break\\\\', GeneratorSupport::singleQuoted('say "hi" & don\'t break\\'));
        self::assertSame("'a', 'b\\'c', '\"d\"'", GeneratorSupport::quotedList(['a', "b'c", '"d"']));
        self::assertSame('ship-widget', GeneratorSupport::kebab('ShipWidget'));
        self::assertSame('ship_widget', GeneratorSupport::snake('ShipWidget'));
        self::assertStringContainsString("'/var/items.json'", GeneratorSupport::storageLookupSnippet('items'));
    }

    public function testStubsPublishFiltersByRuntimeFlavor(): void
    {
        $handler = new StubsPublishHandler(new RootResolver($this->root));
        $result = $handler->handle(['flavor' => 'runtime']);
        self::assertTrue($result['ok']);
        self::assertNotEmpty($result['published']);
        foreach ($result['published'] as $name) {
            self::assertStringEndsWith('.runtime.php.stub', $name);
            self::assertFalse(str_starts_with($name, 'tool'));
        }
    }
}
