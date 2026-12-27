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

use Milpa\DevTools\Tests\Make\Schema\SchemaApp;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** `make` decides what a plugin lacks by what its code does, and not by a text that looks like it. */
final class ThePluginIsReadBeforeItIsWiredTest extends TestCase
{
    private const array FIELDS = ['fields' => 'name:string:80'];

    /** An entity named like its plugin goes by another name in it, and running `make` again registers nothing twice. */
    #[TestWith(['entity'])]
    #[TestWith(['crud'])]
    #[TestWith(['resource'])]
    public function testAnEntityNamedLikeItsPluginIsRegisteredOnce(string $what): void
    {
        $app = new SchemaApp('Contact', 'SELECT 1');
        self::assertTrue($app->make('Contact', 'contacts', ['what' => $what] + self::FIELDS)['ok']);
        $before = $app->read('Contact.php');
        self::assertStringContainsString("ContactEntity::class . 'Repository'", $before, 'the control: it goes by another name');

        $again = $app->make('Contact', 'contacts', ['what' => $what, 'force' => true] + self::FIELDS);

        self::assertTrue($again['ok'], (string) json_encode($again));
        self::assertSame($before, $app->read('Contact.php'));
    }

    /** An entity whose name ends like Part, or goes on after it, does not answer for Part. */
    #[TestWith(['entity', 'SparePart'])]
    #[TestWith(['entity', 'PartEntity'])]
    #[TestWith(['crud', 'SparePart'])]
    #[TestWith(['resource', 'SparePart'])]
    #[TestWith(['form', 'SparePart'])]
    public function testANameThatIsPartOfAnotherIsRegisteredToo(string $what, string $other): void
    {
        $app = new SchemaApp('Shop', 'SELECT 1');
        self::assertTrue($app->make($other, 'others', ['what' => $what] + self::FIELDS)['ok']);

        $made = $app->make('Part', 'parts', ['what' => $what] + self::FIELDS);

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertSame(1, preg_match_all("/\\bPart::class \\. 'Repository',/", $app->read('Shop.php')));
        self::assertSame(1, preg_match_all("/\\b{$other}::class \\. 'Repository',/", $app->read('Shop.php')));
    }

    public function testAServiceWhoseNameIsPartOfAnotherIsRegisteredToo(): void
    {
        $app = new SchemaApp('Shop', 'SELECT 1');
        $app->make('SparePart', 'others', ['what' => 'service']);
        file_put_contents($app->path('Shop.php'), str_replace('// {coa:services}', '', $app->read('Shop.php')));
        self::assertTrue($app->make('Part', 'parts', ['what' => 'service'])['ok']);

        self::assertSame(1, preg_match('/\\\\Part(Service)?::class/', $app->read('Shop.php')), $app->read('Shop.php'));
    }

    /** What is commented out is not there, for who writes it and for who checks it. */
    #[TestWith(['entity', '/^ +\$this->container->registerService\(.*?\);$/ms'])]
    #[TestWith(['operation', '/^ +\S*DeclaredOperation::from\(.*$/m'])]
    public function testWhatIsCommentedOutIsWiredAgain(string $what, string $wiring): void
    {
        $app = new SchemaApp('Shop', 'SELECT 1');
        $app->make('Part', 'parts', ['what' => $what, 'fields' => 'name:string']);
        self::assertSame(1, preg_match_all($wiring, $app->read('Shop.php')), 'the control: it was wired once');
        $off = (string) preg_replace($wiring, '/* $0 */', $app->read('Shop.php'));
        self::assertSame(0, preg_match_all($wiring, $off));
        file_put_contents($app->path('Shop.php'), $off);

        $made = $app->make('Part', 'parts', ['what' => $what, 'fields' => 'name:string', 'force' => true]);

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertSame(1, preg_match_all($wiring, $app->read('Shop.php')));
    }

    /** A routes() the house does not know of gives it nothing: the plugin says it has them, whoever adds the first one. */
    #[TestWith(['controller', '/part'])]
    #[TestWith(['crud', '/parts'])]
    public function testRoutesNobodyReadAreRead(string $what, string $uri): void
    {
        $app = new SchemaApp('Shop', 'SELECT 1');
        mkdir(\dirname($app->path('Shop.php')), 0o775, true);
        file_put_contents($app->path('Shop.php'), "<?php\n\nnamespace App\\Plugins\\Shop;\n\n#[\\Milpa\\Attributes\\PluginMetadata(version: '1.0.0', author: 'A', site: 'https://example.com', name: 'Shop', type: 'Web')]\n"
            . "final class Shop extends \\Milpa\\Support\\AbstractPlugin\n{\n    public function boot(): void\n    {\n    }\n\n    public function routes(): array\n    {\n        return [];\n    }\n}\n");

        $made = $app->make('Part', 'parts', ['what' => $what, 'returns' => 'data'] + self::FIELDS);

        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertNotSame(404, $app->visit('GET', $uri)->status);
    }
}
