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

use Milpa\DevTools\Make\PhpSource;

/**
 * Whether the plugin still builds a landed service or controller with no arguments.
 *
 * `make` registers a scaffold as `new Ledger()`. Once its body asks for a collaborator, that line is
 * a fatal error that every later `make` and `test` meets at boot, far from the landing that caused
 * it. The landing itself is correct, so this is a notice and never a refusal. Both files are read as
 * tokens: nothing is loaded or run. What cannot be read this way, such as an inherited constructor or
 * a plugin that does not parse, is not reported.
 *
 * @internal
 */
final class ConstructorWiring
{
    /**
     * Add the notice to a successful landing. Every other result is returned as it came.
     *
     * @param array<string,mixed> $result
     *
     * @return array<string,mixed>
     */
    public static function advise(array $result, ImplementStaging $target, string $fqcn, string $content): array
    {
        if ($result['ok'] !== true
            || preg_match('~^src/Plugins/([^/]+)/(?:Services|Controllers)/~', $target->relative, $match) !== 1) {
            return $result;
        }
        $plugin = "src/Plugins/{$match[1]}/{$match[1]}.php";
        try {
            $required = (new PhpSource($content))->required($fqcn, '__construct');
            $line = $required === [] ? null : self::emptyCall($target->root . '/' . $plugin, $fqcn);
        } catch (\Throwable) {
            return $result;
        }
        if ($line === null) {
            return $result;
        }

        return $result + [
            'wiring_warning' => "{$plugin}:{$line} still calls `new {$target->class}()`, but its constructor now requires "
                . implode(', ', $required) . '. That call throws ArgumentCountError as written.',
            'next' => "Use `edit` to update `new {$target->class}(...)` in {$plugin} before you run `make` or `test`.",
        ];
    }

    /** The line of the first `new` of this class that passes nothing. A linked plugin file is not read. */
    private static function emptyCall(string $file, string $fqcn): ?int
    {
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        $source = new PhpSource((string) file_get_contents($file));
        foreach ($source->uses($fqcn) as $at) {
            if ($source->tokens[$at - 1]->is(T_NEW) && (!$source->follows($at, '(') || $source->follows($at, '(', ')'))) {
                return $source->tokens[$at]->line;
            }
        }

        return null;
    }
}
