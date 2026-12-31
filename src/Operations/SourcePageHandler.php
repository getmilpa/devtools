<?php

/**
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

use Milpa\Command\InvocationContext;
use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Support\SecretFiles;
use Milpa\DevTools\Support\SourcePath;
use Milpa\DevTools\Support\TrialSource;
use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Contracts\ToolContext;

/**
 * Complete JSON pages of UTF-8 source. A page goes on at the `next_offset` of the one before, passed as `offset`, or by
 * the cursor that binds that byte position to path and content.
 *
 * A source file proven absent is said to be missing, with the place an unpromoted trial keeps it
 * ({@see SourcePath::missing()}); every other path that cannot be read keeps the refusal that says
 * nothing about what is there.
 *
 * `workspace` names the open trial whose copy `path` is read in ({@see TrialSource}); left out, it is the house.
 */
final class SourcePageHandler
{
    public function __construct(private readonly RootResolver $roots = new RootResolver())
    {
    }

    /**
     * The caller supplies a budget outside a model transport; an explicit bound only tightens it.
     * Each invocation rereads the complete file to reject a cursor for changed content.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function handle(array $input, ?InvocationContext $context = null, ?ToolContext $authority = null): array
    {
        $budget = $authority?->resultBudget;
        if (\array_key_exists('max_chars', $input)) {
            if (!\is_int($input['max_chars']) || $input['max_chars'] < 256) {
                return ['ok' => false, 'error' => 'max_chars must be an integer of at least 256'];
            }
            $budget = $budget?->tightenedTo($input['max_chars']) ?? ResultBudget::json($input['max_chars']);
        }
        if ($budget === null) {
            return ['ok' => false, 'error' => 'source:page needs a transport result budget or explicit max_chars'];
        }
        $path = \is_string($input['path'] ?? null) ? trim($input['path']) : '';
        if ($path === '') {
            return ['ok' => false, 'error' => 'path must name a file inside the app root'];
        }
        $root = $this->roots->resolve();
        $found = isset($input['workspace']) ? TrialSource::find($root, $input['workspace'], $path) : $this->inTheHouse($root, $path);
        if (isset($found['error'])) {
            return ['ok' => false, 'error' => $found['error']];
        }
        $file = $found['file'];
        $path = SourcePath::relative($file, $root);
        $content = file_get_contents($file);
        if ($content === false || !mb_check_encoding($content, 'UTF-8')) {
            return ['ok' => false, 'error' => 'source must be readable UTF-8'];
        }
        $digest = hash('sha256', $content);
        $total = \strlen($content);
        $offset = $this->offset($input, $path, $digest, $content);
        if (\is_string($offset)) {
            return ['ok' => false, 'error' => $offset];
        }
        $remaining = substr($content, $offset);
        $page = function (string $part) use ($path, $digest, $offset, $total): array {
            $next = $offset + \strlen($part);

            return ['ok' => true, 'path' => $path, 'sha256' => $digest, 'offset' => $offset,
                'next_offset' => $next, 'total_bytes' => $total, 'content' => $part,
                'next_cursor' => $next === $total ? null : $this->encodeCursor($path, $digest, $next)];
        };
        $full = $page($remaining);
        if ($budget->fits($full)) {
            return $full;
        }
        $low = 0;
        $high = mb_strlen($remaining, 'UTF-8');
        $best = null;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $candidate = $page(mb_substr($remaining, 0, $mid, 'UTF-8'));
            if ($budget->fits($candidate)) {
                $best = $candidate;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }
        if ($best === null || $best['next_offset'] === $offset) {
            return ['ok' => false, 'error' => 'result budget cannot fit source metadata and one character'];
        }

        return $best;
    }

    /**
     * Where this page starts, in bytes, or the reason it starts nowhere: the plain `offset` a page gave as its
     * `next_offset`, or the cursor that binds the same place to the path and the content — one of the two, and either
     * only at a UTF-8 boundary. An offset binds nothing: the path is named beside it, and the page says the hash.
     *
     * @param array<string, mixed> $input
     */
    private function offset(array $input, string $path, string $digest, string $content): int|string
    {
        $byCursor = \array_key_exists('cursor', $input);
        if (\array_key_exists('offset', $input)) {
            $offset = $input['offset'];

            return match (true) {
                $byCursor => 'pass either cursor or offset, not both',
                \is_int($offset) && self::isBoundary($content, $offset) => $offset,
                default => 'source offset must be an integer from 0 to ' . \strlen($content)
                    . ', at a UTF-8 byte boundary of the file: pass the next_offset of the page before',
            };
        }
        if (!$byCursor) {
            return 0;
        }
        $cursor = $this->decodeCursor($input['cursor']);
        if ($cursor === null) {
            return 'invalid source cursor — pass next_offset as integer offset instead, or omit cursor to start from 0';
        }
        if ($cursor['path'] !== $path || $cursor['sha256'] !== $digest) {
            return 'source cursor does not match this path and content; restart the read';
        }

        return self::isBoundary($content, $cursor['offset'])
            ? $cursor['offset']
            : 'source cursor offset must be a UTF-8 byte boundary inside the file';
    }

    private static function isBoundary(string $content, int $offset): bool
    {
        return $offset >= 0 && $offset <= \strlen($content) && mb_check_encoding(substr($content, 0, $offset), 'UTF-8');
    }

    /**
     * The file `$path` names in the house itself, or the reason it is not read.
     *
     * @return array{file: string}|array{error: string}
     */
    private function inTheHouse(string $root, string $path): array
    {
        $file = SourcePath::inside($root, $path);
        if ($file === null) {
            $missing = SourcePath::missing($root, $path);
            if ($missing !== null) {
                // ABSENT IS NOT FORBIDDEN: told that the path is not allowed, a reader retries spellings of a file
                // that is not there. What an unpromoted trial leaves lives only in the trial's copy, so say so.
                return ['error' => "file not found in {$root}: {$path} (if it exists only in an unpromoted trial workspace,"
                    . " check sandbox:list and pass its id as workspace with path={$missing}, or read"
                    . " var/trials/<workspace>/copy/{$missing} without it)"];
            }

            return ['error' => 'path must name a file inside the app root' . TrialSource::way($path)];
        }
        if (SecretFiles::holds($file, $root)) {
            // A SECRET HAS ONE PLACE TO LIVE (greenhouse evidence/1161).
            return ['error' => 'that file is where this house keeps a secret: it is not read'];
        }
        if (SourcePath::isHouseState($file, $root)) {
            // SOURCE READS SOURCE, NOT THE RUNNING HOUSE'S STATE (greenhouse decisions/0618): `var/` and
            // `storage/` are what the house writes as it runs, some of it a live bearer credential.
            return ['error' => 'that path is the running house\'s state, not its source: it is not read'];
        }

        return ['file' => $file];
    }

    /** A continuation token carries identity and position, never authorization. */
    private function encodeCursor(string $path, string $digest, int $offset): string
    {
        return rtrim(strtr(base64_encode(json_encode(['v' => 1, 'path' => $path, 'sha256' => $digest, 'offset' => $offset], \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{v: int, path: string, sha256: string, offset: int}|null */
    private function decodeCursor(mixed $token): ?array
    {
        if (!\is_string($token) || $token === '' || \strlen($token) > 16384 || preg_match('/[^a-zA-Z0-9_-]/', $token)) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        $cursor = $raw === false ? null : json_decode($raw, true);
        if (!\is_array($cursor) || \count($cursor) !== 4 || ($cursor['v'] ?? null) !== 1
            || !\is_string($cursor['path'] ?? null) || !\is_string($cursor['sha256'] ?? null)
            || !\is_int($cursor['offset'] ?? null)) {
            return null;
        }

        return $cursor;
    }
}
