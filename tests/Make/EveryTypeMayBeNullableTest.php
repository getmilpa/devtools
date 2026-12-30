<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Make;

use Milpa\Command\Declaration\DeclaredOperation;
use Milpa\Data\EntityInterface;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\GeneratorInterface;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A resident writes `due:?datetime`, the way PHP writes a type that may be null, and `overrides:json` for an operation
 * because its entity takes it (getmilpa/framework#263). An entity and an operation read both, and what they write is
 * judged by who judges it in a house: the analyser at level 6, the derivation of an operation and the tool registry.
 */
final class EveryTypeMayBeNullableTest extends TestCase
{
    /** Each type with its modifiers, what an entity holds and what an operation receives. */
    private const TYPES = [
        'string' => ['string', 'string'], 'string:120' => ['string', 'string'], 'text' => ['string', 'string'],
        'int' => ['int', 'int'], 'bigint' => ['int', 'int'], 'bool' => ['bool', 'bool'], 'float' => ['float', 'float'],
        'decimal:10,2' => ['string', 'float'], 'date' => ['DateTime', 'string'], 'datetime' => ['DateTime', 'string'],
        'timestamp' => ['DateTime', 'string'], 'uuid' => ['string', 'string'], 'json' => ['array', 'array'],
    ];

    private static int $houses = 0;

    private string $root;

    private string $app;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-nullable-' . bin2hex(random_bytes(6));
        // One namespace per test: the generated classes are loaded into this process.
        $this->app = 'NullableHouse' . getmypid() . 'x' . ++self::$houses;
        mkdir($this->root, 0o775, true);
        file_put_contents($this->root . '/composer.json', json_encode(['autoload' => ['psr-4' => [$this->app . '\\' => 'src/']]], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAnEntityAndAnOperationTakeTheMarkOnTheType(): void
    {
        $marked = self::fields('?', '');
        $entity = $this->write(new EntityGenerator(), 'Rate', $marked);
        $operation = $this->write(new OperationGenerator(), 'ApplyRate', $marked);
        self::assertSame($entity, $this->write(new EntityGenerator(), 'Rate', self::fields('', '?')), 'the mark says the same on the name');
        self::assertSame($operation, $this->write(new OperationGenerator(), 'ApplyRate', self::fields('', '?')));

        foreach (array_values(self::TYPES) as $i => [$held, $received]) {
            self::assertStringContainsString("        public ?{$held} \$f{$i},\n", $entity);
            self::assertStringContainsString("        public readonly ?{$received} \$f{$i} = null,\n", $operation);
        }

        $schema = DeclaredOperation::from($this->load('Operations', 'ApplyRate'), static fn (string $type): object => new \stdClass())->inputSchema ?? [];
        self::assertArrayNotHasKey('required', $schema);
        self::assertSame(
            ['string', 'string', 'string', 'integer', 'integer', 'boolean', 'number', 'number', 'string', 'string', 'string', 'string', 'array'],
            array_column($schema['properties'], 'type'),
        );

        /** @var class-string<EntityInterface> $rate */
        $rate = $this->load('Entities', 'Rate');
        $empty = ['id' => 1] + array_fill_keys(array_map(static fn (int $i): string => "f{$i}", array_keys(array_values(self::TYPES))), null);
        self::assertSame($empty, $rate::fromArray(['id' => 1])->toArray(), 'a field nobody said is null, and never a value nobody gave');
        $full = ['id' => 1, 'f0' => 'a', 'f1' => 'b', 'f2' => 'c', 'f3' => 1, 'f4' => 2, 'f5' => false, 'f6' => 1.5, 'f7' => '10.20',
            'f8' => '2026-01-31T00:00:00+00:00', 'f9' => '2026-01-31T09:00:00+00:00', 'f10' => '2026-01-31T09:00:00+00:00', 'f11' => 'u', 'f12' => ['k' => [1]]];
        self::assertSame($full, $rate::fromArray($full)->toArray());
    }

    /** What is generated passes the analyser a house runs, and the same class without its document does not. */
    public function testWhatIsGeneratedPassesTheAnalyserAtLevelSix(): void
    {
        $this->write(new EntityGenerator(), 'Rate', self::fields('?', ''));
        $this->write(new EntityGenerator(), 'FullRate', self::fields('', ''));
        $this->write(new OperationGenerator(), 'ApplyRate', self::fields('?', ''));
        $full = $this->write(new OperationGenerator(), 'ApplyFullRate', self::fields('', '') . ', tags:json=[]');
        $undocumented = (string) preg_replace('/^ +\* @param array<mixed>.*\n/m', '', str_replace('ApplyFullRate', 'Undocumented', $full));
        file_put_contents($this->file('Operations', 'Undocumented'), $undocumented);

        self::assertSame(
            ['Undocumented.php missingType.iterableValue', 'Undocumented.php missingType.iterableValue'],
            $this->analyse(6),
        );
    }

    /** An entity of the Doctrine host says it in its column too. */
    public function testTheColumnOfALegacyEntityIsNullable(): void
    {
        $context = new GenerationContext('Rates', 'Rate', ['flavor' => 'legacy', 'fields' => self::fields('?', '')], $this->root);
        $code = (new EntityGenerator(doctrineAvailable: true))->generate($context)->files[0]->contents;

        self::assertSame(\count(self::TYPES), substr_count($code, ', nullable: true)]'));
        self::assertStringContainsString("type: 'decimal', precision: 10, scale: 2, nullable: true)]\n    private ?string \$f7 = null;", $code);
        self::assertStringContainsString("type: 'datetime', nullable: true)]\n    private ?DateTime \$f10 = null;", $code);
        self::assertStringContainsString("type: 'guid', nullable: true)]\n    private ?string \$f11 = null;", $code);
        self::assertStringContainsString("    /** @var array<string, mixed>|null */\n    #[ORM\\Column(type: 'json', nullable: true)]\n    private ?array \$f12 = null;", $code);
    }

    /** What the contract of a json input takes, asked to the registry an agent calls it through, and what is said of it. */
    public function testAJsonInputTakesAListAndItsAuthorIsTold(): void
    {
        $context = $this->context('ApplyOverrides', 'overrides:json, meta:?json, tags:json=[]');
        $result = (new OperationGenerator())->generate($context);
        $this->keep($result);
        self::assertStringContainsString(
            "    /**\n     * @param array<mixed> \$overrides\n     * @param array<mixed>|null \$meta\n     * @param array<mixed> \$tags\n     */\n    public function __construct(\n"
            . "        public readonly array \$overrides,\n        public readonly ?array \$meta = null,\n        public readonly array \$tags = [],\n    ) {",
            $result->files[0]->contents,
        );

        $operation = DeclaredOperation::from($this->load('Operations', 'ApplyOverrides'));
        self::assertSame([
            'type' => 'object',
            'required' => ['overrides'],
            'properties' => ['overrides' => ['type' => 'array'], 'meta' => ['type' => 'array', 'default' => null], 'tags' => ['type' => 'array', 'default' => []]],
        ], $operation->inputSchema);

        $registry = new ToolRegistry(new NullLogger());
        $registry->register('apply', 'Apply', $operation->inputSchema, static fn (array $arguments): array => ['ok' => true]);
        $caller = new ToolContext(principal: 'resident', channel: 'cli', scopes: ['*']);
        self::assertTrue($registry->call('apply', ['overrides' => [['key' => 'spring', 'value' => 5]]], $caller)->success);
        self::assertFalse($registry->call('apply', ['overrides' => ['spring' => 5]], $caller)->success);
        self::assertStringContainsString('does not: overrides:json, meta:json, tags:json. A json input is a JSON list', (string) $result->guidance);
        self::assertStringContainsString('refuses an object', (string) $result->guidance);
        self::assertStringNotContainsString('JSON list', (string) (new OperationGenerator())->generate($this->context('Apply', 'due:?date'))->guidance);
    }

    /** @return iterable<string, array{string}> */
    public static function whatIsNoField(): iterable
    {
        foreach (['?', 'f:?', '?f:?', 'f:??datetime', '??f:datetime', 'f:?unknown', 'f:?string:0', 'f:?string:-1', 'f:?decimal:0', 'f:?decimal:0,0',
            'f:?decimal:2,4', 'f:string:0', 'f:?json:5', 'f:datetime?', 'f:?Datetime'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('whatIsNoField')]
    public function testWhatIsNoFieldIsRefusedByBoth(string $field): void
    {
        foreach ([new EntityGenerator(), new OperationGenerator()] as $generator) {
            try {
                $generator->generate($this->context('Rate', 'ok:string, ' . $field));
                self::fail("«{$field}» was taken by make " . $generator->name());
            } catch (\InvalidArgumentException $refused) {
                self::assertNotSame('', $refused->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function defaultsNoJsonHas(): iterable
    {
        foreach (['f:json={}', 'f:json=[1]', "f:json='[]'", 'f:json=', 'f:json=null', 'f:?json=x'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('defaultsNoJsonHas')]
    public function testAJsonInputHasNoOtherDefaultThanTheEmptyList(string $field): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("«{$field}»");

        (new OperationGenerator())->generate($this->context('Rate', $field));
    }

    private static function fields(string $onType, string $onName): string
    {
        $types = array_keys(self::TYPES);

        return implode(', ', array_map(static fn (int $i, string $type): string => "{$onName}f{$i}:{$onType}{$type}", array_keys($types), $types));
    }

    private function context(string $name, string $fields): GenerationContext
    {
        return new GenerationContext('Rates', $name, ['flavor' => 'runtime', 'fields' => $fields, 'operation' => 'rates:apply'], $this->root);
    }

    /** Generates the class, keeps every file of it in the house, and returns its source. */
    private function write(GeneratorInterface $generator, string $name, string $fields): string
    {
        $result = $generator->generate($this->context($name, $fields));
        $this->keep($result);

        return $result->files[0]->contents;
    }

    private function keep(GenerationResult $result): void
    {
        foreach ($result->files as $file) {
            is_dir(\dirname($file->path)) || mkdir(\dirname($file->path), 0o775, true);
            file_put_contents($file->path, $file->contents);
        }
    }

    private function file(string $kind, string $class): string
    {
        return "{$this->root}/src/Plugins/Rates/{$kind}/{$class}.php";
    }

    /** @return class-string */
    private function load(string $kind, string $class): string
    {
        require_once $this->file($kind, $class);

        /** @var class-string */
        return "{$this->app}\\Plugins\\Rates\\{$kind}\\{$class}";
    }

    /** @return list<string> each finding: the file and what it is */
    private function analyse(int $level): array
    {
        $vendor = \dirname(__DIR__, 2) . '/vendor';
        $source = $this->root . '/src/Plugins/Rates';
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: {$level}\n    tmpDir: {$this->root}/cache\n    paths:\n        - {$source}/Entities\n        - {$source}/Operations\n");
        exec(implode(' ', array_map(escapeshellarg(...), [
            \PHP_BINARY, '-d', 'memory_limit=1G', $vendor . '/bin/phpstan', 'analyse', '--configuration=' . $this->root . '/phpstan.neon',
            '--autoload-file=' . $vendor . '/autoload.php', '--no-progress', '--error-format=json',
        ])) . ' 2>/dev/null', $output);
        $report = json_decode(implode("\n", $output), true);
        self::assertIsArray($report, 'the analyser answered');
        self::assertSame([], $report['errors']);
        $found = [];
        foreach ($report['files'] as $file => $said) {
            foreach ($said['messages'] as $message) {
                $found[] = basename($file) . ' ' . ($message['identifier'] ?? $message['message']);
            }
        }

        return $found;
    }
}
