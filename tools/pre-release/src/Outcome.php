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

/** What a process left: its exit code and both of its outputs. */
final readonly class Outcome
{
    /** Keep the three together. */
    public function __construct(public int $exit, public string $out, public string $err)
    {
    }

    /** Enough of the output to recognise it in a log: its beginning and its end, since either can hold the reason. */
    public function excerpt(int $length = 400): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', trim($this->out) . ' ' . trim($this->err)));

        if (\strlen($text) > $length) {
            $half = intdiv($length, 2);
            $text = mb_strcut($text, 0, $half) . ' […] ' . mb_strcut($text, -$half);
        }

        return $text === '' ? '(no output)' : $text;
    }
}
