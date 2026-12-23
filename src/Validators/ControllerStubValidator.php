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

use Milpa\DevTools\Make\PhpSource;
use Milpa\DevTools\Support\ComposerAutoload;
use Milpa\DevTools\Support\SourcePath;

/**
 * Check the runtime controller generator's literal response without loading application code.
 * A missing controller directory leaves the runtime attribute check unchanged. Once a PHP
 * file is present, a failed inspection is a finding, never a successful implementation.
 */
final class ControllerStubValidator
{
    /** Bound the source before tokenization, which can allocate a token per byte. */
    public const MAX_BYTES = 262144;

    /**
     * Examine PHP files directly under this plugin's controller directory.
     *
     * @return array{checked: bool, ok: bool, findings: list<string>}
     */
    public function validate(string $root, string $plugin): array
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $plugin) !== 1) {
            return self::result(["plugin name «{$plugin}» is not a valid identifier for controller inspection"]);
        }
        [$namespace, $src] = ComposerAutoload::primaryNamespace($root) ?? ['App', 'src'];
        $relative = trim($src, '/') . "/Plugins/{$plugin}/Controllers";
        $directory = $root . '/' . $relative;
        if (!is_dir($directory)) {
            return self::result([], false);
        }
        $dir = realpath($directory);
        $base = realpath($root);
        if ($dir === false || $base === false || !str_starts_with($dir, rtrim($base, '/') . '/')) {
            return self::result(["{$relative} escapes the app root and cannot be inspected"]);
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return self::result(["{$relative} cannot be read to inspect controllers"]);
        }
        $files = array_filter($entries, static fn (string $entry): bool => str_ends_with($entry, '.php'));
        $prefix = ltrim("{$namespace}\\Plugins\\{$plugin}\\Controllers\\", '\\');

        return self::result(array_values(array_filter(array_map(
            fn (string $file): ?string => $this->inspect($dir, $file, $relative . '/' . $file, $prefix),
            $files,
        ))), $files !== []);
    }

    /**
     * @param list<string> $findings
     *
     * @return array{checked: bool, ok: bool, findings: list<string>}
     */
    private static function result(array $findings, bool $checked = true): array
    {
        return ['checked' => $checked, 'ok' => $findings === [], 'findings' => $findings];
    }

    /** Report only the relative name, never the parser's source excerpt or the resolved path. */
    private function inspect(string $dir, string $file, string $relative, string $prefix): ?string
    {
        $path = SourcePath::inside($dir, $file);
        if ($path === null) {
            return "{$relative} escapes the plugin controller directory and cannot be inspected";
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false) {
            return "{$relative} cannot be read to verify controller implementation";
        }
        if (\strlen($bytes) > self::MAX_BYTES) {
            return "{$relative} exceeds the controller inspection limit of " . self::MAX_BYTES . ' bytes';
        }
        $class = basename($file, '.php');
        try {
            $source = new PhpSource($bytes);
            $method = $source->method('index', $prefix . $class);
        } catch (\ParseError) {
            return "{$relative} has a PHP syntax error and cannot be inspected";
        }

        return $method !== null && self::stub(\array_slice($source->tokens, $method['open'] + 1, $method['close'] - $method['open'] - 1), $class)
            ? "{$relative} still serves the untouched controller scaffold («{$class} is running.») — implement the route behavior or replace it with a declared screen"
            : null;
    }

    /**
     * Compare the complete body, preserving the boundary between string literals and code.
     * Ignore optional trailing commas in the header list and constructor arguments only.
     *
     * @param list<\PhpToken> $body
     */
    private static function stub(array $body, string $class): bool
    {
        $shape = [];
        foreach ($body as $index => $token) {
            if ($token->is(',') && ($body[$index + 1] ?? null)?->is([']', ')'])) {
                continue;
            }
            $shape[] = match ($token->id) {
                T_CONSTANT_ENCAPSED_STRING => [self::literal($token->text)],
                T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE => strtolower(basename(str_replace('\\', '/', $token->text))),
                default => strtolower($token->text),
            };
        }

        return $shape === [
            'return', 'new', 'response', '(', '200', ',', '[',
            ['content-type'], '=>', ['text/plain; charset=utf-8'], ']', ',',
            [$class . ' is running.'], ')', ';',
        ];
    }

    /** Decode constant strings without evaluating PHP. Only header spelling ignores case. */
    private static function literal(string $quoted): string
    {
        $text = substr($quoted, 1, -1);
        $value = $quoted[0] === "'" ? str_replace(['\\\\', "\\'"], ['\\', "'"], $text) : stripcslashes($text);
        $header = strtolower((string) preg_replace('/\s+/', ' ', trim($value)));

        return \in_array($header, ['content-type', 'text/plain; charset=utf-8'], true) ? $header : $value;
    }
}
