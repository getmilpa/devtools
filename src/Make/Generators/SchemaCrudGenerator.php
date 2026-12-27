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
use Milpa\DevTools\Make\GeneratedMark;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\DevTools\Make\PluginRegistration;
use Milpa\DevTools\Make\PluginSplice;
use Milpa\DevTools\Make\Sql\AppDatabase;
use Milpa\DevTools\Make\Sql\SqlColumn;
use Milpa\DevTools\Make\Sql\SqlSchemaIntrospector;
use Milpa\DevTools\Make\StubLocator;
use Milpa\DevTools\Make\StubRenderer;
use Milpa\DevTools\Make\Support\GeneratorSupport;

/**
 * Makes a list, a form and a JSON API from an SQL table that already exists, and makes them again when it changes.
 *
 * {@see CrudGenerator} starts from the fields somebody types; this one starts from the table. What it writes is of two
 * kinds, and they never mix:
 *
 * - **Generated**: the table's columns and SQL, the controller, the page, its script and the contract of the rules.
 *   Each carries a {@see GeneratedMark}, and each run writes them again.
 * - **Yours**: `Rules/<Name>Rules.php`, the gate and what it recognises as a caller, and the plugin. The first run
 *   writes them. Once they are there they are not even planned again, so `--force` cannot reach them either.
 *
 * Every route is behind the gate, the reads included: the table was there before, and nobody said its rows are public.
 * `public-reads` opens the list and each row on purpose, the first time.
 */
final class SchemaCrudGenerator implements GeneratorInterface
{
    /** @param \PDO|null $pdo the database to read, or null to open the one `dsn` or the app's config names */
    public function __construct(
        private readonly ?\PDO $pdo = null,
        private readonly SqlSchemaIntrospector $schema = new SqlSchemaIntrospector(),
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly PluginSplice $splice = new PluginSplice(),
        private readonly StubLocator $locator = new StubLocator(),
    ) {
    }

    /** The `<what>` token this generator answers to: `'schema-crud'`. */
    public function name(): string
    {
        return 'schema-crud';
    }

    /**
     * Plans the screens of `table`, reading its columns first. Options: `table` (required), `dsn`, `namespace`,
     * `route` and `public-reads`.
     *
     * @throws \InvalidArgumentException when an option is missing or malformed
     * @throws \RuntimeException         when the table is not there or cannot be edited row by row, or the app follows
     *                                   the legacy convention, or the plugin serves that table under another name
     */
    public function generate(GenerationContext $context): GenerationResult
    {
        if ($this->detector->detect($context->root, $context->option('flavor')) !== Flavor::Runtime) {
            throw new \RuntimeException('schema-crud writes for the runtime convention only: pass --flavor=runtime if this app follows it');
        }
        $table = $context->option('table') ?? '';
        if ($table === '') {
            throw new \InvalidArgumentException('schema-crud starts from a table that exists: name it with table=<table>');
        }
        [$namespace, $directory] = GeneratorSupport::primaryNamespace($context->root);
        $namespace = trim($context->option('namespace') ?? $namespace, '\\');
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $namespace) !== 1) {
            throw new \InvalidArgumentException("«{$namespace}» is not a PHP namespace");
        }

        $columns = $this->schema->columns($this->pdo ?? AppDatabase::open($context->root, $context->option('dsn')), $table);
        $key = self::key($table, $columns);
        $home = $context->root . '/' . trim($directory, '/') . '/Plugins/' . $context->plugin;
        $plugin = $namespace . '\\Plugins\\' . $context->plugin;
        $vars = [
            'namespace' => $plugin,
            'pluginClass' => $context->plugin,
            'entity' => $context->name,
            'table' => $table,
            'title' => ucfirst(str_replace('_', ' ', $table)),
            'key' => $key,
            'columns' => self::described($columns),
            'mark' => str_repeat('0', 64),
        ];

        $stubs = $this->locator->at($context->root);
        $render = fn (string $stub, array $with): string => $this->renderer->render($stubs->path($stub), $with);
        $files = [];
        foreach ([
            "Crud/{$context->name}Table" => 'schema-crud-table',
            "Crud/{$context->name}Page" => 'schema-crud-page',
            "Crud/{$context->name}Script" => 'schema-crud-script',
            "Controllers/{$context->name}Controller" => 'schema-crud-controller',
            'Rules/RowRules' => 'schema-crud-rules-contract',
        ] as $file => $stub) {
            $files[] = new PlannedFile("{$home}/{$file}.php", GeneratedMark::stamp($render("{$stub}.runtime.php.stub", $vars)), generated: true);
        }
        foreach ([
            "Rules/{$context->name}Rules" => ['schema-crud-rules', $vars],
            "Http/{$context->name}Gate" => ['schema-crud-gate', $vars],
            "Http/{$context->name}Caller" => ['crud-caller', ['namespace' => $plugin . '\\Http', 'class' => $context->name . 'Caller']],
        ] as $file => [$stub, $with]) {
            // A file that is a person's by now is not in the plan at all, so nothing downstream can overwrite it.
            if (!file_exists("{$home}/{$file}.php")) {
                $files[] = new PlannedFile("{$home}/{$file}.php", $render("{$stub}.runtime.php.stub", $with));
            }
        }

        // An app may keep its own copy of one stub, from a version whose page still carried the script.
        $served = str_contains($render('schema-crud-controller.runtime.php.stub', $vars), "{$context->name}Script::");

        [$wiring, $guidance] = $this->wire($context, "{$home}/{$context->plugin}.php", $plugin, $table, $render);

        return new GenerationResult(
            files: $wiring === null ? $files : [...$files, $wiring],
            verifyKind: 'controller',
            verifyTarget: "{$plugin}\\Controllers\\{$context->name}Controller",
            flavor: Flavor::Runtime,
            guidance: implode(' ', array_filter([
                $guidance,
                "What a {$context->name} may hold is yours to say in {$home}/Rules/{$context->name}Rules.php; make never writes it again.",
                "When the table changes, run this again: the screens follow it and your rules stay.",
                'The screens open the database of the `sql` block of config/app.php, or of `storage`, or var/app.sqlite.',
                self::leftOut($columns),
                $served ? '' : "Your copy in stubs/schema-crud-controller.runtime.php.stub does not serve {$context->name}Script, which is the script of the form: bring that part of show() from the one of the package, or the form is sent without it.",
            ])),
        );
    }

    /**
     * The one column that names a row.
     *
     * @param list<SqlColumn> $columns
     */
    private static function key(string $table, array $columns): string
    {
        $keys = array_values(array_filter($columns, static fn (SqlColumn $column): bool => $column->key));
        if (\count($keys) !== 1 || $keys[0]->type === SqlColumn::BINARY) {
            throw new \RuntimeException("«{$table}» cannot be edited one row at a time: a screen needs a primary key of exactly one column that is not binary, and "
                . ($keys === [] ? 'this connection sees none' : 'its key is ' . implode(' + ', array_map(static fn (SqlColumn $column): string => $column->name, $keys))));
        }

        return $keys[0]->name;
    }

    /** @param list<SqlColumn> $columns */
    private static function described(array $columns): string
    {
        $lines = [];
        foreach ($columns as $column) {
            if ($column->type !== SqlColumn::BINARY) {
                $lines[] = "            '{$column->name}' => ['type' => '{$column->type}', 'length' => " . ($column->length ?? 'null')
                    . ", 'nullable' => " . var_export($column->nullable, true)
                    . ", 'default' => " . var_export($column->hasDefault, true)
                    . ", 'written' => " . var_export(!$column->automatic && !$column->generated, true) . '],';
            }
        }

        return implode("\n", $lines);
    }

    /** @param list<SqlColumn> $columns */
    private static function leftOut(array $columns): string
    {
        $binary = array_filter($columns, static fn (SqlColumn $column): bool => $column->type === SqlColumn::BINARY);

        $names = static fn (array $columns): string => implode(', ', array_map(static fn (SqlColumn $column): string => $column->name, $columns));
        $needed = array_filter($binary, static fn (SqlColumn $column): bool => !$column->nullable && !$column->hasDefault && !$column->generated);

        return $binary === [] ? '' : "Left out, because a form cannot hold bytes: {$names($binary)}."
            . ($needed === [] ? '' : " A new row cannot do without {$names($needed)}, so these screens can only change the rows that exist.");
    }

    /**
     * The plugin that registers the screens and declares their routes. One that already does is left alone, so a second
     * run never touches the file where a person may have opened a route or changed a word.
     *
     * @param \Closure(string, array<string, string>): string $render
     *
     * @return array{?PlannedFile, string}
     */
    private function wire(GenerationContext $context, string $path, string $plugin, string $table, \Closure $render): array
    {
        $exists = is_file($path);
        $source = $exists ? (string) file_get_contents($path) : $render('plugin.standalone.runtime.php.stub', [
            'namespace' => $plugin,
            'class' => $context->plugin,
            'metadataArgs' => '',
        ]);
        $name = $context->name;
        $open = $context->flag('public-reads');
        $wired = $source;
        $byHand = [];
        // A route names the controller too, with its action after it: that is not registering it.
        if (preg_match("/\\b{$name}Controller::class(?!\\s*,\\s*')/", $source) !== 1) {
            $statements = self::registration($plugin, $name);
            try {
                $wired = $this->splice->services($wired, $statements);
            } catch (\RuntimeException $e) {
                $byHand[] = "Add this to its boot() by hand ({$e->getMessage()}):\n\n{$statements}\n";
            }
        }
        if (preg_match("/\\b{$name}Controller::class\\s*,\\s*'/", $source) !== 1) {
            if (str_contains($source, "'{$table}_index'")) {
                throw new \RuntimeException("{$context->plugin} already has routes for «{$table}» that do not go to {$name}Controller: use the name they were made with, or another plugin");
            }
            $routes = self::routes($plugin, $name, $table, $context->option('route') ?? '/' . $table, $open);
            try {
                $wired = $this->splice->routes($wired, $routes);
            } catch (\RuntimeException $e) {
                $byHand[] = "Add these to its routes() by hand ({$e->getMessage()}):\n\n{$routes}\n";
            }
        }

        if ($wired === $source && $exists) {
            return [null, $byHand === [] ? "{$path} already has these screens, and was left as it is." : "{$path} was left as it is.\n\n" . implode("\n", $byHand)];
        }

        return [new PlannedFile($path, $wired, merge: $exists), implode(' ', array_filter([
            $exists ? "Wired into {$path}." : PluginRegistration::guidance($context->plugin),
            $open
                ? "Anyone can read the list and each row; writing needs a caller that {$name}Gate recognises."
                : "Every route needs a caller that {$name}Gate recognises, reading included: with no identity wired they answer 401. To let anyone read, take the gate off those routes, or start with public_reads.",
            ...$byHand,
        ]))];
    }

    private static function registration(string $plugin, string $name): string
    {
        return <<<PHP
            // The screens of {$name}. Its page takes your own words, and its table any other connection.
            \$this->container->registerService(\\{$plugin}\\Controllers\\{$name}Controller::class, new \\{$plugin}\\Controllers\\{$name}Controller(
                \\{$plugin}\\Crud\\{$name}Table::ofTheApp(\$this->container->get(\\Milpa\\Runtime\\Config::class)),
                new \\{$plugin}\\Rules\\{$name}Rules(),
                new \\{$plugin}\\Crud\\{$name}Page(),
            ));
            \$this->container->registerService(\\{$plugin}\\Http\\{$name}Gate::class, new \\{$plugin}\\Http\\{$name}Gate());
            PHP;
    }

    private static function routes(string $plugin, string $name, string $table, string $route, bool $open): string
    {
        $base = GeneratorSupport::singleQuoted(rtrim($route, '/'));
        $lines = [];
        // «new» comes before «{id}», which would match it too.
        foreach ([
            ['index', '', 'GET', 'index', $open],
            ['new', '/new', 'GET', 'blank', false],
            ['create', '', 'POST', 'create', false],
            ['show', '/{id}', 'GET', 'show', $open],
            // A form can only POST; a client of the API may PUT.
            ['update', '/{id}', 'PUT, POST', 'update', false],
            ['delete', '/{id}', 'DELETE', 'delete', false],
        ] as [$verb, $path, $methods, $action, $public]) {
            $methods = '\\Milpa\\Http\\HttpMethod::' . str_replace(', ', ', \\Milpa\\Http\\HttpMethod::', $methods);
            $lines[] = "new \\Milpa\\Http\\Routing\\Route(path: '" . ($base . $path === '' ? '/' : $base . $path) . "', methods: [{$methods}], name: '{$table}_{$verb}', "
                . ($public ? '' : "middleware: [\\{$plugin}\\Http\\{$name}Gate::class], ")
                . "handler: new \\Milpa\\Http\\Routing\\HandlerReference(\\{$plugin}\\Controllers\\{$name}Controller::class, '{$action}')),";
        }

        return implode("\n", $lines);
    }
}
