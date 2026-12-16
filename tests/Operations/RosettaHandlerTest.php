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

use Milpa\DevTools\Operations\DiscoverHandler;
use Milpa\DevTools\Operations\RosettaHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

final class RosettaHandlerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-rosetta-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/vendor/composer', 0o775, true);
        mkdir($this->root . '/vendor/milpa/data', 0o775, true);
        file_put_contents(
            $this->root . '/vendor/composer/installed.json',
            (string) json_encode([
                'packages' => [
                    [
                        'name' => 'milpa/data',
                        'version' => 'v0.6.0',
                        'type' => 'milpa-capability',
                        'install-path' => '../milpa/data',
                        'extra' => [
                            'milpa' => [
                                'capability' => [
                                    'id' => 'data',
                                    'title' => 'Data repositories and schema diff',
                                    'provides' => ['data.repository'],
                                    'unlocks' => ['RepositoryInterface'],
                                ],
                            ],
                        ],
                    ],
                ],
            ], JSON_PRETTY_PRINT),
        );
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->root);
    }

    public function testListsAllTwelveTopicsForLaravelAndSymfonyWithLiveCapabilityStatus(): void
    {
        $handler = new RosettaHandler(new RootResolver($this->root));

        $laravel = $handler->handle([]);
        self::assertTrue($laravel['ok']);
        self::assertSame('laravel', $laravel['from']);
        self::assertNull($laravel['topic']);
        self::assertSame(12, $laravel['total']);
        self::assertCount(12, $laravel['entries']);
        self::assertNotEmpty($laravel['missing_capabilities']);

        $dataEntry = $handler->handle(['from' => 'symfony', 'topic' => 'data']);
        self::assertTrue($dataEntry['ok']);
        self::assertSame('symfony', $dataEntry['from']);
        self::assertSame('data', $dataEntry['topic']);
        self::assertCount(1, $dataEntry['entries']);
        self::assertStringContainsString('Doctrine', $dataEntry['entries'][0]['from']);

        // Installed package milpa/data reports installed=true; uninstalled milpa/sql and milpa/filtered-queries suggest real enable commands.
        $caps = $dataEntry['entries'][0]['capabilities'];
        self::assertTrue($caps[0]['installed']);
        self::assertSame('milpa/data', $caps[0]['package']);
        self::assertSame('persistence', $caps[0]['capability']);
        self::assertFalse($caps[1]['installed']);
        self::assertSame('php bin/coa capabilities:enable sql --sign', $caps[1]['enable']);
        self::assertFalse($caps[2]['installed']);
        self::assertSame('php bin/coa capabilities:enable filtered-queries --sign', $caps[2]['enable']);
    }

    public function testEveryRecommendedCapabilityResolvesToARealPublishedOptInAndCoreLibrariesAreNotEnableable(): void
    {
        $knownCapabilityIds = [
            'milpa/admin' => 'admin',
            'milpa/agent' => 'agent',
            'milpa/agent-workspace' => 'agent-workspace',
            'milpa/ai-gateway' => 'agent-runs',
            'milpa/auth' => 'identity',
            'milpa/cache-config' => 'cache-config',
            'milpa/data' => 'persistence',
            'milpa/devtools' => 'devtools',
            'milpa/filtered-queries' => 'filtered-queries',
            'milpa/forms' => 'forms',
            'milpa/jobs' => 'jobs',
            'milpa/mcp-server' => 'mcp',
            'milpa/openapi' => 'openapi',
            'milpa/phpstan-rules' => 'phpstan-rules',
            'milpa/psr14-bridge' => 'psr14-bridge',
            'milpa/request-scope' => 'request-scope',
            'milpa/roadrunner' => 'roadrunner',
            'milpa/sql' => 'sql',
            'milpa/state-machine' => 'state-machine',
            'milpa/telemetry' => 'telemetry',
            'milpa/testing' => 'testing',
            'milpa/web-search' => 'web-search',
            'milpa/web-security' => 'web-security',
        ];

        $handler = new RosettaHandler(new RootResolver($this->root));
        $report = $handler->handle(['from' => 'laravel']);
        self::assertTrue($report['ok']);

        foreach ($report['missing_capabilities'] as $missing) {
            self::assertArrayHasKey(
                $missing['package'],
                $knownCapabilityIds,
                "Rosetta recommended non-capability package {$missing['package']}",
            );
            self::assertSame(
                $knownCapabilityIds[$missing['package']],
                $missing['capability'],
                "Rosetta capability ID mismatch for {$missing['package']}",
            );
        }

        // Core libraries (like milpa/http) never appear in missing_capabilities.
        $missingPackages = array_column($report['missing_capabilities'], 'package');
        self::assertNotContains('milpa/http', $missingPackages);
        self::assertNotContains('milpa/command', $missingPackages);
        self::assertNotContains('milpa/console', $missingPackages);

        // No nonexistent ghost package names survive anywhere in TOPICS or SYNONYMS.
        $serialized = (string) json_encode([RosettaHandler::TOPICS, RosettaHandler::SYNONYMS]);
        foreach (['milpa/rbac', 'milpa/queue', 'milpa/scheduler', 'milpa/rate-limit'] as $ghost) {
            self::assertStringNotContainsString($ghost, $serialized);
        }
    }

    public function testResolvesFamiliarFrameworkSynonymsAsTopicAndRefusesUnknownInputs(): void
    {
        $handler = new RosettaHandler(new RootResolver($this->root));

        $viaSynonym = $handler->handle(['topic' => 'FormRequest']);
        self::assertTrue($viaSynonym['ok']);
        self::assertSame('validation', $viaSynonym['topic']);
        self::assertStringContainsString('#[Length', $viaSynonym['entries'][0]['milpa']);

        $badFramework = $handler->handle(['from' => 'rails']);
        self::assertFalse($badFramework['ok']);
        self::assertStringContainsString('laravel, symfony', (string) $badFramework['error']);

        $badTopic = $handler->handle(['topic' => 'unknown-topic']);
        self::assertFalse($badTopic['ok']);
        self::assertStringContainsString('validation', (string) $badTopic['error']);
    }

    public function testDiscoverMatchesLaravelAndSymfonySynonymsWithoutAlteringOrdinaryQueries(): void
    {
        $discover = new DiscoverHandler(new RootResolver($this->root));

        $eloquent = $discover->handle(['query' => 'eloquent', 'kinds' => ['capability']]);
        self::assertTrue($eloquent['ok']);
        self::assertSame(['milpa/data'], array_column($eloquent['found'], 'identity'));
        self::assertArrayHasKey('rosetta', $eloquent);
        self::assertSame('data', $eloquent['rosetta']['topic']);
        self::assertSame(
            ['operation' => 'rosetta', 'arguments' => ['from' => 'laravel', 'topic' => 'data']],
            $eloquent['rosetta']['detail'],
        );

        // Executable pointer check: calling rosetta with the exact detail arguments succeeds.
        $rosetta = (new RosettaHandler(new RootResolver($this->root)))->handle($eloquent['rosetta']['detail']['arguments']);
        self::assertTrue($rosetta['ok']);
        self::assertSame('data', $rosetta['topic']);

        $doctrine = $discover->handle(['query' => 'Doctrine', 'kinds' => ['capability']]);
        self::assertSame(['milpa/data'], array_column($doctrine['found'], 'identity'));
        self::assertSame('symfony', $doctrine['rosetta']['from']);

        // Non-synonym query carries no `rosetta` key.
        $ordinary = $discover->handle(['query' => 'NothingMatchesHere', 'kinds' => ['capability']]);
        self::assertTrue($ordinary['ok']);
        self::assertArrayNotHasKey('rosetta', $ordinary);
    }
}
