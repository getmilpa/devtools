<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Tools\PreRelease;

use Milpa\DevTools\Tools\PreRelease\Response;
use Milpa\DevTools\Tools\PreRelease\Server;
use Milpa\DevTools\Tools\PreRelease\SurfaceProof;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** The command line and the web of a house, each asked as its reader asks. */
final class ASurfaceAnswersBeforeTheTagTest extends TestCase
{
    use Workbench;

    public function testAWholeSurfacePasses(): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house'), $verdict);
        self::assertClean($verdict);
    }

    /** @return iterable<string, array{string, string}> the fault, and the only check that may break */
    public static function faults(): iterable
    {
        yield 'a value given after a space' => ['a value after a space is lost', 'serve rehearses on the port it was given'];
        yield 'a rehearsal that forgets a value' => ['a rehearsal forgets', 'foundation:found rehearses with both values'];
        yield 'a rehearsal that writes' => ['a rehearsal writes', 'no rehearsal writes'];
        yield 'an unknown flag answered with 0' => ['an unknown flag passes in serve', 'an unknown flag is refused'];
        yield 'an unknown flag in a rehearsal' => ['an unknown flag passes in http:expose', 'an unknown flag is refused'];
        yield 'a signature with a value' => ['sign takes a value', '--sign takes no value'];
        yield 'a refusal without a word' => ['a refusal is silent', '--sign takes no value'];
        yield 'a crash in place of a refusal' => ['a refusal is a crash', '--sign takes no value'];
        yield 'a help that fails' => ['help is an error', '--help is short'];
        yield 'a help without its command' => ['help names nothing', '--help is short'];
        yield 'a help as long as a manual' => ['help is a manual', '--help is short'];
        yield 'a list with a notice before it' => ['the list is not JSON', 'list --json is one document'];
        yield 'a trial that does not boot' => ['the trial does not boot', 'http:expose rehearses in a confined house'];
        yield 'an empty 404' => ['a 404 is empty', 'a missing page is legible'];
        yield 'a 404 that repeats the path' => ['a 404 repeats the path', 'a missing page is legible'];
        yield 'an empty 404 for a person' => ['a 404 is empty for a person', 'a missing page is legible'];
        yield 'a 404 in text for a program' => ['a 404 is always text', 'a missing page is legible'];
        yield 'a 404 in JSON for a person' => ['a 404 is always JSON', 'a missing page is legible'];
        yield 'a HEAD that is not routed' => ['a HEAD is not routed', 'a HEAD is its GET without the body'];
        yield 'a HEAD that finds what is missing' => ['a HEAD finds what is missing', 'a HEAD is its GET without the body'];
        yield 'a HEAD with another length' => ['a HEAD says it is empty', 'a HEAD is its GET without the body'];
        yield 'a HEAD of a missing page with another length' => ['a HEAD of a missing page says it is empty', 'a HEAD is its GET without the body'];
        yield 'a web write without a signature' => ['the web writes unsigned', 'an unsigned web write is refused'];
        yield 'a web write that only says it happened' => ['the web says it wrote', 'an unsigned web write is refused'];
        yield 'a refusal that came late' => ['the web refuses after writing', 'an unsigned web write is refused'];
    }

    #[DataProvider('faults')]
    public function testOneFaultBreaksOneCheck(string $fault, string $check): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house', $fault), $verdict);
        self::assertOnlyBroke($check, $verdict);
    }

    /** One fault and two owners: neither its GET nor its HEAD may say that it is there. */
    public function testAMissingPageAnsweredWith200IsWrongForBothMethods(): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house', 'a missing page is found'), $verdict);
        self::assertSame(['a missing page is legible', 'a HEAD is its GET without the body'], array_keys($verdict->regressions()));
        self::assertSame(1, $verdict->close());
    }

    /** @return iterable<string, array{Response, ?string}> */
    public static function headsOfAPageOfFiveBytes(): iterable
    {
        yield 'the same, with its length' => [new Response(200, 'text/plain', '', 5), null];
        yield 'the same, without a length' => [new Response(200, 'text/plain', ''), null];
        yield 'another status' => [new Response(405, 'text/plain', '', 5), 'HEAD answered 405 and GET 200'];
        yield 'a body' => [new Response(200, 'text/plain', 'hello', 5), 'HEAD answered with a body of 5 bytes'];
        yield 'a body of one zero' => [new Response(200, 'text/plain', '0'), 'HEAD answered with a body of 1 bytes'];
        yield 'the length of nothing' => [new Response(200, 'text/plain', '', 0), 'HEAD says its GET has 0 bytes, and it has 5'];
        yield 'one byte more' => [new Response(200, 'text/plain', '', 6), 'HEAD says its GET has 6 bytes, and it has 5'];
    }

    /** PHP never sends the body of a HEAD, so a body is only seen here: a house behind another server may send one. */
    #[DataProvider('headsOfAPageOfFiveBytes')]
    public function testAHeadIsComparedWithItsGet(Response $head, ?string $why): void
    {
        self::assertSame($why, $head->whyNotTheHeadOf(new Response(200, 'text/plain', 'hello', 5)));
    }

    public function testTheLengthIsTheOneTheHouseSays(): void
    {
        $house = FakeHouse::build($this->bench . '/house');
        $house->sowProbe();
        Server::on($house->root, static function (Server $web): void {
            foreach (['GET', 'HEAD'] as $method) {
                self::assertSame(\strlen('{"seen":"A"}'), $web->ask($method, '/rcread?item=A')->contentLength, $method);
                self::assertNull($web->ask($method, '/nope')->contentLength, 'nobody said it');
            }
        });
    }

    public function testAMachineThatCannotConfineIsAGap(): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house', 'the machine cannot confine'), $verdict);
        self::assertSame([], $verdict->regressions());
        self::assertSame(['http:expose rehearses in a confined house'], array_keys($verdict->gaps()));
        self::assertSame(2, $verdict->close());
    }

    public function testAnAnswerFromAnotherHouseIsAGap(): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house', 'another house answers'), $verdict);
        self::assertSame([], $verdict->regressions());
        self::assertStringContainsString('was not answered by this house', implode($verdict->gaps()));
        self::assertSame(2, $verdict->close());
    }

    public function testAHouseThatDiesOnARequestIsARegression(): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house', 'the web dies'), $verdict);
        self::assertSame(['the web reads' => 'GET /rcread?item=A got no HTTP answer.'], $verdict->regressions());
        self::assertStringContainsString('does not take connections', implode($verdict->gaps()));
        self::assertSame(1, $verdict->close());
    }

    public function testAHouseWithoutAWebEntryIsAGap(): void
    {
        $house = FakeHouse::build($this->bench . '/house');
        unlink($house->root . '/public/router.php');
        $verdict = $this->verdict();
        SurfaceProof::prove($house, $verdict);
        self::assertSame(['the web'], array_keys($verdict->gaps()));
        self::assertSame(2, $verdict->close());
    }

    public function testAHouseThatAnswersNothingIsNotProvenByItsRefusals(): void
    {
        $verdict = $this->verdict();
        SurfaceProof::prove(FakeHouse::build($this->bench . '/house', 'the house is dark'), $verdict);
        self::assertContains('the web reads', array_keys($verdict->regressions()));
        self::assertSame(1, $verdict->close());
    }
}
