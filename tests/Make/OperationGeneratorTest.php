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

use Milpa\Command\CommandProvider;
use Milpa\Command\Declaration\DeclaredOperation;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\GenerationResult;
use Milpa\DevTools\Make\Generators\EntityGenerator;
use Milpa\DevTools\Make\Generators\OperationGenerator;
use Milpa\DevTools\Make\Generators\PluginGenerator;
use Milpa\DevTools\Make\Markers;
use Milpa\DevTools\Make\PlannedFile;
use Milpa\Data\RepositoryInterface;
use Milpa\Interfaces\Di\DIContainerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * `make what=operation` LEAVES SOMETHING AN AGENT WORKS WITH (greenhouse decisions/0591).
 *
 * Nothing `make` scaffolded entered the agent's catalogue as something to work with: the one thing that showed up,
 * a `#[Tool]`, the house refused as unjudgeable (greenhouse decisions/0585 §9). A real resident decided on its own
 * to write four `#[Operation]` classes, and the house had no door for that: `implement` fills, it does not create
 * (greenhouse evidence/1127). This is the door.
 *
 * The judge here is the real one: every generated class is LOADED and derived with `DeclaredOperation::from()`,
 * the function the house derives an operation with. A scaffold that only looked right would not pass.
 */
final class OperationGeneratorTest extends TestCase
{
    private static int $n = 0;

    private string $root;
    private string $plugin;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-operation-' . uniqid();
        mkdir($this->root, 0o775, true);
        file_put_contents(
            $this->root . '/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], JSON_PRETTY_PRINT),
        );
        // One plugin name per test: the generated classes are loaded into this process.
        $this->plugin = 'Taller' . (++self::$n) . 'x' . getmypid();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testItLeavesADeclaredOperationTheHouseCanDerive(): void
    {
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'description' => 'Prestar una herramienta disponible.', 'fields' => 'id:int']);
        $this->write($result);

        $file = $this->fileNamed($result->files, 'PrestarHerramienta.php');
        self::assertStringEndsWith("/src/Plugins/{$this->plugin}/Operations/PrestarHerramienta.php", $file->path);
        self::assertSame(Flavor::Runtime, $result->flavor);
        self::assertStringContainsString('Externality::ThirdParty', $file->contents);

        $operation = DeclaredOperation::from($this->load($file));

        self::assertSame('herramientas:prestar', $operation->name);
        self::assertSame('Prestar una herramienta disponible.', $operation->description);
        self::assertTrue($operation->mutating, 'said nothing, it mutates: silence never lowers a control');
        self::assertSame(['herramientas:write'], $operation->scopes, 'the scope is the domain of its name, and what a person grants');
        self::assertSame(['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]], $operation->inputSchema);
    }

    public function testWhatItDoesAtWorstIsTheWriteProfileOfTheCourse(): void
    {
        $result = $this->make('AgregarHerramienta', ['operation' => 'herramientas:agregar']);
        $this->write($result);

        $effects = DeclaredOperation::from($this->load($this->fileNamed($result->files, 'AgregarHerramienta.php')))->effects;

        self::assertEquals(new EffectProfile(
            mutation: Mutation::Persistent,
            externality: Externality::None,
            reversibility: Reversibility::ManualRecovery,
            authority: Authority::WriteAsUser,
            subject: Subject::Data,
        ), $effects);
    }

    public function testAnUnfilledScaffoldAnswersThatItIsOneAndNeverOk(): void
    {
        $result = $this->make('DevolverHerramienta', ['operation' => 'herramientas:devolver', 'fields' => 'id:int']);
        $this->write($result);

        $answer = (DeclaredOperation::from($this->load($this->fileNamed($result->files, 'DevolverHerramienta.php')))->handler)(['id' => 7]);

        self::assertFalse($answer['ok'], 'a scaffold that answered ok would be a write that did not happen (greenhouse decisions/0587)');
        self::assertStringContainsString('DevolverHerramienta', $answer['error']);
        self::assertStringContainsString('scaffold', $answer['error']);
        self::assertStringContainsString('implement', $answer['error']);
    }

    public function testAReadSaysSoAndSpendsTheReadScope(): void
    {
        $result = $this->make('ListarHerramientas', ['operation' => 'herramientas:listar', 'reads' => true]);
        $this->write($result);

        $operation = DeclaredOperation::from($this->load($this->fileNamed($result->files, 'ListarHerramientas.php')));

        self::assertFalse($operation->mutating);
        self::assertSame(['herramientas:read'], $operation->scopes);
        self::assertEquals(EffectProfile::readOnly(), $operation->effects);
        $contents = $this->fileNamed($result->files, 'ListarHerramientas.php')->contents;
        self::assertStringNotContainsString('Mutates', $contents);
        self::assertStringContainsString('return ONLY the matching rows in one list key', $contents);
        self::assertStringContainsString('return ONLY the matching rows in one list key', (string) $result->guidance);
    }

    public function testWithoutANameItDerivesOneFromThePluginAndTheClassAndSaysIt(): void
    {
        $this->plugin = 'Prestamos' . self::$n . 'x' . getmypid();
        $result = $this->make('PrestarHerramienta');
        $this->write($result);

        $operation = DeclaredOperation::from($this->load($this->fileNamed($result->files, 'PrestarHerramienta.php')));
        $domain = strtolower($this->plugin);

        self::assertSame($domain . ':prestar-herramienta', $operation->name);
        self::assertSame([$domain . ':write'], $operation->scopes);
        self::assertStringContainsString("«{$domain}:prestar-herramienta»", (string) $result->guidance);
    }

    public function testADottedNameKeepsItsDomain(): void
    {
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas.prestar']);
        $this->write($result);

        $operation = DeclaredOperation::from($this->load($this->fileNamed($result->files, 'PrestarHerramienta.php')));

        self::assertSame('herramientas.prestar', $operation->name);
        self::assertSame(['herramientas:write'], $operation->scopes);
    }

    public function testItsInputIsWhatFieldsDeclare(): void
    {
        $result = $this->make('RegistrarHerramienta', ['operation' => 'herramientas:registrar', 'fields' => 'nombre:string, cantidad:int, ?nota:text, urgente:bool, peso:float']);
        $this->write($result);

        $schema = DeclaredOperation::from($this->load($this->fileNamed($result->files, 'RegistrarHerramienta.php')))->inputSchema;

        self::assertSame(['nombre', 'cantidad', 'urgente', 'peso'], $schema['required'] ?? null, 'a nullable field is optional, and comes last');
        self::assertSame(['nombre', 'cantidad', 'urgente', 'peso', 'nota'], array_keys($schema['properties']));
        self::assertSame('string', $schema['properties']['nombre']['type']);
        self::assertSame('integer', $schema['properties']['cantidad']['type']);
        self::assertSame('boolean', $schema['properties']['urgente']['type']);
        self::assertSame('number', $schema['properties']['peso']['type']);
        self::assertSame('string', $schema['properties']['nota']['type'], 'a text is a string an operation receives');
    }

    public function testWhatRunWorksThroughIsWhatNeedsDeclares(): void
    {
        $result = $this->make('ContarHerramientas', ['operation' => 'herramientas:contar', 'reads' => true, 'needs' => '\\ArrayObject']);
        $this->write($result);
        $class = $this->load($this->fileNamed($result->files, 'ContarHerramientas.php'));

        $asked = [];
        $operation = DeclaredOperation::from($class, static function (string $type) use (&$asked): object {
            $asked[] = $type;

            return new \ArrayObject();
        });
        ($operation->handler)([]);

        self::assertSame(['ArrayObject'], $asked, 'run() receives its collaborators from whoever registers the operation');
    }

    public function testAnOperationOverAnEntityReceivesTheRepositoryOfThatEntity(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));

        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'entity' => 'Herramienta', 'fields' => 'id:int']);
        $this->write($result);
        $operation = $this->fileNamed($result->files, 'PrestarHerramienta.php');
        self::assertStringContainsString('@param RepositoryInterface<Herramienta> $herramientas', $operation->contents);
        self::assertStringContainsString('public function run(RepositoryInterface $herramientas): array', $operation->contents);

        $asked = [];
        $derived = DeclaredOperation::from($this->load($operation), function (string $type) use (&$asked): object {
            $asked[] = $type;

            return $this->createStub(RepositoryInterface::class);
        });
        ($derived->handler)(['id' => 1]);
        self::assertSame([RepositoryInterface::class], $asked, 'its state is where the entity keeps it: the declaration says which entity');

        $plugin = $this->fileNamed($result->files, $this->plugin . '.php')->contents;
        self::assertStringContainsString(
            "\\App\\Plugins\\{$this->plugin}\\Entities\\Herramienta::class . 'Repository'",
            $plugin,
            'and the plugin hands it the repository `make entity` registered, by the same key',
        );
        self::assertStringContainsString('the repository of Herramienta', (string) $result->guidance);
    }

    /**
     * WHERE ITS STATE LIVES IS NOT SOMETHING TO REMEMBER TO SAY (greenhouse evidence/1154). A real resident
     * scaffolded four operations of a plugin with one entity, named the entity in none, and wrote `run()` against
     * the repository: the house landed them green and the first call answered «RepositoryInterface is not
     * registered in the container». A plugin's only entity is the one its operations work over — the house says
     * the same of where their state lives (decisions/0588) — so the scaffold hands it without being asked.
     */
    public function testWithNoEntityNamedThePluginsOnlyEntityIsTheOneRunReceives(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));

        $result = $this->make('RegistrarHerramienta', ['operation' => 'herramientas:registrar', 'fields' => 'nombre:string']);

        $operation = $this->fileNamed($result->files, 'RegistrarHerramienta.php');
        self::assertStringContainsString('public function run(RepositoryInterface $herramientas): array', $operation->contents);
        self::assertStringContainsString('@param RepositoryInterface<Herramienta> $herramientas', $operation->contents);
        self::assertStringContainsString(
            "\\App\\Plugins\\{$this->plugin}\\Entities\\Herramienta::class . 'Repository'",
            $this->fileNamed($result->files, $this->plugin . '.php')->contents,
            'and the entry that lists it hands that repository',
        );
        self::assertStringContainsString('Its run() receives the repository of Herramienta — the only entity of this plugin.', (string) $result->guidance);
    }

    /**
     * The entity's own scaffold said how to reach its repository with the container's id — and `run()` has no
     * container to ask. It says the way an operation has, too.
     */
    public function testTheEntitysScaffoldSaysHowAnOperationReachesItsRepository(): void
    {
        $plugin = (new \Milpa\DevTools\Make\Generators\PluginGenerator())->generate(new GenerationContext($this->plugin, $this->plugin, ['flavor' => 'runtime'], $this->root));
        $this->write($plugin);

        $result = (new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root));

        self::assertStringContainsString('Resolve the repository later via', (string) $result->guidance);
        self::assertStringContainsString('An operation of this plugin does not ask the container for it: its run() receives it', (string) $result->guidance);
    }

    /** A read works over the same store: it receives it too. */
    public function testAReadOfAPluginWithOneEntityReceivesItToo(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));

        $result = $this->make('HerramientasDisponibles', ['operation' => 'herramientas:disponibles', 'reads' => '1']);

        self::assertStringContainsString('public function run(RepositoryInterface $herramientas): array', $this->fileNamed($result->files, 'HerramientasDisponibles.php')->contents);
    }

    /** What lives beside the entities and is not one — a value object, an enum — does not make them several. */
    public function testAClassBesideTheEntitiesThatIsNotOneIsNotCounted(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));
        file_put_contents(
            "{$this->root}/src/Plugins/{$this->plugin}/Entities/Estado.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\{$this->plugin}\\Entities;\n\nenum Estado: string\n{\n    case Disponible = 'disponible';\n}\n",
        );

        $result = $this->make('RegistrarHerramienta', ['operation' => 'herramientas:registrar']);

        self::assertStringContainsString('public function run(RepositoryInterface $herramientas): array', $this->fileNamed($result->files, 'RegistrarHerramienta.php')->contents);
        self::assertStringContainsString('the only entity of this plugin', (string) $result->guidance);
    }

    /** Which of several is a decision nobody made: none is guessed, and the scaffold says there is one to make. */
    public function testWithSeveralEntitiesNoneIsGuessedAndTheGuidanceNamesThem(): void
    {
        foreach (['Herramienta', 'Prestamo'] as $entity) {
            $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, $entity, ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));
        }

        $result = $this->make('RegistrarHerramienta', ['operation' => 'herramientas:registrar', 'fields' => 'nombre:string']);

        $operation = $this->fileNamed($result->files, 'RegistrarHerramienta.php')->contents;
        self::assertStringContainsString('public function run(): array', $operation);
        self::assertStringNotContainsString('RepositoryInterface', $operation);
        self::assertStringContainsString(
            'Its run() receives NO repository: this plugin has several entities (Herramienta, Prestamo) and none was named — if it stores or reads rows, scaffold it with entity=<Entity>.',
            (string) $result->guidance,
        );
    }

    /** A plugin with no entity has no store to hand: nothing is wired, as before, and nothing is said of one. */
    public function testWithNoEntityInThePluginNothingIsWired(): void
    {
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);

        self::assertStringContainsString('public function run(): array', $this->fileNamed($result->files, 'PrestarHerramienta.php')->contents);
        self::assertStringNotContainsString('repository', (string) $result->guidance);
    }

    public function testThePluginResolvesThatRepositoryAndEverythingElseByItsClass(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'entity' => 'Herramienta', 'needs' => 'ArrayObject']);
        $this->write($result);
        $this->load($this->fileNamed($result->files, 'PrestarHerramienta.php'));
        require_once "{$this->root}/src/Plugins/{$this->plugin}/Entities/Herramienta.php";

        $asked = [];
        $container = $this->createStub(DIContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id) use (&$asked): object {
            $asked[] = $id;

            return str_ends_with($id, 'Repository') ? $this->createStub(RepositoryInterface::class) : new \ArrayObject();
        });
        $plugin = $this->load($this->fileNamed($result->files, $this->plugin . '.php'));
        // The plugin `make entity` scaffolded boots a repository from the app's config; only operations() is asked here.
        $instance = new $plugin($container);
        self::assertInstanceOf(CommandProvider::class, $instance);

        ($instance->operations()[0]->handler)([]);

        self::assertSame(["App\\Plugins\\{$this->plugin}\\Entities\\Herramienta" . 'Repository', 'ArrayObject'], $asked);
    }

    public function testAnEntityThePluginDoesNotHaveIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«Herramienta» is not an entity of plugin');

        $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'entity' => 'Herramienta']);
    }

    public function testANameThatIsNotAnOperationNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«Prestar Herramienta»');

        $this->make('PrestarHerramienta', ['operation' => 'Prestar Herramienta']);
    }

    public function testAFieldThatIsNotAnInputIsRefusedAndNothingIsGuessed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«datos:blob»');

        $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'fields' => 'id:int, datos:blob']);
    }

    /**
     * The types and modifiers a resident already writes for an entity are read here too, each as what an operation
     * receives. Measured on a real run: `address:string:200`, `?daily_rate:decimal:10,2` and `check_in:date` came back
     * four times as something no operation declares, and the body was then written without its scaffold.
     */
    public function testTheFieldsOfAnEntityAreInputsOfAnOperation(): void
    {
        $result = $this->make('CreateReservation', [
            'operation' => 'rentals:create-reservation',
            'fields' => 'address:string:200, ?daily_rate:decimal:10, amount:decimal:10,2, check_in:date, check_out:datetime, '
                . 'seen:timestamp, ref:uuid, ?organization_slug:string:120, deposit:decimal:8,2=50.00, ?tax:decimal:4,2, tip:?decimal:4,2, note:?string:80, code:string:3=\'abc\'',
        ]);

        $file = $this->fileNamed($result->files, 'CreateReservation.php');
        self::assertSame(
            [
                'string $address', 'float $amount', 'string $check_in', 'string $check_out', 'string $seen', 'string $ref',
                '?float $daily_rate = null', '?string $organization_slug = null', 'float $deposit = 50.00', '?float $tax = null', '?float $tip = null', '?string $note = null', "string \$code = 'abc'",
            ],
            $this->inputsOf($file->contents),
        );

        $this->write($result);
        $schema = DeclaredOperation::from($this->load($file))->inputSchema ?? [];
        self::assertSame(['address', 'amount', 'check_in', 'check_out', 'seen', 'ref'], $schema['required'] ?? null);
        self::assertSame('number', $schema['properties']['amount']['type']);
        self::assertSame('string', $schema['properties']['check_in']['type'], 'a date crosses a wire as text');
    }

    #[DataProvider('fieldsThatAreNotInputs')]
    public function testAModifierThatSaysNothingIsRefusedAndNothingIsGuessed(string $fields, string $named): void
    {
        try {
            $this->make('Lend', ['operation' => 'tools:lend', 'fields' => $fields]);
            self::fail("«{$fields}» was taken for an input");
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString("«{$named}» is not an input an operation scaffold declares", $refused->getMessage());
            self::assertStringContainsString('string, text, int, bigint, bool, float, decimal, date, datetime, timestamp, uuid, json', $refused->getMessage());
            self::assertStringContainsString('name:string:120', $refused->getMessage());
            self::assertStringContainsString('name:decimal:10,2', $refused->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function fieldsThatAreNotInputs(): iterable
    {
        yield 'a length that is no number' => ['a:string:abc', 'a:string:abc'];
        yield 'no length' => ['a:string:', 'a:string:'];
        yield 'a length of nothing' => ['a:string:0', 'a:string:0'];
        yield 'a length padded with zeros' => ['a:string:0120', 'a:string:0120'];
        yield 'a negative length' => ['a:string:-1', 'a:string:-1'];
        yield 'a length and more' => ['a:string:120:5', 'a:string:120:5'];
        yield 'a length in digits of another script' => ['a:string:١٢', 'a:string:١٢'];
        yield 'a length and a line break' => ["a:string:120\n:x", "a:string:120\n:x"];
        yield 'a length with a scale' => ['a:string:120,2', '2'];
        yield 'an int with a length' => ['a:int:10', 'a:int:10'];
        yield 'a text with a length' => ['a:text:200', 'a:text:200'];
        yield 'a float with a precision' => ['a:float:10,2', 'a:float:10'];
        yield 'a date with a length' => ['a:date:10', 'a:date:10'];
        yield 'a precision that is no number' => ['a:decimal:x', 'a:decimal:x'];
        yield 'a precision of nothing' => ['a:decimal:0', 'a:decimal:0'];
        yield 'a scale past its precision' => ['a:decimal:2,4', 'a:decimal:2,4'];
        yield 'a scale of a scale' => ['a:decimal:10,2,1', '1'];
        yield 'a scale after a space' => ['a:decimal:10, 2', '2'];
        yield 'a precision and its scale in one piece' => ['a:decimal:10|2', 'a:decimal:10|2'];
        yield 'a scale of no decimal' => ['a:int,2', '2'];
        yield 'a type nobody reads' => ['a:blob', 'a:blob'];
        yield 'a type in capitals' => ['a:Date', 'a:Date'];
        yield 'a type that only begins like an enum' => ['plan:enum-type', 'plan:enum-type'];
        yield 'an enum under a name that is none' => ['123:enum:2nd(a,b)', '123:enum:2nd(a,b)'];
        yield 'cases of no class' => ['plan:enum(a,b)', 'plan:enum(a,b)'];
        yield 'a parenthesis nobody opened' => ['a:blob), b:int', 'a:blob)'];
        yield 'a parenthesis closed before it opens' => ['a:blob)(x,y), b:int', 'a:blob)(x,y)'];
        yield 'one parenthesis after another' => ['a:blob(x,y)(z,w), b:int', 'a:blob(x,y)(z,w)'];
        yield 'an equals inside a parenthesis' => ['a:blob(x=1,y), b:int', 'a:blob(x=1,y)'];
    }

    /**
     * An enum is no input the scaffold writes, and the refusal has to say so of the WHOLE field: cut at its first comma
     * it read «plan:enum:PlanKind(free» is not an input, and a real build went looking for a parenthesis
     * (getmilpa/framework#272).
     */
    #[TestWith(['plan:enum:PlanKind(free,pro)', 'plan:enum:PlanKind(free,pro)', 'plan:string', 'PlanKind'])]
    #[TestWith(['id:int, plan:enum:PlanKind(free, pro, team), seats:int', 'plan:enum:PlanKind(free, pro, team)', 'plan:string', 'PlanKind'])]
    #[TestWith(['plan:enum:PlanKind', 'plan:enum:PlanKind', 'plan:string', 'PlanKind'])]
    #[TestWith(['plan:enum:\PlanKind(free,pro)', 'plan:enum:\PlanKind(free,pro)', 'plan:string', 'PlanKind'])]
    #[TestWith(['?plan:enum:PlanKind(free,pro)', '?plan:enum:PlanKind(free,pro)', '?plan:string', 'PlanKind'])]
    #[TestWith(['plan:?enum:PlanKind(free,pro)', 'plan:?enum:PlanKind(free,pro)', '?plan:string', 'PlanKind'])]
    #[TestWith(['plan:enum:PlanKind(free,pro)=free', 'plan:enum:PlanKind(free,pro)=free', 'plan:string', 'PlanKind'])]
    #[TestWith(['plan:enum', 'plan:enum', 'plan:string', 'the enum'])]
    #[TestWith(['plan:enum:Other\PlanKind(free,pro)', 'plan:enum:Other\PlanKind(free,pro)', 'plan:string', 'the enum'])]
    #[TestWith(['plan:enum:PlanKind(free, seats:int', 'plan:enum:PlanKind(free, seats:int', 'plan:string', 'PlanKind'])]
    #[TestWith(['plan:enum:PlanKind((a,b),c), seats:int', 'plan:enum:PlanKind((a,b),c)', 'plan:string', 'PlanKind'])]
    #[TestWith(['id:int, plan:enum:PlanKind(a,(b,(c,d)),e)=a, seats:int', 'plan:enum:PlanKind(a,(b,(c,d)),e)=a', 'plan:string', 'PlanKind'])]
    #[TestWith(['plan : enum : PlanKind(a,b)', 'plan : enum : PlanKind(a,b)', 'plan:string', 'PlanKind'])]
    #[TestWith(['plan:enum=free', 'plan:enum=free', 'plan:string', 'the enum'])]
    #[TestWith(['plan:enum:2nd(a,b)', 'plan:enum:2nd(a,b)', 'plan:string', 'the enum'])]
    public function testAnEnumIsRefusedWholeSayingHowAnOperationTakesOne(string $fields, string $named, string $instead, string $enum): void
    {
        try {
            $this->make('Override', ['operation' => 'plans:override', 'fields' => $fields]);
            self::fail("«{$fields}» was taken for an input");
        } catch (\InvalidArgumentException $refused) {
            self::assertStringStartsWith("«{$named}» is an enum, and an operation scaffold declares scalar inputs — write {$instead} and check it against {$enum} in run()", $refused->getMessage());
            self::assertStringContainsString('or, once scaffolded, give that parameter of the constructor the enum as its type', $refused->getMessage());
            self::assertStringContainsString('enum:<Class>(case1,case2) is for make entity, crud, resource and form', $refused->getMessage());
        }
    }

    /** A parenthesis in a type is of its field, whatever the type: the refusal names it whole. In a default it is text. */
    public function testAParenthesisBelongsToTheTypeItFollowsAndToNoDefault(): void
    {
        $operation = $this->fileNamed($this->make('Lend', ['operation' => 'tools:lend', 'fields' => 'a:string=(, b:int, c:string=)'])->files, 'Lend.php')->contents;
        self::assertSame(['int $b', "string \$a = '('", "string \$c = ')'"], $this->inputsOf($operation));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«plan:PlanKind(free,pro)» is not an input an operation scaffold declares');

        $this->make('Lend', ['operation' => 'tools:lend', 'fields' => 'b:int, plan:PlanKind(free,pro)']);
    }

    /** A decimal inside the default of another field is that field's text: the comma after it still ends the field. */
    public function testADefaultThatLooksLikeADecimalKeepsItsOwnComma(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«2» is not an input');

        $this->make('Lend', ['operation' => 'tools:lend', 'fields' => 'a:string=b:decimal:1,2']);
    }

    /** What the scaffold reads and no contract enforces is said: a length that vanished looks like one that is kept. */
    public function testWhatNobodyEnforcesIsSaidOnce(): void
    {
        $said = $this->make('Lend', ['operation' => 'tools:lend', 'fields' => 'a:string:120, b:decimal:10,2, c:date, d:int, e:string, ?f:uuid=null']);
        $silent = $this->make('Lend', ['operation' => 'tools:lend', 'fields' => 'd:int, e:string, g:decimal']);

        self::assertStringContainsString('run() has to check what the input contract does not: a:string:120, b:decimal:10,2, c:date, f:uuid. ', $said->guidance);
        self::assertStringNotContainsString('the input contract does not', $silent->guidance);
    }

    public function testWithNoPluginYetItScaffoldsOneThatProvidesTheOperation(): void
    {
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);
        $this->write($result);
        $this->load($this->fileNamed($result->files, 'PrestarHerramienta.php'));
        $plugin = $this->fileNamed($result->files, $this->plugin . '.php');

        self::assertFalse($plugin->merge);
        self::assertStringContainsString('// {' . Markers::OPERATIONS . '}', $plugin->contents);
        self::assertSame(['herramientas:prestar'], $this->provided($this->load($plugin)));
    }

    public function testASecondOperationJoinsTheFirstAtTheAnchor(): void
    {
        $this->write($this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']));

        $result = $this->make('DevolverHerramienta', ['operation' => 'herramientas:devolver']);
        $plugin = $this->fileNamed($result->files, $this->plugin . '.php');
        self::assertTrue($plugin->merge, 'an insertion at its anchor, never an overwrite');
        $this->write($result);

        foreach (['PrestarHerramienta', 'DevolverHerramienta'] as $class) {
            require_once "{$this->root}/src/Plugins/{$this->plugin}/Operations/{$class}.php";
        }
        self::assertSame(['herramientas:prestar', 'herramientas:devolver'], $this->provided($this->load($plugin)));
    }

    public function testThePluginMakeScaffoldedBecomesAProviderWithoutAnyoneEditingIt(): void
    {
        $this->write((new PluginGenerator())->generate(new GenerationContext($this->plugin, $this->plugin, ['flavor' => 'runtime'], $this->root)));
        $before = (string) file_get_contents("{$this->root}/src/Plugins/{$this->plugin}/{$this->plugin}.php");
        self::assertStringNotContainsString('operations()', $before, 'the control: the plugin `make plugin` leaves provides no operation');

        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);
        $plugin = $this->fileNamed($result->files, $this->plugin . '.php');
        self::assertTrue($plugin->merge);
        $this->write($result);
        $this->load($this->fileNamed($result->files, 'PrestarHerramienta.php'));

        $class = $this->load($plugin);
        self::assertContains(CommandProvider::class, class_implements($class) ?: []);
        self::assertSame(['herramientas:prestar'], $this->provided($class));
        self::assertStringContainsString('// {' . Markers::OPERATIONS . '}', $plugin->contents, 'and it carries the anchor for the next one');
    }

    public function testThePluginOfAnEntityBecomesAProviderToo(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));

        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);
        $plugin = $this->fileNamed($result->files, $this->plugin . '.php');
        self::assertTrue($plugin->merge);

        self::assertStringContainsString('RepositoryFactory::fromConfig', $plugin->contents, 'what the plugin already wired is still there');
        self::assertStringContainsString('extends AbstractPlugin implements \\Milpa\\Command\\CommandProvider', $plugin->contents);
        $this->assertPhpLints($plugin->contents);
    }

    public function testAnOperationsListSomeoneWroteByHandReceivesTheEntry(): void
    {
        $this->write($this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']));
        $path = "{$this->root}/src/Plugins/{$this->plugin}/{$this->plugin}.php";
        file_put_contents($path, str_replace('            // {' . Markers::OPERATIONS . "}\n", '', (string) file_get_contents($path)));

        $result = $this->make('DevolverHerramienta', ['operation' => 'herramientas:devolver']);
        $plugin = $this->fileNamed($result->files, $this->plugin . '.php');
        self::assertTrue($plugin->merge);
        $this->write($result);

        foreach (['PrestarHerramienta', 'DevolverHerramienta'] as $class) {
            require_once "{$this->root}/src/Plugins/{$this->plugin}/Operations/{$class}.php";
        }
        self::assertSame(['herramientas:prestar', 'herramientas:devolver'], $this->provided($this->load($plugin)));
    }

    public function testScaffoldingTheSameOperationTwiceRegistersItOnce(): void
    {
        $this->write($this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']));

        $again = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);

        self::assertCount(1, $again->files, 'the class is planned again — the write guard decides — and the plugin is left as it is');
        self::assertStringContainsString('Already registered', (string) $again->guidance);
    }

    public function testAClassWhoseNameEndsAnotherIsNotTakenForIt(): void
    {
        $this->write($this->make('NoPrestarHerramienta', ['operation' => 'herramientas:no-prestar']));

        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);

        self::assertCount(2, $result->files, 'the plugin lists NoPrestarHerramienta, which is another class');
        self::assertStringContainsString('\\PrestarHerramienta::class', $this->fileNamed($result->files, $this->plugin . '.php')->contents);
    }

    public function testADescriptionIsCarriedAsItWasWritten(): void
    {
        $said = "Presta la herramienta que 'está' libre */ y nada más \\ ya.";
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'description' => $said]);
        $this->write($result);

        $operation = DeclaredOperation::from($this->load($this->fileNamed($result->files, 'PrestarHerramienta.php')));

        self::assertSame($said, $operation->description, 'a quote, a backslash and a comment end are text, not PHP');
    }

    public function testAPluginItCannotReadIsLeftUntouchedAndTheReasonIsNamed(): void
    {
        mkdir("{$this->root}/src/Plugins/{$this->plugin}", 0o775, true);
        file_put_contents("{$this->root}/src/Plugins/{$this->plugin}/{$this->plugin}.php", "<?php\nfinal class {$this->plugin} {\n");

        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);

        self::assertCount(1, $result->files, 'the operation class only');
        self::assertStringContainsString('could not be registered', (string) $result->guidance);
        self::assertStringContainsString('DeclaredOperation::from', (string) $result->guidance);
    }

    public function testTheResultSaysWhatItLeftAndTheStepThatFollows(): void
    {
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);

        $guidance = (string) $result->guidance;
        self::assertStringContainsString('«herramientas:prestar»', $guidance);
        self::assertStringContainsString('herramientas_prestar', $guidance, 'the name an agent calls it by');
        self::assertStringContainsString('«herramientas:write»', $guidance);
        self::assertStringContainsString('ok: false', $guidance);
        self::assertStringContainsString("implement plugin={$this->plugin} class=PrestarHerramienta", $guidance);
    }

    public function testTheLegacyHostHasNoOperationToScaffold(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('make:operation');

        (new OperationGenerator())->generate(new GenerationContext($this->plugin, 'PrestarHerramienta', ['flavor' => 'legacy'], $this->root));
    }

    /**
     * When the plugin has a runtime entity and sibling operations on disk, the scaffold and its guidance carry
     * the exact entity constructor / canonical key contract and the sibling operations' input signatures — read
     * strictly from source without autoloading (greenhouse evidence/1285).
     */
    public function testScaffoldAndGuidanceSurfaceEntityContractAndSiblingOperations(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext(
            $this->plugin,
            'Herramienta',
            ['flavor' => 'runtime', 'fields' => 'codigo:string, nombre:string, disponible:bool'],
            $this->root,
        )));
        $this->write($this->make('RegistrarHerramienta', [
            'operation' => 'herramientas:registrar',
            'fields' => 'codigo:string, nombre:string',
        ]));
        // Pin an app without AtomicRepository so this assertion stays deterministic on both milpa/data 0.6.x and 0.7.x.
        mkdir($this->root . '/vendor/milpa/data/src', 0o775, true);

        $result = $this->make('PrestarHerramienta', [
            'operation' => 'herramientas:prestar',
            'fields' => 'id:string, quien:string',
        ]);
        $code = $this->fileNamed($result->files, 'PrestarHerramienta.php')->contents;
        $guidance = (string) $result->guidance;

        $expectedContract = 'Entity contract: new Herramienta(int|string|null $id, string $codigo, string $nombre, bool $disponible). RepositoryInterface::find($id) indexes strictly by $id';
        $expectedSibling = 'Sibling operations in this plugin: herramientas:registrar(string $codigo, string $nombre).';

        self::assertStringContainsString($expectedContract, $code);
        self::assertStringContainsString($expectedContract, $guidance);
        self::assertStringContainsString('Since Herramienta also declares $codigo beside $id, pass $codigo as $id in new Herramienta($codigo, ...) (NOT null)', $code);
        self::assertStringContainsString($expectedSibling, $code);
        self::assertStringContainsString($expectedSibling, $guidance);
        self::assertStringContainsString("return `['ok' => false, 'error' => '...']`", $code);
        self::assertStringContainsString('`RepositoryInterface::save($entity)` returns the id it stored; the readonly entity is not changed', $code);
        self::assertStringNotContainsString('AtomicRepository', $code, 'AtomicRepository guidance is omitted when milpa/data does not ship it');
        self::assertSame(1, substr_count($guidance, 'returns the id it stored'));
        self::assertStringContainsString('return ok: false with an error message (never ok: true)', $guidance);
        self::assertStringNotContainsString('herramientas:prestar(', $code, 'an operation never lists itself as its own sibling');
        $this->assertPhpLints($code);
    }

    public function testAtomicRepositoryGuidanceIsEmittedOnlyForMutatingOperationsWhenAvailable(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext(
            $this->plugin,
            'Herramienta',
            ['flavor' => 'runtime', 'fields' => 'nombre:string'],
            $this->root,
        )));

        // App on milpa/data 0.6.x (vendor/milpa/data/src without AtomicRepository.php): never advertised.
        $dataSrc = $this->root . '/vendor/milpa/data/src';
        mkdir($dataSrc, 0o775, true);
        file_put_contents($dataSrc . '/RepositoryInterface.php', "<?php\nnamespace Milpa\\Data;\ninterface RepositoryInterface {}\n");

        $withoutAtomic = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);
        self::assertStringNotContainsString('AtomicRepository', $this->fileNamed($withoutAtomic->files, 'PrestarHerramienta.php')->contents);
        self::assertStringNotContainsString('AtomicRepository', (string) $withoutAtomic->guidance);

        // App on milpa/data 0.7.x (AtomicRepository.php present): emitted for mutating ops, omitted for #[Reads].
        file_put_contents($dataSrc . '/AtomicRepository.php', "<?php\nnamespace Milpa\\Data;\ninterface AtomicRepository extends RepositoryInterface {}\n");

        $mutating = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar']);
        $mutatingCode = $this->fileNamed($mutating->files, 'PrestarHerramienta.php')->contents;
        self::assertStringContainsString('`Milpa\\Data\\AtomicRepository`', $mutatingCode);
        self::assertStringContainsString('transition($id, fn (?Entity $row): ?Entity)', $mutatingCode);
        self::assertStringContainsString('transitionAll(fn (Entity $row): ?Entity)', $mutatingCode);
        self::assertStringContainsString('returning `null` writes nothing', $mutatingCode);
        self::assertStringContainsString('`Milpa\\Data\\AtomicRepository`', (string) $mutating->guidance);

        $readOnly = $this->make('ListarHerramientas', ['operation' => 'herramientas:listar', 'reads' => '1']);
        self::assertStringNotContainsString('AtomicRepository', $this->fileNamed($readOnly->files, 'ListarHerramientas.php')->contents);
        self::assertStringNotContainsString('AtomicRepository', (string) $readOnly->guidance);
    }

    public function testSingleEntityEntryResolvesAtomicRepositoryAndPassesPhpStanLevelEight(): void
    {
        $this->write((new EntityGenerator())->generate(new GenerationContext($this->plugin, 'Herramienta', ['flavor' => 'runtime', 'fields' => 'nombre:string'], $this->root)));
        $result = $this->make('PrestarHerramienta', ['operation' => 'herramientas:prestar', 'entity' => 'Herramienta']);
        $this->write($result);

        $plugin = $this->fileNamed($result->files, $this->plugin . '.php')->contents;
        self::assertStringContainsString(
            "(\$type === \\Milpa\\Data\\RepositoryInterface::class || \$type === 'Milpa\\\\Data\\\\AtomicRepository')",
            $plugin,
        );

        // Execute the generated single-entity resolver directly for both repository types and an unrelated class.
        $entry = OperationGenerator::entry(
            "App\\Plugins\\{$this->plugin}\\Operations\\PrestarHerramienta",
            "App\\Plugins\\{$this->plugin}\\Entities\\Herramienta",
        );
        self::assertSame(1, preg_match('/fn \(string \$type\): object => .+(?=\),$)/', $entry, $m));
        $asked = [];
        $container = $this->createStub(DIContainerInterface::class);
        $container->method('get')->willReturnCallback(static function (string $id) use (&$asked): object {
            $asked[] = $id;

            return new \stdClass();
        });
        $holder = new class ($container, $m[0]) {
            /** @var \Closure(string): object */
            public \Closure $resolver;

            public function __construct(private readonly DIContainerInterface $container, string $expr)
            {
                /** @var \Closure(string): object $fn */
                $fn = eval("return {$expr};");
                $this->resolver = $fn;
            }
        };

        ($holder->resolver)(RepositoryInterface::class);
        ($holder->resolver)('Milpa\\Data\\AtomicRepository');
        ($holder->resolver)('ArrayObject');
        self::assertSame([
            "App\\Plugins\\{$this->plugin}\\Entities\\HerramientaRepository",
            "App\\Plugins\\{$this->plugin}\\Entities\\HerramientaRepository",
            'ArrayObject',
        ], $asked);

        // Verify generated plugin + operation pass PHPStan Level 8 even on milpa/data 0.6.x (no AtomicRepository class).
        $vendor = \dirname(__DIR__, 2) . '/vendor';
        $pluginDir = $this->root . '/src/Plugins/' . $this->plugin;
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 8\n    tmpDir: {$this->root}/cache\n    paths:\n        - {$pluginDir}\n");
        exec(implode(' ', array_map(escapeshellarg(...), [
            \PHP_BINARY, '-d', 'memory_limit=1G', $vendor . '/bin/phpstan', 'analyse', '--configuration=' . $this->root . '/phpstan.neon',
            '--autoload-file=' . $vendor . '/autoload.php', '--no-progress', '--error-format=json',
        ])) . ' 2>/dev/null', $out, $exit);
        $report = json_decode(implode("\n", $out), true);
        self::assertIsArray($report);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertSame([], $report['errors']);
        self::assertSame([], $report['files']);
    }

    /**
     * Ola 0d (greenhouse decisions/0649): `--path` declares the HTTP route path directly on `#[Operation]`
     * while reminding the caller that HTTP exposure remains explicit in `config/http.php` (decisions/0278).
     */
    public function testExplicitPathOptionDeclaresPathOnOperationWithoutAutoExposing(): void
    {
        $result = $this->make('PingProbe', [
            'operation' => 'health:ping',
            'reads' => '1',
            'path' => '/ping',
        ]);

        $operation = $this->fileNamed($result->files, 'PingProbe.php');
        self::assertStringContainsString("#[Operation(name: 'health:ping', description: 'PingProbe operation.', path: '/ping')]", $operation->contents);
        self::assertStringContainsString('NOT auto-exposed', (string) $result->guidance);
        self::assertStringContainsString('config/http.php', (string) $result->guidance);

        $this->write($result);
        $derived = DeclaredOperation::from($this->load($operation), fn (string $type): object => $this->createStub(DIContainerInterface::class));
        self::assertSame('/ping', $derived->path);
        self::assertFalse($derived->mutating);
    }

    public function testInvalidPathOptionIsRefusedFailClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a valid HTTP path');

        $this->make('BadPathOp', [
            'operation' => 'health:bad',
            'path' => 'missing-leading-slash',
        ]);
    }

    /**
     * Optional query/filter/pagination/version inputs accept both nullable (`?name:type`, `name:?type`)
     * and typed default values (`page:int=1`, `order:string=asc`, `active:bool=true`) and emit required
     * parameters first so `DeclaredOperation` only marks non-defaulted fields as required (evidence/1297).
     */
    public function testFieldsSupportOptionalDefaultsAndReadReminder(): void
    {
        $result = $this->make('SearchCatalog', [
            'operation' => 'catalog:search',
            'reads' => '1',
            'fields' => 'category:?string=null, page:int=1, limit:float=99.5, order:string=asc, active:bool=true, code:string',
        ]);

        $file = $this->fileNamed($result->files, 'SearchCatalog.php');
        self::assertStringContainsString('public readonly string $code,', $file->contents);
        self::assertStringContainsString('public readonly ?string $category = null,', $file->contents);
        self::assertStringContainsString('public readonly int $page = 1,', $file->contents);
        self::assertStringContainsString('public readonly float $limit = 99.5,', $file->contents);
        self::assertStringContainsString("public readonly string \$order = 'asc',", $file->contents);
        self::assertStringContainsString('public readonly bool $active = true,', $file->contents);
        self::assertStringContainsString('Optional query, filter, pagination, or version constructor parameters MUST carry default values', $file->contents);

        $this->write($result);
        $op = DeclaredOperation::from($this->load($file), fn (string $type): object => $this->createStub(DIContainerInterface::class));
        self::assertSame(['code'], $op->inputSchema['required']);
    }

    public function testInvalidFieldDefaultIsRefusedFailClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid int default');

        $this->make('BadDefault', [
            'operation' => 'catalog:bad',
            'fields' => 'page:int=abc',
        ]);
    }

    public function testNullDefaultOnNonNullableFieldIsRefusedFailClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-nullable string');

        $this->make('BadNullDefault', [
            'operation' => 'catalog:bad-null',
            'fields' => 'code:string=null',
        ]);
    }

    /** @param array<string, mixed> $options */
    private function make(string $name, array $options = []): GenerationResult
    {
        return (new OperationGenerator())->generate(new GenerationContext($this->plugin, $name, ['flavor' => 'runtime'] + $options, $this->root));
    }

    /** @return list<string> the parameters of the constructor, as they were written */
    private function inputsOf(string $source): array
    {
        preg_match_all('/^        public readonly (.+),$/m', $source, $found);

        return $found[1];
    }

    private function write(GenerationResult $result): void
    {
        foreach ($result->files as $file) {
            @mkdir(\dirname($file->path), 0o775, true);
            file_put_contents($file->path, $file->contents);
        }
    }

    /**
     * Load a planned file's class into this process, and return its name.
     *
     * @return class-string
     */
    private function load(PlannedFile $file): string
    {
        $this->assertPhpLints($file->contents);
        // The plugin is loaded from a copy under another class name each time: one file is rewritten across a test.
        $source = $file->contents;
        preg_match('/^namespace ([^;]+);/m', $source, $namespace);
        preg_match('/^final class (\w+)/m', $source, $class);
        if (($class[1] ?? '') === $this->plugin) {
            $alias = $this->plugin . 'V' . (++self::$n);
            $source = (string) preg_replace('/^final class ' . preg_quote($this->plugin, '/') . '\b/m', 'final class ' . $alias, $source);
            $copy = $this->root . '/' . $alias . '.php';
            file_put_contents($copy, $source);
            require_once $copy;

            /** @var class-string */
            return $namespace[1] . '\\' . $alias;
        }
        require_once $file->path;

        /** @var class-string */
        return $namespace[1] . '\\' . $class[1];
    }

    /**
     * The names of the operations a loaded plugin class provides.
     *
     * @param class-string $plugin
     *
     * @return list<string>
     */
    private function provided(string $plugin): array
    {
        $instance = new $plugin($this->createStub(DIContainerInterface::class));
        self::assertInstanceOf(CommandProvider::class, $instance);

        return array_map(static fn (Operation $operation): string => $operation->name, $instance->operations());
    }

    /** @param list<PlannedFile> $files */
    private function fileNamed(array $files, string $basename): PlannedFile
    {
        foreach ($files as $file) {
            if (basename($file->path) === $basename) {
                return $file;
            }
        }
        self::fail("no planned file named {$basename}");
    }

    private function assertPhpLints(string $code): void
    {
        $tmp = $this->root . '/lint-' . uniqid() . '.php';
        file_put_contents($tmp, $code);
        exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $output, $exitCode);
        unlink($tmp);

        self::assertSame(0, $exitCode, "php -l failed:\n" . implode("\n", $output));
    }
}
