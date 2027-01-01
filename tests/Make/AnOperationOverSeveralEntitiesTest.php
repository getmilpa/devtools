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

use Milpa\Data\InMemoryRepository;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Generators\PluginGenerator;
use Milpa\DevTools\Make\Markers;
use Milpa\DevTools\Tests\Fixtures\ResolverToldTheName;
use Milpa\Interfaces\Di\DIContainerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * `make what=operation entity=Organization,PlanRule` (getmilpa/framework#271).
 *
 * Two real builds wrote operations over two entities, and the scaffold had a way to hand one. There is one repository
 * per entity and one interface for all of them, so what tells them apart is the name of the parameter: the scaffold
 * names them, and the entry that lists the operation resolves by that name.
 */
final class AnOperationOverSeveralEntitiesTest extends TestCase
{
    private static int $n = 0;

    private string $root;
    private string $plugin;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-several-' . uniqid();
        mkdir($this->root, 0o775, true);
        file_put_contents($this->root . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
        // One plugin name per test: the generated classes are loaded into this process.
        $this->plugin = 'Planes' . (++self::$n) . 'x' . getmypid();
        $this->write((new PluginGenerator())->generate(new GenerationContext($this->plugin, $this->plugin, ['flavor' => 'runtime'], $this->root)));
        foreach (['Organization' => 'slug:string', 'PlanRule' => 'cap:int', 'Seat' => 'email:string'] as $entity => $fields) {
            $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, $entity, ['flavor' => 'runtime', 'fields' => $fields], $this->root)));
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testRunReceivesTheRepositoryOfEachEntityUnderItsOwnName(): void
    {
        $operation = $this->written('Override', ['entity' => 'Organization, PlanRule', 'fields' => 'id:int']);

        foreach (['Organization', 'PlanRule'] as $entity) {
            self::assertStringContainsString("use App\\Plugins\\{$this->plugin}\\Entities\\{$entity};\n", $operation);
            self::assertStringContainsString("Entity contract: new {$entity}(", $operation);
            self::assertStringContainsString("RepositoryInterface<{$entity}>::find() returns {$entity}|null", $operation);
        }
        self::assertSame(1, substr_count($operation, "use Milpa\\Data\\RepositoryInterface;\n"));
        self::assertStringNotContainsString('Seat', $operation, 'an entity nobody named is not handed');
        self::assertStringContainsString(
            "    /**\n     * @param RepositoryInterface<Organization> \$organizations\n     * @param RepositoryInterface<PlanRule> \$planRules\n     *\n     * @return array<string, mixed>\n     */\n"
            . '    public function run(RepositoryInterface $organizations, RepositoryInterface $planRules): array',
            $operation,
        );
    }

    public function testItsEntryResolvesEachRepositoryByTheNameOfItsParameter(): void
    {
        $this->written('Override', ['entity' => 'Organization,PlanRule']);

        $entities = "\\App\\Plugins\\{$this->plugin}\\Entities\\";
        self::assertStringContainsString(
            "            \\Milpa\\Command\\Declaration\\DeclaredOperation::from(\\App\\Plugins\\{$this->plugin}\\Operations\\Override::class, "
            . "fn (string \$type, string \$name): object => (\$type === \\Milpa\\Data\\RepositoryInterface::class || \$type === 'Milpa\\\\Data\\\\AtomicRepository') "
            . "? \$this->container->get(match (\$name) { 'organizations' => {$entities}Organization::class . 'Repository', 'planRules' => {$entities}PlanRule::class . 'Repository', default => \$type }) "
            . ": \$this->container->get(\$type)),\n",
            $this->pluginSource(),
            'and what is no repository is found by its class, as ever',
        );
    }

    public function testMultiEntityResolverHandlesAtomicRepositoryByParameterNameAndFailsClosedOnUnknownName(): void
    {
        $entry = OperationGenerator::entry(
            "App\\Plugins\\{$this->plugin}\\Operations\\Override",
            [
                "App\\Plugins\\{$this->plugin}\\Entities\\Organization",
                "App\\Plugins\\{$this->plugin}\\Entities\\PlanRule",
            ],
        );
        self::assertSame(1, preg_match('/fn \(string \$type, string \$name\): object => .+(?=\),$)/', $entry, $m));

        $asked = [];
        $container = $this->createStub(DIContainerInterface::class);
        $container->method('get')->willReturnCallback(static function (string $id) use (&$asked): object {
            $asked[] = $id;

            return new \stdClass();
        });
        $holder = new class ($container, $m[0]) {
            /** @var \Closure(string, string): object */
            public \Closure $resolver;

            public function __construct(private readonly DIContainerInterface $container, string $expr)
            {
                /** @var \Closure(string, string): object $fn */
                $fn = eval("return {$expr};");
                $this->resolver = $fn;
            }
        };

        ($holder->resolver)('Milpa\\Data\\AtomicRepository', 'organizations');
        ($holder->resolver)('Milpa\\Data\\AtomicRepository', 'planRules');
        ($holder->resolver)('Milpa\\Data\\AtomicRepository', 'unknown');
        ($holder->resolver)('ArrayObject', 'arrayObject');

        self::assertSame([
            "App\\Plugins\\{$this->plugin}\\Entities\\OrganizationRepository",
            "App\\Plugins\\{$this->plugin}\\Entities\\PlanRuleRepository",
            'Milpa\\Data\\AtomicRepository',
            'ArrayObject',
        ], $asked);
    }

    /** THE DEFECT, END TO END: the scaffolded plugin lists it, the house calls it, and each parameter has its own. */
    public function testCalledThroughItsPluginEachParameterReceivesItsOwnRepository(): void
    {
        self::needsTheNameOfTheParameter();
        $this->written('Override', ['entity' => 'PlanRule,Organization', 'needs' => 'ArrayObject', 'fields' => 'slug:string']);
        $file = $this->file('Operations/Override');
        file_put_contents($file, (string) preg_replace(
            "/return \\['ok' => false.*?\\];/s",
            "return ['ok' => true, 'rules' => \$planRules->all(), 'organizations' => \$organizations->all(), 'with' => \\count(\$arrayObject)];",
            (string) file_get_contents($file),
            -1,
            $filled,
        ));
        self::assertSame(1, $filled, 'the scaffold answers once, and that is what is filled');

        $entities = "App\\Plugins\\{$this->plugin}\\Entities\\";
        foreach (['Entities/Organization', 'Entities/PlanRule', 'Operations/Override', $this->plugin] as $class) {
            require_once $this->file($class);
        }
        $repositories = [];
        foreach (['Organization' => ['slug' => 'acme'], 'PlanRule' => ['cap' => 7]] as $entity => $row) {
            $class = $entities . $entity;
            self::assertTrue(is_subclass_of($class, \Milpa\Data\EntityInterface::class));
            $repositories[$class . 'Repository'] = new InMemoryRepository($class);
            $repositories[$class . 'Repository']->save($class::fromArray($row));
        }
        $container = $this->createStub(DIContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id): object => $repositories[$id] ?? new $id());
        $plugin = "App\\Plugins\\{$this->plugin}\\{$this->plugin}";

        $answer = ((new $plugin($container))->operations()[0]->handler)(['slug' => 'acme']);

        self::assertInstanceOf($entities . 'Organization', $answer['organizations'][0]);
        self::assertInstanceOf($entities . 'PlanRule', $answer['rules'][0]);
        self::assertSame('acme', $answer['organizations'][0]->slug);
        self::assertSame(7, $answer['rules'][0]->cap);
        self::assertSame(0, $answer['with']);
    }

    /** What the plugin hands is read back from its entry: which entity, for which parameter. */
    public function testWhatAnEntryHandsIsReadBackByTheNameOfTheParameter(): void
    {
        // One by its type and one by its class stand before the one by name: what is read of each is its own entry.
        $this->written('Invite', ['entity' => 'Seat']);
        $this->written('Ping', []);
        $this->written('Override', ['entity' => 'Organization,PlanRule']);
        $source = $this->pluginSource();
        $entities = "App\\Plugins\\{$this->plugin}\\Entities\\";

        self::assertSame(['organizations' => $entities . 'Organization', 'planRules' => $entities . 'PlanRule'], OperationGenerator::entitiesHandedTo($source, 'Override'));
        self::assertSame(['' => $entities . 'Seat'], OperationGenerator::entitiesHandedTo($source, 'Invite'), 'one is handed by its type, whatever its parameter is called');
        self::assertSame([], OperationGenerator::entitiesHandedTo($source, 'Ping'));
        self::assertSame($entities . 'PlanRule', OperationGenerator::entityHandedTo($source, 'Override', 'planRules'));
        self::assertNull(OperationGenerator::entityHandedTo($source, 'Override', 'rules'), 'a name its entry does not have is handed nothing');
        self::assertNull(OperationGenerator::entityHandedTo($source, 'Override'), 'and none of several is taken for the one');
        self::assertSame($entities . 'Seat', OperationGenerator::entityHandedTo($source, 'Invite'));
        self::assertSame($entities . 'Seat', OperationGenerator::entityHandedTo($source, 'Invite', 'anything'));
        self::assertNull(OperationGenerator::entityHandedTo($source, 'Ping'));

        // One someone laid out in their own way, asking the container in each arm, says the same.
        $laidOut = (string) preg_replace("/' => (\\\\App[^,]+'Repository')/", "'\n    => \$this->container->get(\$1)", $source, -1, $arms);
        $laidOut = str_replace(['match ($name) { ', ', default', ' }) '], ["match(\$parameter) {\n    ", ",\n    default", ",\n}) "], $laidOut, $changes);
        self::assertSame([2, 3], [$arms, $changes]);
        self::assertSame(['organizations' => $entities . 'Organization', 'planRules' => $entities . 'PlanRule'], OperationGenerator::entitiesHandedTo($laidOut, 'Override'));
        self::assertSame(['' => $entities . 'Seat'], OperationGenerator::entitiesHandedTo($laidOut, 'Invite'));
    }

    /** @return iterable<string, array{string}> what a plugin may carry after its entries and is none of them */
    public static function whatIsNoEntry(): iterable
    {
        yield 'a match over a status' => ["match (\$status) { 'open' => 1, 'closed' => 0, default => -1 }"];
        yield 'a match that names a repository' => ["\$this->container->get(match (\$status) { 'open' => \\App\\Other\\Entities\\Ticket::class . 'Repository', default => 'none' })"];
        yield 'a repository of its own' => ["\$this->container->get(\\App\\Other\\Entities\\Ticket::class . 'Repository')"];
    }

    /**
     * AN ENTRY ENDS WHERE ITS CALL DOES. What a plugin does elsewhere is not what its entry hands, and a plugin with a
     * `match` in any method lost the entity of every operation listed before it.
     */
    #[DataProvider('whatIsNoEntry')]
    public function testWhatThePluginDoesElsewhereIsNotWhatItsEntryHands(string $elsewhere): void
    {
        $this->written('Override', ['entity' => 'Organization,PlanRule']);
        $this->written('Invite', ['entity' => 'Seat']);
        $this->written('Ping', []);
        $source = $this->pluginSource();
        $end = (int) strrpos($source, '}');
        $entities = "App\\Plugins\\{$this->plugin}\\Entities\\";

        foreach ([
            'in a method after them' => substr($source, 0, $end) . "\n    private function weigh(string \$status): mixed\n    {\n        return {$elsewhere};\n    }\n}\n",
            'in a comment beside them' => str_replace(['Invite::class,', 'Ping::class,'], ["Invite::class, /* {$elsewhere} */", "Ping::class, // {$elsewhere}\n"], $source),
            'in an entry commented out before them' => str_replace('return [', "return [\n            // DeclaredOperation::from(Ping::class, fn (string \$type): object => {$elsewhere}),\n            // DeclaredOperation::from(Invite::class, fn (string \$type): object => {$elsewhere}),", $source),
            'in a list of classes before them' => str_replace('return [', "\$known = [Ping::class, Invite::class, {$elsewhere}];\n\n        return [", $source),
        ] as $where => $plugin) {
            self::assertNotSame($source, $plugin, $where);
            self::assertSame(['' => $entities . 'Seat'], OperationGenerator::entitiesHandedTo($plugin, 'Invite'), $where);
            self::assertSame($entities . 'Seat', OperationGenerator::entityHandedTo($plugin, 'Invite'), $where);
            self::assertSame([], OperationGenerator::entitiesHandedTo($plugin, 'Ping'), $where);
            self::assertSame(['organizations', 'planRules'], array_keys(OperationGenerator::entitiesHandedTo($plugin, 'Override')), $where);

            file_put_contents($this->file($this->plugin), $plugin);
            self::assertStringContainsString('nothing to add.', (string) $this->make('Invite', ['entity' => 'Seat'])->guidance, $where);
        }
    }

    /** One entity is read however its entry finds it, and several that go by no name are not taken for one. */
    public function testAnEntryWrittenByHandIsReadToo(): void
    {
        $seat = "\\App\\Seating\\Entities\\Seat::class . 'Repository'";
        $read = static fn (string $resolver): array => OperationGenerator::entitiesHandedTo("<?php return [DeclaredOperation::from(\n    Invite::class,\n    {$resolver},\n)];", 'Invite');

        foreach ([
            "fn (string \$type): object => \$type === RepositoryInterface::class\n        ? \$this->container->get({$seat})\n        : \$this->container->get(\$type)",
            "fn (string \$type): object => \$this->container->get(match (\$type) {\n        RepositoryInterface::class => {$seat},\n        default => \$type,\n    })",
            "function (string \$type): object {\n        \$say = 'closed :)';\n        \$id = {$seat};\n\n        return \$this->container->get(\$type === RepositoryInterface::class ? \$id : \$type);\n    }",
        ] as $resolver) {
            self::assertSame(['' => 'App\\Seating\\Entities\\Seat'], $read($resolver), $resolver);
        }
        $two = "fn (string \$type, string \$name): object => \$this->container->get(\$name === 'seats' ? {$seat} : \\App\\Seating\\Entities\\Guest::class . 'Repository')";
        self::assertSame([], $read($two), 'which is whose is not guessed');
        self::assertSame([], OperationGenerator::entitiesHandedTo("<?php return [DeclaredOperation::from(Invite::class, fn (string \$type): object => \$this->container->get({$seat}", 'Invite'), 'and a call that never ends hands nothing');
    }

    /** A list someone wrote by hand, with no anchor in it, receives the entry too — before and after one by name. */
    public function testAListWrittenByHandReceivesTheEntry(): void
    {
        $this->written('Invite', ['entity' => 'Seat']);
        foreach (['Override' => 'Organization,PlanRule', 'Remove' => 'Seat'] as $class => $entity) {
            file_put_contents($this->file($this->plugin), str_replace('            // {' . Markers::OPERATIONS . "}\n", '', $this->pluginSource()));
            $this->written($class, ['entity' => $entity]);
        }

        self::assertSame(3, substr_count($this->pluginSource(), 'DeclaredOperation::from('));
        self::assertCount(2, OperationGenerator::entitiesHandedTo($this->pluginSource(), 'Override'));
        self::assertCount(1, OperationGenerator::entitiesHandedTo($this->pluginSource(), 'Remove'));
        exec(escapeshellarg(\PHP_BINARY) . ' -l ' . escapeshellarg($this->file($this->plugin)) . ' 2>&1', $said, $exit);
        self::assertSame(0, $exit, implode("\n", $said));
    }

    /** @return iterable<string, array{string, string}> */
    public static function listsThatAreNotEntities(): iterable
    {
        yield 'one the plugin does not have' => ['Organization,Invoice', '«Invoice» is not an entity of plugin'];
        yield 'the first the plugin does not have' => ['Invoice,Organization', '«Invoice» is not an entity of plugin'];
        yield 'a path' => ['Organization,../Entities/PlanRule', '«../Entities/PlanRule» is not an entity of plugin'];
        yield 'a namespace' => ['Organization,\PlanRule', '«\PlanRule» is not an entity of plugin'];
        yield 'nothing after a comma' => ['Organization,', 'entity «Organization,» has a comma with no name beside it'];
        yield 'nothing before a comma' => [',Organization', 'entity «,Organization» has a comma with no name beside it'];
        yield 'nothing between two' => ['Organization, ,PlanRule', 'entity «Organization, ,PlanRule» has a comma with no name beside it'];
        yield 'commas alone' => [',', 'entity «,» has a comma with no name beside it'];
        yield 'the same twice' => ['Organization,PlanRule,Organization', '«Organization» is named twice in entity'];
    }

    #[DataProvider('listsThatAreNotEntities')]
    public function testAListThatIsNotOfEntitiesIsRefusedWhole(string $entity, string $said): void
    {
        $before = $this->pluginSource();
        try {
            $this->make('Override', ['entity' => $entity]);
            self::fail("«{$entity}» was taken for a list of entities");
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString($said, $refused->getMessage());
        }
        self::assertSame($before, $this->pluginSource());
    }

    /** PHP does not tell `PlanRule` from `planRule`, and both would be `$planRules`. */
    public function testTheSameEntityInAnotherCaseIsTheSame(): void
    {
        copy($this->file('Entities/PlanRule'), $this->file('Entities/planRule'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«planRule» is named twice in entity');

        $this->make('Override', ['entity' => 'PlanRule,planRule']);
    }

    /** A class of `needs` never takes the parameter of a repository: two of one name is a file that does not load. */
    public function testWhatItNeedsBesidesDoesNotTakeTheNameOfARepository(): void
    {
        $two = $this->written('Override', ['entity' => 'Organization,PlanRule', 'needs' => 'App\\Rules\\PlanRules, App\\Mail\\Mailer']);
        $one = $this->written('Invite', ['entity' => 'Seat', 'needs' => 'App\\Seating\\Seats']);

        self::assertStringContainsString('run(RepositoryInterface $organizations, RepositoryInterface $planRules, \\App\\Rules\\PlanRules $planRules2, \\App\\Mail\\Mailer $mailer): array', $two);
        self::assertStringContainsString('run(RepositoryInterface $seats, \\App\\Seating\\Seats $seats2): array', $one);
    }

    /** What an entry cannot tell apart is not scaffolded: `milpa/command` refuses it, and the house would not boot. */
    #[TestWith(['Seat', 'App\\Mail\\Mailer, \\App\\Mail\\Mailer', '«App\\Mail\\Mailer» is named twice in needs'])]
    #[TestWith(['Seat', 'App\\Mail\\Mailer,app\\mail\\mailer', '«app\\mail\\mailer» is named twice in needs'])]
    #[TestWith([null, 'ArrayObject,ArrayObject', '«ArrayObject» is named twice in needs'])]
    #[TestWith(['Seat', '\\Milpa\\Data\\RepositoryInterface', 'name each entity in entity=<Entity>,<Entity>'])]
    #[TestWith(['Organization,PlanRule', 'Milpa\\Data\\RepositoryInterface', 'name each entity in entity=<Entity>,<Entity>'])]
    #[TestWith(['Seat', '\\Milpa\\Data\\AtomicRepository', 'name each entity in entity=<Entity>,<Entity>'])]
    #[TestWith(['Organization,PlanRule', 'Milpa\\Data\\AtomicRepository', 'name each entity in entity=<Entity>,<Entity>'])]
    public function testTwoOfOneTypeInWhatItNeedsAreRefused(?string $entity, string $needs, string $said): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($said);

        $this->make('Override', ['entity' => $entity, 'needs' => $needs]);
    }

    public function testTheGuidanceSaysWhichParameterIsWhichAndWhatToldThemApart(): void
    {
        $several = (string) $this->make('Override', ['entity' => 'Organization,PlanRule'])->guidance;
        $one = (string) $this->make('Override', ['entity' => 'Seat'])->guidance;
        $none = (string) $this->make('Override')->guidance;

        self::assertStringContainsString('Its run() receives the repositories of Organization ($organizations) and PlanRule ($planRules). ', $several);
        self::assertStringContainsString('Its entry in operations() tells them apart by the name of the parameter — fn (string $type, string $name): object — so rename one in both places. ', $several);
        self::assertStringContainsString('Its run() receives the repository of Seat. ', $one);
        self::assertStringNotContainsString('$name', $one);
        self::assertStringContainsString(
            '(Organization, PlanRule, Seat) and none was named — if it stores or reads rows, scaffold it with entity=<Entity>. If it works over several, name them all: entity=<Entity>,<Entity>. ',
            $none,
        );
    }

    /**
     * An operation already listed keeps the entry it has, and that entry is what hands run() its repositories. Made
     * again over other entities, the class would ask for what the entry does not hand: it says the entry it needs.
     */
    public function testMadeAgainOverOtherEntitiesItSaysTheEntryItNeeds(): void
    {
        $this->written('Override', ['entity' => 'Organization']);

        $same = (string) $this->make('Override', ['entity' => 'Organization'])->guidance;
        $more = (string) $this->make('Override', ['entity' => 'Organization,PlanRule'])->guidance;
        $other = (string) $this->make('Override', ['entity' => 'Seat'])->guidance;

        self::assertStringContainsString('already lists Override — nothing to add.', $same);
        self::assertStringContainsString("already lists Override, but its entry does not hand what this run() receives. Replace that entry with:\n\n\\Milpa\\Command\\", $more);
        self::assertStringContainsString("'planRules' => ", $more);
        self::assertStringContainsString("\\Entities\\Seat::class . 'Repository'", $other);

        $this->written('Merge', ['entity' => 'Organization,PlanRule']);
        self::assertStringContainsString('nothing to add.', (string) $this->make('Merge', ['entity' => 'PlanRule,Organization'])->guidance, 'the order of the parameters is no difference: they are told apart by name');
        self::assertStringContainsString('nothing to add.', (string) $this->make('Merge')->guidance, 'a scaffold that takes no repository asks for none');
    }

    /** `milpa/command` tells a resolver the name of the parameter from 0.32.3 on. Before it there is nothing to call. */
    private static function needsTheNameOfTheParameter(): void
    {
        if (!ResolverToldTheName::byTheInstalledCommand()) {
            self::markTestSkipped(ResolverToldTheName::OTHERWISE);
        }
    }

    /** @param array<string, mixed> $options */
    private function make(string $name, array $options = []): GenerationResult
    {
        return (new OperationGenerator())->generate(new GenerationContext($this->plugin, $name, ['flavor' => 'runtime', ...array_filter($options, static fn (mixed $o): bool => $o !== null)], $this->root));
    }

    /**
     * The source of the operation, once it and its plugin are on disk.
     *
     * @param array<string, mixed> $options
     */
    private function written(string $name, array $options): string
    {
        $this->write($this->make($name, $options));

        return (string) file_get_contents($this->file("Operations/{$name}"));
    }

    private function write(GenerationResult $result): void
    {
        foreach ($result->files as $file) {
            @mkdir(\dirname($file->path), 0o775, true);
            file_put_contents($file->path, $file->contents);
        }
    }

    private function file(string $class): string
    {
        return "{$this->root}/src/Plugins/{$this->plugin}/{$class}.php";
    }

    private function pluginSource(): string
    {
        return (string) file_get_contents($this->file($this->plugin));
    }
}
