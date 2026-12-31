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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Milpa\DevTools\Make\FieldParser;

final class FieldParserTest extends TestCase
{
    public function testParsesScalarsWithNullableAndModifiers(): void
    {
        $fields = (new FieldParser())->parse('title:string, ?subtitle:string:120, price:decimal:10,2, views:int, published:bool');

        $this->assertCount(5, $fields);

        $this->assertSame('title', $fields[0]->name);
        $this->assertSame('scalar', $fields[0]->kind);
        $this->assertSame('string', $fields[0]->phpType);
        $this->assertSame('string', $fields[0]->columnType);
        $this->assertFalse($fields[0]->nullable);

        $this->assertTrue($fields[1]->nullable);
        $this->assertSame(120, $fields[1]->modifiers['length']);

        $this->assertSame('string', $fields[2]->phpType);
        $this->assertSame('decimal', $fields[2]->columnType);
        $this->assertSame(10, $fields[2]->modifiers['precision']);
        $this->assertSame(2, $fields[2]->modifiers['scale']);

        $this->assertSame('int', $fields[3]->phpType);
        $this->assertSame('bool', $fields[4]->phpType);
    }

    public function testParsesEnumAndBelongsTo(): void
    {
        $fields = (new FieldParser())->parse('state:enum:OpportunityState, client:belongsTo:Client');

        $this->assertSame('enum', $fields[0]->kind);
        $this->assertSame('OpportunityState', $fields[0]->phpType);
        $this->assertSame('string', $fields[0]->columnType);
        $this->assertSame('OpportunityState', $fields[0]->target);

        $this->assertSame('belongsTo', $fields[1]->kind);
        $this->assertSame('Client', $fields[1]->phpType);
        $this->assertSame('Client', $fields[1]->target);
        $this->assertSame([], $fields[0]->cases, 'an enum with no case list is referenced, not made');
    }

    public function testEnumWithDeclaredCasesCarriesThemAndTheirCommasDoNotSplitFields(): void
    {
        // The case list's commas must not be mistaken for the field separator, and the target must be
        // the bare class name with its cases carried separately — so the enum can be GENERATED.
        $fields = (new FieldParser())->parse('titulo:string, prioridad:enum:PrioridadTarea(baja,media,alta), ?fecha:date');

        $this->assertCount(3, $fields, 'the enum(…) commas do not split the field list');
        $this->assertSame('prioridad', $fields[1]->name);
        $this->assertSame('enum', $fields[1]->kind);
        $this->assertSame('PrioridadTarea', $fields[1]->target, 'the target is the bare class name');
        $this->assertSame(['baja', 'media', 'alta'], $fields[1]->cases);
        $this->assertSame('date', $fields[2]->columnType);
        $this->assertTrue($fields[2]->nullable);
    }

    /**
     * `\UserRole` is how PHP writes the enum of the global namespace, and a real build wrote its fields so
     * (getmilpa/framework#272). The mark says nothing `UserRole` does not, so both are the same field.
     */
    #[TestWith(['role:enum:\UserRole(owner,manager,member)', 'role:enum:UserRole(owner,manager,member)'])]
    #[TestWith(['role:enum:\UserRole', 'role:enum:UserRole'])]
    #[TestWith(['?role:enum:\UserRole(owner)', 'role:?enum:UserRole(owner)'])]
    #[TestWith(['a:enum:\Kind(x,y), b:enum:Kind', 'a:enum:Kind(x,y), b:enum:\Kind'])]
    public function testALeadingBackslashOfAnEnumIsTheSameEnum(string $marked, string $bare): void
    {
        $fields = (new FieldParser())->parse($marked);

        $this->assertEquals((new FieldParser())->parse($bare), $fields);
        $this->assertStringNotContainsString('\\', $fields[0]->phpType . $fields[0]->target);
    }

    /** The mark reads the same on the name and on the type, whatever the type is. */
    #[TestWith(['string:120'])]
    #[TestWith(['decimal:10,2'])]
    #[TestWith(['datetime'])]
    #[TestWith(['timestamp'])]
    #[TestWith(['uuid'])]
    #[TestWith(['json'])]
    #[TestWith(['enum:Kind(a,b)'])]
    #[TestWith(['belongsTo:Client'])]
    public function testTheNullableMarkMayBeOnTheType(string $type): void
    {
        $parser = new FieldParser();
        [$field, $next] = $parser->parse("f:?{$type}, next:{$type}");

        $this->assertTrue($field->nullable);
        $this->assertFalse($next->nullable, 'the mark is of one field');
        $this->assertEquals([$field], $parser->parse("?f:{$type}"));
        $this->assertEquals([$field], $parser->parse("?f:?{$type}"));
    }

    #[TestWith(['f:?', "malformed field 'f:?'"])]
    #[TestWith(['?', "malformed field '?'"])]
    #[TestWith(['f:??datetime', "unknown field type '?datetime' for field 'f'"])]
    #[TestWith(['??f:datetime', 'field name «?f» is not a name'])]
    #[TestWith(['f:?unknown', "unknown field type 'unknown' for field 'f'"])]
    #[TestWith(['f:?string:0', "invalid length modifier '0' on 'f'"])]
    #[TestWith(['f:?decimal:0', "invalid decimal modifier '0' on 'f'"])]
    #[TestWith(['f:decimal:0,0', "invalid decimal modifier '0,0' on 'f'"])]
    #[TestWith(['f:decimal:2,4', "invalid decimal modifier '2,4' on 'f'"])]
    public function testWhatIsMarkedAndNoTypeIsRefused(string $dsl, string $said): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($said);
        (new FieldParser())->parse($dsl);
    }

    public function testEmptyDslIsNoFields(): void
    {
        $this->assertSame([], (new FieldParser())->parse('  '));
    }

    public function testUnknownTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("unknown field type 'wat'");
        (new FieldParser())->parse('x:wat');
    }

    /**
     * And the refusal NAMES the valid types.
     *
     * The DSL says `int`/`bool` where Doctrine's column types say `integer`/`boolean`, so the column
     * name is the natural first guess — an agent scaffolding a CRUD guessed `integer` and the old
     * message gave it nothing to retry with. `int` appearing in the message is what turns a dead end
     * into a second attempt.
     */
    public function testTheRefusalNamesTheValidTypes(): void
    {
        try {
            (new FieldParser())->parse('cantidad:integer');
            $this->fail('an unknown type has to be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('int', $e->getMessage());
            $this->assertStringContainsString('datetime', $e->getMessage());
            $this->assertStringContainsString('belongsTo', $e->getMessage());
        }
    }

    /** Fields that cannot be in one class are refused here: what they make does not load. */
    #[TestWith(['name:string, name:int', 'field name «name» is declared twice'])]
    #[TestWith(['name:string, ?Name:string', 'field name «Name» is declared twice'])]
    #[TestWith(['this:string', 'field name «this»'])]
    #[TestWith(['k:enum:Class(a)', 'enum «Class» of field «k» is a word of PHP'])]
    #[TestWith(['k:enum:Object(a)', 'enum «Object» of field «k» is a word of PHP'])]
    #[TestWith(['k:enum:Kind(a), j:enum:Kind(b)', 'enum «Kind» is declared twice, with other cases'])]
    public function testFieldsThatCannotBeInOneClassAreRefused(string $dsl, string $said): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($said);
        (new FieldParser())->parse($dsl);
    }

    public function testAnEnumMayBeOfTwoFields(): void
    {
        $fields = (new FieldParser())->parse('first:enum:Kind(a,b), second:enum:Kind, third:enum:Kind(a,b), These:string');

        $this->assertSame([['a', 'b'], [], ['a', 'b'], []], array_column($fields, 'cases'));
        $this->assertSame([0, 1, 2, 3], array_keys($fields));
        $this->assertSame('These', $fields[3]->name);
    }

    /** A name becomes a property, a column and part of a path, so it is one word or it is refused, saying which. */
    #[TestWith(["a' . exit() . 'b:string", "field name «a' . exit() . 'b»"])]
    #[TestWith(['due-date:date', 'field name «due-date»'])]
    #[TestWith(['?2nd:string', 'field name «2nd»'])]
    #[TestWith(['año:int', 'field name «año»'])]
    #[TestWith(["a\nb:string", 'field name «'])]
    #[TestWith(['m:enum:../Entities/Inquiry', 'enum «../Entities/Inquiry» of field «m»'])]
    #[TestWith(["m:enum:Kind'(a,b)", "enum «Kind'(a,b)» of field «m»"])]
    #[TestWith(['m:enum:Kind(a', 'enum «Kind(a» of field «m»'])]
    #[TestWith(['m:enum:Other\Kind(a)', 'enum «Other\Kind(a)» of field «m»'])]
    #[TestWith(['m:enum:\Other\Kind(a,b)', 'enum «\Other\Kind(a,b)» of field «m»'])]
    #[TestWith(['m:enum:\Other\Kind', 'enum «\Other\Kind» of field «m»'])]
    #[TestWith(["m:enum:\\\\Kind(a)", "enum «\\\\Kind(a)» of field «m»"])]
    #[TestWith(['m:enum:Kind\(a)', 'enum «Kind\(a)» of field «m»'])]
    #[TestWith(["m:enum:\\", "enum «\\» of field «m»"])]
    #[TestWith(['m:enum:\Class(a)', 'enum «Class» of field «m» is a word of PHP'])]
    #[TestWith(['m:enum:\2nd(a)', 'enum «2nd(a)» of field «m»'])]
    #[TestWith(['o:belongsTo:../User', 'entity «../User» of field «o»'])]
    public function testANameThatIsNotOneWordIsRefused(string $dsl, string $said): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($said);
        (new FieldParser())->parse($dsl);
    }
}
