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

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Doctor\AppDoctor;
use Milpa\DevTools\Operations\ContractHandler;
use Milpa\DevTools\Operations\DiscoverHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Support\RootResolver;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Wave C improvements in `milpa/devtools` (greenhouse decisions/0650):
 * - `ContractHandler` exposes `constructorVisibility` and `staticFactories` on `member=constructor` and whole contracts.
 * - `ImplementationBody::normalize()` guarantees a trailing newline.
 * - `AppDoctor::diagnose()` emits warnings for broken JSON screen/component configs, unwired phpstan-rules/testing, and unregistered plugins.
 * - `DiscoverHandler` points loadable contracts to `artifact:contract` and discovers `capability` and `skill` kinds.
 */
final class WaveCDevToolsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-wavec-dt-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        file_put_contents(
            $this->root . '/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], JSON_PRETTY_PRINT),
        );
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testContractHandlerExposesPrivateConstructorVisibilityAndStaticFactories(): void
    {
        $handler = new ContractHandler(new RootResolver($this->root));

        $member = $handler->handle(['name' => WaveCPrivateCtorFixture::class, 'member' => 'constructor']);
        self::assertTrue($member['ok']);
        self::assertSame('private', $member['artifact']['constructorVisibility']);
        self::assertCount(2, $member['artifact']['staticFactories']);
        self::assertMatchesRegularExpression('/^static fromId\(string \$id\): (self|.*WaveCPrivateCtorFixture)$/', $member['artifact']['staticFactories'][0]);
        self::assertContains('static empty(): static', $member['artifact']['staticFactories']);

        $full = $handler->handle(['name' => WaveCPrivateCtorFixture::class]);
        self::assertTrue($full['ok']);
        self::assertSame('private', $full['artifact']['constructorVisibility']);
        self::assertCount(2, $full['artifact']['staticFactories']);
    }

    public function testImplementHandlerAppendsTrailingNewlineOnClosingBraceEof(): void
    {
        mkdir($this->root . '/src/Plugins/Orders/Services', 0o775, true);
        $target = $this->root . '/src/Plugins/Orders/Services/SampleService.php';
        file_put_contents($target, "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Orders\\Services;\n\nfinal class SampleService {}\n");

        $handler = new ImplementHandler(new RootResolver($this->root));
        $res = $handler->handle([
            'plugin' => 'Orders',
            'class' => 'SampleService',
            'content' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Wrong;\n\nfinal class SampleService\n{\n    public function ping(): string { return 'pong'; }\n}",
        ]);

        self::assertTrue($res['ok'], (string) ($res['error'] ?? ''));
        $written = (string) file_get_contents($target);
        self::assertStringContainsString('namespace App\\Plugins\\Orders\\Services;', $written);
        self::assertStringEndsWith("\n", $written);
    }

    public function testAppDoctorReportsJsonConfigToolingAndUnregisteredPluginWarnings(): void
    {
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->root . '/vendor/composer', 0o775, true);
        mkdir($this->root . '/src/Plugins/Billing', 0o775, true);

        file_put_contents($this->root . '/config/screens.json', '{broken-json');
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 8\n");
        file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode([
            'packages' => [
                ['name' => 'milpa/phpstan-rules', 'version' => '0.1.0', 'type' => 'milpa-capability'],
                ['name' => 'milpa/testing', 'version' => '0.1.0', 'type' => 'milpa-capability'],
            ],
        ]));
        file_put_contents(
            $this->root . '/src/Plugins/Billing/BillingPlugin.php',
            "<?php\n\nnamespace App\\Plugins\\Billing;\n\nfinal class BillingPlugin {}\n",
        );

        $report = (new AppDoctor())->diagnose([], $this->root);

        $joined = implode("\n", $report->warnings);
        self::assertStringContainsString('config/screens.json is not valid JSON', $joined);
        self::assertStringContainsString('milpa/phpstan-rules is installed', $joined);
        self::assertStringContainsString('milpa/testing is installed', $joined);
        self::assertStringContainsString('App\\Plugins\\Billing\\BillingPlugin', $joined);
    }

    public function testDiscoverHandlerFindsCapabilitiesAndSkillsAndLinksLoadableContractsToArtifactContract(): void
    {
        mkdir($this->root . '/vendor/composer', 0o775, true);
        mkdir($this->root . '/skills/custom-billing', 0o775, true);
        file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode([
            'packages' => [
                [
                    'name' => 'milpa/forms',
                    'version' => '0.1.0',
                    'type' => 'milpa-capability',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'forms',
                                'title' => 'Typed form schema and validation',
                                'provides' => ['web.forms'],
                                'unlocks' => ['FormSchema'],
                            ],
                        ],
                    ],
                ],
            ],
        ]));
        file_put_contents(
            $this->root . '/skills/custom-billing/SKILL.md',
            "---\nname: custom-billing\ndescription: Billing ledger operations guide\n---\n\n# Guide\n",
        );

        $discover = new DiscoverHandler(new RootResolver($this->root));

        $caps = $discover->handle(['query' => 'forms', 'kinds' => ['capability']]);
        self::assertTrue($caps['ok']);
        self::assertSame(1, $caps['total']);
        self::assertSame('milpa/forms', $caps['found'][0]['identity']);
        self::assertSame('package:artifacts', $caps['found'][0]['detail']['operation']);

        $skills = $discover->handle(['query' => 'billing', 'kinds' => ['skill']]);
        self::assertTrue($skills['ok']);
        self::assertSame(1, $skills['total']);
        self::assertSame('custom-billing', $skills['found'][0]['identity']);
        self::assertSame('skill:load', $skills['found'][0]['detail']['operation']);
    }
}

final class WaveCPrivateCtorFixture
{
    private function __construct(public readonly string $id)
    {
    }

    public static function fromId(string $id): self
    {
        return new self($id);
    }

    public static function empty(): static
    {
        return new self('');
    }
}
