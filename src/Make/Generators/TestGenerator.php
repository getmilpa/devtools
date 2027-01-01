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

namespace Milpa\DevTools\Make\Generators;

use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\Support\GeneratorSupport;

/**
 * Scaffold the behavioral judge of a class: `tests/Plugins/<Plugin>/<Class>Test.php`.
 *
 * ── WHY THE SCAFFOLD FAILS ON PURPOSE ────────────────────────────────────────────────────────────
 *
 * The landing gate runs this judge whenever its subject lands (`implement`/`edit`). A scaffold that
 * passed vacuously — an empty method, a `markTestIncomplete` — would GREEN-LIGHT every body the
 * moment the file exists: a judge that judges nothing, wearing a verdict. So the scaffold's one
 * test is `self::fail(...)` with instructions: it stays red for `test` and CI until somebody
 * declares what the class must DO. While the generated placeholder is still byte-for-byte untouched,
 * landing the subject reports `behavior unjudged` instead of deadlocking against PHPStan level 6;
 * any edit to the test restores the hard behavioral landing gate.
 *
 * The judge itself lands through the SAME gate (implement reaches `tests/Plugins/`), and the gate
 * knows a judge never judges itself — otherwise this red would be unlandable.
 *
 * ── THE JUDGE OF AN OPERATION HOLDS WHAT THE OPERATION WORKS THROUGH (greenhouse evidence/1156) ────
 *
 * The house says the judge comes before the body. Three real residents out of three, with their operations
 * scaffolded, spent their next fourteen to seventeen calls to the model finding out one thing the house knew: how
 * a test gets the repository `run()` receives. One never found it and filled no body. So when the class judged
 * is an operation of the plugin, the scaffold already builds that repository —in memory— and shows the call the
 * house makes. It still fails on purpose: what it must DO is the one thing no scaffold knows.
 *
 * A name that already ends in `Test` IS the judge. Appending the suffix again invents a class the
 * landing gate cannot find (`TareaServiceTest` → `TareaServiceTestTest`) and the guidance used to
 * teach the resulting cycle: fill that phantom, then land a body that does not exist.
 */
final class TestGenerator implements GeneratorInterface
{
    /** Supported repository parameter type names mapped to their canonical FQCN. */
    private const REPOSITORY_TYPES = [
        'repositoryinterface' => 'Milpa\\Data\\RepositoryInterface',
        'milpa\\data\\repositoryinterface' => 'Milpa\\Data\\RepositoryInterface',
        'atomicrepository' => 'Milpa\\Data\\AtomicRepository',
        'milpa\\data\\atomicrepository' => 'Milpa\\Data\\AtomicRepository',
    ];

    /** Sample literals for scalar constructor inputs in operation test stubs. */
    private const SAMPLES = ['string' => "'…'", 'int' => '1', 'float' => '1.0', 'bool' => 'true', 'array' => '[]'];

    /** The `<what>` token this generator answers to: `'test'`. */
    public function name(): string
    {
        return 'test';
    }

    /**
     * Compare the actual test with this generator's plan. A method name or
     * PHPUnit failure alone cannot establish that the scaffold is intact.
     *
     * @return array{code: string, file: string, sha256: string, message: string}|null
     *
     * @internal
     */
    public static function warning(PlannedFile $plan, string $file): ?array
    {
        if (($file !== $plan->path && !str_ends_with($file, '/' . $plan->path))
            || !str_contains($plan->contents, 'testDeclareWhatItMustDo') || !str_contains($plan->contents, 'self::fail(')
            || is_link($file) || !is_file($file) || @file_get_contents($file) !== $plan->contents) {
            return null;
        }
        return [
            'code' => 'untouched_test_scaffold',
            'file' => $plan->path,
            'sha256' => hash('sha256', $plan->contents),
            'message' => 'The generated test still fails by design. Replace the untouched placeholder testDeclareWhatItMustDo '
                . 'and its self::fail with behavioral assertions before delivery.',
        ];
    }

    /** Renders the judge scaffold and points the next step at the REAL target — never a cycle. */
    public function generate(GenerationContext $context): GenerationResult
    {
        $plugin = $context->plugin;
        [$judge, $target] = $this->judgeAndTarget($context->name);
        $path = "tests/Plugins/{$plugin}/{$judge}.php";
        $operation = $this->operation($context, $target);
        if ($operation !== null) {
            $testingHint = $this->hasTestingPackage($context->root)
                ? " For full plugin contract assertions over a booted Kernel, you may also use Milpa\\Testing\\TestApp::boot(plugins: [{$plugin}::class], config: ['storage' => ['driver' => 'memory']])."
                : '';

            return new GenerationResult(
                files: [new PlannedFile($path, $this->judgeOfAnOperation($plugin, $judge, $target, $operation))],
                guidance: "This judge (class {$judge}) will run when {$target} lands. "
                    . ($operation['repositories'] === [] ? 'It shows' : "It already holds what {$target}::run() works through — the "
                        . (\count($operation['repositories']) === 1 ? 'repository' : 'repositories') . ' of '
                        . implode(' and ', array_map(self::shortName(...), $operation['repositories'])) . ', in memory — and shows')
                    . " the call the house makes: fill it with `implement` declaring what {$target} must do. If it calls "
                    . "another operation of this plugin, land that one's body first: a judge runs over the house as it "
                    . 'is, and a scaffold answers ok: false.' . $testingHint,
            );
        }

        if ($target === $plugin && ($pluginJudge = $this->judgeOfAPlugin($context, $plugin, $judge, $target)) !== null) {
            return new GenerationResult(files: [new PlannedFile($path, $pluginJudge['contents'])], guidance: $pluginJudge['guidance']);
        }

        $contents = <<<PHP
<?php

declare(strict_types=1);

namespace App\\Tests\\Plugins\\{$plugin};

use PHPUnit\\Framework\\TestCase;

/**
 * The behavioral judge of {@see \\App\\Plugins\\{$plugin}\\{$target}}.
 *
 * The landing gate runs this file whenever {$target} lands: red restores the original byte for
 * byte, green is named in the landing's verdict. Declare here what the class must DO — not what
 * it looks like; the gate already judges shape.
 */
final class {$judge} extends TestCase
{
    public function testDeclareWhatItMustDo(): void
    {
        // Replace this with real behavior. It fails ON PURPOSE: a judge that judges nothing must
        // not green-light anything — until this is real, no body of {$target} lands past the gate.
        self::fail('this judge does not judge anything yet — declare what {$target} must DO');
    }
}

PHP;

        return new GenerationResult(
            files: [new PlannedFile($path, $contents)],
            guidance: $this->guidance($context, $judge, $target),
        );
    }

    /**
     * What the judge of an operation is scaffolded from, read from the operation's own source and from the entry
     * that lists it in its plugin — or `null` when the target is not an operation of this plugin.
     *
     * Read, never loaded: this runs in a copy of the house whose classes nothing autoloads here.
     *
     * @return array{fqcn: string, input: list<string>, optional: list<string>, hands: list<string>, repositories: array<string, string>, repositoryTypes: array<string, string>}|null
     */
    private function operation(GenerationContext $context, string $target): ?array
    {
        $dir = $context->root . '/src/Plugins/' . $context->plugin;
        $file = $dir . '/Operations/' . $target . '.php';
        $source = is_file($file) ? (string) file_get_contents($file) : '';
        if (!str_contains($source, '#[Operation(') || preg_match('/^namespace ([^;]+);/m', $source, $namespace) !== 1) {
            return null;
        }

        $parameter = '/(\??[A-Za-z_\\\\][A-Za-z0-9_\\\\|]*)\s+\$(\w+)(\s*=)?/';
        $input = $optional = $hands = $repositories = $repositoryTypes = [];
        if (preg_match('/function __construct\((.*?)\)\s*\{/s', $source, $constructor) === 1) {
            preg_match_all($parameter, $constructor[1], $fields, PREG_SET_ORDER);
            foreach ($fields as $field) {
                if (($field[3] ?? '') !== '') {
                    $optional[] = $field[2];
                } else {
                    $input[] = $field[2] . ': ' . self::sample($field[1]);
                }
            }
        }

        $pluginFile = $dir . '/' . $context->plugin . '.php';
        $handed = is_file($pluginFile) ? OperationGenerator::entitiesHandedTo((string) file_get_contents($pluginFile), $target) : [];
        if (preg_match('/function run\((.*?)\)\s*:/s', $source, $run) === 1) {
            $aliases = self::useAliases($source);
            preg_match_all($parameter, $run[1], $takes, PREG_SET_ORDER);
            foreach ($takes as $taken) {
                $entity = $handed[$taken[2]] ?? ($repositories === [] ? $handed[''] ?? null : null);
                $repoType = self::repositoryType($taken[1], $aliases);
                if ($entity !== null && $repoType !== null) {
                    $repositories[$taken[2]] = $entity;
                    $repositoryTypes[$taken[2]] = $repoType;
                    $hands[] = '$this->' . $taken[2];
                    continue;
                }
                $hands[] = "/* {$taken[1]} \${$taken[2]} */";
            }
        }

        return ['fqcn' => $namespace[1] . '\\' . $target, 'input' => $input, 'optional' => $optional, 'hands' => $hands, 'repositories' => $repositories, 'repositoryTypes' => $repositoryTypes];
    }

    /** @return array<string, string> */
    private static function useAliases(string $source): array
    {
        $aliases = [];
        preg_match_all('/^\s*use\s+(?!function\b|const\b)([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?:\s*\{([^}]+)\}|\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/m', GeneratorSupport::withoutComments($source), $imports, \PREG_SET_ORDER);
        foreach ($imports as $import) {
            foreach (($import[2] ?? '') !== '' ? array_filter(array_map(trim(...), explode(',', $import[2])), static fn (string $v): bool => $v !== '') : [''] as $item) {
                [$sub, $as] = $item === '' ? ['', $import[3] ?? ''] : array_pad(preg_split('/\s+as\s+/i', $item, 2) ?: [], 2, '');
                $fqcn = trim($import[1], '\\') . ($sub === '' ? '' : '\\' . ltrim($sub, '\\'));
                $aliases[strtolower($as !== '' ? $as : self::shortName($fqcn))] = $fqcn;
            }
        }

        return $aliases;
    }

    /**
     * Resolves a supported repository parameter type hint (short, aliased, qualified, or FQCN) to its canonical FQCN.
     *
     * @param array<string, string> $aliases
     */
    private static function repositoryType(string $type, array $aliases): ?string
    {
        $bare = ltrim($type, '?');
        $parts = explode('\\', ltrim($bare, '\\'), 2);
        $resolved = !str_starts_with($bare, '\\') && isset($aliases[$head = strtolower($parts[0])])
            ? $aliases[$head] . (isset($parts[1]) ? '\\' . $parts[1] : '')
            : ltrim($bare, '\\');

        return self::REPOSITORY_TYPES[strtolower($resolved)] ?? null;
    }

    /** The name of a class without its namespace. */
    private static function shortName(string $fqcn): string
    {
        return substr((string) strrchr('\\' . $fqcn, '\\'), 1);
    }

    /** A value of an input's type that the call can be made with — the judge's author replaces it. */
    private static function sample(string $type): string
    {
        $bare = ltrim($type, '?');

        return self::SAMPLES[$bare] ?? 'null /* ' . $bare . ' */';
    }

    /**
     * The judge of an operation: it holds what `run()` works through and shows the call the house makes.
     *
     * @param array{fqcn: string, input: list<string>, optional: list<string>, hands: list<string>, repositories: array<string, string>, repositoryTypes: array<string, string>} $operation
     */
    private function judgeOfAnOperation(string $plugin, string $judge, string $target, array $operation): string
    {
        $uses = [$operation['fqcn'], 'PHPUnit\\Framework\\TestCase'];
        $holds = '';
        $after = '$answer';
        if ($operation['repositories'] !== []) {
            array_push($uses, 'Milpa\\Data\\InMemoryRepository', ...array_values(array_unique($operation['repositoryTypes'])), ...array_values(array_unique($operation['repositories'])));
            $after = '$answer, and on what $this->' . implode(' and $this->', array_keys($operation['repositories']))
                . (\count($operation['repositories']) === 1 ? ' holds' : ' hold') . ' afterwards';
            $holds = self::repositoryScaffold($target, $operation['repositories'], $operation['repositoryTypes']);
        }
        $uses = self::imports($uses);
        $input = implode(', ', $operation['input']);
        $hands = implode(', ', $operation['hands']);
        $optional = $operation['optional'] === [] ? '' : '        // Left out of that call because it is optional: ' . implode(', ', $operation['optional']) . ".\n";

        return <<<PHP
<?php

declare(strict_types=1);

namespace App\\Tests\\Plugins\\{$plugin};

{$uses}

/**
 * The behavioral judge of {@see {$target}}.
 *
 * The landing gate runs this file whenever {$target} lands: red restores the original byte for
 * byte, green is named in the landing's verdict. Declare here what the class must DO — not what
 * it looks like; the gate already judges shape.
 *
 * It runs over the house as it is when {$target} lands. If it calls another operation of this plugin,
 * that one's body has to be in the house first: a scaffold answers `ok: false`, and no judge goes green
 * over that.
 */
final class {$judge} extends TestCase
{
{$holds}    public function testDeclareWhatItMustDo(): void
    {
        // {$target} is called here the way the house calls it — built with its input, and its run()
        // handed what it works through:
        //
        //     \$answer = (new {$target}({$input}))->run({$hands});
        //
{$optional}        // Assert on {$after}. Narrow nullable find() results with self::assertNotNull(\$row) before reading properties.
        //
        // Replace this with real behavior. It fails ON PURPOSE: a judge that judges nothing must
        // not green-light anything — until this is real, no body of {$target} lands past the gate.
        self::fail('this judge does not judge anything yet — declare what {$target} must DO');
    }
}

PHP;
    }

    /**
     * Renders typed repository properties and `setUp()` for an operation test class.
     *
     * @param array<string, string> $repositories
     * @param array<string, string> $repositoryTypes
     */
    private static function repositoryScaffold(string $target, array $repositories, array $repositoryTypes): string
    {
        $says = "    /**\n     * What {$target}::run() works through, as the house hands it — in memory here: a test stores nothing.\n     *\n     * ";
        $holds = $built = '';
        foreach ($repositories as $name => $fqcn) {
            $entity = self::shortName($fqcn);
            $repoShort = self::shortName($repositoryTypes[$name]);
            $holds .= ($holds === '' ? $says : '    /** ') . "@var {$repoShort}<{$entity}>" . ($holds === '' ? "\n    " : '') . " */\n"
                . "    private {$repoShort} \${$name};\n\n";
            $built .= "        \$this->{$name} = new InMemoryRepository({$entity}::class);\n";
        }

        return $holds . "    protected function setUp(): void\n    {\n{$built}    }\n\n";
    }

    /**
     * Plugin-level behavioral judge when `make what=test plugin=<P> name=<P>Test` targets the plugin
     * itself and entities already exist under `src/Plugins/<P>/Entities/`.
     *
     * Pre-wires typed `@var RepositoryInterface<Entity>` properties and `setUp()` in memory so
     * multi-operation flow tests start PHPStan Level 6/8 clean instead of hand-writing untyped
     * `RepositoryInterface` helpers (greenhouse decisions/0648).
     *
     * @return array{contents: string, guidance: string}|null
     */
    private function judgeOfAPlugin(GenerationContext $context, string $plugin, string $judge, string $target): ?array
    {
        [$appNamespace, $appDir] = GeneratorSupport::primaryNamespace($context->root);
        $pluginDir = $context->root . '/' . trim($appDir, '/') . '/Plugins/' . $plugin;
        if ($this->hasTestingPackage($context->root) && is_file($pluginDir . '/' . $plugin . '.php')) {
            return $this->judgeOfAPluginWithTestApp($appNamespace, $plugin, $judge, $target);
        }

        $entities = OperationGenerator::entitiesIn($pluginDir);
        if ($entities === []) {
            return null;
        }

        $uses = self::imports([
            'Milpa\\Data\\InMemoryRepository',
            'PHPUnit\\Framework\\TestCase',
            ...array_map(static fn (string $e): string => "{$appNamespace}\\Plugins\\{$plugin}\\Entities\\{$e}", $entities),
        ]);
        $propsBlock = implode("\n\n", array_map(
            static fn (string $e): string => "    /** @var InMemoryRepository<{$e}> */\n    private InMemoryRepository \$" . lcfirst($e) . 's;',
            $entities,
        ));
        $setupBlock = implode("\n", array_map(
            static fn (string $e): string => '        $this->' . lcfirst($e) . "s = new InMemoryRepository({$e}::class);",
            $entities,
        ));
        $entityList = implode(', ', $entities);

        $contents = <<<PHP
<?php

declare(strict_types=1);

namespace App\\Tests\\Plugins\\{$plugin};

{$uses}

/**
 * The behavioral judge of {@see \\{$appNamespace}\\Plugins\\{$plugin}\\{$target}}.
 *
 * Exercises the plugin's operations end to end against typed in-memory repositories.
 * Declare here what the plugin must DO — full lifecycle, state transitions, and guard refusals.
 */
final class {$judge} extends TestCase
{
{$propsBlock}

    protected function setUp(): void
    {
{$setupBlock}
    }

    public function testDeclareWhatItMustDo(): void
    {
        // Replace this with real end-to-end behavior covering every operation of {$plugin}.
        // Narrow nullable find() results with self::assertNotNull(\$row) before reading properties.
        // It fails ON PURPOSE: a judge that judges nothing must not green-light anything.
        self::fail('this judge does not judge anything yet — declare what {$target} must DO');
    }
}

PHP;

        return [
            'contents' => $contents,
            'guidance' => "This plugin judge (class {$judge}) already holds typed in-memory repositories for {$entityList}. "
                . "Fill it with `implement` declaring the end-to-end behavior of {$plugin}'s operations.",
        ];
    }

    /**
     * Opt-in `Milpa\Testing\TestApp` plugin judge when `milpa/testing` is installed in the house
     * (greenhouse evidence/1297). Leaves Control A (houses without `milpa/testing`) completely unchanged.
     *
     * @return array{contents: string, guidance: string}
     */
    private function judgeOfAPluginWithTestApp(string $appNamespace, string $plugin, string $judge, string $target): array
    {
        $pluginFqcn = "{$appNamespace}\\Plugins\\{$plugin}\\{$plugin}";
        $usesBlock = self::imports([$pluginFqcn, 'Milpa\\Testing\\TestApp', 'PHPUnit\\Framework\\TestCase']);

        $contents = <<<PHP
<?php

declare(strict_types=1);

namespace App\\Tests\\Plugins\\{$plugin};

{$usesBlock}

/**
 * The behavioral contract judge of {@see \\{$pluginFqcn}}.
 *
 * Boots a real isolated {@see TestApp} over in-memory storage so operations, declared effects,
 * scopes, and full domain lifecycles are verified end to end.
 */
final class {$judge} extends TestCase
{
    private TestApp \$app;

    protected function setUp(): void
    {
        \$this->app = TestApp::boot(
            plugins: [{$plugin}::class],
            config: ['storage' => ['driver' => 'memory']],
        );
    }

    public function testDeclareWhatItMustDo(): void
    {
        // Replace this with real contract assertions using \$this->app:
        //   \$this->app->assertHasOperation('domain:verb');
        //   \$this->app->assertOperationRequiresScopes('domain:verb', ['domain:write']);
        //   \$outcome = \$this->app->runOperation('domain:verb', [...])->assertOk();
        //   \$data = \$outcome->asArray(); // OperationOutcome is an object — read keys via asArray(), NOT \$outcome['...'] or \$outcome->result()
        //   \$this->app->runOperation('domain:verb', [...])->assertRefused('code');
        // It fails ON PURPOSE: a judge that judges nothing must not green-light anything.
        self::fail('this judge does not judge anything yet — declare what {$target} must DO');
    }
}

PHP;

        return [
            'contents' => $contents,
            'guidance' => "This plugin judge (class {$judge}) boots Milpa\\Testing\\TestApp with {$plugin} over in-memory storage. "
                . "Fill it with `implement` using \$this->app->assertHasOperation(), assertOperationRequiresScopes(), and runOperation()->assertOk()/assertRefused() (read returned array fields via \$outcome->asArray()) to verify {$plugin} end to end.",
        ];
    }

    /** @param list<string> $classes */
    private static function imports(array $classes): string
    {
        sort($classes);
        return implode("\n", array_map(static fn (string $class): string => "use {$class};", $classes));
    }

    /** Only the installed package list and the two dependency sections count. */
    private function hasTestingPackage(string $root): bool
    {
        $root = rtrim($root, '/');
        $packages = is_file($installed = $root . '/vendor/composer/installed.json') ? (json_decode((string) file_get_contents($installed), true)['packages'] ?? []) : [];
        $manifest = is_file($composer = $root . '/composer.json') ? json_decode((string) file_get_contents($composer), true) : null;

        return (is_array($packages) && in_array('milpa/testing', array_column($packages, 'name'), true))
            || (is_array($manifest['require'] ?? null) && array_key_exists('milpa/testing', $manifest['require']))
            || (is_array($manifest['require-dev'] ?? null) && array_key_exists('milpa/testing', $manifest['require-dev']));
    }

    /**
     * Splits `$name` into the judge class and the production class it judges.
     *
     * @return array{0: string, 1: string}
     */
    private function judgeAndTarget(string $name): array
    {
        $target = $name !== 'Test' && str_ends_with($name, 'Test') ? substr($name, 0, -4) : $name;

        return [$target . 'Test', $target];
    }

    /** Names the real target so missing targets never teach a circular implement loop. */
    private function guidance(GenerationContext $context, string $judge, string $target): string
    {
        return $this->targetExists($context, $target)
            ? "This judge (class {$judge}) will run when {$target} lands. Fill it with `implement` declaring what {$target} must do."
            : "No {$target} exists yet in plugin {$context->plugin}. Create the target first, or implement the judge (class {$judge}) and {$target} together.";
    }

    /** True when `$target.php` already lives under `src/Plugins/<plugin>/`. */
    private function targetExists(GenerationContext $context, string $target): bool
    {
        if (!is_dir($tree = $context->root . '/src/Plugins/' . $context->plugin)) {
            return false;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->getFilename() === $target . '.php') {
                return true;
            }
        }

        return false;
    }
}
