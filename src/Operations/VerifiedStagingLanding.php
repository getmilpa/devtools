<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

/**
 * One cooperative writer per canonical destination. The lock spans both snapshots,
 * syntax, the in-place judges, any rollback, and the last observation of staging.
 * Hold it before taking the amendment's inode lock. Keep the lock file itself
 * outside the plugin and stable across callers, including after a failed landing.
 *
 * @internal
 */
final class VerifiedStagingLanding
{
    private ?LandingFile $published = null;

    /** @param resource $lock */
    private function __construct(
        public readonly ImplementStaging $target,
        public readonly LandingFile $live,
        private readonly ?LandingFile $staging,
        private readonly ?string $mode,
        private readonly string $lockPath,
        private readonly mixed $lock,
    ) {
    }

    /**
     * The trial runner supplies the shared workspace scratch directory in var/.
     * Reject a redirected temporary directory that could appear in a plugin diff.
     *
     * @param array<string,mixed>                $input
     * @param callable(self):array<string,mixed> $write
     *
     * @return array<string,mixed>
     */
    public static function run(ImplementStaging $target, ?string $mode, array $input, callable $write): array
    {
        $tmp = realpath(sys_get_temp_dir());
        if ($tmp === false || preg_match('~/(?:src|tests)/Plugins(?:/|$)~', $tmp)) {
            return ['ok' => false, 'error' => 'a writable temporary directory outside the plugin trees is required'];
        }
        $path = $tmp . '/milpa-implement-' . hash('sha256', $target->file) . '.lock';
        $lock = LandingFile::lock($path);
        if ($lock === null) {
            return ['ok' => false, 'error' => 'destination busy or lock unsafe; read the current files before retrying'];
        }
        try {
            $live = LandingFile::read($target->file);
            $staging = LandingFile::read($target->part);
            if ($live === null || ($staging === null && !LandingFile::absent($target->part))) {
                return ['ok' => false, 'error' => 'PHP and staging must be readable regular files inside the plugin, without symlinks or hardlinks'];
            }
            $step = new self($target, $live, $staging, $mode, $path, $lock);
            return $step->guard($input) ?? $write($step);
        } finally {
            fclose($lock);
        }
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>|null
     */
    private function guard(array $input): ?array
    {
        $supplied = array_key_exists('replace_staging_sha256', $input);
        if ($supplied && ($this->mode !== null || $this->staging === null)) {
            return ['ok' => false, 'error' => 'replace_staging_sha256 requires inline implement and existing staging'];
        }
        if ($this->staging === null) {
            return $this->mode === 'discard'
                ? ['ok' => false, 'error' => "nothing to discard: no staged draft exists beside {$this->target->relative}"]
                : (in_array($this->mode, ['append', 'amend', 'finish'], true)
                    ? ['ok' => false, 'error' => "nothing to {$this->mode}: no staged work; open it with mode=start first"] : null);
        }
        if ($this->mode !== null) {
            return null;
        }
        $sha = $this->staging->sha256();
        $path = $this->target->relative . ImplementHandler::STAGING_SUFFIX;
        return ($supplied ? $input['replace_staging_sha256'] === $sha : getenv('MILPA_TRIAL') === '1') ? null
            : ['ok' => false, 'error' => "review {$path} before replacing it; supply replace_staging_sha256={$sha}", 'staging' => $path, 'sha256' => $sha];
    }

    /** The outer lock is already held. Recheck the snapshot after acquiring the staging inode. */
    public function lockForAmendment(): ?LandingFile
    {
        return $this->staging !== null && $this->staging->lockStaging() && $this->current() ? $this->staging : null;
    }

    /** Append and finish require an existing file, checked under the destination lock. */
    public function stagedBytes(): string
    {
        return $this->staging->bytes ?? throw new \LogicException('Staging was not required by this operation.');
    }

    /** Stage bytes only while both the scaffold and prior assembly still match. */
    public function stage(string $bytes): bool
    {
        $mode = $this->mode === 'reset' ? $this->live->mode : ($this->staging->mode ?? $this->live->mode);
        return self::replaceVerified($this->target->part, $bytes, $mode, $this->current(...)) && $this->ownsDestination();
    }

    /** Remove an existing regular staging sibling while preserving live PHP and the destination lock.
     *
     * @param array<string,mixed> $success
     *
     * @return array<string,mixed>
     */
    public function discard(array $success): array
    {
        if ($this->staging === null || !$this->current() || !LandingFile::remove($this->target->part)) {
            return $this->abort("could not discard staging beside {$this->target->relative}");
        }
        return $this->ownsDestination() && LandingFile::absent($this->target->part) ? $success : $this->recover($this->staging);
    }

    /** Keep identical PHP in place. Its bytes and identity still have to pass the final check. */
    public function publish(string $bytes): bool
    {
        $this->published = $bytes === $this->live->bytes ? $this->live : LandingFile::replace($this->target->file, $bytes, $this->live->mode, $this->current(...));
        return $this->published !== null && $this->current();
    }

    private function ownsDestination(): bool
    {
        return LandingFile::attached($this->lockPath, $this->lock) && ($this->published ?? $this->live)->current($this->target->file);
    }

    /** Observe both sides of the same landing, including an originally absent sibling. */
    public function current(): bool
    {
        return $this->ownsDestination() && ($this->staging?->current($this->target->part) ?? LandingFile::absent($this->target->part));
    }

    /** Never restore over a third party. A concurrent staging change does not prevent a safe PHP rollback. */
    public function restore(): bool
    {
        return $this->published === null || $this->published === $this->live ? $this->ownsDestination()
            : self::replaceVerified($this->target->file, $this->live->bytes, $this->live->mode, $this->ownsDestination(...));
    }

    /** A failed termination never returns the verdict or a cleanup declaration.
     *
     * @return array<string,mixed>
     */
    public function abort(string $error): array
    {
        return ['ok' => false, 'error' => $error] + ($this->restore() ? [] : ['restoration_incomplete' => true]);
    }

    /**
     * Only inline implement and finish consume staging. Emit the two independent
     * digests after observing exact normalized PHP and the absent sibling.
     *
     * @param array<string,mixed> $success
     *
     * @return array<string,mixed>
     */
    public function complete(array $success): array
    {
        if ($this->published === null || !$this->current()) {
            return $this->abort('destination or staging changed during verification');
        }
        if ($this->mode === 'edit' || $this->staging === null) {
            return $success;
        }
        if (!LandingFile::remove($this->target->part)) {
            return $this->abort('could not remove the verified staging sibling');
        }
        return !$this->ownsDestination() || !LandingFile::absent($this->target->part) ? $this->recover($this->staging) : $success + [
            'staging_cleanup' => ['schema' => 'milpa.staging-cleanup/v1', 'action' => $this->mode === 'finish' ? 'consumed' : 'replaced',
                'staging' => $this->target->relative . ImplementHandler::STAGING_SUFFIX,
                'before_sha256' => $this->staging->sha256(), 'landed_sha256' => $this->published->sha256(), 'deleted' => true],
        ];
    }

    /** After our own unlink, recover staging exclusively. Never replace a newly arrived sibling.
     *
     * @return array<string,mixed>
     */
    private function recover(LandingFile $staging): array
    {
        $part = $this->target->part;
        $recovered = self::replaceVerified($part, $staging->bytes, $staging->mode, static fn (): bool => LandingFile::absent($part), true);
        return $this->abort('destination changed during staging cleanup') + ($recovered ? [] : ['restoration_incomplete' => true]);
    }

    /** @param callable():bool $current */
    private static function replaceVerified(string $path, string $bytes, int $mode, callable $current, bool $exclusive = false): bool
    {
        $file = LandingFile::replace($path, $bytes, $mode, $current, $exclusive);
        return $file !== null && $file->current($path);
    }
}
