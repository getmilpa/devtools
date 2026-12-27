<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tools\PreRelease;

/** A key made for one run, so signed commands are really signed and no key of a person is used. */
final readonly class Signer
{
    private function __construct(private string $home)
    {
    }

    /** Make the key. */
    public static function create(): self
    {
        $home = Files::temporary('key');
        $outcome = Process::run(
            ['gpg', '--batch', '--pinentry-mode', 'loopback', '--passphrase', '', '--quick-gen-key', 'Release candidate gate <gate@example.invalid>', 'ed25519', 'sign', '1d'],
            $home,
            ['GNUPGHOME' => $home],
        );
        if ($outcome->exit !== 0) {
            Files::remove($home);
            throw new Incomplete('gpg could not make a key for this run: ' . $outcome->excerpt());
        }

        return new self($home);
    }

    /**
     * What a house needs to sign with this key.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        return ['GNUPGHOME' => $this->home];
    }

    /** Stop the agent of the key and remove it. */
    public function discard(): void
    {
        Process::run(['gpgconf', '--kill', 'all'], $this->home, $this->environment());
        Files::remove($this->home);
    }
}
