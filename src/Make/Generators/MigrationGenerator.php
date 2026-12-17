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

namespace Milpa\DevTools\Make\Generators;

use Milpa\DevTools\Make\ConventionDetector;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\StubLocator;
use Milpa\DevTools\Make\StubRenderer;
use Milpa\DevTools\Support\ComposerAutoload;

/**
 * Generates a versioned SQL schema migration implementing `Milpa\Sql\MigrationInterface` under
 * `{appDir}/Plugins/{plugin}/Migrations/{name}.php`.
 */
final class MigrationGenerator implements GeneratorInterface
{
    private StubLocator $stubs;

    public function __construct(
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly StubLocator $locator = new StubLocator(),
    ) {
        $this->stubs = $this->locator;
    }

    /** The `<what>` token this generator answers to: `'migration'`. */
    public function name(): string
    {
        return 'migration';
    }

    /**
     * Renders a runtime `MigrationInterface` class for `milpa/sql`.
     *
     * @throws \RuntimeException when the detected/forced flavor is {@see Flavor::Legacy}
     */
    public function generate(GenerationContext $context): GenerationResult
    {
        $this->stubs = $this->locator->at($context->root);
        $flavor = $this->detector->detect($context->root, $context->option('flavor'));

        if ($flavor !== Flavor::Runtime) {
            throw new \RuntimeException(
                'make:migration targets the runtime milpa/sql MigrationInterface contract and has no legacy convention; use --flavor=runtime.',
            );
        }

        [$appNamespace, $appDir] = ComposerAutoload::primaryNamespace($context->root) ?? ['App', 'src'];
        $appDir = trim($appDir, '/');

        $namespace = $appNamespace . '\\Plugins\\' . $context->plugin . '\\Migrations';
        $path = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin
            . '/Migrations/' . $context->name . '.php';

        $snakeName = self::toSnakeCase($context->name);
        $table = $context->option('table') ?? self::deriveTable($snakeName);
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException(\sprintf('Invalid SQL table identifier "%s".', $table));
        }

        $nextSeq = $this->nextSequenceNumber(\dirname($path));
        $version = \sprintf('%04d_%s', $nextSeq, $snakeName);
        $description = $context->option('description') ?? ('Apply ' . str_replace('_', ' ', $snakeName));

        $contents = $this->renderer->render($this->stubs->path('migration.runtime.php.stub'), [
            'namespace' => $namespace,
            'plugin' => $context->plugin,
            'class' => $context->name,
            'version' => self::escapeSingleQuoted($version),
            'description' => self::escapeSingleQuoted($description),
            'table' => $table,
        ]);

        $fqcn = $namespace . '\\' . $context->name;
        $guidance = "Register new \\{$fqcn}() in your Milpa\\Sql\\MigrationProviderInterface implementation, "
            . 'then run `php bin/coa db:status` and `php bin/coa db:migrate`.';

        return new GenerationResult(
            files: [new PlannedFile($path, $contents)],
            verifyKind: null,
            verifyTarget: $fqcn,
            flavor: Flavor::Runtime,
            guidance: $guidance,
        );
    }

    private function nextSequenceNumber(string $migrationsDir): int
    {
        if (!is_dir($migrationsDir)) {
            return 1;
        }
        $existing = glob($migrationsDir . '/*.php') ?: [];

        return \count($existing) + 1;
    }

    private static function toSnakeCase(string $value): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $value);

        return strtolower(\is_string($snake) ? $snake : $value);
    }

    private static function deriveTable(string $snakeName): string
    {
        $stripped = preg_replace('/^(create|add|alter|drop)_/', '', $snakeName);
        $candidate = \is_string($stripped) && $stripped !== '' ? $stripped : $snakeName;
        $candidate = preg_replace('/_table$/', '', $candidate);

        return \is_string($candidate) && $candidate !== '' ? $candidate : $snakeName;
    }

    private static function escapeSingleQuoted(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }
}
