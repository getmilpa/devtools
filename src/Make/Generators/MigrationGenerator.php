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
use Milpa\DevTools\Make\OptInPackage;
use Milpa\DevTools\Make\PhpSource;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\PluginRegistration;
use Milpa\DevTools\Make\PluginSplice;
use Milpa\DevTools\Make\PluginSurgeon;
use Milpa\DevTools\Make\StubLocator;
use Milpa\DevTools\Make\StubRenderer;

/**
 * Generates a versioned SQL schema migration implementing `Milpa\Sql\MigrationInterface` under
 * `{appDir}/Plugins/{plugin}/Migrations/{name}.php`, and lists it in the `migrations()` of its plugin, which is where
 * `db:status` and `db:migrate` read from. A plugin that does not exist is written with it.
 */
final class MigrationGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly StubLocator $locator = new StubLocator(),
        private readonly PluginSplice $splice = new PluginSplice(),
    ) {
    }

    /** The `<what>` token this generator answers to: `'migration'`. */
    public function name(): string
    {
        return 'migration';
    }

    /**
     * Renders a runtime `MigrationInterface` class for `milpa/sql` and registers it in its plugin.
     *
     * @throws \RuntimeException for {@see Flavor::Legacy} or an installed app without milpa/sql
     */
    public function generate(GenerationContext $context): GenerationResult
    {
        $flavor = $this->detector->detect($context->root, $context->option('flavor'));

        if ($flavor !== Flavor::Runtime) {
            throw new \RuntimeException(
                'make:migration targets the runtime milpa/sql MigrationInterface contract and has no legacy convention; use --flavor=runtime.',
            );
        }

        [$namespace, $path] = OptInPackage::target($context, 'milpa/sql', 'Migrations');

        $snakeName = self::toSnakeCase($context->name);
        $table = $context->option('table') ?? self::deriveTable($snakeName);
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException(\sprintf('Invalid SQL table identifier "%s".', $table));
        }

        $nextSeq = $this->nextSequenceNumber(\dirname($path));
        $version = \sprintf('%04d_%s', $nextSeq, $snakeName);
        $description = $context->option('description') ?? ('Apply ' . str_replace('_', ' ', $snakeName));

        $contents = $this->renderer->render($this->locator->at($context->root)->path('migration.runtime.php.stub'), [
            'namespace' => $namespace,
            'plugin' => $context->plugin,
            'class' => $context->name,
            'version' => self::escapeSingleQuoted($version),
            'description' => self::escapeSingleQuoted($description),
            'table' => $table,
        ]);

        $fqcn = $namespace . '\\' . $context->name;
        [$plugin, $guidance] = $this->register($context, $fqcn, \dirname($path, 2) . "/{$context->plugin}.php");

        return new GenerationResult(
            files: [new PlannedFile($path, $contents), ...($plugin === null ? [] : [$plugin])],
            verifyKind: null,
            verifyTarget: $fqcn,
            flavor: Flavor::Runtime,
            guidance: $guidance,
        );
    }

    /**
     * Whether a plugin gives the house this migration: the class says it provides them, and its `migrations()` names this
     * one. The generator and the postcondition ask the same question.
     *
     * @param string $fqcn the migration, with its namespace
     */
    public static function registeredIn(string $pluginSource, string $fqcn): bool
    {
        try {
            return self::lists($pluginSource, $fqcn) && (new PhpSource($pluginSource))->implementing('Milpa\\Sql\\MigrationProviderInterface');
        } catch (\ParseError|\RuntimeException) {
            return false;
        }
    }

    private static function lists(string $pluginSource, string $fqcn): bool
    {
        try {
            return (new PhpSource($pluginSource))->uses($fqcn, 'migrations') !== [];
        } catch (\ParseError|\RuntimeException) {
            return false;
        }
    }

    /** @return array{?PlannedFile, string} the plugin that lists the migration, when it has to change, and what to do next */
    private function register(GenerationContext $context, string $fqcn, string $path): array
    {
        $next = '`php bin/coa db:status` and `php bin/coa db:migrate`. This SQL table is queried through `ConnectionInterface` '
            . '(`PdoConnection`); never give it the name of one a `TransactionalRepository` keeps, which it creates itself to hold '
            . 'JSON documents (`seq`, `id`, `doc`).';
        $entry = "new \\{$fqcn}(),";
        if (!is_file($path)) {
            $plugin = $this->renderer->render($this->locator->at($context->root)->path('plugin.standalone.runtime.php.stub'), [
                'namespace' => substr($fqcn, 0, -\strlen("\\Migrations\\{$context->name}")),
                'class' => $context->plugin,
                'metadataArgs' => '',
            ]);

            return [
                new PlannedFile($path, $this->splice->migrations($plugin, $entry)),
                PluginRegistration::guidance($context->plugin) . " Run {$next}",
            ];
        }

        $existing = (string) file_get_contents($path);
        if (self::registeredIn($existing, $fqcn)) {
            return [null, "Already registered: {$path} already lists {$context->name}. Run {$next}"];
        }
        try {
            $wired = self::lists($existing, $fqcn)
                ? (new PluginSurgeon())->ensureImplements($existing, 'Milpa\\Sql\\MigrationProviderInterface')
                : $this->splice->migrations($existing, $entry);

            return [new PlannedFile($path, $wired, merge: true), "Wired into {$path}. Run {$next}"];
        } catch (\RuntimeException $e) {
            return [null, "The migration could not be registered in {$path} ({$e->getMessage()}) — the file is left untouched, and "
                . 'until the plugin provides it `db:status` does not show it. Make it implement '
                . "\\Milpa\\Sql\\MigrationProviderInterface, list this in the array its migrations() returns, and run {$next}\n\n{$entry}\n"];
        }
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
