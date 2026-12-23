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

namespace Milpa\DevTools\Tests\Validators;

use Milpa\DevTools\Operations\MakeHandler;
use Milpa\DevTools\Operations\ValidateHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Validators\ControllerStubValidator;
use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * Only the expected class and its actual index body can match the generated controller.
 *
 * @guards implemented controllers, CRUD methods, class names and case-sensitive literals
 *
 * @refuses an untouched generated response, malformed PHP or an incomplete inspection
 *
 * @subject-in milpa/devtools
 */
final class ControllerStubValidatorTest extends ValidationHouseTestCase
{
    public function testUntouchedRuntimeControllerStubFailsValidationAndImplementedControllerPasses(): void
    {
        $make = new MakeHandler(new RootResolver($this->root), static fn (): ?BootWitnessInterface => null, static fn (): array => []);
        self::assertTrue($make->handle(['what' => 'plugin', 'plugin' => 'Academies', 'name' => 'Academies', 'no_verify' => true])['ok']);
        self::assertTrue($make->handle([
            'what' => 'controller',
            'plugin' => 'Academies',
            'name' => 'PanelController',
            'route' => '/panel',
            'returns' => 'data',
            'no_verify' => true,
        ])['ok']);

        $red = (new ValidateHandler(new RootResolver($this->root)))->handle(['target' => 'Academies']);
        self::assertFalse($red['ok']);
        self::assertFalse($red['checks']['controllers']['ok']);
        self::assertStringContainsString('PanelController.php still serves the untouched controller scaffold', $red['checks']['controllers']['findings'][0]);

        // Single-fault negative control: replace the stub body with real behavior -> validation turns green.
        $file = $this->root . '/src/Plugins/Academies/Controllers/PanelController.php';
        $source = (string) file_get_contents($file);
        file_put_contents($file, str_replace("'PanelController is running.'", "'{\"status\":\"ok\"}'", $source));

        $green = (new ValidateHandler(new RootResolver($this->root)))->handle(['target' => 'Academies']);
        self::assertTrue($green['ok'], json_encode($green) ?: '');
        self::assertTrue($green['checks']['controllers']['ok']);
        self::assertSame([], $green['checks']['controllers']['findings']);
    }

    public function testCommentsDependencyInjectionAndTrailingCommasKeepTheStub(): void
    {
        $dir = $this->root . '/src/Plugins/Edge/Controllers';
        mkdir($dir, 0o775, true);

        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        // Stub with attribute ::class reference, DI __construct(), comments, FQCN Response, double quotes, and trailing commas -> STILL caught.
        file_put_contents($dir . '/CommentedController.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Plugins\Edge\Controllers;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;
            #[SomeAttr(\stdClass::class)]
            final class CommentedController
            {
                public function __construct(private readonly object $repo) {}
                public function index(ServerRequestInterface $req): ResponseInterface
                {
                    // untouched body with comment and trailing commas
                    return new \Nyholm\Psr7\Response(
                        200,
                        ["Content-Type" => "text/plain;  charset=utf-8",],
                        "CommentedController is running.",
                    );
                }
            }
            PHP);

        // Implemented CRUD-like controller in the same plugin -> NOT flagged.
        file_put_contents($dir . '/RealCrudController.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Plugins\Edge\Controllers;
            use Nyholm\Psr7\Response;
            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;
            final class RealCrudController
            {
                public function index(ServerRequestInterface $request): ResponseInterface
                {
                    // Note: RealCrudController is running.
                    return new Response(200, ['Content-Type' => 'application/json'], '[]');
                }
                public function store(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(201, ['Content-Type' => 'application/json'], '{}');
                }
            }
            PHP);

        $validator = new ControllerStubValidator();
        $result = $validator->validate($this->root, 'Edge');
        self::assertTrue($result['checked']);
        self::assertFalse($result['ok']);
        self::assertCount(1, $result['findings']);
        self::assertStringContainsString('CommentedController.php', $result['findings'][0]);
    }

    public function testInspectionStaysInThePluginAndReportsUnreadableFiles(): void
    {
        $dir = $this->root . '/src/Plugins/Edge/Controllers';
        mkdir($dir, 0o775, true);
        $validator = new ControllerStubValidator();
        // Traversal or glob metacharacters in plugin name fail closed.
        foreach (['../Edge', 'Edge*', 'Edge/Sub', ''] as $badPlugin) {
            $bad = $validator->validate($this->root, $badPlugin);
            self::assertTrue($bad['checked']);
            self::assertFalse($bad['ok']);
        }

        // Symlinked controller escaping plugin directory fails closed.
        $outside = sys_get_temp_dir() . '/outside-ctrl-' . bin2hex(random_bytes(4)) . '.php';
        $this->outsidePaths[] = $outside;
        file_put_contents($outside, "<?php\nfinal class EscapeController {}\n");
        symlink($outside, $dir . '/EscapeController.php');
        $escaped = $validator->validate($this->root, 'Edge');
        self::assertFalse($escaped['ok']);
        self::assertStringContainsString('EscapeController.php escapes the plugin controller directory', implode("\n", $escaped['findings']));
        unlink($dir . '/EscapeController.php');

        // Unreadable controller fails closed (when not running as root).
        if (\function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $unreadable = $dir . '/LockedController.php';
            file_put_contents($unreadable, "<?php\nfinal class LockedController {}\n");
            chmod($unreadable, 0o000);
            try {
                $locked = $validator->validate($this->root, 'Edge');
                self::assertFalse($locked['ok']);
                self::assertStringContainsString('LockedController.php cannot be read', implode("\n", $locked['findings']));
            } finally {
                chmod($unreadable, 0o644);
                unlink($unreadable);
            }
        }
    }

    public function testPluginWithNoControllersLeavesControllerCheckUnchecked(): void
    {
        $result = (new ControllerStubValidator())->validate($this->root, 'EmptyPlugin');

        self::assertFalse($result['checked']);
        self::assertTrue($result['ok']);
        self::assertSame([], $result['findings']);
    }

    public function testSyntaxFailureNamesTheRelativeFileAndNeverTheSourceText(): void
    {
        $file = $this->controllerPath();
        file_put_contents($file, '<?php class PanelController { public function index() { privateMarker }');
        $result = (new ControllerStubValidator())->validate($this->root, 'Panel');

        self::assertTrue($result['checked']);
        self::assertFalse($result['ok']);
        self::assertStringContainsString('PanelController.php has a PHP syntax error', $result['findings'][0]);
        self::assertStringNotContainsString('privateMarker', $result['findings'][0]);
        self::assertStringNotContainsString($this->root, $result['findings'][0]);
    }

    public function testControllerBytesAreLimitedBeforeParsing(): void
    {
        $file = $this->controllerPath();
        $validator = new ControllerStubValidator();
        $valid = str_pad('<?php class Helper {}', 262144);
        file_put_contents($file, $valid);
        self::assertTrue($validator->validate($this->root, 'Panel')['ok']);

        file_put_contents($file, $valid . ' ');
        $result = $validator->validate($this->root, 'Panel');
        self::assertFalse($result['ok']);
        self::assertStringContainsString('exceeds the controller inspection limit of 262144 bytes', $result['findings'][0]);
    }

    public function testOnlyTheNamedControllersIndexDecidesInBothDirections(): void
    {
        $file = $this->controllerPath();
        $validator = new ControllerStubValidator();
        $stub = "return new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'PanelController is running.');";
        $implemented = 'return new Response(204);';
        $namespace = $this->namespace . '\\Plugins\\Panel\\Controllers';
        foreach ([true, false] as $untouched) {
            [$expected, $other] = $untouched ? [$stub, $implemented] : [$implemented, $stub];
            $helper = "class Helper { public function index() { {$other} } }";
            $panel = "final class PanelController { public function index() { {$expected} } }";
            foreach (["{$helper} {$panel}", "{$panel} {$helper}"] as $declarations) {
                file_put_contents($file, "<?php namespace {$namespace}; {$declarations}");
                self::assertSame(!$untouched, $validator->validate($this->root, 'Panel')['ok']);
            }

            file_put_contents($file, "<?php namespace Other { class PanelController { function index() { {$other} } } }"
                . " namespace {$namespace} { {$panel} }");
            self::assertSame(!$untouched, $validator->validate($this->root, 'Panel')['ok']);
        }
    }

    public function testANestedHelperAndUnrelatedLiteralsCannotBeTheIndexBody(): void
    {
        $file = $this->controllerPath();
        $namespace = $this->namespace . '\\Plugins\\Panel\\Controllers';
        file_put_contents($file, "<?php namespace {$namespace};" . <<<'PHP'
            final class PanelController {
                public function factory() {
                    return new class {
                        public function index() {
                            return new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'PanelController is running.');
                        }
                    };
                }
                public function index() {
                    $status = 'PanelController is running.';
                    return new Response(200, ['Content-Type' => 'application/json'], $status);
                }
            }
            PHP);
        self::assertTrue((new ControllerStubValidator())->validate($this->root, 'Panel')['ok']);
    }

    private function controllerPath(): string
    {
        $dir = $this->root . '/src/Plugins/Panel/Controllers';
        mkdir($dir, 0o775, true);

        return $dir . '/PanelController.php';
    }
}
