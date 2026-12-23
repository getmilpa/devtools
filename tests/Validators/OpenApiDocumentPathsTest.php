<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Validators;

use Milpa\DevTools\Validators\OpenApiDocumentPaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * OpenAPI parity relies on a complete and bounded list of HTTP operations.
 *
 * @guards supported versions, metadata, nested schema references and server precedence
 *
 * @refuses unknown methods, direct references, malformed paths and excessive expansions
 *
 * @subject-in milpa/devtools
 */
final class OpenApiDocumentPathsTest extends TestCase
{
    #[DataProvider('invalidPaths')]
    public function testUnsupportedOperationsNeverReturnPartialSuccess(string $document, string $reason): void
    {
        $result = OpenApiDocumentPaths::extract($document);
        self::assertArrayNotHasKey('routes', $result);
        self::assertStringContainsString($reason, $result['error'] ?? '');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidPaths(): iterable
    {
        yield '3.2 methods' => [
            '{"openapi":"3.2.0","paths":{"/ok":{"get":{},"query":{},"additionalOperations":{"COPY":{}}}}}',
            '3.0.x and 3.1.x',
        ];
        yield 'version needs a patch' => ['{"openapi":"3.1","paths":{"/ok":{"get":{}}}}', '3.0.x and 3.1.x'];
        yield 'trailing newline' => ['{"openapi":"3.1.0\n","paths":{"/ok":{"get":{}}}}', '3.0.x and 3.1.x'];
        yield 'a path reference' => ['{"openapi":"3.0.3","paths":{"/ok":{"get":{},"$ref":null}}}', '$ref'];
        yield 'an operation reference' => [
            '{"openapi":"3.1.0","paths":{"/ok":{"get":{},"post":{"$ref":"#/components/Example"}}}}', '$ref',
        ];
        yield 'reference with siblings' => [
            '{"openapi":"3.1.1","paths":{"/ok":{"get":{"summary":"example","$ref":null}}}}', '$ref',
        ];
        foreach (['query', 'additionalOperations', '200', 'copy', 'Get'] as $field) {
            yield 'unknown key ' . $field => [
                '{"openapi":"3.1.0","paths":{"/ok":{"get":{},"' . $field . '":{}}}}', $field,
            ];
        }
        yield 'malformed path' => ['{"openapi":"3.1.0","paths":{"/ok\n":{"get":{}}}}', 'leading-slash'];
        yield 'bad metadata' => ['{"openapi":"3.1.0","paths":{"/ok":{"get":{},"parameters":[1]}}}', 'parameters'];
        yield 'bad server' => ['{"openapi":"3.0.3","servers":[null],"paths":{"/ok":{"get":{}}}}', 'server'];
        yield 'invalid URL' => ['{"openapi":"3.0.3","servers":[{"url":"http://"}],"paths":{"/ok":{"get":{}}}}', 'URL'];
        yield 'malformed variable' => ['{"openapi":"3.0.3","servers":[{"url":"/{v"}],"paths":{"/ok":{"get":{}}}}', 'unresolved'];
    }

    public function testMetadataAndReferencesInsideAnOperationAreNotOperations(): void
    {
        $result = OpenApiDocumentPaths::extract(<<<'JSON'
            {
              "openapi": "3.1.1",
              "servers": [{"url": "https://example.test/api/"}, {"url": "/api"}],
              "paths": {
                "x-note": true,
                "/": {
                  "summary": "Home",
                  "description": "Root of the service",
                  "parameters": [{"$ref": "#/components/parameters/Locale"}],
                  "x-settings": {"copy": true},
                  "get": {
                    "responses": {"200": {"content": {"application/json": {"schema": {"$ref": "#/components/schemas/Home"}}}}}
                  },
                  "trace": {"servers": []}
                }
              }
            }
            JSON);

        self::assertSame(['routes' => [
            ['method' => 'GET', 'path' => '/api'],
            ['method' => 'TRACE', 'path' => '/'],
        ]], $result);
    }

    public function testServerExpansionStopsAtTheCandidateLimitBeforeDeduplication(): void
    {
        $targets = array_map(static fn (int $i): array => ['url' => '/v' . $i], range(1, 64));
        $paths = array_fill_keys(array_map(static fn (int $i): string => '/p' . $i, range(1, 64)), ['get' => new \stdClass()]);
        $doc = ['openapi' => '3.0.3', 'servers' => $targets, 'paths' => $paths];
        $limit = OpenApiDocumentPaths::extract(json_encode($doc, JSON_THROW_ON_ERROR));
        self::assertCount(4096, $limit['routes'] ?? []);
        $doc['servers'][] = $targets[0];
        $over = OpenApiDocumentPaths::extract(json_encode($doc, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('routes', $over);
        self::assertStringContainsString('4096 routes', $over['error'] ?? '');
    }

    public function testTheExpandedPathByteBudgetAlsoAppliesToLongPrefixes(): void
    {
        $paths = array_fill_keys(array_map(static fn (int $i): string => '/p' . $i, range(1, 128)), ['get' => new \stdClass()]);
        $spec = ['openapi' => '3.0.3', 'servers' => [['url' => '/' . str_repeat('v', 65536)]], 'paths' => $paths];
        $result = OpenApiDocumentPaths::extract(json_encode($spec, JSON_THROW_ON_ERROR));

        self::assertArrayNotHasKey('routes', $result);
        self::assertStringContainsString('path bytes', $result['error'] ?? '');
    }

    public function testServerAndVariableLimitsApplyBeforeBuildingTheProduct(): void
    {
        $base = ['openapi' => '3.1.0', 'paths' => ['/ok' => ['get' => new \stdClass()]]];
        $servers = array_fill(0, 4097, ['url' => '/same']);
        $tooMany = OpenApiDocumentPaths::extract(json_encode(['servers' => $servers] + $base, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('4096 routes', $tooMany['error'] ?? '');

        $server = ['url' => str_repeat('/{v}', 129), 'variables' => ['v' => ['default' => str_repeat('a', 65536)]]];
        $tooLong = OpenApiDocumentPaths::extract(json_encode(['servers' => [$server]] + $base, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('expansion limit', $tooLong['error'] ?? '');
    }
}
