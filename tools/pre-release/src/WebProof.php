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

/** What the web of any house owes to whoever asks, with the probe sown and exposed. */
final class WebProof
{
    /** A house that routes nothing refuses everything, so a good read comes first. */
    public static function reads(Server $web): string
    {
        $answer = $web->ask('GET', '/rcread?item=A', ['Accept' => 'application/json']);
        if ($answer->status !== 200 || $answer->json() !== ['seen' => 'A']) {
            throw new Regression('GET /rcread?item=A answered ' . $answer->excerpt());
        }

        return $answer->excerpt();
    }

    /** `HEAD` is its `GET` without the body, for a page that is there and for one that is not. */
    public static function answersHeadWithoutABody(Server $web): string
    {
        $seen = [];
        foreach (['/rcread?item=A' => 200, '/rc' . bin2hex(random_bytes(6)) => 404] as $path => $status) {
            [$get, $head] = [$web->ask('GET', $path), $web->ask('HEAD', $path)];
            $wrong = $get->status === $status ? $head->whyNotTheHeadOf($get) : "GET answered {$get->status}";
            if ($wrong !== null) {
                throw new Regression("$path: $wrong");
            }
            $seen[] = $head->status . ' and ' . ($head->contentLength === null ? 'no length' : "the length of its GET, {$head->contentLength}");
        }

        return implode('; ', $seen);
    }

    /** 403, in JSON, and before the operation runs. */
    public static function refusesAnUnsignedWrite(House $house, Server $web): string
    {
        $answer = $web->ask('POST', '/rcwrite', ['Content-Type' => 'application/json'], '{"item":"A"}');
        if ($house->wrote()) {
            throw new Regression('an unsigned POST /rcwrite ran the operation, and answered ' . $answer->excerpt());
        }
        if ($answer->status !== 403 || !\is_array($answer->json())) {
            throw new Regression('an unsigned POST /rcwrite answered ' . $answer->excerpt());
        }

        return $answer->excerpt();
    }

    /** 400, and not a failure of the house. */
    public static function refusesATruncatedBody(Server $web): string
    {
        $answer = $web->ask('POST', '/rcwrite', ['Content-Type' => 'application/json'], '{"item":');
        if ($answer->status !== 400 || !\is_array($answer->json())) {
            throw new Regression('a truncated body answered ' . $answer->excerpt());
        }

        return $answer->excerpt();
    }

    /** 500 with a body, and without the message of the exception. */
    public static function keepsTheReasonOfAFailure(Server $web): string
    {
        $answer = $web->ask('GET', '/rcread?item=fault', ['Accept' => 'application/json']);
        if ($answer->status !== 500 || !\is_array($answer->json()) || str_contains($answer->body, 'fixture failure')) {
            throw new Regression('an operation that throws answered ' . $answer->excerpt());
        }

        return $answer->excerpt();
    }

    /** A 404 with a body in the form the reader asked for, which never repeats the path. */
    public static function namesAMissingPage(Server $web): string
    {
        $seen = [];
        $token = 'rc' . bin2hex(random_bytes(6));
        foreach (['application/json' => 'application/json', 'text/plain, */*' => 'text/plain'] as $accept => $type) {
            $answer = $web->ask('GET', "/$token/%3Cb%3E?q=$token", ['Accept' => $accept]);
            $wrong = match (true) {
                $answer->status !== 404 => 'it is not a 404',
                trim($answer->body) === '' => 'its body is empty',
                str_contains($answer->body, $token) || str_contains($answer->body, '<b>') => 'it repeats the path',
                !str_starts_with($answer->type, $type) => "the reader asked for $type",
                $type === 'application/json' && !\is_array($answer->json()) => 'its JSON cannot be read',
                default => null,
            };
            if ($wrong !== null) {
                throw new Regression("$wrong: " . $answer->excerpt());
            }
            $seen[] = $answer->excerpt();
        }

        return implode(' and ', $seen);
    }
}
