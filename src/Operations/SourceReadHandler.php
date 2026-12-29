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

namespace Milpa\DevTools\Operations;

use Milpa\DevTools\Support\RootResolver;
use Milpa\DevTools\Support\SecretFiles;
use Milpa\DevTools\Support\SourcePath;
use Milpa\DevTools\Support\TrialSource;

/**
 * `source:read` — returns a raw slice of one source file inside the app root, by line range.
 *
 * The debt this pays (measured on a live cattle run): the agent said, literally, «I don't have a
 * read file tool». Without one, `edit`'s find/replace contract is unusable — a find must match the
 * file VERBATIM, and text remembered or deduced rarely does — so every change fell back to
 * `implement` reconstructing the whole file from memory. Read first, then find/replace exactly what
 * was read.
 *
 * The path discipline is {@see TestHandler}'s: a path that resolves outside the root is refused
 * before anything is opened, because once this is an operation the input no longer comes only from
 * a person typing on their own machine. Two things inside the root are refused too: a file the house
 * keeps a secret in ({@see SecretFiles}), and the running house's STATE under `var/`/`storage/`
 * ({@see SourcePath::isHouseState()}, greenhouse decisions/0618) — this reads SOURCE to edit it, not
 * the sessions, tokens and ledgers the house writes as it runs. Truncation is declared, never silent,
 * and the default slice is small on purpose — ask again with `from` rather than paging a whole file.
 *
 * Not found is `ok:false` with a reason, never an exception (same contract as {@see ValidateHandler}). A source file
 * proven absent is said to be missing, with the place an unpromoted trial keeps it ({@see SourcePath::missing()});
 * every other path that cannot be read keeps the refusal that says nothing about what is there.
 *
 * `workspace` names the open trial whose copy `path` is read in ({@see TrialSource}); left out, it is the house.
 */
final class SourceReadHandler
{
    /** The default slice — enough to see a class's shape without paying for the whole file. */
    private const DEFAULT_LINES = 120;

    /** The ceiling per call: a bigger question is asked again with `from`, not answered bigger. */
    private const MAX_LINES = 400;

    public function __construct(private readonly RootResolver $roots = new RootResolver())
    {
    }

    /**
     * Reads up to `lines` lines starting at 1-based `from`, with honest accounting: how many lines
     * the file has, how many came back, and whether anything after the slice was left out.
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, path?: string, from?: int, lines?: int, total_lines?: int, content?: string, truncated?: bool, error?: string}
     */
    public function handle(array $input): array
    {
        $path = \is_string($input['path'] ?? null) ? trim($input['path']) : '';
        if ($path === '') {
            return ['ok' => false, 'error' => 'name the file: source:read needs `path`'];
        }

        $root = $this->roots->resolve();
        $found = isset($input['workspace']) ? TrialSource::find($root, $input['workspace'], $path) : $this->inTheHouse($root, $path);
        if (isset($found['error'])) {
            return ['ok' => false, 'error' => $found['error']];
        }
        $file = $found['file'];

        $from = \is_int($input['from'] ?? null) ? max(1, $input['from']) : 1;
        $budget = \is_int($input['lines'] ?? null) ? $input['lines'] : self::DEFAULT_LINES;
        $budget = max(1, min(self::MAX_LINES, $budget));

        $all = file($file);
        if ($all === false) {
            return ['ok' => false, 'error' => "could not read {$path}"];
        }

        $total = \count($all);
        if ($from > $total && $total > 0) {
            return ['ok' => false, 'error' => "`from` is past the end — {$path} has {$total} lines"];
        }

        $slice = \array_slice($all, $from - 1, $budget);

        return [
            'ok' => true,
            'path' => $this->relativePath($file, $root),
            'from' => $from,
            'lines' => \count($slice),
            'total_lines' => $total,
            'content' => implode('', $slice),
            'truncated' => $from - 1 + \count($slice) < $total,
        ];
    }

    /**
     * The file `$path` names in the house itself, or the reason it is not read.
     *
     * @return array{file: string}|array{error: string}
     */
    private function inTheHouse(string $root, string $path): array
    {
        $file = $this->insideRoot($root, $path);
        if ($file === null) {
            $missing = SourcePath::missing($root, $path);
            if ($missing !== null) {
                // ABSENT IS NOT FORBIDDEN: told that the path is not allowed, a reader retries spellings of a file
                // that is not there. What a rolled-back promotion leaves lives only in the trial's copy, so say so.
                return ['error' => "file not found in {$root}: {$path} (if it exists only in an unpromoted trial workspace,"
                    . " check sandbox:list and pass its id as workspace with path={$missing}, or read"
                    . " var/trials/<workspace>/copy/{$missing} without it)"];
            }

            return ['error' => "`path` has to be a file inside {$root} — got: {$path}" . TrialSource::way($path)];
        }
        if (SecretFiles::holds($file, $root)) {
            // A SECRET HAS ONE PLACE TO LIVE (greenhouse evidence/1161): the files the house keeps a secret in
            // are inside the root and real, but a read does not hand them back. The refusal names the path only.
            return ['error' => "{$path} is where this house keeps a secret: it is not read"];
        }
        if (SourcePath::isHouseState($file, $root)) {
            // SOURCE:READ READS SOURCE, NOT THE RUNNING HOUSE'S STATE (greenhouse decisions/0618). `var/` and
            // `storage/` are what the house writes as it runs — sessions, tokens, enrollments, the agent's
            // log, trial copies — and some of it is a live bearer credential (the passkey session store). A
            // read of source is not the door to any of it. The refusal names the path only.
            return ['error' => "{$path} is the running house's state, not its source: it is not read"];
        }

        return ['file' => $file];
    }

    /**
     * The absolute path when it is a real FILE inside the root; `null` otherwise. Same realpath
     * discipline as {@see TestHandler}: symlinks and `..` are resolved BEFORE the containment check,
     * so a path that merely looks inside cannot escape.
     */
    private function insideRoot(string $root, string $path): ?string
    {
        return SourcePath::inside($root, $path);
    }

    /** Returns a stable path relative to the host app root. */
    private function relativePath(string $path, string $root): string
    {
        return SourcePath::relative($path, $root);
    }
}
