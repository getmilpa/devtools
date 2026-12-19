<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

/**
 * One resolved scaffold and its non-bootable sibling. A partial result always describes
 * staging only. Only the complete body can pass the landing gate.
 *
 * @internal
 */
final readonly class ImplementStaging
{
    public string $relative;
    public string $part;
    public string $class;

    private function __construct(public string $root, public string $plugin, public string $file)
    {
        $this->relative = substr($file, strlen($root) + 1);
        $this->part = $file . ImplementHandler::STAGING_SUFFIX;
        $this->class = basename($file, '.php');
    }

    /** Find exact filenames without following subdirectory links, with labels relative to the tree.
     *
     * @return \Generator<string,string> Absolute path to plugin-relative class.
     */
    public static function named(string $tree, string $name): \Generator
    {
        if (is_dir($tree)) {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->getFilename() === $name . '.php') {
                    $path = $entry->getPathname();
                    yield $path => str_replace('/', '\\', substr($path, strlen($tree) + 1, -4));
                }
            }
        }
    }

    /** Resolve one class for both implement and edit. Never let an ambiguous name pick a file.
     *
     * @return self|array{ok:false,error:string}
     */
    public static function resolve(string $root, string $plugin, string $class, ?string $mode): self|array
    {
        $resolved = ImplementHandler::resolveScaffold($root, $plugin, $class);
        if ($resolved['ambiguous'] !== []) {
            return ['ok' => false, 'error' => "class «{$class}» is ambiguous in plugin «{$plugin}» — pass a qualified name to pick one: "
                . implode(', ', $resolved['ambiguous'])];
        }
        $file = $resolved['file'];
        if ($file === null) {
            return ['ok' => false, 'error' => in_array($mode, ['append', 'amend', 'reset', 'finish'], true)
                ? "nothing to {$mode}: no scaffold declares class «{$class}» in plugin «{$plugin}» — "
                    . 'scaffold it with `make`, then land the first section with mode=start'
                : ImplementHandler::unscaffolded($plugin, $class, $mode === 'edit' ? 'editing' : 'filling')];
        }
        if (in_array($mode, ['append', 'finish'], true) && !is_file($file . ImplementHandler::STAGING_SUFFIX)) {
            return [
                'ok' => false,
                'error' => "nothing to {$mode}: no staged work for class «{$class}» in plugin «{$plugin}» — "
                    . 'open the file with mode=start, which writes the first section beside the scaffold',
            ];
        }
        return new self($root, $plugin, $file);
    }

    /** Start deliberately truncates a stale assembly. Append adds bytes verbatim to an open one.
     *
     * @return array<string,mixed>
     */
    public function write(string $mode, string $content): array
    {
        if ($mode === 'reset') {
            return $this->reset();
        }
        $start = $mode === 'start';
        if (file_put_contents($this->part, $content, $start ? 0 : FILE_APPEND) === false) {
            return ['ok' => false, 'error' => ($start ? 'could not open staging beside ' : 'could not append to staging beside ') . $this->file];
        }
        return $this->partial(hash_file('sha256', $this->part), $start
            ? 'started (staged, nothing live) — nothing verified, nothing judged: a partial file '
                . 'is not valid PHP, and the live scaffold stays untouched. Send each next section with '
                . 'mode=append (each at or below ' . ImplementHandler::MAX_INLINE_BYTES
                . ' bytes), then mode=finish to verify, judge, and publish.'
            : 'appended verbatim to staging — nothing verified, nothing judged, live scaffold '
                . 'untouched. More sections go through mode=append; mode=finish verifies, judges, and '
                . 'publishes the assembled file.');
    }

    /** Replace staging atomically with exact live bytes and the live file's permissions.
     *
     * @return array<string,mixed>
     */
    private function reset(): array
    {
        if (is_link($this->file) || !is_file($this->file)) {
            return ['ok' => false, 'error' => 'reset requires a regular live PHP file inside its plugin tree'];
        }
        if (is_link($this->part)) {
            return ['ok' => false, 'error' => 'reset refuses a symlink staging file'];
        }
        $live = file_get_contents($this->file);
        if ($live === false || !self::replace($this->part, $live, fileperms($this->file))
            || hash_file('sha256', $this->part) !== hash('sha256', $live)) {
            return ['ok' => false, 'error' => "could not reset staging from live PHP at {$this->file}"];
        }
        return $this->partial(
            hash('sha256', $live),
            'reset staging to an exact copy of live PHP — nothing verified, nothing judged; '
            . 'live PHP is untouched. Apply this staged change through the host promotion flow, '
            . 'then mode=amend can make bounded edits and mode=finish verifies and judges them.'
        );
    }

    /** No verification key can be quoted from a partial result.
     * @return array<string,mixed>
     */
    private function partial(string|false $sha, string $note): array
    {
        return [
            'ok' => true,
            'file' => $this->relative,
            'staging' => $this->relative . ImplementHandler::STAGING_SUFFIX,
            'sha256' => $sha,
            'partial' => $note,
        ];
    }

    /**
     * A sibling temp file and a single rename keep each replacement on one filesystem.
     * A crash during the write can damage only the temporary file. Copy the intended
     * permissions before swapping the inode so a restore never narrows the scaffold's mode.
     * The optional predicate runs immediately before the swap, after all temporary I/O.
     *
     * @param null|callable():bool $current
     */
    public static function replace(string $file, string $content, int|false $mode, ?callable $current = null): bool
    {
        $temporary = @tempnam(dirname($file), '.milpa-land-');
        if ($temporary === false) {
            return false;
        }
        try {
            return dirname($temporary) === realpath(dirname($file))
                && @file_put_contents($temporary, $content) === strlen($content)
                && ($mode === false || @chmod($temporary, $mode & 0o777))
                && ($current === null || $current())
                && @rename($temporary, $file);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
