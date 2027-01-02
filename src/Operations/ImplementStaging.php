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
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS)) as $entry) {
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
            return ['ok' => false, 'error' => "class «{$class}» is ambiguous in plugin «{$plugin}» — pass a qualified name to pick one: " . implode(', ', $resolved['ambiguous'])];
        }
        return $resolved['file'] !== null
            ? self::forFile($root, $resolved['file'], $plugin)
            : ['ok' => false, 'error' => in_array($mode, ['append', 'amend', 'reset', 'discard', 'finish'], true)
                ? "nothing to {$mode}: no scaffold declares class «{$class}» in plugin «{$plugin}» — "
                    . 'scaffold it with `make`, then land the first section with mode=start'
                : ImplementHandler::unscaffolded($plugin, $class, $mode === 'edit' ? 'editing' : 'filling')];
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
        return $canonical === false || !str_starts_with($file, $root . '/') || str_contains($file, "\0")
            || !preg_match('~^(?:src|tests)/Plugins/([A-Za-z_][A-Za-z0-9_]*)/(?:[^/\\\\]+/)*[^/\\\\]+\.php$~D', $relative, $match)
            || !self::selected($plugin, $match[1]) || realpath($file) !== $canonical . '/' . $relative
            ? ['ok' => false, 'error' => 'a scaffold inside its own plugin tree without symlink redirection is required']
            : new self($canonical, $match[1], $canonical . '/' . $relative);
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
        return $step->stage($bytes)
            ? $this->partial($mode, $bytes)
            : ['ok' => false, 'error' => "could not {$mode} staging beside {$this->relative}"];
    }

    /** Remove the staged sibling while preserving live PHP untouched.
     *
     * @return array<string,mixed>
     */
    public function discard(VerifiedStagingLanding $step): array
    {
        return $step->discard()
            ? ['ok' => true, 'file' => $this->relative, 'staging' => $this->relative . ImplementHandler::STAGING_SUFFIX,
                'staged' => false, 'discarded' => true, 'verified' => false, 'phase' => 'discard']
            : ['ok' => false, 'error' => "could not discard staging beside {$this->relative}"];
    }

    /** Report local evidence only. The host owns the trial state (0661).
     * @return array<string, mixed>
     */
    public function partial(string $phase, string $bytes): array
    {
        return [
            'ok' => true, 'file' => $this->relative, 'staging' => $this->relative . ImplementHandler::STAGING_SUFFIX,
            'sha256' => hash('sha256', $bytes), 'staged' => true, 'verified' => false, 'phase' => $phase,
            'max_inline_bytes' => ImplementHandler::MAX_INLINE_BYTES,
            'partial' => 'Draft only, nothing verified. Live PHP is unchanged. Only finish judges the assembled file.',
        ];
    }
}
