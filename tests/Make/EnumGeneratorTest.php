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

use Milpa\DevTools\Make\Generators\EnumGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The cases of an enum are what somebody declared, whatever they are written with, and the file that holds them loads. */
final class EnumGeneratorTest extends TestCase
{
    /** @return iterable<string, array{list<string>, array<string, string>}> the cases declared, and the enum they make */
    public static function cases(): iterable
    {
        yield 'words' => [['alta', 'media'], ['alta' => 'alta', 'media' => 'media']];
        yield 'a quote' => [["it's"], ['it_s' => "it's"]];
        yield 'a backslash at the end' => [['a\\', 'b'], ['a_' => 'a\\', 'b' => 'b']];
        yield 'a backslash before a quote' => [["x\\' . exit() . '"], ['x_____exit______' => "x\\' . exit() . '"]];
        yield 'starting with a digit' => [['1st'], ['c_1st' => '1st']];
        yield 'two that read the same as a name' => [['A+', 'A-', 'A_'], ['A_' => 'A+', 'A__2' => 'A-', 'A__3' => 'A_']];
        yield 'one said twice' => [['a', 'a', ' a '], ['a' => 'a']];
        yield 'a name PHP keeps' => [['class', 'Class'], ['class_' => 'class', 'Class_' => 'Class']];
    }

    /**
     * @param list<string>          $declared
     * @param array<string, string> $made
     */
    #[DataProvider('cases')]
    public function testTheEnumHoldsTheCasesAsTheyWereDeclared(array $declared, array $made): void
    {
        $namespace = 'Milpa\DevTools\Tests\Made\E' . bin2hex(random_bytes(6));
        eval(substr(EnumGenerator::render($namespace, 'Kind', $declared), \strlen('<?php')));

        self::assertSame($made, array_column(\constant($namespace . '\Kind::' . array_key_first($made))::cases(), 'value', 'name'));
    }
}
