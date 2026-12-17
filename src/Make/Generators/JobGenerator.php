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
 * Generates an idempotent background job handler implementing `Milpa\Jobs\JobHandlerInterface` under
 * `{appDir}/Plugins/{plugin}/Jobs/{name}.php`.
 */
final class JobGenerator implements GeneratorInterface
{
    private StubLocator $stubs;

    public function __construct(
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly StubLocator $locator = new StubLocator(),
    ) {
        $this->stubs = $this->locator;
    }

    /** The `<what>` token this generator answers to: `'job'`. */
    public function name(): string
    {
        return 'job';
    }

    /**
     * Renders a runtime `JobHandlerInterface` class for `milpa/jobs`.
     *
     * @throws \RuntimeException when the detected/forced flavor is {@see Flavor::Legacy}
     */
    public function generate(GenerationContext $context): GenerationResult
    {
        $this->stubs = $this->locator->at($context->root);
        $flavor = $this->detector->detect($context->root, $context->option('flavor'));

        if ($flavor !== Flavor::Runtime) {
            throw new \RuntimeException(
                'make:job targets the runtime milpa/jobs JobHandlerInterface contract and has no legacy convention; use --flavor=runtime.',
            );
        }

        [$appNamespace, $appDir] = ComposerAutoload::primaryNamespace($context->root) ?? ['App', 'src'];
        $appDir = trim($appDir, '/');

        $namespace = $appNamespace . '\\Plugins\\' . $context->plugin . '\\Jobs';
        $path = $context->root . '/' . $appDir . '/Plugins/' . $context->plugin
            . '/Jobs/' . $context->name . '.php';

        $pluginSlug = self::toSnakeCase($context->plugin);
        $jobSlug = preg_replace('/_?(handler|job)$/', '', self::toSnakeCase($context->name));
        $normalizedJobSlug = \is_string($jobSlug) && $jobSlug !== '' ? $jobSlug : self::toSnakeCase($context->name);
        $jobType = $pluginSlug . '.' . $normalizedJobSlug;

        $contents = $this->renderer->render($this->stubs->path('job.runtime.php.stub'), [
            'namespace' => $namespace,
            'plugin' => $context->plugin,
            'class' => $context->name,
            'jobType' => $jobType,
        ]);

        $fqcn = $namespace . '\\' . $context->name;
        $guidance = "Register \\{$fqcn}::JOB_TYPE => new \\{$fqcn}() in your Milpa\\Jobs\\JobWorker handlers map, "
            . 'then process bounded batches with `php bin/coa jobs:work --max=20`.';

        return new GenerationResult(
            files: [new PlannedFile($path, $contents)],
            verifyKind: null,
            verifyTarget: $fqcn,
            flavor: Flavor::Runtime,
            guidance: $guidance,
        );
    }

    private static function toSnakeCase(string $value): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $value);

        return strtolower(\is_string($snake) ? $snake : $value);
    }
}
