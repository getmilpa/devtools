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

/** One answer of the web, as it arrived. */
final readonly class Response
{
    /** Keep the three together. */
    public function __construct(public int $status, public string $type, public string $body)
    {
    }

    /** The body as JSON, or null when it is something else. */
    public function json(): mixed
    {
        return str_starts_with($this->type, 'application/json') ? json_decode($this->body, true) : null;
    }

    /** Status, type and the beginning of the body, for a log. */
    public function excerpt(): string
    {
        return \sprintf('%d %s «%s»', $this->status, $this->type === '' ? '(no type)' : $this->type, mb_strcut(trim($this->body), 0, 200));
    }
}
