<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\DevTools\Operations;

/** Repair the staging sibling owned by ImplementHandler; never judge or publish live PHP. */
final class StagingAmendment
{
    /**
     * Check the amendment's bounded input before opening any file.
     *
     * @param array<string, mixed> $input
     */
    public static function validate(array $input): ?string
    {
        if (array_key_exists('content', $input)) {
            return 'mode=amend takes no `content`; supply exact `edits` and the current staging `expected_sha256`';
        }
        if (!is_string($input['expected_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $input['expected_sha256']) !== 1) {
            return 'mode=amend requires `expected_sha256`: the current staging SHA-256 as 64 lowercase hex characters';
        }
        $edits = $input['edits'] ?? null;
        if (!is_array($edits) || !array_is_list($edits) || $edits === []) {
            return 'mode=amend requires a nonempty list of exact or anchored replacements in `edits`';
        }
        $bytes = 0;
        foreach ($edits as $edit) {
            if (!is_array($edit) || !is_string($edit['replace'] ?? null)) {
                return 'each amendment requires a string `replace` and an exact, anchored or line-range selector';
            }
            $keys = array_keys($edit);
            sort($keys);
            $exact = $keys === ['find', 'replace']
                && is_string($edit['find']) && $edit['find'] !== '';
            $anchored = $keys === ['after', 'before', 'replace']
                && is_string($edit['before']) && $edit['before'] !== ''
                && is_string($edit['after']) && $edit['after'] !== '';
            $lineRange = $keys === ['end_line', 'replace', 'start_line']
                && is_int($edit['start_line']) && $edit['start_line'] >= 1
                && is_int($edit['end_line']) && $edit['end_line'] >= $edit['start_line'];
            if ((int) $exact + (int) $anchored + (int) $lineRange !== 1) {
                return 'each amendment uses exactly one shape: nonempty string `find` plus string `replace`, '
                    . 'nonempty string `before` and `after` anchors plus string `replace`, or integer '
                    . '`start_line` and `end_line` (1-based, inclusive) plus string `replace`';
            }
            // Every field in the validated shape contributes its transmitted byte length.
            $bytes += array_sum(array_map(static fn (string|int $value): int => strlen((string) $value), $edit));
            if ($bytes > ImplementHandler::MAX_INLINE_BYTES) {
                return 'refused: total edit bytes exceed MAX_INLINE_BYTES (' . ImplementHandler::MAX_INLINE_BYTES
                    . '); split the amendment and use each resulting staging hash';
            }
        }
        return null;
    }

    /**
     * Amend only a confined, existing staging file with the expected current bytes.
     *
     * The lock coordinates amend calls on the opened inode. Recheck that inode and its bytes
     * before atomic replacement. This is not a cross-writer transaction: callers must serialize
     * start/append/finish and external writes, as the governed trial runtime already does.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public static function apply(string $root, string $file, array $input): array
    {
        $error = self::validate($input);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        $root = rtrim($root, '/');
        $relative = substr($file, strlen($root) + 1);
        $canonicalRoot = realpath($root);
        if ($canonicalRoot === false || !str_starts_with($file, $root . '/')
            || !preg_match('~^(?:src|tests)/Plugins/[A-Za-z_][A-Za-z0-9_]*/~', $relative)
            || realpath($file) !== $canonicalRoot . '/' . $relative) {
            return ['ok' => false, 'error' => 'amend requires a scaffold inside its plugin tree without symlink redirection'];
        }
        $staging = $file . ImplementHandler::STAGING_SUFFIX;
        if (is_link($staging)) {
            return ['ok' => false, 'error' => 'amend refuses a symlink staging file'];
        }
        if (!is_file($staging)) {
            return ['ok' => false, 'error' => 'nothing to amend: no staged work; open it with mode=start first'];
        }
        $handle = @fopen($staging, 'rb');
        if ($handle === false) {
            return ['ok' => false, 'error' => 'could not read staging for amendment'];
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return ['ok' => false, 'error' => 'staging is busy; read its current bytes and hash after the other writer finishes'];
            }
            return self::amend($handle, $staging, $relative, $input);
        } finally {
            fclose($handle);
        }
    }

    /** Hold the lock until the original inode and bytes have been checked at the replacement point.
     *
     * @param resource            $handle
     * @param array<string,mixed> $input
     *
     * @return array<string,mixed>
     */
    private static function amend($handle, string $staging, string $relative, array $input): array
    {
        $stat = fstat($handle);
        $before = stream_get_contents($handle);
        if ($stat === false || $before === false || !self::sameFile($staging, $stat)) {
            return ['ok' => false, 'error' => 'staging changed identity or is linked; read its current state before amending'];
        }
        $digest = hash('sha256', $before);
        if ($digest !== $input['expected_sha256']) {
            return ['ok' => false, 'error' => 'staging hash mismatch; read the current staging before rebuilding your edits',
                'sha256' => $digest];
        }
        $content = $before;
        foreach ($input['edits'] as $index => $edit) {
            $patch = self::patch($content, $edit, $index + 1);
            if (!$patch['ok']) {
                return $patch;
            }
            $content = $patch['content'];
        }
        $current = static fn (): bool => self::sameFile($staging, $stat) && rewind($handle) && stream_get_contents($handle) === $before;
        if (!ImplementStaging::replace($staging, $content, $stat['mode'], $current)) {
            return ['ok' => false, 'error' => 'could not replace staging; read the current candidate before retrying'];
        }
        return [
            'ok' => true,
            'file' => $relative,
            'staging' => $relative . ImplementHandler::STAGING_SUFFIX,
            'before_sha256' => $digest,
            'sha256' => hash('sha256', $content),
            'edits_applied' => count($input['edits']),
            'partial' => 'amended staging only — nothing verified, nothing judged; live PHP is untouched. '
                . 'Apply this staged change through the host promotion flow, then mode=finish verifies and judges it.',
        ];
    }

    /** @param array<string,mixed> $edit
     * @return array<string,mixed>
     */
    private static function patch(string $content, array $edit, int $number): array
    {
        if (!array_key_exists('find', $edit)) {
            return array_key_exists('before', $edit)
                ? self::between($content, $edit, $number) : self::lines($content, $edit, $number);
        }
        $patch = EditPairs::apply($content, [$edit], 'CURRENT staging');
        if (!$patch['ok']) {
            $patch['error'] = str_replace('edit #1', 'edit #' . $number, $patch['error']);
        }
        return $patch;
    }

    /**
     * Replace only the bytes between two unique preserved anchors.
     *
     * @param array<string, mixed> $edit
     *
     * @return array<string, mixed>
     */
    private static function between(string $content, array $edit, int $number): array
    {
        // validate() has already checked the exact key set, types, and non-empty anchors.
        ['before' => $before, 'after' => $after, 'replace' => $replacement] = $edit;
        foreach (['before' => $before, 'after' => $after] as $name => $anchor) {
            $count = substr_count($content, $anchor);
            if ($count === 0) {
                return ['ok' => false, 'error' => "edit #{$number} {$name} anchor matches nothing in CURRENT staging"];
            }
            if ($count !== 1) {
                return ['ok' => false, 'error' => "edit #{$number} {$name} anchor is ambiguous: it appears {$count} times"];
            }
        }
        // The counts above prove both positions in this immutable string.
        $start = strpos($content, $before) + strlen($before);
        $end = strpos($content, $after);
        if ($end < $start) {
            return ['ok' => false, 'error' => "edit #{$number} anchors are reversed; `before` must precede `after`"];
        }

        return ['ok' => true, 'content' => substr($content, 0, $start) . $replacement . substr($content, $end)];
    }

    /**
     * Replace complete 1-based inclusive lines without quoting their current contents.
     *
     * Line numbers address the content produced by preceding edits. Replacement bytes are
     * verbatim, including any line ending needed before the preserved suffix.
     *
     * @param array<string, mixed> $edit
     *
     * @return array<string, mixed>
     */
    private static function lines(string $content, array $edit, int $number): array
    {
        ['start_line' => $start, 'end_line' => $end, 'replace' => $replacement] = $edit;
        $lines = preg_split('/(?<=\n)/', $content, -1, PREG_SPLIT_NO_EMPTY);
        if ($lines === false || $end > count($lines)) {
            return ['ok' => false, 'error' => "edit #{$number} line range {$start}-{$end} exceeds CURRENT staging's "
                . count($lines) . ' lines'];
        }

        return [
            'ok' => true,
            'content' => implode('', array_slice($lines, 0, $start - 1))
                . $replacement
                . implode('', array_slice($lines, $end)),
        ];
    }

    /**
     * Refuse replacement, redirection or hardlinks to the opened regular staging inode.
     *
     * @phpstan-impure
     *
     * @param array<string|int, int> $opened
     */
    private static function sameFile(string $path, array $opened): bool
    {
        clearstatcache(true, $path);
        $current = lstat($path);
        return $current !== false && ($current['mode'] & 0o170000) === 0o100000
            && $current['nlink'] === 1 && $current['dev'] === $opened['dev'] && $current['ino'] === $opened['ino'];
    }
}
