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

namespace Milpa\DevTools\Tests\Make;

use Milpa\DevTools\Make\Flavor;
use Milpa\DevTools\Make\GenerationContext;
use Milpa\DevTools\Make\Generators\JobGenerator;
use Milpa\DevTools\Make\Generators\MigrationGenerator;
use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MigrationAndJobGeneratorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-devtools-dx2-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/composer.json', json_encode([
            'name' => 'demo/app',
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
        ], \JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        self::removeDir($this->root);
    }

    public function testMigrationGeneratorScaffoldsVersionedSqlMigrationAndIncrementsSequence(): void
    {
        $gen = new MigrationGenerator();
        self::assertSame('migration', $gen->name());

        $first = $gen->generate(new GenerationContext(
            plugin: 'Billing',
            name: 'CreateInvoicesTable',
            options: ['description' => 'Create invoices table'],
            root: $this->root,
        ));

        self::assertSame(Flavor::Runtime, $first->flavor);
        self::assertCount(2, $first->files, 'the migration, and the plugin that lists it');
        $file = $first->files[0];
        self::assertSame($this->root . '/src/Plugins/Billing/Migrations/CreateInvoicesTable.php', $file->path);
        self::assertStringContainsString('namespace App\\Plugins\\Billing\\Migrations;', $file->contents);
        self::assertStringContainsString('final readonly class CreateInvoicesTable implements MigrationInterface', $file->contents);
        self::assertStringContainsString("return '0001_create_invoices_table';", $file->contents);
        self::assertStringContainsString("return 'Create invoices table';", $file->contents);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS invoices', $file->contents);
        self::assertStringContainsString('DROP TABLE IF EXISTS invoices', $file->contents);
        self::assertStringContainsString('php bin/coa db:migrate', (string) $first->guidance);

        mkdir(\dirname($file->path), 0o775, true);
        file_put_contents($file->path, $file->contents);

        $second = $gen->generate(new GenerationContext(
            plugin: 'Billing',
            name: 'AddInvoiceAudit',
            options: ['table' => 'invoice_audit'],
            root: $this->root,
        ));
        self::assertStringContainsString("return '0002_add_invoice_audit';", $second->files[0]->contents);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS invoice_audit', $second->files[0]->contents);
    }

    /**
     * A migration's table and a repository's are two tables (getmilpa/framework#292). Both are created with `IF NOT
     * EXISTS`, so under one name the second is never created, and its queries ask for columns the first does not have.
     * Whoever makes a migration is told, whatever became of the plugin that lists it.
     */
    public function testEveryGuidanceSaysTheTableIsNotTheOneATransactionalRepositoryKeeps(): void
    {
        $gen = new MigrationGenerator();
        $context = new GenerationContext('Billing', 'CreateInvoicesTable', [], $this->root);
        $plugin = $this->root . '/src/Plugins/Billing/Billing.php';
        $says = 'This SQL table is queried through `ConnectionInterface` (`PdoConnection`); never give it the name of one a '
            . '`TransactionalRepository` keeps, which it creates itself to hold JSON documents (`seq`, `id`, `doc`).';

        $founded = $gen->generate($context);
        self::assertStringContainsString($says, (string) $founded->guidance);

        mkdir(\dirname($plugin), 0o775, true);
        file_put_contents($plugin, $founded->files[1]->contents);
        $listed = (string) $gen->generate($context)->guidance;
        self::assertStringStartsWith('Already registered', $listed);
        self::assertStringContainsString($says, $listed);

        $wired = (string) $gen->generate(new GenerationContext('Billing', 'AddInvoiceAudit', [], $this->root))->guidance;
        self::assertStringStartsWith('Wired into', $wired);
        self::assertStringContainsString($says, $wired);

        file_put_contents($plugin, '<?php // no class to wire');
        $left = (string) $gen->generate($context)->guidance;
        self::assertStringStartsWith('The migration could not be registered', $left);
        self::assertStringContainsString($says, $left);
    }

    public function testMigrationGeneratorRejectsLegacyFlavorAndInvalidTableName(): void
    {
        $gen = new MigrationGenerator();

        try {
            $gen->generate(new GenerationContext('Billing', 'CreateInvoices', ['flavor' => 'legacy'], $this->root));
            self::fail('Expected RuntimeException on legacy flavor.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('make:migration', $error->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $gen->generate(new GenerationContext('Billing', 'CreateInvoices', ['table' => 'bad; DROP TABLE x'], $this->root));
    }

    public function testJobGeneratorScaffoldsIdempotentJobHandlerAndRejectsLegacyFlavor(): void
    {
        $gen = new JobGenerator();
        self::assertSame('job', $gen->name());

        $result = $gen->generate(new GenerationContext(
            plugin: 'Notifications',
            name: 'SendWelcomeEmailJob',
            options: [],
            root: $this->root,
        ));

        self::assertSame(Flavor::Runtime, $result->flavor);
        self::assertCount(1, $result->files);
        $file = $result->files[0];
        self::assertSame($this->root . '/src/Plugins/Notifications/Jobs/SendWelcomeEmailJob.php', $file->path);
        self::assertStringContainsString('namespace App\\Plugins\\Notifications\\Jobs;', $file->contents);
        self::assertStringContainsString('final readonly class SendWelcomeEmailJob implements JobHandlerInterface', $file->contents);
        self::assertStringContainsString("public const JOB_TYPE = 'notifications.send_welcome_email';", $file->contents);
        self::assertStringContainsString('php bin/coa jobs:work --max=20', (string) $result->guidance);

        $this->expectException(\RuntimeException::class);
        $gen->generate(new GenerationContext('Notifications', 'SendWelcomeEmailJob', ['flavor' => 'legacy'], $this->root));
    }

    public function testMakeHandlerCreatesMigrationAndJobEndToEnd(): void
    {
        $handler = new MakeHandler(new RootResolver($this->root), static fn (): null => null);

        $migrationResult = $handler->handle([
            'what' => 'migration',
            'plugin' => 'Orders',
            'name' => 'CreateOrdersTable',
            'no_verify' => true,
        ]);
        self::assertTrue($migrationResult['ok']);
        self::assertFileExists($this->root . '/src/Plugins/Orders/Migrations/CreateOrdersTable.php');

        $jobResult = $handler->handle([
            'what' => 'job',
            'plugin' => 'Orders',
            'name' => 'SendOrderReceiptHandler',
            'no_verify' => true,
        ]);
        self::assertTrue($jobResult['ok']);
        self::assertFileExists($this->root . '/src/Plugins/Orders/Jobs/SendOrderReceiptHandler.php');
        self::assertStringContainsString(
            "public const JOB_TYPE = 'orders.send_order_receipt';",
            (string) file_get_contents($this->root . '/src/Plugins/Orders/Jobs/SendOrderReceiptHandler.php'),
        );
    }

    #[TestWith(['job', 'milpa/jobs', 'milpa/sql', 'Jobs'])]
    #[TestWith(['migration', 'milpa/sql', 'milpa/jobs', 'Migrations'])]
    public function testOnlyThePackageInstalledInTheTargetAppUnlocksTheGenerator(string $what, string $package, string $other, string $directory): void
    {
        $generator = $what === 'job' ? new JobGenerator() : new MigrationGenerator();
        $context = new GenerationContext('Rentals', 'CreateBookings', [], $this->root);
        $handler = new MakeHandler(new RootResolver($this->root), static fn (): null => null);
        $args = ['what' => $what, 'plugin' => 'Rentals', 'name' => 'CreateBookings', 'no_verify' => true];
        $manifest = $this->root . '/vendor/composer/installed.json';
        mkdir(\dirname($manifest), 0o775, true);
        file_put_contents($manifest, json_encode(['packages' => [['name' => $other], ['name' => $package . '-extra']]], \JSON_THROW_ON_ERROR));

        $message = null;
        try {
            $generator->generate($context);
        } catch (\RuntimeException $error) {
            $message = $error->getMessage();
        }
        self::assertNotNull($message);
        self::assertStringContainsString('php bin/coa capabilities:enable ' . $package, $message);
        $refusal = $handler->handle($args);
        self::assertFalse($refusal['ok']);
        self::assertSame([], $refusal['files']);
        self::assertNull($refusal['guidance']);
        self::assertSame($message, $refusal['error']);
        self::assertDirectoryDoesNotExist($this->root . '/src/Plugins');

        $entries = [['name' => $other], ['name' => $package]];
        file_put_contents($manifest, json_encode($what === 'job' ? ['packages' => $entries] : $entries, \JSON_THROW_ON_ERROR));
        $path = $this->root . '/src/Plugins/Rentals/' . $directory . '/CreateBookings.php';
        self::assertSame($path, $generator->generate($context)->files[0]->path);
        self::assertFileDoesNotExist($path);
        self::assertTrue($handler->handle($args)['ok']);
        self::assertFileExists($path);
    }

    #[TestWith(['job', 'milpa/jobs'])]
    #[TestWith(['migration', 'milpa/sql'])]
    public function testAnInvalidInstallRecordCannotBeMistakenForAnUninstalledFixture(string $what, string $package): void
    {
        $manifest = $this->root . '/vendor/composer/installed.json';
        mkdir(\dirname($manifest), 0o775, true);
        file_put_contents($manifest, '{"packages":[');
        $handler = new MakeHandler(new RootResolver($this->root), static fn (): null => null);
        $args = ['what' => $what, 'plugin' => 'Rentals', 'name' => 'CreateBookings'];
        $result = $handler->handle($args);
        self::assertFalse($result['ok']);
        self::assertSame([], $result['files']);
        self::assertStringContainsString('capabilities:enable ' . $package, $result['error']);
        unlink($manifest);
        mkdir($manifest);
        self::assertFalse($handler->handle($args + ['dry_run' => true])['ok']);
        self::assertDirectoryDoesNotExist($this->root . '/src/Plugins');
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (!\is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
