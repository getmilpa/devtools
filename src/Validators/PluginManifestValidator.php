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
 * Validates a Milpa plugin manifest (`milpa.json`) against the shape defined by
 * `schema/milpa-plugin.schema.json` (capability-spec.md §3). Hand-rolled (no JSON-schema library),
 * covering the rules that matter: required top-level fields, a composer-style `name`, a semver
 * `version`, and the shape of every capability record (canonical `capabilities.*`) or legacy FQCN
 * (`contracts.*`).
 *
 * Originally ported from `scripts/library/validate-plugin-manifest.php` (B5 / T011).
 */
final class PluginManifestValidator
{
    private const SEMVER = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';
    private const FQCN = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/';

    private const PACKAGE = '#^[a-z0-9]([a-z0-9._-]*)/[a-z0-9]([a-z0-9._-]*)$#';
    private const REQUIRED = [
        'provides' => ['id', 'interface', 'contractVersion', 'service'],
        'requires' => ['id', 'interface', 'constraint'],
        'suggests' => ['id', 'interface', 'constraint'],
    ];

    /** Validates the `milpa.json` manifest at `$path` and returns every shape error found. */
    public function validate(string $path): ManifestValidationResult
    {
        return new ManifestValidationResult($path, $this->errors($path));
    }

    /** @return list<string> */
    private function errors(string $path): array
    {
        if (!is_file($path)) {
            return ["file not found: {$path}"];
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return ["cannot read: {$path}"];
        }

        try {
            /** @var mixed $data */
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['invalid JSON: ' . $e->getMessage()];
        }

        // A JSON list decodes to a PHP array too: the root is asked in its JSON shape, or `["a"]` read as five
        // missing fields instead of the one thing wrong with it.
        if (!is_array($data) || !json_decode($raw) instanceof \stdClass) {
            return ['manifest root must be a JSON object'];
        }

        return [
            ...self::missing($data, ['name', 'version', 'type', 'namespace', 'entrypoint'], static fn (string $field): string => "missing or empty required field: {$field}"),
            ...self::format($data['name'] ?? null, self::PACKAGE, 'name must be composer-style vendor/plugin (lowercase)'),
            ...self::format($data['version'] ?? null, self::SEMVER, 'version must be semver'),
            ...self::section('capabilities', $data['capabilities'] ?? []),
            ...self::section('contracts', $data['contracts'] ?? []),
        ];
    }

    /**
     * Required fields are non-empty strings at both the document and capability levels.
     *
     * @param \Closure(string): string $message
     * @param array<mixed>             $data
     * @param list<string>             $keys
     *
     * @return list<string>
     */
    private static function missing(array $data, array $keys, \Closure $message): array
    {
        $missing = array_filter($keys, static fn (string $key): bool => !is_string($data[$key] ?? null) || trim($data[$key]) === '');

        return array_values(array_map($message, $missing));
    }

    /**
     * A non-string already has a required-field diagnostic. An empty string still gets
     * both diagnostics in the established order.
     *
     * @return list<string>
     */
    private static function format(mixed $value, string $pattern, string $rule): array
    {
        return is_string($value) && preg_match($pattern, $value) !== 1 ? ["{$rule}: '{$value}'"] : [];
    }

    /**
     * Both manifest generations group entries in the same order. Their leaf records
     * differ, and malformed groups must leave the remaining diagnostics intact.
     *
     * @return list<string>
     */
    private static function section(string $section, mixed $groups): array
    {
        if (!is_array($groups)) {
            return ["{$section} must be an object"];
        }
        $errors = [];
        foreach (self::REQUIRED as $kind => $keys) {
            $records = $groups[$kind] ?? [];
            if (!is_array($records)) {
                $errors[] = "{$section}.{$kind} must be an array";

                continue;
            }
            foreach ($records as $index => $record) {
                $at = "{$section}.{$kind}[{$index}]";
                array_push($errors, ...($section === 'contracts'
                    ? self::contract($record, $at)
                    : self::capability($record, $at, $keys, $kind === 'provides')));
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private static function contract(mixed $value, string $at): array
    {
        return is_string($value) && preg_match(self::FQCN, $value) === 1 ? [] : ["{$at} is not a valid FQCN string"];
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private static function capability(mixed $record, string $at, array $keys, bool $provided): array
    {
        if (!is_array($record)) {
            return ["{$at} must be an object"];
        }

        return [
            ...self::missing($record, $keys, static fn (string $key): string => "{$at}: missing required key '{$key}'"),
            ...self::format($record['interface'] ?? null, self::FQCN, "{$at}.interface is not a valid FQCN"),
            ...self::format($provided ? ($record['service'] ?? null) : null, self::FQCN, "{$at}.service is not a valid FQCN"),
            ...self::format($provided ? ($record['contractVersion'] ?? null) : null, self::SEMVER, "{$at}.contractVersion must be semver"),
        ];
    }
}
