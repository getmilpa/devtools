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

/**
 * Read the HTTP operations in the paths map of OpenAPI 3.0 and 3.1 JSON documents.
 * The server closest to an operation wins. Reject anything that would silently omit
 * a method or require following a reference to discover its route.
 *
 * @phpstan-type Route array{method: string, path: string}
 */
final class OpenApiDocumentPaths
{
    /** Count candidate routes before deduplication, including each server alternative. */
    public const MAX_ROUTES = 4096;

    /** Bound repeated long paths and variable defaults separately from the route count. */
    private const MAX_EXPANDED_BYTES = 8_388_608;

    private const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'];

    /**
     * Expose either the complete list or a single diagnostic. No partial list survives
     * an unsupported Path Item, Operation Object or Server Object.
     *
     * @return array{routes: list<Route>}|array{error: string}
     */
    public static function extract(string $rawJson): array
    {
        try {
            $document = json_decode($rawJson, false, 512, \JSON_THROW_ON_ERROR);
            $version = $document->openapi ?? null;
            if (!\is_string($version) || preg_match('/\A3\.[01]\.(?:0|[1-9][0-9]*)\z/', $version) !== 1) {
                throw new \InvalidArgumentException('Route parity supports OpenAPI 3.0.x and 3.1.x only');
            }
            if (!($document->paths ?? null) instanceof \stdClass) {
                throw new \InvalidArgumentException('OpenAPI spec must be a JSON object with a non-empty `paths` map');
            }

            return ['routes' => self::expand($document->paths, self::servers($document, ['']))];
        } catch (\JsonException $error) {
            return ['error' => 'OpenAPI spec is not valid JSON: ' . $error->getMessage()];
        } catch (\InvalidArgumentException $error) {
            return ['error' => $error->getMessage()];
        }
    }

    /**
     * @param list<string> $servers
     *
     * @return list<Route>
     */
    private static function expand(\stdClass $paths, array $servers): array
    {
        $routes = [];
        $remaining = self::MAX_ROUTES;
        $bytes = self::MAX_EXPANDED_BYTES;
        foreach (get_object_vars($paths) as $path => $item) {
            $path = (string) $path;
            if (self::extension($path)) {
                continue;
            }
            if (!$item instanceof \stdClass || preg_match('~\A/[^?#\s\x00-\x1f\x7f]*\z~u', $path) !== 1) {
                throw new \InvalidArgumentException('OpenAPI `paths` must map leading-slash paths to operation objects');
            }
            foreach (self::operations($path, $item, $servers) as $route) {
                $bytes -= \strlen($route['path']);
                if (--$remaining < 0 || $bytes < 0) {
                    throw new \InvalidArgumentException('OpenAPI expanded routes exceed the limit of ' . self::MAX_ROUTES . ' routes or ' . self::MAX_EXPANDED_BYTES . ' path bytes');
                }
                $routes[$route['method'] . ' ' . $route['path']] = $route;
            }
        }

        return array_values($routes) ?: throw new \InvalidArgumentException('OpenAPI `paths` declares no HTTP operations');
    }

    /**
     * @param list<string> $inherited
     *
     * @return iterable<Route>
     */
    private static function operations(string $path, \stdClass $item, array $inherited): iterable
    {
        $servers = self::servers($item, $inherited);
        foreach (get_object_vars($item) as $key => $operation) {
            $key = (string) $key;
            if (self::metadata($key, $operation)) {
                continue;
            }
            if (!\in_array($key, self::METHODS, true)) {
                throw new \InvalidArgumentException("Unsupported OpenAPI Path Item field «{$key}» at {$path}");
            }
            if (!$operation instanceof \stdClass) {
                throw new \InvalidArgumentException("OpenAPI operation {$key} {$path} must be a JSON object");
            }
            if (property_exists($operation, '$ref')) {
                throw new \InvalidArgumentException("OpenAPI operation {$key} {$path} cannot use a direct \$ref");
            }
            foreach (self::servers($operation, $servers) as $prefix) {
                yield ['method' => strtoupper($key), 'path' => $path === '/' && $prefix !== '' ? $prefix : $prefix . $path];
            }
        }
    }

    /** The servers field was already checked while deriving this Path Item's prefixes. */
    private static function metadata(string $key, mixed $value): bool
    {
        return match ($key) {
            'summary', 'description' => \is_string($value),
            'parameters' => \is_array($value) && array_filter($value, static fn ($entry): bool => !$entry instanceof \stdClass) === [],
            'servers' => true,
            default => self::extension($key),
        };
    }

    private static function extension(string $key): bool
    {
        return str_starts_with($key, 'x-') && \strlen($key) > 2;
    }

    /**
     * @param list<string> $inherited
     *
     * @return list<string>
     */
    private static function servers(\stdClass $owner, array $inherited): array
    {
        if (!property_exists($owner, 'servers')) {
            return $inherited;
        }
        if (!\is_array($owner->servers)) {
            throw new \InvalidArgumentException('OpenAPI `servers` must be a JSON array of server objects');
        }

        if (\count($owner->servers) > self::MAX_ROUTES) {
            throw new \InvalidArgumentException('OpenAPI server list exceeds the expansion limit of ' . self::MAX_ROUTES . ' routes');
        }
        $bytes = self::MAX_EXPANDED_BYTES;
        $prefixes = [];
        foreach ($owner->servers as $server) {
            $prefixes[] = self::prefix($server, $bytes);
        }

        return $prefixes ?: [''];
    }

    /** Expand server defaults without resolving hosts or issuing requests. */
    private static function prefix(mixed $server, int &$bytes): string
    {
        $url = $server->url ?? null;
        if (!\is_string($url) || trim($url) === '') {
            throw new \InvalidArgumentException('Each OpenAPI server needs a non-empty URL string');
        }
        $variables = $server->variables ?? null;
        $resolved = preg_replace_callback('~\{([^/{}]+)\}~', static function (array $match) use ($variables, &$bytes): string {
            $value = $variables->{$match[1]}->default ?? null;
            if (!\is_string($value) || ($bytes -= \strlen($value)) < 0) {
                throw new \InvalidArgumentException('OpenAPI server variable default is missing or exceeds the expansion limit');
            }

            return $value;
        }, trim($url));
        if ($resolved === null || strpbrk($resolved, '{}') !== false) {
            throw new \InvalidArgumentException('OpenAPI server URL has unresolved template variables');
        }

        return self::pathPrefix($resolved);
    }

    private static function pathPrefix(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);
        if ($path === false) {
            throw new \InvalidArgumentException('OpenAPI server URL cannot be parsed');
        }
        $prefix = rtrim($path ?? '', '/');

        return $prefix !== '' && !str_starts_with($prefix, '/') ? '/' . $prefix : $prefix;
    }
}
