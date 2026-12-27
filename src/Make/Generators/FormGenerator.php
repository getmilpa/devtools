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
use Milpa\DevTools\Make\FieldParser;
use Milpa\DevTools\Make\FieldSpec;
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
use Milpa\DevTools\Make\Support\GeneratorSupport;
use Milpa\DevTools\Make\Surface;

/**
 * Generates a public web form that works as written: a page with CSRF protection, the entity it keeps, and the operation
 * behind both, which the terminal and MCP call too.
 *
 * The page comes from `milpa/forms` and its session from `milpa/web-security`, so an app without them is refused. The
 * entity is {@see EntityGenerator}'s, and so is its registration in a plugin that already exists.
 */
final class FormGenerator implements GeneratorInterface
{
    /** What a JSON Schema says of each field type. A type that is not here has no input in a form. */
    private const array TYPES = [
        'string' => ['string', null],
        'text' => ['string', null],
        'integer' => ['integer', null],
        'bigint' => ['integer', null],
        'boolean' => ['boolean', null],
        'float' => ['number', null],
        'decimal' => ['number', null],
        'date' => ['string', 'date'],
        'datetime' => ['string', 'date-time'],
    ];

    private const OPERATIONS = 'Milpa\\Command\\CommandProvider';

    private const ROUTES = 'Milpa\\Runtime\\Http\\RouteProviderInterface';

    public function __construct(
        private readonly EntityGenerator $entities = new EntityGenerator(),
        private readonly StubRenderer $renderer = new StubRenderer(),
        private readonly ConventionDetector $detector = new ConventionDetector(),
        private readonly StubLocator $locator = new StubLocator(),
        private readonly PluginSplice $splice = new PluginSplice(),
        private readonly FieldParser $parser = new FieldParser(),
    ) {
    }

    /** The `<what>` token this generator answers to: `'form'`. */
    public function name(): string
    {
        return 'form';
    }

    /**
     * Renders the entity, the controller and the plugin that wires them, or adds the form to the plugin that exists.
     *
     * @throws \RuntimeException         for {@see Flavor::Legacy} or an installed app without milpa/forms and milpa/web-security
     * @throws \InvalidArgumentException when a form cannot be made of what was declared, saying what to change
     */
    public function generate(GenerationContext $context): GenerationResult
    {
        if ($this->detector->detect($context->root, $context->option('flavor')) !== Flavor::Runtime) {
            throw new \RuntimeException('make:form targets the runtime milpa/forms contract and has no legacy convention; use --flavor=runtime.');
        }
        [$namespace, $target] = OptInPackage::target($context, 'milpa/forms', 'Controllers');
        OptInPackage::target($context, 'milpa/web-security', 'Controllers');

        $fields = $this->fields($context);
        $table = self::table($context);
        $operation = $this->operationName($context);
        $title = self::humanize($context->name);
        $base = Surface::route($context->option('route') ?? "/{$table}");
        $class = $context->name . 'FormController';
        $pluginNamespace = substr($namespace, 0, -\strlen('\\Controllers'));
        $entity = "{$pluginNamespace}\\Entities\\{$context->name}";
        $stub = $this->locator->at($context->root)->path('form-controller.runtime.php.stub');
        $controller = $this->renderer->render($stub, [
            'namespace' => $namespace,
            'class' => $class,
            'title' => $title,
            'base' => $base,
            'operationName' => $operation,
            'domain' => OperationGenerator::domainOf($operation),
            'description' => GeneratorSupport::singleQuoted($context->option('description') ?? "Save what the form «{$title}» asks for"),
            'properties' => implode("\n", array_map(
                static fn (FieldSpec $field): string => '                    ' . self::property($field, $pluginNamespace . '\\Enums\\'),
                $fields,
            )),
            'required' => implode(', ', array_map(
                static fn (FieldSpec $field): string => "'{$field->name}'",
                array_filter($fields, static fn (FieldSpec $field): bool => !$field->nullable),
            )),
            'blankOptionals' => self::blankOptionals($fields),
        ] + self::reference($stub, $class, $entity));

        $entityOptions = ['flavor' => 'runtime', 'public-when' => null] + $context->options;
        $made = $this->entities->generate(new GenerationContext($context->plugin, $context->name, $entityOptions, $context->root));
        $path = \dirname($target, 2) . "/{$context->plugin}.php";
        $files = array_values(array_filter($made->files, static fn (PlannedFile $file): bool => $file->path !== $path));
        $files[] = new PlannedFile(\dirname($target) . "/{$class}.php", $controller);

        $callers = "GET and POST {$base} serve the form, and `php bin/coa {$operation}` and MCP run the same operation. "
            . 'Anyone who can reach the page can send it: add your middleware to its route to close it.';
        if (is_file($path)) {
            $entityWiring = array_values(array_filter($made->files, static fn (PlannedFile $file): bool => $file->path === $path));
            [$plugin, $guidance] = $this->wire($context, $path, $entityWiring[0]->contents ?? null, "\\{$namespace}\\{$class}", "\\{$entity}", $base);
            $guidance = $guidance === null ? "Wired into {$path}. {$callers}" : $guidance . "\n\n" . $made->guidance;
        } else {
            $stub = $this->locator->at($context->root)->path('form-plugin.runtime.php.stub');
            $plugin = new PlannedFile($path, $this->renderer->render($stub, [
                'namespace' => $pluginNamespace,
                'class' => $context->plugin,
                'controllerNamespace' => $namespace,
                'controllerClass' => $class,
                'table' => $table,
                'base' => $base,
            ] + self::reference($stub, $context->plugin, $entity)));
            $guidance = PluginRegistration::guidance($context->plugin) . " {$callers} What is sent is kept in var/{$table}.json "
                . "until config/app.php has a 'storage' block.";
        }

        return new GenerationResult(
            files: [...$files, ...($plugin === null ? [] : [$plugin])],
            verifyKind: 'controller',
            verifyTarget: "{$namespace}\\{$class}",
            flavor: Flavor::Runtime,
            guidance: $guidance,
        );
    }

    /**
     * Whether the plugin does each part of the wiring already. The generator and the postconditions ask the same question.
     *
     * @return array{controller: bool, operation: bool, route: bool}
     */
    public static function wiredIn(string $plugin, GenerationContext $context): array
    {
        $found = self::found($plugin, $context);

        return [
            'controller' => $found['controller'],
            'operation' => $found['listed'] && $found['provider'],
            'route' => $found['routes'] !== [] && !\in_array(false, $found['routes'], true) && $found['served'],
        ];
    }

    /**
     * What the code of the plugin has of the form: its controller in the container, its operation in the list and its
     * routes, each with whether it is behind the stack of the form; and whether the plugin says it has operations and
     * routes, because the house reads the lists of nobody else.
     *
     * @return array{controller: bool, listed: bool, provider: bool, routes: list<bool>, served: bool}
     */
    private static function found(string $plugin, GenerationContext $context): array
    {
        $class = GeneratorSupport::primaryNamespace($context->root)[0] . "\\Plugins\\{$context->plugin}\\Controllers\\{$context->name}FormController";
        try {
            $source = new PhpSource($plugin);

            return [
                // With its instance after it. A route builds a reference with it, and its action comes after it.
                'controller' => array_filter($source->uses($class), static fn (int $at): bool => $source->follows($at, '::', 'class', ',')
                    && !$source->tokens[$at + 4]->is(T_CONSTANT_ENCAPSED_STRING) && !$source->tokens[$at - 3]->is(T_NEW)) !== [],
                'listed' => array_filter($source->uses($class, 'operations'), static fn (int $at): bool => $source->follows($at, '::', 'class', ')', '->', 'operation', '(')) !== [],
                'provider' => $source->implementing(self::OPERATIONS),
                'routes' => self::routesOf($source, self::table($context) . '_form'),
                'served' => $source->implementing(self::ROUTES),
            ];
        } catch (\ParseError|\RuntimeException) {
            return ['controller' => false, 'listed' => false, 'provider' => false, 'routes' => [], 'served' => false];
        }
    }

    /**
     * The routes of that name in `routes()`, and whether each is behind the stack of the form. What another route has,
     * or the rest of the file, says nothing about these.
     *
     * @return list<bool>
     */
    private static function routesOf(PhpSource $source, string $name): array
    {
        $stacks = $source->uses('Milpa\\Forms\\FormMiddlewareStack', 'routes');
        $routes = [];
        foreach ($source->uses('Milpa\\Http\\Routing\\Route', 'routes') as $at) {
            $open = $at + ($source->tokens[$at + 1]->is(T_DOUBLE_COLON) ? 3 : 1);
            if (!$source->tokens[$open]->is('(')) {
                continue;
            }
            $close = $source->closing($open);
            for ($i = $open + 1; $i < $close; ++$i) {
                if ($source->tokens[$i]->is(['(', '['])) {
                    $i = $source->closing($i);
                } elseif ($source->tokens[$i]->is(T_CONSTANT_ENCAPSED_STRING) && substr($source->tokens[$i]->text, 1, -1) === $name) {
                    $routes[] = array_filter($stacks, static fn (int $stack): bool => $open < $stack && $stack < $close) !== [];
                }
            }
        }

        return $routes;
    }

    /**
     * Adds what an existing plugin lacks of the form, each part on its own.
     *
     * @param ?string $registered the plugin once {@see EntityGenerator} registered the repository, when it had to
     *
     * @return array{?PlannedFile, ?string} the plugin when it changes, and what is left for a person, if anything is
     */
    private function wire(GenerationContext $context, string $path, ?string $registered, string $controller, string $entity, string $base): array
    {
        $existing = (string) file_get_contents($path);
        $plugin = $registered ?? $existing;
        $table = self::table($context);
        $wired = self::wiredIn($plugin, $context);
        ['listed' => $listed, 'routes' => $routes] = self::found($plugin, $context);
        // What is listed already is not listed again: the plugin only has to say that it has it.
        $says = static fn (string $interface): \Closure => static fn (string $plugin): string => (new PluginSurgeon())->ensureImplements($plugin, $interface);
        $parts = [
            'controller' => ['boot()', $this->splice->services(...), "\$this->container->registerService(\n"
                . "    {$controller}::class,\n"
                . "    new {$controller}(\$this->container->get({$entity}::class . 'Repository')),\n"
                . ');'],
            'operation' => ['what operations() returns', $listed ? $says(self::OPERATIONS) : $this->splice->operations(...), "\$this->container->get({$controller}::class)->operation(),"],
            'route' => ['what routes() returns', match (true) {
                $routes === [] => $this->splice->routes(...),
                \in_array(false, $routes, true) => static fn (): never => throw new \RuntimeException("the route '{$table}_form' is there without FormMiddlewareStack, so nothing checks who sends it: put this one in its place"),
                default => $says(self::ROUTES),
            }, "new \\Milpa\\Http\\Routing\\Route(\n"
                . "    path: '{$base}',\n"
                . "    methods: [\\Milpa\\Http\\HttpMethod::GET, \\Milpa\\Http\\HttpMethod::POST],\n"
                . "    name: '{$table}_form',\n"
                . "    middleware: \\Milpa\\Forms\\FormMiddlewareStack::forPath(\n"
                . "        '{$base}',\n"
                . "        (new \\Milpa\\Runtime\\Support\\RootResolver())->resolve() . '/var/csrf',\n"
                . "        new \\Nyholm\\Psr7\\Factory\\Psr17Factory(),\n"
                . "        cookiePolicy: new \\Milpa\\WebSecurity\\SessionCookiePolicy(cookieName: 'milpa_form_session', secure: true, allowInsecureLoopback: true),\n"
                . "    ),\n"
                . "    handler: new \\Milpa\\Http\\Routing\\HandlerReference({$controller}::class, 'index'),\n"
                . "),\n"
                . "new \\Milpa\\Http\\Routing\\Route(\n"
                . "    path: '{$base}.css',\n"
                . "    methods: [\\Milpa\\Http\\HttpMethod::GET],\n"
                . "    name: '{$table}_form_stylesheet',\n"
                . "    handler: new \\Milpa\\Http\\Routing\\HandlerReference({$controller}::class, 'stylesheet'),\n"
                . '),'],
        ];
        $missing = [];
        foreach ($parts as $part => [$place, $add, $code]) {
            try {
                $plugin = $wired[$part] ? $plugin : $add($plugin, $code);
            } catch (\RuntimeException $e) {
                $missing[] = "In {$place} ({$e->getMessage()}):\n\n{$code}";
            }
        }

        return [
            $plugin === $existing ? null : new PlannedFile($path, $plugin, merge: true),
            $missing === [] ? null : "The plugin at {$path} could not take the whole form, and until it does the form does not work. "
                . "Add this by hand (it needs no imports):\n\n" . implode("\n\n", $missing),
        ];
    }

    private static function table(GenerationContext $context): string
    {
        $table = $context->option('table') ?? strtolower($context->name) . 's';

        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $table) === 1 ? $table
            : throw new \InvalidArgumentException("«{$table}» is not a table name: write it with letters, digits and _");
    }

    /** @return non-empty-list<FieldSpec> */
    private function fields(GenerationContext $context): array
    {
        if (trim($context->option('public-when') ?? '') !== '') {
            throw new \InvalidArgumentException('a form takes no «public_when»: whoever sends it would decide what the app shows. Scaffold what shows the rows on its own');
        }
        $fields = $this->parser->parse($context->option('fields') ?? '', supportsRelations: false);
        foreach ($fields as $field) {
            if ($field->kind !== 'enum' && !isset(self::TYPES[$field->columnType])) {
                throw new \InvalidArgumentException("field '{$field->name}' is {$field->columnType}, and a form has no input for it — leave it out, or declare what it holds as fields of their own");
            }
            if ($field->name === '_csrf') {
                throw new \InvalidArgumentException("field '_csrf' is the form's own token — choose a different name");
            }
        }

        return $fields ?: throw new \InvalidArgumentException('a form needs «fields»: what it asks for, as <name>:<type>, separated by commas');
    }

    private function operationName(GenerationContext $context): string
    {
        $given = trim($context->option('operation') ?? '');
        $name = $given !== '' ? $given
            : GeneratorSupport::kebab($context->plugin) . ':submit_' . GeneratorSupport::snake($context->name);

        return OperationGenerator::operationName(new GenerationContext($context->plugin, $context->name, ['operation' => $name], $context->root));
    }

    /** The entry of one field in `properties`. */
    private static function property(FieldSpec $field, string $enums): string
    {
        [$type, $format] = self::TYPES[$field->kind === 'enum' ? 'string' : $field->columnType];
        $format ??= $field->kind !== 'enum' && $field->columnType === 'string' && preg_match('/(\A|_)email\z/', $field->name) === 1 ? 'email' : null;
        $free = $field->kind !== 'enum' && \in_array($field->columnType, ['string', 'text'], true);
        $length = $field->columnType === 'text' ? 2000 : ($field->modifiers['length'] ?? null);
        // An optional choice needs a way to choose nothing.
        $cases = "array_column(\\{$enums}{$field->target}::cases(), 'value')";

        $schema = array_filter([
            'type' => "'{$type}'",
            // The label of the input, where the name of the field does not say how to write it.
            'description' => $field->columnType === 'datetime' ? "'" . self::humanize($field->name) . " (like 2026-01-31T09:00:00Z)'" : null,
            'nullable' => $field->nullable ? 'true' : null,
            'minLength' => $free && !$field->nullable ? '1' : null,
            'maxLength' => $length === null ? null : (string) $length,
            'format' => $format === null ? null : "'{$format}'",
            'enum' => $field->kind !== 'enum' ? null : ($field->nullable ? "['', ...{$cases}]" : $cases),
        ], static fn (?string $value): bool => $value !== null);

        return "'{$field->name}' => [" . implode(', ', array_map(
            static fn (string $key, string $value): string => "'{$key}' => {$value}",
            array_keys($schema),
            $schema,
        )) . '],';
    }

    /**
     * A page sends every text input, and the ones left empty as ''. An optional one that says nothing is null.
     *
     * @param list<FieldSpec> $fields
     */
    private static function blankOptionals(array $fields): string
    {
        $names = array_map(static fn (FieldSpec $field): string => "'{$field->name}'", array_filter(
            $fields,
            static fn (FieldSpec $field): bool => $field->nullable && ($field->kind === 'enum' || self::TYPES[$field->columnType][0] === 'string'),
        ));

        return $names === [] ? '' : "        // The page sends an input left empty as ''.\n"
            . '        foreach ([' . implode(', ', $names) . "] as \$optional) {\n"
            . "            \$input[\$optional] = (\$input[\$optional] ?? '') === '' ? null : \$input[\$optional];\n"
            . "        }\n";
    }

    /**
     * How a stub names the entity: as it is, or as `<Name>Entity` where the file already has something of that name.
     *
     * @return array{entityImport: string, entityRef: string}
     */
    private static function reference(string $stub, string $class, string $entity): array
    {
        $name = substr($entity, (int) strrpos($entity, '\\') + 1);
        $taken = strcasecmp($name, $class) === 0
            || preg_match('/^use [^;]*\\\\' . preg_quote($name, '/') . ';/mi', (string) file_get_contents($stub)) === 1;

        return $taken
            ? ['entityImport' => "{$entity} as {$name}Entity", 'entityRef' => "{$name}Entity"]
            : ['entityImport' => $entity, 'entityRef' => $name];
    }

    /** `SupportTicket` and `support_ticket` as «Support ticket». */
    private static function humanize(string $name): string
    {
        return ucfirst(str_replace('_', ' ', GeneratorSupport::snake($name)));
    }
}
