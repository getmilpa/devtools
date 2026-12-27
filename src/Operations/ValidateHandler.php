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

namespace Milpa\DevTools\Operations;

use Milpa\DevTools\Support\RootResolver;
use Milpa\Attributes\PluginMetadata;
use Milpa\DevTools\Support\ComposerAutoload;
use Milpa\DevTools\Validators\ControllerStubValidator;
use Milpa\DevTools\Validators\MetadataParityValidator;
use Milpa\DevTools\Validators\OpenApiRouteParityValidator;
use Milpa\DevTools\Validators\PluginManifestValidator;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\DevTools\Validators\ProviderImplementsValidator;

/**
 * Validate a legacy manifest or a runtime plugin using the convention that produced it.
 * The result remains structured so the CLI and other surfaces can present the same verdict.
 *
 * A legacy plugin declares its providers in milpa.json. A runtime plugin supplies a metadata
 * attribute and can also include generated controllers whose bodies still need implementation.
 * Both conventions support optional comparison with a local OpenAPI 3.0 or 3.1 document.
 * That check asks the booted router which methods and paths it actually serves.
 */
final class ValidateHandler
{
    /**
     * @param null|\Closure(string): array{booted: bool, reason?: ?string, served: list<array{method: string, path: string, name: string}>} $surfaceProbe
     */
    public function __construct(
        private readonly RootResolver $roots = new RootResolver(),
        private readonly ?\Closure $surfaceProbe = null,
    ) {
    }

    /**
     * A missing target or invalid optional input gets a structured refusal before boot.
     * Supplying an empty path must never silently drop a requested parity check.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, target: string, manifest: string, checks?: array<string, array{ok: bool, findings: list<string>}>, error?: string}
     */
    public function handle(array $input): array
    {
        $target = \is_string($input['target'] ?? null) ? $input['target'] : '';
        if ($target === '') {
            return ['ok' => false, 'target' => '', 'manifest' => '', 'error' => 'missing `target`: a plugin name or the path to a milpa.json'];
        }
        $openapi = $input['openapi'] ?? null;
        if (\array_key_exists('openapi', $input) && !self::validPath($openapi)) {
            return ['ok' => false, 'target' => $target, 'manifest' => '', 'error' => '`openapi` must be a file path inside the app root'];
        }

        $root = $this->roots->resolve();

        $manifest = is_file($target) ? $target : $this->legacyManifest($root, $target);
        if ($manifest !== null) {
            return $this->validateLegacyManifest($root, $target, $manifest, $openapi);
        }

        $class = $this->runtimeClass($root, $target);
        if ($class !== null) {
            return $this->validateRuntime($root, $target, $class, $openapi);
        }

        return [
            'ok' => false,
            'target' => $target,
            'manifest' => '',
            'error' => "plugin «{$target}» not found: neither plugins/{$target}/milpa.json nor a "
                . 'class with `#[PluginMetadata]` under src/Plugins/',
        ];
    }

    /** @phpstan-assert-if-true non-empty-string $path */
    private static function validPath(mixed $path): bool
    {
        return \is_string($path) && preg_match('/\S/u', $path) === 1 && !str_contains($path, "\0");
    }

    /**
     * Validate a legacy plugin manifest, its declared providers, and attribute parity when loadable.
     *
     * @return array{ok: bool, target: string, manifest: string, checks: array<string, array{ok: bool, findings: list<string>}>}
     */
    private function validateLegacyManifest(string $root, string $target, string $manifest, ?string $openapi): array
    {
        $shape = (new PluginManifestValidator())->validate($manifest);
        $providers = (new ProviderImplementsValidator())->validate([$manifest]);

        $checks = [
            'manifest' => ['ok' => $shape->ok(), 'findings' => $shape->errors],
            'providers' => ['ok' => $providers->ok(), 'findings' => $providers->violations],
        ];

        $class = $this->manifestClass($manifest);
        if ($class !== null) {
            $parity = (new MetadataParityValidator())->validate($manifest, $class);
            $checks['parity'] = ['ok' => $parity->ok(), 'findings' => $parity->divergent];
        }

        return $this->report($root, $target, $manifest, $checks, $openapi);
    }

    /**
     * Look up the legacy manifest by the local plugin name.
     */
    private function legacyManifest(string $root, string $target): ?string
    {
        $path = $root . '/plugins/' . $target . '/milpa.json';

        return is_file($path) ? $path : null;
    }

    /**
     * Follow the runtime generator's PSR-4 convention. Check the file before attempting
     * to load the entry point so an unrelated autoloadable class cannot act as a plugin.
     */
    private function runtimeClass(string $root, string $target): ?string
    {
        [$namespace, $dir] = ComposerAutoload::primaryNamespace($root) ?? ['App', 'src'];
        $file = $root . '/' . trim($dir, '/') . '/Plugins/' . $target . '/' . $target . '.php';

        return is_file($file) ? $namespace . '\\Plugins\\' . $target . '\\' . $target : null;
    }

    /**
     * Find the declared class to compare its metadata with the manifest.
     *
     * @return class-string|null
     */
    private function manifestClass(string $manifest): ?string
    {
        $data = json_decode((string) file_get_contents($manifest), true);
        $namespace = \is_string($data['namespace'] ?? null) ? trim($data['namespace'], '\\') : '';
        $entry = \is_string($data['entrypoint'] ?? null) ? $data['entrypoint'] : '';
        if ($namespace === '' || $entry === '') {
            return null;
        }

        $class = $namespace . '\\' . basename($entry, '.php');

        return class_exists($class) ? $class : null;
    }

    /**
     * Validate runtime metadata and inspect controllers only when present.
     *
     * @return array{ok: bool, target: string, manifest: string, checks?: array<string, array{ok: bool, findings: list<string>}>, error?: string}
     */
    private function validateRuntime(string $root, string $target, string $class, ?string $openapi): array
    {
        if (!class_exists($class)) {
            return [
                'ok' => false,
                'target' => $target,
                'manifest' => '',
                'error' => "class «{$class}» exists on disk and cannot be loaded (autoload? namespace?)",
            ];
        }

        $attributes = (new \ReflectionClass($class))->getAttributes(PluginMetadata::class);
        if ($attributes === []) {
            return [
                'ok' => false,
                'target' => $target,
                'manifest' => '',
                'error' => "«{$class}» declares no `#[PluginMetadata]`, so the kernel cannot boot it",
            ];
        }

        $meta = $attributes[0]->newInstance();
        $findings = array_values(array_filter([
            trim($meta->name) === '' ? 'the attribute declares no `name`' : null,
            preg_match('/^\d+\.\d+\.\d+/', $meta->version) !== 1 ? "`version` is not semver: «{$meta->version}»" : null,
            !is_subclass_of($class, PluginInterface::class) ? "«{$class}» does not implement PluginInterface" : null,
        ]));

        $checks = [
            'attribute' => ['ok' => $findings === [], 'findings' => $findings],
        ];
        $controllers = (new ControllerStubValidator())->validate($root, $target);
        if ($controllers['checked']) {
            $checks['controllers'] = ['ok' => $controllers['ok'], 'findings' => $controllers['findings']];
        }

        return $this->report($root, $target, '', $checks, $openapi);
    }

    /**
     * Include parity in the aggregate verdict under either plugin convention. Omission
     * preserves the original checks and does not start a child process.
     *
     * @param array<string, array{ok: bool, findings: list<string>}> $checks
     *
     * @return array{ok: bool, target: string, manifest: string, convention?: string, checks: array<string, array{ok: bool, findings: list<string>}>}
     */
    private function report(string $root, string $target, string $manifest, array $checks, ?string $openapi): array
    {
        if ($openapi !== null) {
            $checks['openapi_parity'] = (new OpenApiRouteParityValidator())->validate($root, $openapi, $this->surfaceProbe);
        }

        return [
            'ok' => !\in_array(false, array_column($checks, 'ok'), true),
            'target' => $target,
            'manifest' => $manifest,
            ...($manifest === '' ? ['convention' => 'runtime'] : []),
            'checks' => $checks,
        ];
    }
}
