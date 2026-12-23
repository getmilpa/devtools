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

namespace Milpa\DevTools\Validators;

use Milpa\DevTools\Operations\ServedRoutes;
use Milpa\DevTools\Support\SecretFiles;
use Milpa\DevTools\Support\SourcePath;

/**
 * Verifies parity between every `(METHOD, /path)` declared in an OpenAPI 3.0 or 3.1 JSON document and the HTTP routes
 * actually mounted in the booted house router.
 *
 * Measured (greenhouse 1316 autopsy, R1-cloud-r1): `Training` declared five paths under
 * `/organizations/{organization_id}/training` in a valid OpenAPI 3.0.3 specification, while none of them were
 * mounted in the house router and every HTTP request returned 404.
 */
final class OpenApiRouteParityValidator
{
    /** Upper bound on OpenAPI spec size read into memory (2 MiB). */
    private const MAX_BYTES = 2_097_152;

    /**
     * Validate that every HTTP operation declared in `$openapiPath` (strictly contained within `$root`) is mounted.
     *
     * @param null|\Closure(string): array{booted: bool, reason?: ?string, served: list<array{method: string, path: string, name: string}>} $surfaceProbe
     *
     * @return array{ok: bool, findings: list<string>}
     */
    public function validate(string $root, string $openapiPath, ?\Closure $surfaceProbe = null): array
    {
        try {
            $paths = OpenApiDocumentPaths::extract(self::read($root, $openapiPath));
            if (isset($paths['error'])) {
                return ['ok' => false, 'findings' => [$paths['error']]];
            }
            $surface = $surfaceProbe === null ? (new ServedRoutes())->houseSurface($root) : $surfaceProbe($root);
            $mounted = self::index($surface);
        } catch (\InvalidArgumentException $error) {
            return ['ok' => false, 'findings' => [$error->getMessage()]];
        }

        $findings = array_filter(array_map(static function (array $route) use ($mounted): ?string {
            $key = self::key($route['path'], true);
            $label = "declared OpenAPI route {$route['method']} {$route['path']}";

            return match (true) {
                $key === null => "{$label} uses a partial-segment template that the house HTTP router cannot match",
                !isset($mounted[$route['method']][$key]) => "{$label} is not mounted in the house HTTP router",
                default => null,
            };
        }, $paths['routes']));

        return ['ok' => $findings === [], 'findings' => array_values($findings)];
    }

    /** Resolve the file before checking sensitive locations. Read one extra byte to detect truncation. */
    private static function read(string $root, string $path): string
    {
        if (trim($path) === '' || str_contains($path, "\0")) {
            throw new \InvalidArgumentException('OpenAPI spec path must be a non-empty file inside the app root');
        }
        $file = SourcePath::inside($root, trim($path))
            ?? throw new \InvalidArgumentException("OpenAPI spec «{$path}» must be an existing file inside the app root");
        if (SecretFiles::holds($file, $root)) {
            throw new \InvalidArgumentException("OpenAPI spec «{$path}» is a house secret file and cannot be read");
        }
        if (SourcePath::isHouseState($file, $root)) {
            throw new \InvalidArgumentException("OpenAPI spec «{$path}» is in house state and cannot be read");
        }
        $raw = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);

        return match (true) {
            $raw === false => throw new \InvalidArgumentException("OpenAPI spec «{$path}» cannot be read"),
            \strlen($raw) > self::MAX_BYTES => throw new \InvalidArgumentException("OpenAPI spec «{$path}» exceeds the maximum allowed size"),
            default => $raw,
        };
    }

    /**
     * Index the actual router, keeping combined HTTP methods on the same path.
     *
     * @return array<string, array<string, true>>
     */
    private static function index(mixed $surface): array
    {
        if (!\is_array($surface) || ($surface['booted'] ?? null) !== true
            || !\is_array($surface['served'] ?? null) || !array_is_list($surface['served'])) {
            throw new \InvalidArgumentException('the house did not boot to inspect mounted HTTP routes');
        }
        $mounted = [];
        foreach ($surface['served'] as $row) {
            $key = self::mountedPath($row);
            foreach (explode('|', $row['method']) as $method) {
                $mounted[strtoupper($method)][$key] = true;
            }
        }

        return $mounted;
    }

    private static function mountedPath(mixed $row): string
    {
        $fields = \is_array($row) ? $row : [];
        $path = $fields['path'] ?? null;
        $methods = $fields['method'] ?? null;
        if (!\is_string($path) || preg_match('/\A[^\s\x00-\x1f\x7f]+\z/u', $path) !== 1
            || !\is_string($methods) || preg_match('/\A[A-Za-z]+(?:\|[A-Za-z]+)*\z/', $methods) !== 1) {
            throw new \InvalidArgumentException('the house returned a malformed HTTP route');
        }

        return self::key($path, false) ?? throw new \InvalidArgumentException('the house returned an invalid route path');
    }

    /**
     * Serialize a typed sequence. The router treats a segment such as "{}" as literal
     * text. OpenAPI allows a wider set of parameter names, but partial templates cannot
     * be represented by the router's whole-segment placeholders.
     */
    private static function key(string $path, bool $declared): ?string
    {
        $parameter = $declared ? '/\A\{[^{}\/\s]+\}\z/' : '/\A\{\w+\}\z/';
        $segments = [];
        foreach (explode('/', trim($path, '/')) as $segment) {
            if (preg_match($parameter, $segment) === 1) {
                $segments[] = ['param'];
            } elseif ($declared && strpbrk($segment, '{}') !== false) {
                return null;
            } else {
                $segments[] = ['literal', $segment];
            }
        }

        return serialize($segments);
    }
}
