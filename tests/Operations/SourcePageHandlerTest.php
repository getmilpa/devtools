<?php

/**
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\SourcePageHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pages reconstruct source exactly while rejecting stale identity and escaped roots. */
final class SourcePageHandlerTest extends TestCase
{
    private string $root;
    private SourcePageHandler $handler;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-page-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        file_put_contents($this->root . '/sample.txt', str_repeat("ñ🌽/\\\"\r\nnext\tline\n", 400));
        $this->handler = new SourcePageHandler(new RootResolver($this->root));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public static function budgets(): iterable
    {
        yield 'default window' => [8000, 999999];
        yield 'small window' => [6144, 999999];
        yield 'producer tightens' => [8000, 900];
    }

    #[DataProvider('budgets')]
    public function testMultilineUnicodeAndEscapesReconstructExactly(int $transport, int $requested): void
    {
        $budget = ResultBudget::json($transport);
        $context = new ToolContext(resultBudget: $budget);
        $input = ['path' => 'sample.txt', 'max_chars' => $requested];
        $expected = file_get_contents($this->root . '/sample.txt');
        $received = '';
        $pages = 0;
        do {
            $page = $this->handler->handle($input, authority: $context);
            self::assertTrue($page['ok']);
            self::assertTrue($budget->tightenedTo($requested)->fits($page));
            self::assertSame($page, json_decode($budget->encode($page), true, 512, JSON_THROW_ON_ERROR));
            self::assertSame('sample.txt', $page['path']);
            self::assertSame(hash('sha256', $expected), $page['sha256']);
            self::assertSame(strlen($received), $page['offset']);
            self::assertSame(strlen($expected), $page['total_bytes']);
            self::assertTrue(mb_check_encoding($page['content'], 'UTF-8'));
            $received .= $page['content'];
            self::assertSame(strlen($received), $page['next_offset']);
            self::assertNotSame('', $page['content']);
            $input['cursor'] = $page['next_cursor'];
            self::assertLessThan(100, ++$pages);
        } while ($page['next_cursor'] !== null);
        self::assertGreaterThan(1, $pages);
        self::assertSame($expected, $received);
    }

    public function testExplicitBudgetWorksWithoutTransportAndEmptyFileCompletes(): void
    {
        file_put_contents($this->root . '/empty.txt', '');
        $page = $this->handler->handle(['path' => $this->root . '/empty.txt', 'max_chars' => 256]);
        self::assertTrue($page['ok']);
        self::assertSame('empty.txt', $page['path']);
        self::assertSame('', $page['content']);
        self::assertSame(0, $page['next_offset']);
        self::assertNull($page['next_cursor']);
        self::assertTrue(ResultBudget::json(256)->fits($page));
    }

    public function testMissingBudgetAndInsufficientMetadataSpaceAreExplicitFailures(): void
    {
        self::assertFalse($this->handler->handle(['path' => 'sample.txt'])['ok']);
        foreach ([0, 255, '8000', null] as $limit) {
            self::assertFalse($this->handler->handle(['path' => 'sample.txt', 'max_chars' => $limit])['ok']);
        }
        $small = $this->handler->handle(['path' => 'sample.txt', 'max_chars' => 256]);
        self::assertFalse($small['ok']);
        self::assertStringContainsString('metadata', $small['error']);
    }

    public function testContentChangeAndCrossFileCursorAreRejected(): void
    {
        $input = ['path' => 'sample.txt', 'max_chars' => 800];
        $first = $this->handler->handle($input);
        $input['cursor'] = $first['next_cursor'];
        file_put_contents($this->root . '/other.txt', file_get_contents($this->root . '/sample.txt'));
        self::assertFalse($this->handler->handle(array_replace($input, ['path' => 'other.txt']))['ok']);
        file_put_contents($this->root . '/sample.txt', 'changed');
        self::assertFalse($this->handler->handle($input)['ok']);
        self::assertSame('changed', $this->handler->handle(['path' => 'sample.txt', 'max_chars' => 800])['content']);
    }

    public static function invalidCursors(): iterable
    {
        foreach ([null, 1, [], '', '*', 'a', str_repeat('a', 16385), 'bnVsbA'] as $i => $value) {
            yield 'malformed ' . $i => [$value, null];
        }
        foreach ([-1, 999999, 1] as $offset) {
            yield 'invalid byte offset ' . $offset => [null, ['offset' => $offset]];
        }
        yield 'wrong version' => [null, ['v' => 2]];
        yield 'extra property' => [null, ['extra' => true]];
        yield 'string offset' => [null, ['offset' => '1']];
        yield 'wrong hash' => [null, ['sha256' => 'wrong']];
    }

    #[DataProvider('invalidCursors')]
    public function testMalformedOrInvalidCursorCannotAdvance(mixed $token, ?array $changes): void
    {
        if ($changes !== null) {
            $cursor = array_replace(['v' => 1, 'path' => 'sample.txt', 'sha256' => hash_file('sha256', $this->root . '/sample.txt'), 'offset' => 0], $changes);
            $token = rtrim(strtr(base64_encode(json_encode($cursor, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        }
        self::assertFalse($this->handler->handle(['path' => 'sample.txt', 'max_chars' => 800, 'cursor' => $token])['ok']);
    }

    /**
     * The number a page gives goes on as well as its cursor: the two name one place, and give one page.
     */
    public function testTheNextOffsetOfAPageReadsTheSamePageItsCursorDoes(): void
    {
        $input = ['path' => 'sample.txt', 'max_chars' => 900];
        $page = $this->handler->handle($input);
        self::assertSame($page, $this->handler->handle($input + ['offset' => 0]), 'zero is where a read starts');

        $received = $page['content'];
        $pages = 1;
        while ($page['next_cursor'] !== null) {
            $byOffset = $this->handler->handle($input + ['offset' => $page['next_offset']]);
            self::assertSame($this->handler->handle($input + ['cursor' => $page['next_cursor']]), $byOffset, 'the two ways on are one page');
            $page = $byOffset;
            $received .= $page['content'];
            self::assertLessThan(100, ++$pages);
        }

        self::assertGreaterThan(2, $pages);
        self::assertSame(file_get_contents($this->root . '/sample.txt'), $received);
        $end = $this->handler->handle($input + ['offset' => $page['next_offset']]);
        self::assertSame([true, '', null], [$end['ok'], $end['content'], $end['next_cursor']], 'past the last page there is nothing, and no error');
    }

    /** @return iterable<string, array{mixed}> */
    public static function offsetsThatAreNone(): iterable
    {
        yield 'negative' => [-1];
        yield 'past the end' => [400 * 21 + 1];
        yield 'inside a character of two bytes' => [1];
        yield 'inside a character of four bytes' => [4];
        yield 'the digits as text' => ['2'];
        yield 'a float' => [2.0];
        yield 'true' => [true];
        yield 'null' => [null];
        yield 'a list' => [[2]];
    }

    #[DataProvider('offsetsThatAreNone')]
    public function testAnOffsetThatIsNoBoundaryOfTheFileIsRefused(mixed $offset): void
    {
        self::assertSame(400 * 21, filesize($this->root . '/sample.txt'));

        self::assertSame(
            ['ok' => false, 'error' => 'source offset must be an integer from 0 to 8400, at a UTF-8 byte boundary of the file: pass the next_offset of the page before'],
            $this->handler->handle(['path' => 'sample.txt', 'max_chars' => 900, 'offset' => $offset]),
        );
        self::assertTrue($this->handler->handle(['path' => 'sample.txt', 'max_chars' => 900, 'offset' => 2])['ok'], 'the control: this one is a boundary');
    }

    /** Two ways to say where to start is no way: which one was meant is not guessed, not even when they agree. */
    public function testACursorAndAnOffsetTogetherAreRefused(): void
    {
        $input = ['path' => 'sample.txt', 'max_chars' => 900];
        $page = $this->handler->handle($input);

        foreach ([['cursor' => $page['next_cursor'], 'offset' => $page['next_offset']], ['cursor' => $page['next_cursor'], 'offset' => null], ['cursor' => '', 'offset' => 0]] as $both) {
            self::assertSame(['ok' => false, 'error' => 'pass either cursor or offset, not both'], $this->handler->handle($input + $both));
        }
    }

    /** A cursor retyped wrong is told the way on; one that is whole and names other bytes keeps its own refusal. */
    public function testACursorThatCannotBeReadIsToldTheWayOn(): void
    {
        $input = ['path' => 'sample.txt', 'max_chars' => 900];
        $cursor = (string) $this->handler->handle($input)['next_cursor'];

        foreach ([substr($cursor, 0, -6), '', '?', 9, null] as $wrong) {
            self::assertSame(
                ['ok' => false, 'error' => 'invalid source cursor — pass next_offset as integer offset instead, or omit cursor to start from 0'],
                $this->handler->handle($input + ['cursor' => $wrong]),
            );
        }

        file_put_contents($this->root . '/sample.txt', 'changed');
        self::assertSame(
            ['ok' => false, 'error' => 'source cursor does not match this path and content; restart the read'],
            $this->handler->handle($input + ['cursor' => $cursor]),
        );
        $token = static fn (int $offset): string => rtrim(strtr(base64_encode(json_encode(['v' => 1, 'path' => 'sample.txt', 'sha256' => hash('sha256', 'changed'), 'offset' => $offset], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        foreach ([-1, 8] as $outside) {
            self::assertSame(
                ['ok' => false, 'error' => 'source cursor offset must be a UTF-8 byte boundary inside the file'],
                $this->handler->handle($input + ['cursor' => $token($outside)]),
            );
        }
        self::assertSame('ged', $this->handler->handle($input + ['cursor' => $token(4)])['content'], 'the control: the same token with a boundary');
    }

    /** An offset says where in a file, and never which file: what is not read without it is not read with it. */
    public function testAnOffsetOpensNoFileACallWithoutItDoesNot(): void
    {
        file_put_contents($this->root . '/.env', "SECRET=canary\n");
        mkdir($this->root . '/var');
        file_put_contents($this->root . '/var/state.json', '{}');

        foreach (['.env', 'var/state.json', 'missing.php', '../outside.php'] as $path) {
            $input = ['path' => $path, 'max_chars' => 900];
            $refused = $this->handler->handle($input);
            self::assertFalse($refused['ok'], $path);
            self::assertSame($refused, $this->handler->handle($input + ['offset' => 0]), $path);
        }
    }

    public function testMissingPathsTraversalAndExternalSymlinksAreRejected(): void
    {
        $outside = $this->root . '-outside';
        file_put_contents($outside, 'external');
        symlink($outside, $this->root . '/linked');
        try {
            foreach (['missing', '', '.', $outside, '../' . basename($outside), 'linked'] as $path) {
                self::assertFalse($this->handler->handle(['path' => $path, 'max_chars' => 800])['ok'], $path);
            }
        } finally {
            unlink($outside);
        }
    }

    public function testInvalidUtf8IsRejectedBeforeSplitting(): void
    {
        file_put_contents($this->root . '/sample.txt', "\xFF");
        self::assertFalse($this->handler->handle(['path' => 'sample.txt', 'max_chars' => 800])['ok']);
    }

    /**
     * A SECRET HAS ONE PLACE TO LIVE (greenhouse evidence/1161): a page of source does not hand back a file
     * the house keeps a secret in.
     *
     * @param string $path the relative path of a secret file inside the house or a trial copy
     */
    #[DataProvider('existingSecretFiles')]
    public function testAFileThatHoldsASecretIsNotPaged(string $path): void
    {
        $full = $this->root . '/' . $path;
        @mkdir(\dirname($full), 0o775, true);
        file_put_contents($full, "SECRET=canary\n");
        $context = new ToolContext(resultBudget: ResultBudget::json(8000));

        $result = $this->handler->handle(['path' => $path], null, $context);

        self::assertSame(
            ['ok' => false, 'error' => 'that file is where this house keeps a secret: it is not read'],
            $result,
            $path,
        );
        self::assertArrayNotHasKey('content', $result);
        self::assertStringNotContainsString('canary', (string) $result['error']);
    }

    /** @return iterable<string, array{string}> */
    public static function existingSecretFiles(): iterable
    {
        yield 'the environment file' => ['.env'];
        yield 'an env-local file' => ['.env.local'];
        yield 'the secret envelope' => ['.milpa/secrets.json'];
        yield 'composer credentials' => ['auth.json'];
        yield 'a trial copy of the environment file' => ['var/trials/w1/copy/.env'];
        yield 'the passkey session store' => ['var/passkey/sessions.json'];
        yield 'the HTTP confirm tokens' => ['storage/confirm-tokens.json'];
        yield 'the agent session log' => ['var/agent-sessions.jsonl'];
        yield 'a trial copy own session store' => ['var/trials/w1/copy/var/passkey/sessions.json'];
    }

    /**
     * Existing runtime state files keep their state refusal and never expose content.
     *
     * @param string $path a non-secret file under the house's runtime state
     */
    #[DataProvider('existingHouseStateFiles')]
    public function testExistingHouseStateFilesKeepTheirStateRefusal(string $path): void
    {
        $full = $this->root . '/' . $path;
        @mkdir(\dirname($full), 0o775, true);
        file_put_contents($full, "{\"canary\":\"value\"}\n");

        $result = $this->handler->handle(['path' => $path, 'max_chars' => 800]);

        self::assertSame(
            ['ok' => false, 'error' => 'that path is the running house\'s state, not its source: it is not read'],
            $result,
            $path,
        );
        self::assertArrayNotHasKey('content', $result);
        self::assertStringNotContainsString('canary', (string) $result['error']);
    }

    /** @return iterable<string, array{string}> */
    public static function existingHouseStateFiles(): iterable
    {
        yield 'runtime var log' => ['var/coa-tui.log'];
        yield 'runtime storage cache' => ['storage/cache.json'];
        yield 'git config' => ['.git/config'];
        yield 'comal state' => ['.comal/sessions/run.jsonl'];
        yield 'claude state' => ['.claude/settings.local.json'];
        yield 'codex state' => ['.codex/config.toml'];
        yield 'a trial copy own var log' => ['var/trials/w1/copy/var/coa-tui.log'];
        yield 'a trial copy own storage cache' => ['var/trials/w1/copy/storage/cache.json'];
    }

    /** Source files inside an open trial copy remain readable as source. */
    public function testExistingSourceFileInsideAnOpenTrialCopyReadsSuccessfully(): void
    {
        $relative = 'var/trials/w1/copy/src/Plugins/Ledger/Entities/Account.php';
        $full = $this->root . '/' . $relative;
        mkdir(\dirname($full), 0o775, true);
        $source = "<?php\n\ndeclare(strict_types=1);\n\nfinal class Account {}\n";
        file_put_contents($full, $source);

        $result = $this->handler->handle(['path' => $relative, 'max_chars' => 800]);

        self::assertTrue($result['ok']);
        self::assertSame($relative, $result['path']);
        self::assertSame($source, $result['content']);
        self::assertNull($result['next_cursor']);
    }

    /**
     * ABSENT IS NOT FORBIDDEN. A proven missing source file inside the app root reports itself as missing
     * and points readers to unpromoted trial workspaces, matching `source:read`.
     *
     * @param string $path     the path as asked; `{root}` stands for the house's root
     * @param string $expected the name the hint gives it inside a trial's copy
     */
    #[DataProvider('missingSource')]
    public function testAMissingSourceFileIsAnsweredAsMissing(string $path, string $expected): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/var/trials/w1/copy/src', 0o775, true);
        symlink($this->root . '/src', $this->root . '/alias');
        $path = str_replace('{root}', $this->root, $path);

        $result = $this->handler->handle(['path' => $path, 'max_chars' => 800]);

        self::assertSame(
            [
                'ok' => false,
                'error' => "file not found in {$this->root}: {$path} (if it exists only in an unpromoted trial "
                    . "workspace, check sandbox:list and pass its id as workspace with path={$expected}, or read "
                    . "var/trials/<workspace>/copy/{$expected} without it)",
            ],
            $result,
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function missingSource(): iterable
    {
        yield 'entity under missing plugin tree' => ['src/Plugins/Ledger/Entities/Account.php', 'src/Plugins/Ledger/Entities/Account.php'];
        yield 'relative' => ['src/Nope.php', 'src/Nope.php'];
        yield 'absolute inside the root' => ['{root}/src/Plugins/Ledger/Entities/Account.php', 'src/Plugins/Ledger/Entities/Account.php'];
        yield 'at the top of the house' => ['nope.md', 'nope.md'];
        yield 'with redundant separators' => ['./src//./Nope.php', 'src/Nope.php'];
        yield 'with the other separator' => ['src\\Nope.php', 'src/Nope.php'];
        yield 'through a link that stays inside' => ['alias/Nope.php', 'src/Nope.php'];
        yield 'in the copy of a trial' => ['var/trials/w1/copy/src/Plugins/Ledger/Entities/Account.php', 'src/Plugins/Ledger/Entities/Account.php'];
        yield 'an environment template, which is no secret' => ['.env.example', '.env.example'];
        yield 'a directory that merely looks like state' => ['src/var/Nope.php', 'src/var/Nope.php'];
    }

    /**
     * ONLY A PROVEN ABSENCE OF SOURCE IS SAID (fail closed). Every forbidden or adversarial path keeps the
     * opaque refusal word for word so existence and names are never leaked.
     *
     * @param string $path the path as asked; `{root}` stands for the house's root
     */
    #[DataProvider('neverSaidToBeMissing')]
    public function testWhatIsNotAMissingSourceFileKeepsItsOpaqueRefusal(string $path): void
    {
        $outside = $this->root . '-outside';
        mkdir($outside . '/deep', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Existing.php', "<?php\n");
        chmod($this->root . '/src/Existing.php', 0o755);
        mkdir($this->root . '/var/trials/w1/copy/src', 0o775, true);
        mkdir($this->root . '/.milpa', 0o775, true);
        mkdir($this->root . '/.git/hooks', 0o775, true);
        mkdir($this->root . '/storage', 0o775, true);
        mkdir($this->root . '/conf', 0o775, true);
        symlink($outside . '/deep', $this->root . '/src/out');
        symlink($this->root . '/src', $outside . '/deep/back');
        symlink($outside . '/nope.php', $this->root . '/src/dangling.php');
        symlink($this->root . '/src/nope-either.php', $this->root . '/src/dangling-inside.php');
        symlink($this->root . '/var', $this->root . '/src/state');
        symlink($this->root . '/src', $this->root . '/var/way-out');
        symlink($this->root . '/storage', $this->root . '/src/storage-link');
        symlink($this->root . '/src', $this->root . '/storage/way-out');
        symlink($this->root . '/.git', $this->root . '/src/git-link');
        symlink($this->root . '/src', $this->root . '/.git/way-out');
        symlink($this->root . '/.milpa', $this->root . '/envelope');
        symlink($this->root . '/conf', $this->root . '/conf/.milpa');
        $path = str_replace('{root}', $this->root, $path);

        try {
            self::assertSame($this->opaqueRefusal(), $this->handler->handle(['path' => $path, 'max_chars' => 800]), $path);
        } finally {
            $this->removeDirectory($outside);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function neverSaidToBeMissing(): iterable
    {
        yield 'empty path' => [''];
        yield 'whitespace path' => ['   '];
        yield 'an escape' => ['../etc/passwd'];
        yield 'an escape from a directory inside' => ['src/../../nope.php'];
        yield 'an escape behind a missing directory' => ['src/nope/../../../etc/nope'];
        yield 'an escape with the other separator' => ['..\\etc\\nope'];
        yield 'a .. that stays inside' => ['src/../src/Nope.php'];
        yield 'a .. that bounces off a state directory' => ['src/../.git/hooks/../../src/Nope.php'];
        yield 'a .. that bounces off a state directory that is not there' => ['src/../.git/nope/../../src/Nope.php'];
        yield 'an absolute path outside' => ['/nope-of-this-house/Nope.php'];
        yield 'an absolute path that escapes the root it names' => ['{root}/../nope.php'];
        yield 'a sibling that shares the root as a prefix' => ['{root}-outside/Nope.php'];
        yield 'a link to a directory outside' => ['src/out/Nope.php'];
        yield 'a link outside, hidden by a ..' => ['src/out/../Nope.php'];
        yield 'a way back in that goes through the outside' => ['src/out/back/Nope.php'];
        yield 'a dangling link that points outside' => ['src/dangling.php'];
        yield 'a dangling link used as a directory' => ['src/dangling.php/Nope.php'];
        yield 'a dangling link that points inside' => ['src/dangling-inside.php'];
        yield 'the environment file' => ['.env'];
        yield 'a local environment file' => ['.env.local'];
        yield 'a nested environment file, in capitals' => ['config/.ENV.local'];
        yield 'the secret envelope' => ['.milpa/secrets.json'];
        yield 'the secret envelope, with redundant separators' => ['.milpa/.//secrets.json'];
        yield 'below the environment file' => ['.env/foo'];
        yield 'below a local environment file' => ['.env.local/foo'];
        yield 'below the secret envelope' => ['.milpa/secrets.json/foo'];
        yield 'below the secret envelope through an innocent link' => ['envelope/secrets.json/foo'];
        yield 'below a secret name that resolves to an innocent one' => ['conf/.milpa/secrets.json/foo'];
        yield 'below composer credentials' => ['auth.json/foo/bar'];
        yield 'below an environment file in the copy of a trial' => ['var/trials/w1/copy/.env/x'];
        yield 'below an environment file in a copy that is not there' => ['var/trials/nope/copy/.env/x'];
        yield 'below composer credentials in the copy of a trial' => ['var/trials/w1/copy/auth.json/x'];
        yield 'the secret envelope through an innocent link' => ['envelope/secrets.json'];
        yield 'a secret name that resolves to an innocent one' => ['conf/.milpa/secrets.json'];
        yield 'the same, with a doubled separator' => ['conf/.milpa//secrets.json'];
        yield 'the same, with a dot in the middle' => ['conf/.milpa/./secrets.json'];
        yield 'the same, with a separator at the end' => ['conf/.milpa/secrets.json/'];
        yield 'composer credentials' => ['auth.json'];
        yield 'an environment file in the copy of a trial' => ['var/trials/w1/copy/.env'];
        yield 'the agent session log' => ['var/agent-sessions.jsonl'];
        yield 'storage state' => ['storage/x'];
        yield 'the same, behind a dot' => ['./storage/x'];
        yield 'the same, behind the root and a dot' => ['{root}/./storage/x'];
        yield 'state in capitals' => ['VAR/x'];
        yield 'state after a ..' => ['src/../var/x'];
        yield 'state through a link' => ['src/state/x'];
        yield 'a way through var state, in by one link and out by another' => ['src/state/way-out/Nope.php'];
        yield 'storage through a link' => ['src/storage-link/x'];
        yield 'a way through storage state, in by one link and out by another' => ['src/storage-link/way-out/Nope.php'];
        yield 'git through a link' => ['src/git-link/config'];
        yield 'a way through git state, in by one link and out by another' => ['src/git-link/way-out/Nope.php'];
        yield 'git state' => ['.git/config'];
        yield 'comal state' => ['.comal/x'];
        yield 'claude state' => ['.claude/x'];
        yield 'codex state' => ['.codex/x'];
        yield 'a trial, outside its copy' => ['var/trials/w1/nope.json'];
        yield 'a trial copy that is not there' => ['var/trials/w2/copy'];
        yield 'the state of a trial copy' => ['var/trials/w1/copy/var/x'];
        yield 'the storage of a trial copy' => ['var/trials/w1/copy/storage/x'];
        yield 'a copy inside a copy' => ['var/trials/w1/copy/var/trials/w2/copy/src/Nope.php'];
        yield 'an existing directory' => ['src'];
        yield 'the root itself' => ['.'];
        yield 'an existing file with the other separator' => ['src\\Existing.php'];
        yield 'a file used as a directory' => ['src/Existing.php/Nope.php'];
        yield 'a missing directory' => ['src/Nope.php/'];
        yield 'a missing directory with the other separator' => ['src/Nope.php\\'];
        yield 'a missing directory by its dot' => ['src/Nope.php/.'];
        yield 'a null byte' => ["src/No\0pe.php"];
        yield 'a null byte after a file that exists' => ["sample.txt\0.txt"];
        yield 'a control character' => ["src/No\npe.php"];
        yield 'a letter some disks fold into a state name' => ["\u{017F}torage/x"];
        yield 'a letter some disks fold into a secret name' => [".milpa/\u{017F}ecrets.json/x"];
        yield 'an accented name, which disks do not all compare alike' => ["src/Peque\u{00F1}o.php"];
    }

    /** A `storage` symlink inside the root is still withheld before resolving to its target directory. */
    public function testASymlinkedStorageDirectoryStillReturnsOpaqueRefusal(): void
    {
        mkdir($this->root . '/shared', 0o775, true);
        symlink($this->root . '/shared', $this->root . '/storage');

        foreach (['storage/x', './storage/x', $this->root . '/./storage/x'] as $path) {
            self::assertSame($this->opaqueRefusal(), $this->handler->handle(['path' => $path, 'max_chars' => 800]), $path);
        }
    }

    /** What lies outside is not described: a file that exists there and one that does not get the same refusal. */
    public function testAnEscapeIsAnsweredTheSameWhetherItsTargetExistsOrNot(): void
    {
        $outside = $this->root . '-outside';
        mkdir($outside, 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($outside . '/there.php', 'canary');
        symlink($outside, $this->root . '/src/out');

        try {
            foreach (['there.php', 'nope.php'] as $name) {
                foreach (["src/out/{$name}", '../' . basename($outside) . '/' . $name, "{$outside}/{$name}"] as $path) {
                    self::assertSame($this->opaqueRefusal(), $this->handler->handle(['path' => $path, 'max_chars' => 800]), $path);
                }
            }
        } finally {
            $this->removeDirectory($outside);
        }
    }

    /**
     * A directory that cannot be entered or listed proves nothing about absence; every query beneath it
     * keeps the opaque refusal.
     *
     * @param string       $closed the directory that loses a permission, relative to the root
     * @param list<string> $paths  paths queried below it
     */
    #[DataProvider('closedDirectories')]
    public function testADirectoryThatCannotBeLookedIntoDoesNotProveAnAbsence(string $closed, int $mode, array $paths): void
    {
        mkdir($this->root . '/src/closed/inner', 0o775, true);
        file_put_contents($this->root . '/src/closed/There.php', "<?php\n");
        $directory = rtrim($this->root . '/' . $closed, '/');
        chmod($directory, $mode);

        try {
            if (is_executable($directory) && is_readable($directory)) {
                self::markTestSkipped('this user looks into every directory');
            }
            foreach ($paths as $path) {
                self::assertSame($this->opaqueRefusal(), $this->handler->handle(['path' => $path, 'max_chars' => 800]), $path);
            }
        } finally {
            chmod($directory, 0o775);
        }
    }

    /** @return iterable<string, array{string, int, list<string>}> */
    public static function closedDirectories(): iterable
    {
        $below = ['src/closed/Nope.php', 'src/closed/inner/Nope.php', 'src/closed/nope/Nope.php'];
        yield 'not entered' => ['src/closed', 0o600, [...$below, 'src/closed/There.php']];
        yield 'not listed' => ['src/closed', 0o300, $below];
        yield 'neither' => ['src/closed', 0o000, [...$below, 'src/closed/There.php']];
        yield 'the root, not listed' => ['', 0o300, ['nope.md', 'src/Nope.php', 'nope/Nope.php']];
    }

    /** Absence is asked of the disk even when another process removed a previously cached path. */
    public function testAFileRemovedByAnotherProcessIsMissing(): void
    {
        $file = $this->root . '/sample.txt';
        self::assertNotFalse(realpath($file));
        exec('rm ' . escapeshellarg($file), result_code: $status);
        self::assertSame(0, $status);

        $result = $this->handler->handle(['path' => 'sample.txt', 'max_chars' => 800]);

        self::assertStringStartsWith("file not found in {$this->root}: sample.txt ", (string) ($result['error'] ?? ''));
    }

    /** @return array{ok: false, error: string} */
    private function opaqueRefusal(): array
    {
        return ['ok' => false, 'error' => 'path must name a file inside the app root'];
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0o775);
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
