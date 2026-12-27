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
    /** Keep the four together. The length is the one the answer says of itself, and null when it says none. */
    public function __construct(public int $status, public string $type, public string $body, public ?int $contentLength = null)
    {
    }

    /**
     * Why this is not what `HEAD` owes after that `GET`, or null when it is.
     *
     * It owes the same status and no body. It may say no length; the one it says is of the body it left out.
     */
    public function whyNotTheHeadOf(self $get): ?string
    {
        return match (true) {
            $this->status !== $get->status => "HEAD answered {$this->status} and GET {$get->status}",
            $this->body !== '' => 'HEAD answered with a body of ' . \strlen($this->body) . ' bytes',
            $this->contentLength !== null && $this->contentLength !== \strlen($get->body) => "HEAD says its GET has {$this->contentLength} bytes, and it has " . \strlen($get->body),
            default => null,
        };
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
