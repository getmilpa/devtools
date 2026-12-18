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

use Milpa\DevTools\Operations\TestBaselineHandler;
use Milpa\DevTools\Operations\TestHandler;
use Milpa\DevTools\Support\ProcessRunner;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Test\TemporaryCache;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class PhpUnitEnvironmentTest extends TestCase
{
    private const PROVIDER = [
        'MILPA_AGENT_API_KEY', 'MILPA_AGENT_BASE_URL', 'MILPA_AGENT_MODEL', 'MILPA_AGENT_PROVIDER',
        'MILPA_AGENT_BASIC_AUTH', 'MILPA_AGENT_FUTURE_SETTING', 'OPENAI_API_KEY', 'ANTHROPIC_API_KEY',
        'GEMINI_API_KEY', 'OLLAMA_API_KEY',
    ];

    #[RunInSeparateProcess]
    public function testOnlyThePhpUnitChildrenLoseTheLiveProvider(): void
    {
        foreach (self::PROVIDER as $name) {
            putenv($name . '=live-provider');
        }
        putenv('PHPUNIT_APP_FIXTURE=keep');
        putenv('MILPA_AGENTLESS=unrelated');
        $root = TemporaryCache::create();
        try {
            mkdir($root . '/vendor/bin', 0700, true);
            file_put_contents($root . '/vendor/bin/phpunit', self::probe());
            $roots = new RootResolver($root);
            $baseline = new TestBaselineHandler($roots, baselines: $root . '/snapshots');
            $runs = [(new TestHandler($roots))->handle([]), $baseline->handleBaseline([]), $baseline->handleDelta([])];

            foreach ($runs as $run) {
                self::assertTrue($run['ok'], $run['error'] ?? '');
                $child = json_decode($run['output'], true, 512, \JSON_THROW_ON_ERROR);
                self::assertSame([], array_values(array_intersect(self::PROVIDER, $child['keys'])));
                self::assertSame(['keep', 'unrelated'], $child['fixtures']);
                self::assertSame([getenv('PATH'), getenv('HOME'), getenv('PHP_INI_SCAN_DIR')], $child['runtime']);
                self::assertStringNotContainsString('live-provider', $run['command']);
            }
            foreach (self::PROVIDER as $name) {
                self::assertSame('live-provider', getenv($name));
            }
            $other = (new ProcessRunner())->run([\PHP_BINARY, '-r', 'echo getenv("MILPA_AGENT_MODEL");'], $root, 10);
            self::assertSame('live-provider', $other['output']);
        } finally {
            TemporaryCache::remove($root);
        }
    }

    private static function probe(): string
    {
        return <<<'PHP'
            <?php
            $junit = array_search('--log-junit', $argv, true);
            if ($junit !== false) {
                file_put_contents($argv[$junit + 1], '<testsuite><testcase class="Probe" name="env"/></testsuite>');
            }
            echo json_encode([
                'keys' => array_keys(getenv()),
                'fixtures' => [getenv('PHPUNIT_APP_FIXTURE'), getenv('MILPA_AGENTLESS')],
                'runtime' => [getenv('PATH'), getenv('HOME'), getenv('PHP_INI_SCAN_DIR')],
            ], JSON_THROW_ON_ERROR);
            PHP;
    }
}
