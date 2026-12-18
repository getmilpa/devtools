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

namespace Milpa\DevTools\Make;

use Milpa\DevTools\Doctor\InstalledPackages;
use Milpa\DevTools\Support\ComposerAutoload;

/**
 * Checks that an installed application provides the interface the generated class implements.
 * Projects without an installation record can still plan files before Composer runs.
 *
 * @internal
 */
final class OptInPackage
{
    /**
     * Resolve the plugin class only after checking the installation at the target root.
     *
     * @return array{string, string} the namespace and source path
     *
     * @throws \RuntimeException when the installation cannot supply the required package
     */
    public static function target(GenerationContext $context, string $package, string $directory): array
    {
        self::requireInstalled($context->root, $package);
        [$namespace, $appDir] = ComposerAutoload::primaryNamespace($context->root) ?? ['App', 'src'];

        return [
            $namespace . '\\Plugins\\' . $context->plugin . '\\' . $directory,
            $context->root . '/' . trim($appDir, '/') . '/Plugins/' . $context->plugin . '/' . $directory . '/' . $context->name . '.php',
        ];
    }

    /** An absent record is allowed before installation. An unreadable or invalid one cannot prove availability. */
    private static function requireInstalled(string $root, string $package): void
    {
        $manifest = rtrim($root, '/') . '/vendor/composer/installed.json';
        if (!file_exists($manifest) && !is_link($manifest)) {
            return;
        }
        if (is_file($manifest) && is_readable($manifest) && InstalledPackages::has($root, $package)) {
            return;
        }

        throw new \RuntimeException("This generator requires {$package}. Run `php bin/coa capabilities:enable {$package}` and retry.");
    }
}
