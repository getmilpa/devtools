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

namespace Milpa\DevTools\Tests\Make\Schema;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The script of the generated form, run by Node against a page of a few lines. */
final class TheFormIsSentOnceTest extends TestCase
{
    private const string PAGE = <<<'JS'
        const log = [];
        const notice = {hidden: true, focus: () => log.push('focus notice')};
        const form = {
            action: '/things',
            matches: () => true, submit: () => log.push('plain submit'),
            querySelector: (what) => what === '[data-lost]' ? notice : null,
        };
        let submit;
        globalThis.addEventListener = () => {};
        globalThis.FormData = class { *[Symbol.iterator]() { yield ['_csrf', 't0k3n']; yield ['name', 'two']; } };
        globalThis.DOMParser = class { parseFromString(text) { return {body: text}; } };
        globalThis.location = {assign: (url) => log.push('go ' + url)};
        globalThis.document = {
            addEventListener: (name, run) => { submit = run; },
            body: {replaceWith: (body) => log.push('show ' + body)},
            querySelector: () => ({focus: () => log.push('focus alert')}),
        };
        const send = () => submit({target: form, preventDefault: () => {}});
        JS;

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function answers(): iterable
    {
        yield 'it was saved' => ["{redirected: true, url: '/things/2'}", '', ['POST /things t0k3n {"_csrf":"t0k3n","name":"two"}', 'go /things/2']];
        yield 'it was refused' => ["{redirected: false, text: async () => 'the form again'}", '', ['POST /things t0k3n {"_csrf":"t0k3n","name":"two"}', 'show the form again', 'focus alert']];
        // The row may be there already: sending it again by itself could make it twice.
        yield 'the answer was lost' => ['null', "throw new Error('lost');", ['POST /things t0k3n {"_csrf":"t0k3n","name":"two"}', 'focus notice', 'notice shown: true', 'POST /things t0k3n {"_csrf":"t0k3n","name":"two"}', 'focus notice']];
    }

    /** @param list<string> $expected */
    #[DataProvider('answers')]
    public function testOneSubmitIsOneRequest(string $answer, string $fails, array $expected): void
    {
        $lost = $fails !== '';
        $done = $this->node(self::PAGE . "\nglobalThis.fetch = async (url, how) => { log.push([how.method, url, how.headers['X-CSRF-Token'], how.body].join(' ')); await null; {$fails} return {$answer}; };\n"
            . $this->script() . "\nsend(); await send();\nawait new Promise((next) => setTimeout(next, 20));\n"
            . ($lost ? "log.push('notice shown: ' + !notice.hidden);\nawait send();\n" : '')
            . "console.log(JSON.stringify(log));\n");

        self::assertSame($expected, json_decode($done, true, flags: \JSON_THROW_ON_ERROR));
    }

    private function script(): string
    {
        $stub = (string) file_get_contents(\dirname(__DIR__, 3) . '/src/Make/stubs/schema-crud-script.runtime.php.stub');
        self::assertSame(1, preg_match("/<<<'JS'\\n(.*?)\\n\\s*JS;/s", $stub, $script));

        return $script[1];
    }

    private function node(string $program): string
    {
        $process = @proc_open(['node', '--input-type=module', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!\is_resource($process)) {
            self::markTestSkipped('node is not installed');
        }
        fwrite($pipes[0], $program);
        fclose($pipes[0]);
        $said = (string) stream_get_contents($pipes[1]);
        $complained = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $complained);

        return $said;
    }
}
