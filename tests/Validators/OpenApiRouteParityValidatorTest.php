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

use Milpa\DevTools\Operations\DevToolsOperations;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Operations\ValidateHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Validators\OpenApiRouteParityValidator;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * HTTP routes declared by the specification must be mounted in the booted house.
 *
 * @guards renamed parameters, servers at three levels, trace, extensions and legacy manifests
 *
 * @refuses missing routes, partial templates, unreadable specifications and malformed documents
 *
 * @subject-in milpa/devtools
 */
final class OpenApiRouteParityValidatorTest extends ValidationHouseTestCase
{
    public function testOpenApiRouteParityDetectsAllFiveMissingR1RoutesAndPassesOnceMounted(): void
    {
        $make = new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null, static fn (): array => []);
        self::assertTrue($make->handle(['what' => 'plugin', 'plugin' => 'Training', 'name' => 'Training', 'no_verify' => true])['ok']);
        $this->writeOpenApi('openapi.json', [
            '/organizations/{organization_id}/training' => ['post' => ['operationId' => 'training_start']],
            '/organizations/{organization_id}/training/expire' => ['post' => ['operationId' => 'training_expire']],
            '/organizations/{organization_id}/training/{session_id}' => ['get' => ['operationId' => 'training_show']],
            '/organizations/{organization_id}/training/{session_id}/complete' => ['post' => ['operationId' => 'training_complete']],
            '/organizations/{organization_id}/training/{session_id}/abandon' => ['post' => ['operationId' => 'training_abandon']],
        ]);

        // Pre-fix R1 state: only /, /design/* and /panel mounted.
        $missing = (new ValidateHandler(
            new RootResolver($this->root),
            static fn (): array => [
                'booted' => true,
                'reason' => null,
                'served' => [
                    ['method' => 'GET', 'path' => '/', 'name' => 'home'],
                    ['method' => 'GET', 'path' => '/panel', 'name' => 'panel_index'],
                ],
            ],
        ))->handle(['target' => 'Training', 'openapi' => 'openapi.json']);

        self::assertFalse($missing['ok']);
        self::assertFalse($missing['checks']['openapi_parity']['ok']);
        self::assertCount(5, $missing['checks']['openapi_parity']['findings']);
        self::assertStringContainsString('POST /organizations/{organization_id}/training is not mounted', $missing['checks']['openapi_parity']['findings'][0]);

        // Positive control: mount all 5 routes (even with different placeholder names like {orgId}/{id} and GET|HEAD).
        $mounted = (new ValidateHandler(
            new RootResolver($this->root),
            static fn (): array => [
                'booted' => true,
                'reason' => null,
                'served' => [
                    ['method' => 'POST', 'path' => '/organizations/{orgId}/training', 'name' => 't_start'],
                    ['method' => 'POST', 'path' => '/organizations/{orgId}/training/expire', 'name' => 't_expire'],
                    ['method' => 'GET|HEAD', 'path' => '/organizations/{orgId}/training/{id}', 'name' => 't_show'],
                    ['method' => 'POST', 'path' => '/organizations/{orgId}/training/{id}/complete', 'name' => 't_complete'],
                    ['method' => 'POST', 'path' => '/organizations/{orgId}/training/{id}/abandon', 'name' => 't_abandon'],
                ],
            ],
        ))->handle(['target' => 'Training', 'openapi' => 'openapi.json']);

        self::assertTrue($mounted['ok'], json_encode($mounted) ?: '');
        self::assertTrue($mounted['checks']['openapi_parity']['ok']);
        self::assertSame([], $mounted['checks']['openapi_parity']['findings']);
    }

    public function testOpenApiRouteParityHonorsServersExtensionsTraceAndRouterParameterGrammar(): void
    {
        $validator = new OpenApiRouteParityValidator();

        // Root servers[], path-item servers[], operation servers[], template variable default, x-* extension, and TRACE.
        file_put_contents($this->root . '/servers.json', json_encode([
            'openapi' => '3.1.0',
            'servers' => [['url' => 'https://api.example.com/{stage}/v1', 'variables' => ['stage' => ['default' => 'api']]]],
            'paths' => [
                'x-vendor-note' => 'ignored',
                '/items/{item-id}' => [
                    'get' => new \stdClass(),
                    'trace' => ['servers' => [['url' => '/debug']]],
                ],
                '/health' => [
                    'servers' => [['url' => '/ops/']],
                    'get' => new \stdClass(),
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $ok = $validator->validate($this->root, 'servers.json', static fn (): array => [
            'booted' => true,
            'reason' => null,
            'served' => [
                ['method' => 'GET', 'path' => '/api/v1/items/{item_id}', 'name' => 'items_show'],
                ['method' => 'TRACE', 'path' => '/debug/items/{id}', 'name' => 'items_trace'],
                ['method' => 'GET', 'path' => '/ops/health', 'name' => 'ops_health'],
            ],
        ]);
        self::assertTrue($ok['ok'], json_encode($ok) ?: '');

        // Router parameter grammar negative controls: Milpa Router ONLY accepts whole-segment {word};
        // regex, optional, hyphenated, and partial segments are matched literally and MUST NOT satisfy OpenAPI templates.
        $this->writeOpenApi('grammar.json', [
            '/items/{id}' => ['get' => new \stdClass()],
            '/files/{id}.json' => ['get' => new \stdClass()],
        ]);
        $mismatch = $validator->validate($this->root, 'grammar.json', static fn (): array => [
            'booted' => true,
            'reason' => null,
            'served' => [
                ['method' => 'GET', 'path' => '/items/{id:\d+}', 'name' => 'bad_regex'],
                ['method' => 'GET', 'path' => '/items/{id?}', 'name' => 'bad_opt'],
                ['method' => 'GET', 'path' => '/items/{item-id}', 'name' => 'bad_hyphen'],
                ['method' => 'GET', 'path' => '/files/{id}.json', 'name' => 'bad_partial'],
            ],
        ]);
        self::assertFalse($mismatch['ok']);
        self::assertCount(2, $mismatch['findings']);
        self::assertStringContainsString('GET /items/{id} is not mounted', $mismatch['findings'][0]);
        self::assertStringContainsString('partial-segment template', $mismatch['findings'][1]);
    }

    public function testMalformedDeclarationsFailBeforeComparingRoutes(): void
    {
        $validator = new OpenApiRouteParityValidator();
        $bootedEmpty = static fn (): array => ['booted' => true, 'reason' => null, 'served' => []];

        // Path Item $ref fails closed.
        file_put_contents($this->root . '/ref.json', '{"openapi":"3.0.3","paths":{"/a":{"$ref":"#/components/pathItems/A"}}}');
        $ref = $validator->validate($this->root, 'ref.json', $bootedEmpty);
        self::assertFalse($ref['ok']);
        self::assertStringContainsString('$ref', $ref['findings'][0]);

        // Malformed operation values (list [], string, null) fail closed.
        foreach (['{"openapi":"3.0.3","paths":{"/a":{"get":[]}}}', '{"openapi":"3.0.3","paths":{"/a":{"get":"bad"}}}', '{"openapi":"3.0.3","paths":{"/a":{"get":null}}}'] as $idx => $json) {
            file_put_contents($this->root . "/malformed-{$idx}.json", $json);
            $res = $validator->validate($this->root, "malformed-{$idx}.json", $bootedEmpty);
            self::assertFalse($res['ok']);
            self::assertStringContainsString('must be a JSON object', $res['findings'][0]);
        }

        // Swagger 2.0, unresolved server variable, numeric JSON keys, and explicit `"servers": null` fail closed without TypeError.
        file_put_contents($this->root . '/swagger2.json', '{"swagger":"2.0","paths":{"/a":{"get":{}}}}');
        self::assertFalse($validator->validate($this->root, 'swagger2.json', $bootedEmpty)['ok']);
        file_put_contents($this->root . '/bad-server.json', '{"openapi":"3.0.3","servers":[{"url":"https://api.example.com/{env}"}],"paths":{"/a":{"get":{}}}}');
        self::assertFalse($validator->validate($this->root, 'bad-server.json', $bootedEmpty)['ok']);

        file_put_contents($this->root . '/num-path-key.json', '{"openapi":"3.0.3","paths":{"0":{"get":{}}}}');
        self::assertFalse($validator->validate($this->root, 'num-path-key.json', $bootedEmpty)['ok']);
        file_put_contents($this->root . '/num-item-key.json', '{"openapi":"3.0.3","paths":{"/a":{"200":{"description":"oops"},"get":{}}}}');
        $numItem = $validator->validate($this->root, 'num-item-key.json', static fn (): array => [
            'booted' => true,
            'reason' => null,
            'served' => [['method' => 'GET', 'path' => '/a', 'name' => 'a']],
        ]);
        self::assertFalse($numItem['ok'], json_encode($numItem) ?: '');

        foreach ([
            '{"openapi":"3.0.3","servers":null,"paths":{"/a":{"get":{}}}}',
            '{"openapi":"3.0.3","servers":[{"url":"/v1"}],"paths":{"/a":{"servers":null,"get":{}}}}',
            '{"openapi":"3.0.3","servers":[{"url":"/v1"}],"paths":{"/a":{"get":{"servers":null}}}}',
        ] as $idx => $nullServers) {
            file_put_contents($this->root . "/null-servers-{$idx}.json", $nullServers);
            $res = $validator->validate($this->root, "null-servers-{$idx}.json", $bootedEmpty);
            self::assertFalse($res['ok']);
            self::assertStringContainsString('`servers` must be a JSON array', $res['findings'][0]);
        }
    }

    public function testOnlyContainedPublicFilesWithinTheLimitCanBeRead(): void
    {
        $validator = new OpenApiRouteParityValidator();
        $bootedEmpty = static fn (): array => ['booted' => true, 'reason' => null, 'served' => []];
        // Uniform error (no filesystem existence oracle) for nonexistent, symlink escape, and prefix-collision sibling dir.
        $siblingDir = $this->root . '2';
        $this->outsidePaths[] = $siblingDir;
        mkdir($siblingDir, 0o775, true);
        file_put_contents($siblingDir . '/spec.json', '{"openapi":"3.0.3","paths":{"/ping":{"get":{}}}}');
        symlink($siblingDir . '/spec.json', $this->root . '/escape.json');

        $missingErr = $validator->validate($this->root, 'missing.json', $bootedEmpty)['findings'][0];
        $escapedErr = $validator->validate($this->root, 'escape.json', $bootedEmpty)['findings'][0];
        $prefixErr = $validator->validate($this->root, $siblingDir . '/spec.json', $bootedEmpty)['findings'][0];
        self::assertSame(
            str_replace('missing.json', '<P>', $missingErr),
            str_replace('escape.json', '<P>', $escapedErr),
        );
        self::assertSame(
            str_replace('missing.json', '<P>', $missingErr),
            str_replace($siblingDir . '/spec.json', '<P>', $prefixErr),
        );

        // Secret files and house state are refused before reading.
        file_put_contents($this->root . '/.env', '{"openapi":"3.0.3","paths":{"/a":{"get":{}}}}');
        $secretRes = $validator->validate($this->root, '.env', $bootedEmpty);
        self::assertFalse($secretRes['ok']);
        self::assertStringContainsString('house secret', $secretRes['findings'][0]);

        mkdir($this->root . '/storage', 0o775, true);
        file_put_contents($this->root . '/storage/openapi.json', '{"openapi":"3.0.3","paths":{"/a":{"get":{}}}}');
        $stateRes = $validator->validate($this->root, 'storage/openapi.json', $bootedEmpty);
        self::assertFalse($stateRes['ok']);
        self::assertStringContainsString('house state', $stateRes['findings'][0]);

        // Oversized spec (> 2 MiB) fails closed.
        file_put_contents($this->root . '/huge.json', str_repeat(' ', 2_097_153));
        $hugeRes = $validator->validate($this->root, 'huge.json', $bootedEmpty);
        self::assertFalse($hugeRes['ok']);
        self::assertStringContainsString('maximum allowed size', $hugeRes['findings'][0]);
    }

    public function testWrongMethodsFailedBootAndMalformedSpecsFailValidation(): void
    {
        $validator = new OpenApiRouteParityValidator();
        // Wrong method, unbooted house, malformed JSON, empty paths, and non-string ValidateHandler arg fail closed.
        $this->writeOpenApi('single.json', ['/items/{id}' => ['post' => ['summary' => 'Create']]]);
        self::assertFalse($validator->validate($this->root, 'single.json', static fn (): array => [
            'booted' => true,
            'reason' => null,
            'served' => [['method' => 'GET', 'path' => '/items/{id}', 'name' => 'items_show']],
        ])['ok']);
        self::assertFalse($validator->validate($this->root, 'single.json', static fn (): array => [
            'booted' => false,
            'reason' => 'missing autoloader',
            'served' => [],
        ])['ok']);
        file_put_contents($this->root . '/bad.json', '{not json');
        self::assertFalse($validator->validate($this->root, 'bad.json')['ok']);
        file_put_contents($this->root . '/empty-paths.json', '{"openapi":"3.0.3","paths":{}}');
        self::assertFalse($validator->validate($this->root, 'empty-paths.json')['ok']);

        $badArg = (new ValidateHandler(new RootResolver($this->root)))->handle(['target' => 'Training', 'openapi' => ['bad']]);
        self::assertFalse($badArg['ok']);
        self::assertStringContainsString('`openapi` must be a file path', (string) ($badArg['error'] ?? ''));
    }

    public function testLegacyManifestValidateSupportsOpenApiParity(): void
    {
        // Legacy manifest branch on ValidateHandler.
        mkdir($this->root . '/plugins/LegacyApi', 0o775, true);
        file_put_contents($this->root . '/plugins/LegacyApi/milpa.json', json_encode([
            'name' => 'LegacyApi',
            'version' => '1.0.0',
            'type' => 'Web',
            'author' => 'Test',
            'site' => 'https://example.com',
            'namespace' => 'Legacy\\Api',
            'entrypoint' => 'LegacyApi.php',
            'provides' => [],
        ], JSON_THROW_ON_ERROR));
        $this->writeOpenApi('legacy-openapi.json', ['/legacy/{id}' => ['get' => new \stdClass()]]);

        $legacyMissing = (new ValidateHandler(
            new RootResolver($this->root),
            static fn (): array => ['booted' => true, 'reason' => null, 'served' => []],
        ))->handle(['target' => 'LegacyApi', 'openapi' => 'legacy-openapi.json']);
        self::assertFalse($legacyMissing['ok']);
        self::assertFalse($legacyMissing['checks']['openapi_parity']['ok']);
    }

    public function testTheSubprocessChecksTheActualBootedRouter(): void
    {
        $this->writeOpenApi('legacy-openapi.json', ['/legacy/{id}' => ['get' => new \stdClass()]]);
        // End-to-end subprocess check through default ServedRoutes::houseSurface() against a real booted house.
        mkdir($this->root . '/vendor', 0o775, true);
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->root . '/src/Plugins/SubRouter', 0o775, true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4(" . var_export($this->namespace . '\\', true) . ", __DIR__ . '/../src/', true);\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($this->root . '/src/Plugins/SubRouter/SubRouter.php', <<<PHP
            <?php
            declare(strict_types=1);
            namespace {$this->namespace}\\Plugins\\SubRouter;
            use Milpa\\Attributes\\PluginMetadata;
            use Milpa\\Http\\HttpMethod;
            use Milpa\\Http\\Routing\\HandlerReference;
            use Milpa\\Http\\Routing\\Route;
            use Milpa\\Interfaces\\Di\\DIContainerInterface;
            use Milpa\\Interfaces\\Plugin\\PluginInterface;
            use Milpa\\Runtime\\Http\\RouteProviderInterface;
            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'SubRouter', type: 'Web')]
            final class SubRouter implements PluginInterface, RouteProviderInterface
            {
                public function __construct(private readonly DIContainerInterface \$container) {}
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
                public function routes(): array
                {
                    return [new Route('/legacy/{id}', HttpMethod::GET, 'legacy_show', [], new HandlerReference(self::class, 'boot'))];
                }
            }
            PHP);

        file_put_contents($this->root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");
        $subRed = (new OpenApiRouteParityValidator())->validate($this->root, 'legacy-openapi.json');
        self::assertFalse($subRed['ok']);
        self::assertStringContainsString('GET /legacy/{id} is not mounted', $subRed['findings'][0]);

        file_put_contents($this->root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => [\\{$this->namespace}\\Plugins\\SubRouter\\SubRouter::class]];\n");
        $subGreen = (new OpenApiRouteParityValidator())->validate($this->root, 'legacy-openapi.json');
        self::assertTrue($subGreen['ok'], json_encode($subGreen) ?: '');
    }

    public function testValidateOperationSchemaExposesOptionalOpenApiInput(): void
    {
        $validate = (new DevToolsOperations())->operations()[0];
        self::assertSame('validate', $validate->name);
        self::assertSame(['target'], $validate->inputSchema['required']);
        self::assertSame('string', $validate->inputSchema['properties']['openapi']['type'] ?? null);
    }

    public function testParameterNamesAreInterchangeableButLiteralBracesStayLiteral(): void
    {
        $validator = new OpenApiRouteParityValidator();
        $this->writeOpenApi('items.json', ['/items/{id}' => ['get' => new \stdClass()]]);
        foreach (['/items/{}', '/items/param', '/items/{bad-name}', "/items/{id}\n", '/{id}/items', '/items/{item}'] as $path) {
            $check = $validator->validate($this->root, 'items.json', static fn (): array => [
                'booted' => true, 'served' => [['method' => 'GET', 'path' => $path, 'name' => 'items']],
            ]);
            self::assertSame($path === '/items/{item}', $check['ok'], $path);
        }
        $this->writeOpenApi('empty.json', ['/items/{}' => ['get' => new \stdClass()]]);
        $bad = $validator->validate($this->root, 'empty.json', static fn (): array => [
            'booted' => true, 'served' => [['method' => 'GET', 'path' => '/items/{}', 'name' => 'bad']],
        ]);
        self::assertFalse($bad['ok']);
    }

    public function testExplicitOpenApiRequiresAPathEvenForAnOtherwiseValidTarget(): void
    {
        $make = new MakeHandler(new RootResolver($this->root), static fn () => null, static fn (): array => []);
        self::assertTrue($make->handle(['what' => 'plugin', 'plugin' => 'Training', 'name' => 'Training', 'no_verify' => true])['ok']);
        $handler = new ValidateHandler(new RootResolver($this->root));
        $absent = $handler->handle(['target' => 'Training']);
        self::assertTrue($absent['ok']);
        self::assertArrayNotHasKey('openapi_parity', $absent['checks']);

        foreach (['', "  \t\n", null, false, [], 0, "bad\0file"] as $value) {
            $invalid = $handler->handle(['target' => 'Training', 'openapi' => $value]);
            self::assertFalse($invalid['ok']);
            self::assertStringContainsString('openapi', $invalid['error']);
        }
    }

    public function testMalformedMountsCannotCertifyADeclaration(): void
    {
        $this->writeOpenApi('ok.json', ['/ok' => ['get' => new \stdClass()]]);
        $validator = new OpenApiRouteParityValidator();
        foreach ([null, new \stdClass(), ['booted' => true, 'served' => ['key' => ['method' => 'GET', 'path' => '/ok']]]] as $surface) {
            $result = $validator->validate($this->root, 'ok.json', static fn () => $surface);
            self::assertFalse($result['ok']);
        }
        foreach ([null, new \stdClass(), ['method' => 'GET|', 'path' => '/ok'],
            ['method' => 'GET', 'path' => []], ['method' => 'GET', 'path' => "/ok\n"]] as $row) {
            $result = $validator->validate($this->root, 'ok.json', static fn (): array => [
                'booted' => true,
                'served' => [['method' => 'GET', 'path' => '/ok', 'name' => 'ok'], $row],
            ]);

            self::assertFalse($result['ok']);
            self::assertStringContainsString('malformed HTTP route', $result['findings'][0]);
        }
    }
}
