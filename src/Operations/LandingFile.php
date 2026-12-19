<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

/**
 * Hold the inode open for the whole transaction, including after a rename.
 * An unlinked inode cannot then be recycled under our cached device and number.
 * Check both the directory entry and the original descriptor before relying on bytes.
 *
 * @internal
 */
final readonly class LandingFile
{
    /** @param resource $handle */
    private function __construct(private mixed $handle, public string $bytes, public int $mode)
    {
    }

    /** Open a confined regular file without accepting an alias or short read. */
    public static function read(string $path): ?self
    {
        $stat = self::regular($path);
        if ($stat === null || ($handle = @fopen($path, 'rbe')) === false) {
            return null;
        }
        $bytes = stream_get_contents($handle);
        if ($bytes === false || strlen($bytes) !== $stat['size']) {
            return null;
        }
        $file = new self($handle, $bytes, $stat['mode'] & 0o777);
        return $file->current($path) ? $file : null;
    }

    /** Absence excludes dangling symlinks and unreadable ancestor directories. */
    public static function absent(string $path): bool
    {
        clearstatcache(true);
        $parent = dirname($path);
        return realpath($parent) === $parent && is_executable($parent) && !is_link($path) && !file_exists($path);
    }

    /** @return array<int|string,int>|null */
    private static function regular(string $path, bool $allowPair = false): ?array
    {
        clearstatcache(true);
        $stat = @lstat($path);
        return $stat !== false && ($stat['mode'] & 0o170000) === 0o100000 && ($stat['nlink'] === 1 || ($allowPair && $stat['nlink'] === 2))
            && !is_link($path) && realpath($path) === $path ? $stat : null;
    }

    /** The stable advisory lock is never truncated or unlinked. Close releases it.
     *
     * @return resource|null
     */
    public static function lock(string $path)
    {
        $handle = self::absent($path) ? @fopen($path, 'x+be') : (self::regular($path) !== null ? @fopen($path, 'r+be') : false);
        return $handle !== false && flock($handle, LOCK_EX | LOCK_NB) && self::attached($path, $handle) ? $handle : null;
    }

    /** Compare a pinned descriptor with a fresh, single-link file at its canonical name.
     *
     * @param resource $handle
     */
    public static function attached(string $path, $handle, ?int $mode = null, bool $allowPair = false): bool
    {
        $opened = fstat($handle);
        $current = self::regular($path, $allowPair);
        return $opened !== false && $current !== null && $current['dev'] === $opened['dev'] && $current['ino'] === $opened['ino']
            && ($mode === null || ($current['mode'] & 0o777) === $mode);
    }

    /** The amendment's inner lock is acquired only under the destination lock. */
    public function lockStaging(): bool
    {
        return flock($this->handle, LOCK_EX | LOCK_NB);
    }

    /** Read through the pinned descriptor. Replacing the name with an identical inode copy still fails. */
    public function current(string $path): bool
    {
        return rewind($this->handle) && stream_get_contents($this->handle) === $this->bytes
            && self::attached($path, $this->handle, $this->mode);
    }

    /** Content digest for the native proof or a caller's guarded replacement. */
    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }

    /**
     * Prepare the complete replacement on this filesystem. Keep the prepared inode
     * pinned across rename and recheck the previous occupant immediately before it.
     * Recovery of removed staging uses an exclusive link so a newer sibling wins.
     *
     * @param callable():bool $current
     */
    public static function replace(string $path, string $bytes, int $mode, callable $current, bool $exclusive = false): ?self
    {
        $temporary = dirname($path) . '/.milpa-land-' . bin2hex(random_bytes(12));
        if (!$current() || ($handle = @fopen($temporary, 'x+be')) === false) {
            return null;
        }
        try {
            $prepared = new self($handle, $bytes, $mode);
            return $prepared->install($temporary, $path, $current, $exclusive) ? $prepared : null;
        } finally {
            if (self::attached($temporary, $handle, allowPair: $exclusive)) {
                self::remove($temporary);
            }
        }
    }

    /** @param callable():bool $current */
    private function install(string $temporary, string $path, callable $current, bool $exclusive): bool
    {
        return $this->prepare($temporary) && $current()
            && ($exclusive ? @link($temporary, $path) : @rename($temporary, $path));
    }

    private function prepare(string $path): bool
    {
        return fwrite($this->handle, $this->bytes) === strlen($this->bytes) && fflush($this->handle)
            && self::attached($path, $this->handle) && @chmod($path, $this->mode) && $this->current($path);
    }

    /** Turn a filesystem warning into a checked failure so the caller can still restore safely. */
    public static function remove(string $path): bool
    {
        set_error_handler(static fn (int $severity, string $message) => throw new \ErrorException($message, 0, $severity), E_WARNING);
        try {
            return unlink($path) && self::absent($path);
        } catch (\ErrorException) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
