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

namespace Milpa\DevTools\Validators;

/**
 * Autoloads each plugin manifest's declared providers and asserts they are real:
 *   - `capabilities.provides[]` (typed records): the `interface` MUST autoload, the `service` MUST
 *     autoload, and the service MUST implement/extend the interface;
 *   - `contracts.provides[]` (legacy bare FQCNs): the declared interface MUST autoload.
 *
 * Requires the host's Composer autoloader to already be active (it reflects real, loaded types), so
 * an unresolved FQCN surfaces as a violation rather than a fatal.
 *
 * Originally ported from `scripts/library/validate-provider-implements.php` (B5 / T013).
 */
final class ProviderImplementsValidator
{
    /**
     * Autoloads and checks every declared provider across `$manifestFiles`.
     *
     * @param list<string> $manifestFiles
     */
    public function validate(array $manifestFiles): ProviderImplementsResult
    {
        $violations = [];
        $checked = 0;

        foreach ($manifestFiles as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $manifest = json_decode($raw, true);
            if (!is_array($manifest)) {
                $violations[] = "{$file}: invalid JSON";
                continue;
            }

            foreach (self::providers($manifest) as [$name, $service]) {
                ++$checked;
                $failure = self::failure($name, $service);
                if ($failure !== null) {
                    $violations[] = "{$file}: {$failure}";
                }
            }
        }

        return new ProviderImplementsResult($checked, $violations);
    }

    /** Check the declared type first, then its implementation if one was specified. */
    private static function failure(string $name, ?string $service): ?string
    {
        $interface = ltrim($name, '\\');
        $exists = interface_exists($interface) || class_exists($interface) || trait_exists($interface);

        return match (true) {
            !$exists => $service === null
                ? "declared provider interface does not autoload — {$name}"
                : "interface does not autoload — {$interface}",
            $service === null => null,
            !class_exists($service) => "service does not autoload — {$service}",
            !is_a($service, $interface, true) => "{$service} does not implement {$interface}",
            default => null,
        };
    }

    /**
     * Shape diagnostics belong to PluginManifestValidator. Count only complete pairs
     * and legacy names, preserving the original spelling of a legacy declaration.
     *
     * @param array<mixed> $manifest
     *
     * @return iterable<array{string, ?string}>
     */
    private static function providers(array $manifest): iterable
    {
        foreach (self::entries($manifest['capabilities'] ?? null) as $record) {
            if (is_string($record['interface'] ?? null) && is_string($record['service'] ?? null)) {
                yield [$record['interface'], ltrim($record['service'], '\\')];
            }
        }
        foreach (self::entries($manifest['contracts'] ?? null) as $name) {
            if (is_string($name)) {
                yield [$name, null];
            }
        }
    }

    /** @return array<mixed> */
    private static function entries(mixed $group): array
    {
        return is_array($group['provides'] ?? null) ? $group['provides'] : [];
    }
}
