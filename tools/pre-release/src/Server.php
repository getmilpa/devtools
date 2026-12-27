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

/**
 * PHP's own server on a house, through a router that signs each answer and counts the files it loaded.
 *
 * The signature is what tells this house from another process that already had the port.
 */
final class Server
{
    /** @var resource */
    private $process;

    private int $asked = 0;

    /** @param resource $process */
    private function __construct($process, private readonly string $bench, private readonly int $port, private readonly string $nonce)
    {
        $this->process = $process;
    }

    /**
     * Serve a house for as long as the callback runs.
     *
     * @template T
     *
     * @param \Closure(self): T $use
     *
     * @return T
     */
    public static function on(string $root, \Closure $use): mixed
    {
        $server = self::start($root);
        try {
            return $use($server);
        } finally {
            proc_terminate($server->process, 9);
            proc_close($server->process);
            Files::remove($server->bench);
        }
    }

    /**
     * Ask, and follow nothing.
     *
     * @param array<string, string> $headers
     */
    public function ask(string $method, string $path, array $headers = [], ?string $body = null): Response
    {
        $lines = ["$method $path HTTP/1.0", 'Host: localhost:' . $this->port, 'Connection: close'];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        if ($body !== null) {
            $lines[] = 'Content-Length: ' . \strlen($body);
        }
        $socket = @stream_socket_client("tcp://127.0.0.1:$this->port", $code, $error, 5);
        if ($socket === false) {
            throw new Incomplete("The server of the house does not take connections: $error.");
        }
        stream_set_timeout($socket, 30);
        fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
        $text = (string) stream_get_contents($socket);
        fclose($socket);
        ++$this->asked;

        [$head, $content] = explode("\r\n\r\n", $text, 2) + [1 => ''];
        if (preg_match('~^HTTP/\S+ (\d{3})~', $head, $status) !== 1) {
            throw new Regression("$method $path got no HTTP answer.");
        }
        if (!str_contains($head, "\r\nX-Release-Candidate: $this->nonce")) {
            throw new Incomplete("$method $path was not answered by this house.");
        }

        return new Response(
            (int) $status[1],
            preg_match('~\r\nContent-Type: *([^\r\n]+)~i', $head, $type) === 1 ? $type[1] : '',
            $content,
            preg_match('~\r\nContent-Length: *(\d+) *(?:\r\n|\z)~i', $head, $length) === 1 ? (int) $length[1] : null,
        );
    }

    /**
     * How many PHP files each request loaded, in order. The count is written after the answer, so it is waited for.
     *
     * @return list<int>
     */
    public function loads(): array
    {
        $limit = microtime(true) + 5;
        do {
            $lines = is_file("$this->bench/loads") ? file("$this->bench/loads", \FILE_IGNORE_NEW_LINES) : [];
            if ($lines !== false && \count($lines) === $this->asked) {
                return array_map(intval(...), $lines);
            }
            usleep(5000);
        } while (microtime(true) < $limit);

        throw new Incomplete("The house answered $this->asked requests and did not count the files of all of them.");
    }

    private static function start(string $root): self
    {
        if (!is_file("$root/public/router.php")) {
            throw new Incomplete("$root has no public/router.php to serve.");
        }
        $bench = Files::temporary('web');
        $nonce = bin2hex(random_bytes(8));
        Files::write("$bench/router.php", strtr((string) file_get_contents(\dirname(__DIR__) . '/stubs/watched-router.php.stub'), [
            "'{{loads}}'" => var_export("$bench/loads", true),
            "'{{nonce}}'" => var_export($nonce, true),
            "'{{router}}'" => var_export("$root/public/router.php", true),
        ]));

        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = $free === false ? 0 : (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        if ($free === false || $port === 0) {
            throw new Incomplete('No port is free on this machine.');
        }
        fclose($free);

        $log = ['file', "$bench/log", 'a'];
        $process = proc_open([\PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public", "$bench/router.php"], [['file', '/dev/null', 'r'], $log, $log], $pipes, $root, Process::environment([]));
        if ($process === false) {
            throw new Incomplete('PHP could not start its server.');
        }
        $limit = microtime(true) + 10;
        while (microtime(true) < $limit && proc_get_status($process)['running']) {
            $socket = @stream_socket_client("tcp://127.0.0.1:$port", $code, $error, 1);
            if ($socket !== false) {
                fclose($socket);

                return new self($process, $bench, $port, $nonce);
            }
            usleep(10_000);
        }
        proc_terminate($process, 9);
        proc_close($process);
        throw new Incomplete('PHP could not serve the house: ' . trim((string) file_get_contents("$bench/log")));
    }
}
