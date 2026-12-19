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
        if (is_dir($tree) && realpath($tree) === $tree) {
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
        return self::forFile($root, $file, $plugin);
    }

    /** Verify the component boundary for both discovery and direct staging amendments.
     *
     * @return self|array{ok:false,error:string}
     */
    public static function forFile(string $root, string $file, mixed $plugin): self|array
    {
        clearstatcache(true);
        $relative = substr($file, strlen($root) + 1);
        $canonical = $root === '' || str_contains($root, "\0") ? false : realpath($root);
        if ($canonical === false || !str_starts_with($file, $root . '/') || str_contains($file, "\0")
            || !preg_match('~^(?:src|tests)/Plugins/([A-Za-z_][A-Za-z0-9_]*)/(?:[^/\\\\]+/)*[^/\\\\]+\.php$~D', $relative, $match)
            || !self::selected($plugin, $match[1]) || realpath($file) !== $canonical . '/' . $relative) {
            return ['ok' => false, 'error' => 'a scaffold inside its own plugin tree without symlink redirection is required'];
        }
        return new self($canonical, $match[1], $canonical . '/' . $relative);
    }

    /** The direct amendment API permits an omitted plugin. An explicit selector must match. */
    private static function selected(mixed $plugin, string $directory): bool
    {
        return $plugin === null || (is_string($plugin) && trim($plugin) === $directory);
    }

    /** Reset copies live bytes and permissions. Start replaces stale staging, append preserves it verbatim.
     *
     * @return array<string,mixed>
     */
    public function write(VerifiedStagingLanding $step, string $mode, string $content): array
    {
        $bytes = match ($mode) {
            'reset' => $step->live->bytes,
            'append' => $step->stagedBytes() . $content,
            default => $content,
        };
        if (!$step->stage($bytes)) {
            return ['ok' => false, 'error' => "could not {$mode} staging beside {$this->relative}"];
        }
        if ($mode === 'reset') {
            return $this->partial(
                hash('sha256', $bytes),
                'reset staging to an exact copy of live PHP — nothing verified, nothing judged; '
                . 'live PHP is untouched. Apply this staged change through the host promotion flow, '
                . 'then mode=amend can make bounded edits and mode=finish verifies and judges them.'
            );
        }
        return $this->partial(hash('sha256', $bytes), $mode === 'start'
            ? 'started (staged, nothing live) — nothing verified, nothing judged: a partial file '
                . 'is not valid PHP, and the live scaffold stays untouched. Send each next section with '
                . 'mode=append (each at or below ' . ImplementHandler::MAX_INLINE_BYTES
                . ' bytes), then mode=finish to verify, judge, and publish.'
            : 'appended verbatim to staging — nothing verified, nothing judged, live scaffold '
                . 'untouched. More sections go through mode=append; mode=finish verifies, judges, and '
                . 'publishes the assembled file.');
    }

    /** No verification key can be quoted from a partial result.
     * @return array<string,mixed>
     */
    private function partial(string $sha, string $note): array
    {
        return [
            'ok' => true,
            'file' => $this->relative,
            'staging' => $this->relative . ImplementHandler::STAGING_SUFFIX,
            'sha256' => $sha,
            'partial' => $note,
        ];
    }
}
