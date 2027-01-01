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

namespace Milpa\DevTools\Tests\Operations;

use Milpa\Command\Declaration\DeclaredOperation;
use Milpa\DevTools\Operations\ConstructionProbe;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Tests\Fixtures\ResolverToldTheName;
use PHPUnit\Framework\TestCase;

/**
 * What an operation's `run()` works through, the house hands it — judged when the code lands, not at its first call
 * (greenhouse evidence/1154; the rule of decisions/0541, for what the catalogue offers).
 *
 * A real resident scaffolded an operation naming no entity and wrote its `run()` against
 * `Milpa\Data\RepositoryInterface`. Every judge passed — syntax, namespace, static conformance — and the first call
 * answered «Service "Milpa\Data\RepositoryInterface" is not registered in the container». The house resolves what
 * `run()` takes through the entry that lists the operation in its plugin, and that entry resolved by class; a
 * repository has no class to be found by. The house's own act, in a booted copy, is the judge here too.
 */
final class ImplementHandsAnOperationWhatItWorksThroughTest extends TestCase
{
    private const BY_CLASS = 'fn (string $type): object => $this->container->get($type)';
    private const BY_ENTITY = "fn (string \$type): object => (\$type === \\Milpa\\Data\\RepositoryInterface::class || \$type === 'Milpa\\\\Data\\\\AtomicRepository') ? \$this->container->get(\\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository') : \$this->container->get(\$type)";

    private const BY_NAME = "fn (string \$type, string \$name): object => (\$type === \\Milpa\\Data\\RepositoryInterface::class || \$type === 'Milpa\\\\Data\\\\AtomicRepository') ? \$this->container->get(match (\$name) { 'cajas' => \\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository', 'estantes' => \\App\\Plugins\\Bodega\\Entities\\Estante::class . 'Repository', default => \$type }) : \$this->container->get(\$type)";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-handed-' . bin2hex(random_bytes(4));
        foreach (['vendor', 'config', 'src/Plugins/Bodega/Entities', 'src/Plugins/Bodega/Operations', 'src/Plugins/Bodega/Services'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        $package = \dirname(__DIR__, 2);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
            . var_export($package . '/vendor/autoload.php', true) . ";\n"
            . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n\nreturn \$loader;\n");
        file_put_contents($this->root . '/config/app.php', "<?php\n\nreturn ['app' => ['debug' => false]];\n");
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Bodega\\Bodega::class]];\n");
        file_put_contents($this->root . '/src/Plugins/Bodega/Entities/Caja.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Bodega\Entities;

            use Milpa\Data\EntityInterface;

            final readonly class Caja implements EntityInterface
            {
                public function __construct(public int|string|null $id, public string $etiqueta)
                {
                }

                public function id(): int|string|null
                {
                    return $this->id;
                }

                public function toArray(): array
                {
                    return ['id' => $this->id, 'etiqueta' => $this->etiqueta];
                }

                public static function fromArray(array $row): static
                {
                    return new self($row['id'] ?? null, $row['etiqueta']);
                }
            }
            PHP);
        file_put_contents($this->root . '/src/Plugins/Bodega/Services/Etiquetas.php', "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace App\\Plugins\\Bodega\\Services;\n\ninterface Etiquetas\n{\n    public function limpia(string \$etiqueta): string;\n}\n");
        $this->plugin(self::BY_CLASS);
        file_put_contents($this->operationFile(), $this->operation('', '', "return ['ok' => false, 'error' => 'not implemented'];"));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * THE RUN OF EVIDENCE/1154: scaffolded with no entity, written against the repository. It is refused before it
     * lands, saying what `run()` asked for, what the house answered, why, and the edit that makes its entry hand it
     * — with the order in which the two land. The scaffold survives byte for byte.
     */
    public function testARunThatAsksForARepositoryItsEntryCannotHandIsRefusedWithTheWay(): void
    {
        $before = (string) file_get_contents($this->operationFile());

        $r = $this->implement($this->saves());

        self::assertFalse($r['ok'], 'an operation the house cannot run landed');
        $error = (string) $r['error'];
        self::assertStringContainsString('the house cannot hand «GuardarCaja» what its run() works through', $error);
        self::assertStringContainsString('«bodega:guardar»', $error);
        self::assertStringContainsString('Milpa\\Data\\RepositoryInterface', $error);
        self::assertStringContainsString('is not registered in the container', $error, 'what the house itself answered');
        self::assertStringNotContainsString('..', $error, 'the house\'s sentence ends once');
        self::assertStringContainsString('A repository has no class to be found by: it is reached by its entity', $error);
        self::assertStringContainsString('This plugin\'s entities: Caja', $error);
        // The way, exact and in order: the entry first, then this body again.
        self::assertStringContainsString('edit plugin=Bodega class=Bodega', $error);
        $entry = '\\Milpa\\Command\\Declaration\\DeclaredOperation::from(\\App\\Plugins\\Bodega\\Operations\\GuardarCaja::class, ';
        self::assertStringContainsString('find: ' . $entry . self::BY_CLASS . '),', $error, 'the whole entry: in a plugin with four operations the resolver alone is in four places');
        self::assertStringContainsString('replace: ' . $entry . self::BY_ENTITY . '),', $error);
        self::assertMatchesRegularExpression('/1\..*edit plugin=Bodega.*2\..*implement plugin=Bodega class=GuardarCaja/s', $error);
        self::assertSame($before, (string) file_get_contents($this->operationFile()), 'the refused body stayed on disk');
        self::assertSame('collaborators', $r['diagnostic']['phase'] ?? null);
        self::assertTrue($r['diagnostic']['rolled_back'] ?? false);
        self::assertSame('bodega:guardar', $r['diagnostic']['result']['operation'] ?? null);
        self::assertSame('Milpa\\Data\\RepositoryInterface', $r['diagnostic']['result']['unhanded'][0]['type'] ?? null);
    }

    public function testTheSameBodyLandsOnceItsEntryNamesTheEntityAndItSavesAndReads(): void
    {
        $this->plugin(self::BY_ENTITY);

        $r = $this->implement($this->saves());

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('run() is handed what it works through', (string) $r['verified']);
        // And it is not only resolvable: called the way the house calls it, it stores a row and reads it back.
        exec(\PHP_BINARY . ' -r ' . escapeshellarg(
            'require ' . var_export($this->root . '/vendor/autoload.php', true) . '; $c = new \Milpa\Container\DIContainer();'
            . ' $p = new \App\Plugins\Bodega\Bodega($c); $p->boot(); $op = $p->operations()[0];'
            . ' ($op->handler)(["etiqueta" => "Tornillos"]); echo json_encode(($op->handler)(["etiqueta" => "Clavos"]));',
        ) . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertSame(['ok' => true, 'cajas' => 2], json_decode(implode("\n", $out), true));
    }

    /** With several entities the house names them and guesses none: the edit is written for the one that is said. */
    public function testWithSeveralEntitiesItNamesThemAndWritesNoEditForAGuess(): void
    {
        copy($this->root . '/src/Plugins/Bodega/Entities/Caja.php', $this->root . '/src/Plugins/Bodega/Entities/Estante.php');
        file_put_contents($this->root . '/src/Plugins/Bodega/Entities/Estante.php', str_replace('class Caja', 'class Estante', (string) file_get_contents($this->root . '/src/Plugins/Bodega/Entities/Estante.php')));

        $error = (string) $this->implement($this->saves())['error'];

        self::assertStringContainsString('This plugin\'s entities: Caja, Estante', $error);
        self::assertStringContainsString('<Entity>::class', $error, 'the edit leaves the entity to be named');
        self::assertStringNotContainsString('Entities\\Caja::class . \'Repository\'', $error);
    }

    /**
     * OVER SEVERAL ENTITIES (getmilpa/framework#271). One interface is several repositories, and the entry tells them
     * apart by the name of the parameter: the body lands, and called through its plugin it writes in each its own.
     */
    public function testARunOverTwoEntitiesLandsAndWritesInTheRepositoryOfEach(): void
    {
        $this->needsTheNameOfTheParameter();
        $this->withAnotherEntity();

        $r = $this->implement($this->moves('RepositoryInterface $estantes, ?\Milpa\Command\InvocationContext $context, RepositoryInterface $cajas'));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('run() is handed what it works through', (string) $r['verified']);
        exec(\PHP_BINARY . ' -r ' . escapeshellarg(
            'require ' . var_export($this->root . '/vendor/autoload.php', true) . '; $c = new \Milpa\Container\DIContainer();'
            . ' $p = new \App\Plugins\Bodega\Bodega($c); $p->boot(); $op = $p->operations()[0];'
            . ' ($op->handler)(["etiqueta" => "A"]); echo json_encode(($op->handler)(["etiqueta" => "B"]));',
        ) . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertSame(
            ['ok' => true, 'cajas' => ['Caja', 'Caja'], 'estantes' => ['Estante']],
            json_decode(implode("\n", $out), true),
            'two boxes and one shelf: a repository handed twice would hold the three',
        );
    }

    /** A parameter its entry has no name for is handed nothing. It is refused saying which names there are. */
    public function testARunThatRenamesARepositoryIsRefusedNamingTheOnesItsEntryHands(): void
    {
        $this->needsTheNameOfTheParameter();
        $this->withAnotherEntity();

        $r = $this->implement($this->moves('RepositoryInterface $estantes, RepositoryInterface $guardadas', '$guardadas'));

        self::assertFalse($r['ok'], 'an operation the house cannot run landed');
        $error = (string) $r['error'];
        self::assertStringContainsString('asked for Milpa\\Data\\RepositoryInterface $guardadas, and the house answered: the collaborator is not registered in the container.', $error);
        self::assertStringNotContainsString('$estantes, and the house answered', $error, 'the one it was handed is not a gap');
        self::assertStringContainsString('Its entry hands each repository by the name of its parameter: $cajas (Caja), $estantes (Estante).', $error);
        self::assertMatchesRegularExpression('/1\. Name the parameters of run\(\) as its entry does, or add an arm for \$guardadas to the match of its entry — edit plugin=Bodega class=Bodega\.\n2\. Then send this same implement/', $error);
        self::assertStringNotContainsString('find:', $error, 'an entry for one entity is no fix of this');
        self::assertSame(
            [['type' => 'Milpa\\Data\\RepositoryInterface', 'error' => 'the collaborator is not registered in the container', 'parameter' => 'guardadas']],
            $r['diagnostic']['result']['unhanded'] ?? null,
        );
    }

    /**
     * What an entry by name could not hand has three reasons, and each its way: a name it does not have, a repository
     * nobody registered, and a `milpa/command` that tells it no name.
     */
    public function testEachReasonAnEntryByNameHandsNothingHasItsOwnWay(): void
    {
        $this->withAnotherEntity();
        $way = fn (array $unhanded): string => ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            array_map(static fn (string $parameter): array => ['type' => 'Milpa\\Data\\RepositoryInterface', 'error' => 'no'] + ($parameter === '' ? [] : ['parameter' => $parameter]), $unhanded),
        );
        $rename = 'Name the parameters of run() as its entry does, or add an arm for $guardadas';
        $register = "Register the repository of Estante in boot() of Bodega, under \\App\\Plugins\\Bodega\\Entities\\Estante::class . 'Repository', as `make entity` does.";
        $update = 'Update milpa/command to 0.32.3 or later: the one installed tells an entry the type alone';

        self::assertStringContainsString("1. {$rename}", $way(['guardadas']));
        self::assertStringNotContainsString($register, $way(['guardadas']));
        self::assertStringContainsString("1. {$register}\n2. Then send", $way(['estantes']));
        self::assertStringContainsString("1. {$rename}", $way(['guardadas', 'estantes']));
        self::assertStringContainsString("\n2. {$register}\n3. Then send", $way(['guardadas', 'estantes']));
        self::assertStringContainsString("1. {$update}", $way(['', '']));
        self::assertStringContainsString("\n2. Then send", $way(['', '']), 'said once, however many it could not hand');

        $this->plugin(self::BY_ENTITY);
        self::assertStringNotContainsString('by the name of its parameter', $way(['']), 'an entry for one entity goes by no name');
        self::assertStringContainsString('the resolver `make` writes is', $way(['']));
    }

    /** The entry that knows the type alone cannot hand two: the contract says so before anything is called. */
    public function testARunOverTwoEntitiesWhoseEntryKnowsTheTypeAloneIsRefused(): void
    {
        $this->needsTheNameOfTheParameter();
        $this->plugin(self::BY_ENTITY);
        $before = (string) file_get_contents($this->operationFile());

        $r = $this->implement($this->moves('RepositoryInterface $estantes, RepositoryInterface $cajas'));

        self::assertFalse($r['ok']);
        self::assertStringContainsString('run() takes more than one Milpa\\Data\\RepositoryInterface ($estantes, $cajas)', (string) $r['error']);
        self::assertStringContainsString('fn (string $type, string $parameter): object', (string) $r['error']);
        self::assertSame($before, (string) file_get_contents($this->operationFile()));
    }

    /** Listed by nobody yet, its declaration is judged as the entry `make` writes for it would have it. */
    public function testARunOverTwoEntitiesThatNoPluginListsYetLands(): void
    {
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");

        $r = $this->implement($this->moves('RepositoryInterface $estantes, RepositoryInterface $cajas'));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('what run() works through unjudged', (string) $r['verified']);
    }

    /** Who is running it is handed by the house and asked of nobody: an entry that has no answer for it is no gap. */
    public function testTheContextIsNotAskedOfTheEntry(): void
    {
        $this->plugin('fn (string $type): object => throw new \\LogicException("asked for {$type}")');

        $r = $this->implement($this->operation('', '?\Milpa\Command\InvocationContext $context', "return ['ok' => true, 'by' => \$context?->actor];"));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('run() is handed what it works through', (string) $r['verified']);
    }

    /** Anything else nobody registered is the same defect, and its fix is the one a controller's has. */
    public function testAServiceNobodyRegisteredIsRefusedNamingItsType(): void
    {
        $r = $this->implement($this->operation("use App\\Plugins\\Bodega\\Services\\Etiquetas;\n", 'Etiquetas $etiquetas', "return ['ok' => true, 'etiqueta' => \$etiquetas->limpia(\$this->etiqueta)];"));

        self::assertFalse($r['ok']);
        $error = (string) $r['error'];
        self::assertStringContainsString('App\\Plugins\\Bodega\\Services\\Etiquetas', $error);
        self::assertStringContainsString('registerService(\\App\\Plugins\\Bodega\\Services\\Etiquetas::class', $error);
        self::assertStringContainsString('boot()', $error);
        self::assertStringNotContainsString('reached by its entity', $error);
    }

    public function testARunThatAsksForNothingLandsAndIsSaidHanded(): void
    {
        $r = $this->implement($this->operation('', '', "return ['ok' => true];"));

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('run() is handed what it works through', (string) $r['verified']);
    }

    /**
     * A SILENT GAP READS AS COVERED. An operation whose plugin the house does not boot yet — scaffolded, and not
     * registered — is in no catalogue, so nothing can be asked for it: it lands, and the result says that what its
     * run() works through went unjudged, and why.
     */
    public function testAnOperationTheBootedHouseDoesNotOfferLandsAndSaysItWentUnjudged(): void
    {
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");

        $r = $this->implement($this->saves());

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringContainsString('what run() works through unjudged — no operation the booted house offers is this class', (string) $r['verified']);
        self::assertStringNotContainsString('is handed what it works through', (string) $r['verified']);
    }

    /** A class no operation of the house is: nothing is asked of it here, and nothing is said. */
    public function testAClassThatIsNoOperationIsNotAsked(): void
    {
        file_put_contents($this->root . '/src/Plugins/Bodega/Services/Limpia.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Bodega\\Services;\n\nfinal class Limpia\n{\n}\n");

        $r = (new ImplementHandler(new RootResolver($this->root)))->handle(['plugin' => 'Bodega', 'class' => 'Limpia', 'content' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Bodega\\Services;\n\nfinal class Limpia\n{\n    public function limpia(string \$e): string\n    {\n        return trim(\$e);\n    }\n}\n"]);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertStringNotContainsString('run()', (string) $r['verified']);
    }

    /** The probe alone, as the gate reads it. */
    public function testTheProbeSaysWhichOperationAndWhatItCouldNotBeHanded(): void
    {
        file_put_contents($this->operationFile(), $this->saves());

        $asked = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');

        self::assertSame('bodega:guardar', $asked['operation']['name'] ?? null);
        self::assertFalse($asked['operation']['handed'] ?? null);
        self::assertSame('Milpa\\Data\\RepositoryInterface', $asked['operation']['unhanded'][0]['type'] ?? null);
        self::assertStringContainsString('is not registered in the container', (string) ($asked['operation']['unhanded'][0]['error'] ?? ''));
        self::assertSame([], $asked['routes'] ?? null, 'no route names it: construction is not asked');
    }

    /**
     * Verifies `Milpa\Data\AtomicRepository` collaborator probing and remediation across both
     * `milpa/data 0.6.x` and `0.7.x`:
     * - fails closed when a collaborator type is missing in the app;
     * - fails closed when a registered store implements only `RepositoryInterface` (not `AtomicRepository`);
     * - passes when the registered store implements `AtomicRepository`;
     * - fails closed when a single-entity entry receives two repository parameters of different types;
     * - guides entity wiring (never `registerService`) when unwired, naming the exact entity/entry;
     * - still flags unrelated unregistered services and avoids circular guidance for `RepositoryInterface`.
     */
    public function testAtomicRepositoryPassesProbeWhenWiredAndGuidesEntityWiringWhenUnhanded(): void
    {
        $atomicOp = $this->operation(
            "use App\\Plugins\\Bodega\\Entities\\Caja;\nuse Milpa\\Data\\AtomicRepository;\n",
            'AtomicRepository $cajas',
            "\$cajas->save(new Caja(null, \$this->etiqueta));\n\n        return ['ok' => true];",
        );
        file_put_contents($this->operationFile(), $atomicOp);

        // 0. Missing collaborator type in app fails closed and triggers upgrade guidance for AtomicRepository.
        $this->plugin(self::BY_ENTITY);
        if (!interface_exists('Milpa\\Data\\AtomicRepository')) {
            $missingInterface = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
            self::assertFalse($missingInterface['operation']['handed'] ?? null);
            self::assertStringContainsString('does not exist in this app', (string) ($missingInterface['operation']['unhanded'][0]['error'] ?? ''));
            $upgradeGuidance = ConstructionProbe::unhanded(
                $this->root . '/src/Plugins/Bodega',
                'Bodega',
                'GuardarCaja',
                'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
                'bodega:guardar',
                $missingInterface['operation']['unhanded'],
            );
            self::assertStringContainsString('Upgrade milpa/data to 0.7 or later', $upgradeGuidance);
        } else {
            file_put_contents(
                $this->operationFile(),
                $this->operation('', '\\App\\Missing\\NonExistentContract $missing', "return ['ok' => true];"),
            );
            $missingType = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
            self::assertFalse($missingType['operation']['handed'] ?? null);
            self::assertStringContainsString('does not exist in this app', (string) ($missingType['operation']['unhanded'][0]['error'] ?? ''));
            $upgradeGuidance = ConstructionProbe::unhanded(
                $this->root . '/src/Plugins/Bodega',
                'Bodega',
                'GuardarCaja',
                'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
                'bodega:guardar',
                [['type' => 'Milpa\\Data\\AtomicRepository', 'error' => 'the collaborator type does not exist in this app']],
            );
            self::assertStringContainsString('Upgrade milpa/data to 0.7 or later', $upgradeGuidance);
            file_put_contents($this->operationFile(), $atomicOp);
        }

        // Expose a RepositoryInterface-only store (never implements AtomicRepository on 0.6 or 0.7) plus
        // a local AtomicRepository compat shim + implementing store when running on milpa/data 0.6.x.
        mkdir($this->root . '/src/DataCompat', 0o775, true);
        file_put_contents($this->root . '/src/DataCompat/PlainRepositoryOnlyStore.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\DataCompat;

            use Milpa\Data\EntityInterface;
            use Milpa\Data\InMemoryRepository;
            use Milpa\Data\RepositoryInterface;

            /** @template T of EntityInterface @implements RepositoryInterface<T> */
            final class PlainRepositoryOnlyStore implements RepositoryInterface
            {
                /** @var InMemoryRepository<T> */
                private InMemoryRepository $inner;

                /** @param class-string<T> $entityClass */
                public function __construct(string $entityClass)
                {
                    $this->inner = new InMemoryRepository($entityClass);
                }

                public function find(int|string $id): ?EntityInterface { return $this->inner->find($id); }
                public function save(EntityInterface $entity): int|string { return $this->inner->save($entity); }
                public function delete(int|string $id): void { $this->inner->delete($id); }
                public function all(): array { return $this->inner->all(); }
                public function nextId(): int|string { return $this->inner->nextId(); }
                public function query(array $criteria): array { return $this->inner->query($criteria); }
            }
            PHP);

        $atomicStore = '\\Milpa\\Data\\InMemoryRepository';
        if (!interface_exists('Milpa\\Data\\AtomicRepository')) {
            $atomicStore = '\\App\\DataCompat\\AtomicMemoryStore';
            file_put_contents($this->root . '/src/DataCompat/AtomicRepository.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace Milpa\Data;

                /** @template T of EntityInterface @extends RepositoryInterface<T> */
                interface AtomicRepository extends RepositoryInterface
                {
                }
                PHP);
            file_put_contents($this->root . '/src/DataCompat/AtomicMemoryStore.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\DataCompat;

                use Milpa\Data\AtomicRepository;
                use Milpa\Data\EntityInterface;
                use Milpa\Data\InMemoryRepository;

                /** @template T of EntityInterface @implements AtomicRepository<T> */
                final class AtomicMemoryStore implements AtomicRepository
                {
                    /** @var InMemoryRepository<T> */
                    private InMemoryRepository $inner;

                    /** @param class-string<T> $entityClass */
                    public function __construct(string $entityClass)
                    {
                        $this->inner = new InMemoryRepository($entityClass);
                    }

                    public function find(int|string $id): ?EntityInterface { return $this->inner->find($id); }
                    public function save(EntityInterface $entity): int|string { return $this->inner->save($entity); }
                    public function delete(int|string $id): void { $this->inner->delete($id); }
                    public function all(): array { return $this->inner->all(); }
                    public function nextId(): int|string { return $this->inner->nextId(); }
                    public function query(array $criteria): array { return $this->inner->query($criteria); }
                }
                PHP);
            $package = \dirname(__DIR__, 2);
            file_put_contents($this->root . '/vendor/autoload.php', "<?php\n\$loader = require "
                . var_export($package . '/vendor/autoload.php', true) . ";\n"
                . "\$loader->addPsr4('App\\\\', __DIR__ . '/../src/', true);\n"
                . "if (!interface_exists('Milpa\\\\Data\\\\AtomicRepository', false)) {\n"
                . "    require_once __DIR__ . '/../src/DataCompat/AtomicRepository.php';\n"
                . "}\n\nreturn \$loader;\n");
        }

        // 1. RepositoryInterface-only store MUST fail closed when run() requires AtomicRepository.
        $this->plugin(self::BY_ENTITY, '\\App\\DataCompat\\PlainRepositoryOnlyStore');
        $wrongImpl = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
        self::assertFalse($wrongImpl['operation']['handed'] ?? null);
        self::assertStringContainsString('does not implement Milpa\\Data\\AtomicRepository', (string) ($wrongImpl['operation']['unhanded'][0]['error'] ?? ''));
        $implGuidance = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            $wrongImpl['operation']['unhanded'],
        );
        self::assertStringContainsString('Register a repository implementing «Milpa\\Data\\AtomicRepository»', $implGuidance);
        self::assertStringContainsString('or type-hint Milpa\\Data\\RepositoryInterface', $implGuidance);

        // Non-circular guidance when the mismatched type is already RepositoryInterface.
        $repoMismatchGuidance = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            [['type' => 'Milpa\\Data\\RepositoryInterface', 'error' => 'the entry returned stdClass, which does not implement Milpa\\Data\\RepositoryInterface']],
        );
        self::assertStringContainsString('Register a repository implementing «Milpa\\Data\\RepositoryInterface»', $repoMismatchGuidance);
        self::assertStringNotContainsString('or type-hint Milpa\\Data\\RepositoryInterface', $repoMismatchGuidance);

        // 2. Wired via BY_ENTITY with an actually-implementing store -> probe succeeds cleanly.
        $this->plugin(self::BY_ENTITY, $atomicStore);
        $wired = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
        self::assertSame('bodega:guardar', $wired['operation']['name'] ?? null);
        self::assertTrue($wired['operation']['handed'] ?? null);
        self::assertSame([], $wired['operation']['unhanded'] ?? null);

        // 3. Single-entity resolver (BY_ENTITY) + two repository params of DIFFERENT types MUST fail closed!
        $entitiesDir = $this->root . '/src/Plugins/Bodega/Entities/';
        file_put_contents($entitiesDir . 'Estante.php', str_replace('class Caja', 'class Estante', (string) file_get_contents($entitiesDir . 'Caja.php')));
        $twoRepoOp = $this->operation(
            "use App\\Plugins\\Bodega\\Entities\\Caja;\nuse Milpa\\Data\\AtomicRepository;\nuse Milpa\\Data\\RepositoryInterface;\n",
            'RepositoryInterface $cajas, AtomicRepository $estantes',
            "\$cajas->save(new Caja(null, \$this->etiqueta));\n\n        return ['ok' => true, 'e' => \\count(\$estantes->all())];",
        );
        file_put_contents($this->operationFile(), $twoRepoOp);
        $b1Probe = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
        self::assertFalse($b1Probe['operation']['handed'] ?? null);
        self::assertSame('Milpa\\Data\\AtomicRepository', $b1Probe['operation']['unhanded'][0]['type'] ?? null);
        self::assertSame('estantes', $b1Probe['operation']['unhanded'][0]['parameter'] ?? null);
        self::assertStringContainsString('multiple repository parameters', (string) ($b1Probe['operation']['unhanded'][0]['error'] ?? ''));
        $b1Guidance = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            $b1Probe['operation']['unhanded'],
        );
        self::assertStringContainsString('fn (string $type, string $name): object', $b1Guidance);
        self::assertStringContainsString("'cajas' => \\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository'", $b1Guidance);
        self::assertStringContainsString("'estantes' => \\App\\Plugins\\Bodega\\Entities\\Estante::class . 'Repository'", $b1Guidance);

        // And with BY_NAME + implementing store for both entities, the same two-repo operation passes cleanly!
        $this->withAnotherEntity($atomicStore);
        $b1Fixed = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
        self::assertTrue($b1Fixed['operation']['handed'] ?? null);
        self::assertSame([], $b1Fixed['operation']['unhanded'] ?? null);

        // 4. Unwired (BY_CLASS) -> probe fails and ConstructionProbe::unhanded() guides entity resolver, NOT registerService.
        unlink($entitiesDir . 'Estante.php');
        file_put_contents($this->operationFile(), $atomicOp);
        $this->plugin(self::BY_CLASS, $atomicStore);
        $unwired = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
        self::assertFalse($unwired['operation']['handed'] ?? null);
        self::assertSame('Milpa\\Data\\AtomicRepository', $unwired['operation']['unhanded'][0]['type'] ?? null);

        $guidance = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            $unwired['operation']['unhanded'],
        );
        self::assertStringContainsString('A repository has no class to be found by: it is reached by its entity', $guidance);
        self::assertStringContainsString("This plugin's entities: Caja.", $guidance);
        self::assertStringContainsString('edit plugin=Bodega class=Bodega', $guidance);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $guidance);

        // 5. Unregistered non-entity service beside AtomicRepository STILL fails and gets registerService guidance.
        $mixedOp = $this->operation(
            "use App\\Plugins\\Bodega\\Services\\Etiquetas;\nuse Milpa\\Data\\AtomicRepository;\n",
            'AtomicRepository $cajas, Etiquetas $etiquetas',
            "return ['ok' => true, 'e' => \$etiquetas->limpia(\$this->etiqueta)];",
        );
        file_put_contents($this->operationFile(), $mixedOp);
        $this->plugin(self::BY_ENTITY, $atomicStore);
        $mixedProbe = (new ConstructionProbe())->probe($this->root, 'App\\Plugins\\Bodega\\Operations\\GuardarCaja');
        self::assertFalse($mixedProbe['operation']['handed'] ?? null);
        self::assertCount(1, $mixedProbe['operation']['unhanded'] ?? []);
        self::assertSame('App\\Plugins\\Bodega\\Services\\Etiquetas', $mixedProbe['operation']['unhanded'][0]['type'] ?? null);
        $mixedGuidance = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            $mixedProbe['operation']['unhanded'],
        );
        self::assertStringContainsString('registerService(\\App\\Plugins\\Bodega\\Services\\Etiquetas::class', $mixedGuidance);

        // 6. Multi-entity legacy single-entity entry already naming Caja prints Caja (not <Entity>),
        // and outdated named entry prints the exact updated named replacement snippet.
        $this->withAnotherEntity($atomicStore);
        $this->plugin("fn (string \$type): object => \$type === \\Milpa\\Data\\RepositoryInterface::class ? \$this->container->get(\\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository') : \$this->container->get(\$type)");
        $legacySingleInMulti = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            [['type' => 'Milpa\\Data\\AtomicRepository', 'error' => 'not registered']],
        );
        self::assertStringContainsString("\\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository'", $legacySingleInMulti);
        self::assertStringNotContainsString('<Entity>', $legacySingleInMulti);

        $this->withAnotherEntity($atomicStore);
        $renamedWay = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            [['type' => 'Milpa\\Data\\AtomicRepository', 'error' => 'not registered', 'parameter' => 'guardadas']],
        );
        self::assertStringContainsString('add an arm for $guardadas', $renamedWay);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $renamedWay);

        $this->plugin("fn (string \$type, string \$name): object => \$type === \\Milpa\\Data\\RepositoryInterface::class ? \$this->container->get(match (\$name) { 'cajas' => \\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository', 'estantes' => \\App\\Plugins\\Bodega\\Entities\\Estante::class . 'Repository', default => \$type }) : \$this->container->get(\$type)");
        $legacyWay = ConstructionProbe::unhanded(
            $this->root . '/src/Plugins/Bodega',
            'Bodega',
            'GuardarCaja',
            'App\\Plugins\\Bodega\\Operations\\GuardarCaja',
            'bodega:guardar',
            [['type' => 'Milpa\\Data\\AtomicRepository', 'error' => 'not registered', 'parameter' => 'cajas']],
        );
        self::assertStringContainsString("resolve 'Milpa\\\\Data\\\\AtomicRepository' alongside", $legacyWay);
        self::assertStringContainsString('DeclaredOperation::from(\\App\\Plugins\\Bodega\\Operations\\GuardarCaja::class, fn (string $type, string $name): object =>', $legacyWay);
        self::assertStringNotContainsString('registerService(\\Milpa\\Data\\AtomicRepository::class', $legacyWay);
    }

    /**
     * WHAT THE PROBE READS OF `milpa/command`, PINNED. The resolver an entry hands lives only inside the handler
     * `DeclaredOperation::from()` returns; the probe reaches it there. If that package changes how it closes over
     * it, this goes red here — and not as a judge that silently stopped judging.
     */
    public function testTheHandlerOfADeclaredOperationStillCarriesWhatTheProbeReads(): void
    {
        file_put_contents($this->operationFile(), $this->saves());
        require_once $this->root . '/vendor/autoload.php';
        $class = 'App\\Plugins\\Bodega\\Operations\\GuardarCaja';
        $resolve = static fn (string $type): object => new \stdClass();

        $closed = (new \ReflectionFunction(DeclaredOperation::from($class, $resolve)->handler))->getStaticVariables();

        self::assertSame($class, $closed['class'] ?? null);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $closed['collaborators'] ?? null);
        self::assertSame($resolve, $closed['resolve'] ?? null);

        $this->needsTheNameOfTheParameter();
        self::assertSame([], $closed['names'] ?? null, 'a resolver that knows the type alone is told no name');
        $told = (new \ReflectionFunction(DeclaredOperation::from($class, static fn (string $type, string $name): object => new \stdClass())->handler))->getStaticVariables();
        self::assertSame(['repository'], $told['names'] ?? null, 'and one that takes it is told this one');
    }

    /** `milpa/command` tells a resolver the name of the parameter from 0.32.3 on. Before it no entry hands several. */
    private function needsTheNameOfTheParameter(): void
    {
        if (!ResolverToldTheName::byTheInstalledCommand()) {
            self::markTestSkipped(ResolverToldTheName::OTHERWISE);
        }
    }

    /** A second entity, Estante, and a plugin that hands both by name. */
    private function withAnotherEntity(string $repoClass = '\\Milpa\\Data\\InMemoryRepository'): void
    {
        $entities = $this->root . '/src/Plugins/Bodega/Entities/';
        file_put_contents($entities . 'Estante.php', str_replace('class Caja', 'class Estante', (string) file_get_contents($entities . 'Caja.php')));
        $this->plugin(self::BY_NAME, $repoClass);
        $plugin = $this->root . '/src/Plugins/Bodega/Bodega.php';
        $caja = "        \$this->container->registerService(\n            \\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository',\n"
            . "            new {$repoClass}(\\App\\Plugins\\Bodega\\Entities\\Caja::class),\n        );\n";
        file_put_contents($plugin, str_replace($caja, $caja . str_replace('Caja', 'Estante', $caja), (string) file_get_contents($plugin), $added));
        self::assertSame(1, $added);
    }

    /** A body over two repositories: a box each time, and a shelf when there is none. */
    private function moves(string $parameters, string $cajas = '$cajas'): string
    {
        return $this->operation(
            "use App\\Plugins\\Bodega\\Entities\\Caja;\nuse App\\Plugins\\Bodega\\Entities\\Estante;\nuse Milpa\\Data\\RepositoryInterface;\n",
            $parameters,
            "{$cajas}->save(new Caja(null, \$this->etiqueta));\n        if (\$estantes->all() === []) {\n            \$estantes->save(new Estante(null, \$this->etiqueta));\n        }\n"
            . "        \$named = static fn (object \$row): string => substr((string) strrchr(\$row::class, '\\\\'), 1);\n\n"
            . "        return ['ok' => true, 'cajas' => array_map(\$named, {$cajas}->all()), 'estantes' => array_map(\$named, \$estantes->all())];",
        );
    }

    private function operationFile(): string
    {
        return $this->root . '/src/Plugins/Bodega/Operations/GuardarCaja.php';
    }

    /** The body a resident wrote: it saves a row through the repository and counts what is there. */
    private function saves(): string
    {
        return $this->operation(
            "use App\\Plugins\\Bodega\\Entities\\Caja;\nuse Milpa\\Data\\RepositoryInterface;\n",
            'RepositoryInterface $repository',
            "\$repository->save(new Caja(null, \$this->etiqueta));\n\n        return ['ok' => true, 'cajas' => \\count(\$repository->all())];",
        );
    }

    /** `bodega:guardar`, with `$uses` imported, `run()` taking `$parameters` and doing `$body`. */
    private function operation(string $uses, string $parameters, string $body): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Bodega\\Operations;\n\n{$uses}"
            . "use Milpa\\Command\\Declaration\\Mutates;\nuse Milpa\\Command\\Declaration\\Needs;\nuse Milpa\\Command\\Declaration\\Operation;\n"
            . "use Milpa\\Command\\Effect\\Authority;\nuse Milpa\\Command\\Effect\\Externality;\nuse Milpa\\Command\\Effect\\Mutation;\n"
            . "use Milpa\\Command\\Effect\\Reversibility;\nuse Milpa\\Command\\Effect\\Subject;\n\n"
            . "#[Operation(name: 'bodega:guardar', description: 'Guarda una caja.')]\n"
            . "#[Mutates(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data)]\n"
            . "#[Needs(scopes: ['bodega:write'])]\nfinal class GuardarCaja\n{\n"
            . "    public function __construct(public readonly string \$etiqueta)\n    {\n    }\n\n"
            . "    /** @return array<string, mixed> */\n    public function run({$parameters}): array\n    {\n        {$body}\n    }\n}\n";
    }

    /** The Bodega plugin: it registers the repository of Caja, and lists the operation with `$resolver`. */
    private function plugin(string $resolver, string $repoClass = '\\Milpa\\Data\\InMemoryRepository'): void
    {
        file_put_contents($this->root . '/src/Plugins/Bodega/Bodega.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Plugins\\Bodega;

            use Milpa\\Attributes\\PluginMetadata;
            use Milpa\\Interfaces\\Di\\DIContainerInterface;
            use Milpa\\Interfaces\\Plugin\\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Bodega', type: 'Service')]
            final class Bodega implements PluginInterface, \\Milpa\\Command\\CommandProvider
            {
                public function __construct(private readonly DIContainerInterface \$container)
                {
                }

                public function boot(): void
                {
                    \$this->container->registerService(
                        \\App\\Plugins\\Bodega\\Entities\\Caja::class . 'Repository',
                        new {$repoClass}(\\App\\Plugins\\Bodega\\Entities\\Caja::class),
                    );
                }

                public function install(): void
                {
                }

                public function uninstall(): void
                {
                }

                public function enable(): void
                {
                }

                public function disable(): void
                {
                }

                /** @return list<\\Milpa\\Command\\Operation> */
                public function operations(): array
                {
                    return [
                        \\Milpa\\Command\\Declaration\\DeclaredOperation::from(\\App\\Plugins\\Bodega\\Operations\\GuardarCaja::class, {$resolver}),
                        // {coa:operations}
                    ];
                }
            }
            PHP);
    }

    /** @return array<string, mixed> */
    private function implement(string $content): array
    {
        return (new ImplementHandler(new RootResolver($this->root)))->handle(['plugin' => 'Bodega', 'class' => 'GuardarCaja', 'content' => $content]);
    }

    /**
     * A direct `RepositoryInterface::class` registration in `boot()` cannot silently satisfy a `BY_CLASS` operation entry,
     * names the true registration origin (same plugin or cross-plugin), and never instructs injecting collaborators into `__construct()`.
     */
    public function testAnOperationCannotSilentlyLandThroughASharedRepositoryContainerRegistration(): void
    {
        $pluginFile = $this->root . '/src/Plugins/Bodega/Bodega.php';
        $source = (string) file_get_contents($pluginFile);
        file_put_contents($pluginFile, str_replace(
            "new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Bodega\\Entities\\Caja::class),\n        );",
            "new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Bodega\\Entities\\Caja::class),\n        );\n        \$this->container->registerService(\\Milpa\\Data\\RepositoryInterface::class, new \\Milpa\\Data\\InMemoryRepository(\\App\\Plugins\\Bodega\\Entities\\Caja::class));",
            $source,
        ));
        $before = (string) file_get_contents($this->operationFile());

        $r = $this->implement($this->saves());

        self::assertFalse($r['ok'], 'an operation must not silently pass via a shared RepositoryInterface container registration');
        self::assertSame('container', $r['diagnostic']['phase'] ?? null);
        self::assertSame(['Milpa\\Data\\RepositoryInterface'], $r['diagnostic']['result']['shared_repositories'] ?? null);
        self::assertMatchesRegularExpression('/^Bodega\.php:\d+$/', (string) ($r['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''));
        self::assertStringContainsString('An operation never injects repositories or collaborators into __construct()', (string) $r['error']);
        self::assertStringContainsString('DeclaredOperation::from(GuardarCaja::class', (string) $r['error']);
        self::assertStringNotContainsString("into GuardarCaja's constructor", (string) $r['error']);
        self::assertSame($before, (string) file_get_contents($this->operationFile()));

        // Cross-plugin origin: Catalog registers RepositoryInterface while Bodega is clean -> refusal names Catalog.php:<line>, never Bodega::boot().
        file_put_contents($pluginFile, $source);
        mkdir($this->root . '/src/Plugins/Catalog', 0o775, true);
        file_put_contents($this->root . '/src/Plugins/Catalog/Catalog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Catalog;

            use App\Plugins\Bodega\Entities\Caja;
            use Milpa\Attributes\PluginMetadata;
            use Milpa\Data\InMemoryRepository;
            use Milpa\Data\RepositoryInterface;
            use Milpa\Interfaces\Di\DIContainerInterface;
            use Milpa\Interfaces\Plugin\PluginInterface;

            #[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://example.com', name: 'Catalog', type: 'Service')]
            final class Catalog implements PluginInterface
            {
                public function __construct(private readonly DIContainerInterface $container) {}
                public function boot(): void
                {
                    $this->container->registerService(RepositoryInterface::class, new InMemoryRepository(Caja::class));
                }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }

            PHP);
        file_put_contents($this->root . '/config/boot.php', "<?php\n\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), "
            . "'plugins' => [\\App\\Plugins\\Catalog\\Catalog::class, \\App\\Plugins\\Bodega\\Bodega::class]];\n");

        $cross = $this->implement($this->saves());
        self::assertFalse($cross['ok']);
        self::assertMatchesRegularExpression('/^Catalog\.php:\d+$/', (string) ($cross['diagnostic']['result']['shared_repository_origins']['Milpa\\Data\\RepositoryInterface'] ?? ''));
        self::assertMatchesRegularExpression('/at Catalog\.php:\d+:/', (string) $cross['error']);
        self::assertStringNotContainsString('Bodega::boot()', (string) $cross['error']);
        self::assertStringContainsString('An operation never injects repositories or collaborators into __construct()', (string) $cross['error']);
        self::assertStringNotContainsString("into GuardarCaja's constructor", (string) $cross['error']);
    }
}
