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

/** Several capabilities in one house: installed as a person would, used through every surface, and taken back. */
final class ComposedStack
{
    /** Two sets that applications install together: what operates a house, and what serves its traffic. */
    private const STACKS = [
        'operate' => ['milpa/auth', 'milpa/admin', 'milpa/agent', 'milpa/devtools', 'milpa/mcp-server', 'milpa/openapi'],
        'serve' => ['milpa/sql', 'milpa/idempotency-receipts', 'milpa/forms', 'milpa/roadrunner', 'milpa/telemetry', 'milpa/webhooks'],
    ];

    /** State of a running house. It is not part of what a person takes back. */
    private const RUNTIME = ['vendor', 'var', 'storage'];

    /**
     * The packages that are there first, and the ones added after them and taken back at the end.
     *
     * A capability is added to its siblings and taken back alone. A package every house has cannot be taken
     * back, so with it the whole stack is.
     *
     * @param string $choice     `operate`, `serve`, or `auto` for the one that has the package
     * @param bool   $everywhere whether the template already brings the package
     *
     * @return array{list<string>, list<string>}
     */
    public static function of(string $choice, string $package, bool $everywhere): array
    {
        if ($choice === 'auto') {
            $choice = \in_array($package, self::STACKS['serve'], true) ? 'serve' : 'operate';
        }
        $stack = self::STACKS[$choice] ?? throw new Incomplete("There is no stack «{$choice}»: write operate, serve or auto.");

        return $everywhere ? [[], $stack] : [array_values(array_diff($stack, [$package])), [$package]];
    }

    /**
     * Compose both in a house that can sign, prove its surfaces and take back what was added.
     *
     * @param list<string> $siblings
     * @param list<string> $added
     * @param string|null  $candidate null when the same proof runs without one
     */
    public static function prove(House $house, array $siblings, array $added, ?string $candidate, Verdict $verdict): void
    {
        $stack = [...$siblings, ...$added];
        if (!$verdict->check('the house answers before anything is added', static function () use ($house): string {
            $house->sowProbe();

            return Server::on($house->root, WebProof::reads(...));
        })) {
            return;
        }
        if (!self::enable($house, $siblings, $verdict)) {
            return;
        }
        $before = self::photograph($house);
        if (!self::enable($house, $added, $verdict)) {
            return;
        }
        if ($candidate !== null && !$verdict->check('the house runs the candidate', static fn (): string => $candidate . ' ' . $house->holds($candidate))) {
            return;
        }

        $verdict->check('one lock holds the whole stack', static function () use ($house, $stack): string {
            $missing = array_diff($stack, array_keys($house->locked()));

            return $missing === [] ? \count($house->locked()) . ' packages' : throw new Regression('composer.lock does not have ' . implode(', ', $missing));
        });
        $verdict->check('no class is defined twice', static function () use ($house): string {
            $outcome = $house->composer('dump-autoload', '--dry-run', '--optimize', '--strict-ambiguous', '--no-interaction');

            return $outcome->exit === 0 ? 'the autoloader is not ambiguous' : throw new Regression($outcome->excerpt());
        });
        if (\in_array('milpa/devtools', $stack, true)) {
            $verdict->check('the doctor finds the service healthy', static fn (): string => self::doctor($house));
        }
        self::terminal($house, $verdict);
        self::protocol($house, \in_array('milpa/mcp-server', $stack, true), $verdict);
        self::web($house, $stack, $verdict);
        if (array_diff(Isolation::NEEDS, $stack) === []) {
            $verdict->check('a worker keeps its requests apart', static fn (): string => Isolation::prove($house));
        }
        $verdict->check('what was added can be taken back', static fn (): string => self::takeBack($house, $before, \in_array('milpa/admin', $added, true)));
    }

    /** @param list<string> $packages */
    private static function enable(House $house, array $packages, Verdict $verdict): bool
    {
        foreach ($packages as $package) {
            if (!$verdict->check("enable $package", static function () use ($house, $package): string {
                $result = $house->result('capabilities:enable', $package, '--sign');
                // It boots twice: with the packages, and with what the package registers, when it registers something.
                $packages = \is_array($result['composer'] ?? null) ? $result['composer']['house_boots'] ?? null : null;
                if ($packages !== true || ($result['house_boots'] ?? true) !== true || ($result['plugins_refused'] ?? null) !== []) {
                    unset($result['unlocked'], $result['hint'], $result['catalogue']);
                    throw new Regression("the house did not take $package whole: " . json_encode($result, \JSON_UNESCAPED_SLASHES));
                }

                return ($house->locked()[$package] ?? 'enabled') . ', and the house boots';
            })) {
                return false;
            }
        }

        return true;
    }

    /**
     * The diagnosis of the house itself, which `--ci` makes fail when nobody would be answered.
     *
     * A runtime that came before that flag is asked what it knows, and the line says that it was.
     */
    private static function doctor(House $house): string
    {
        $help = $house->coa('doctor', '--help');
        if ($help->exit !== 0) {
            throw new Regression("`coa doctor --help` ended in {$help->exit}: " . $help->excerpt());
        }
        if (preg_match('/(?<![\w-])--ci(?![\w-])/', $help->out) !== 1) {
            $outcome = $house->coa('doctor');

            return $outcome->exit === 0 ? 'exit 0, from a doctor without --ci' : throw new Regression("`coa doctor` ended in {$outcome->exit}: " . $outcome->excerpt(1200));
        }
        $outcome = $house->coa('doctor', '--ci', '--json');
        $report = json_decode($outcome->out, true);
        if ($outcome->exit !== 0 || !\is_array($report) || ($report['ci_ok'] ?? null) !== true) {
            throw new Regression("`coa doctor --ci --json` ended in {$outcome->exit}: " . $outcome->excerpt(1200));
        }

        return 'exit 0 and ci_ok';
    }

    private static function terminal(House $house, Verdict $verdict): void
    {
        $verdict->check('the terminal reads', static function () use ($house): string {
            $result = $house->result('rcread', '--item=A');

            return $result === ['seen' => 'A'] ? 'seen A' : throw new Regression('`coa rcread --item=A` answered ' . json_encode($result));
        });
        $verdict->check('an unsigned command writes nothing', static function () use ($house): string {
            $outcome = $house->coa('rcwrite', '--item=A', '--json');
            $wrote = $house->wrote();
            if ($wrote || $outcome->exit !== 1) {
                throw new Regression("`coa rcwrite` without --sign ended in {$outcome->exit}: " . $outcome->excerpt());
            }

            return $outcome->excerpt(120);
        });
    }

    private static function protocol(House $house, bool $on, Verdict $verdict): void
    {
        $messages = '';
        foreach ([
            ['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'release-candidate', 'version' => '1']]],
            ['method' => 'notifications/initialized'],
            ['id' => 2, 'method' => 'tools/list', 'params' => new \stdClass()],
            ['id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'rcread', 'arguments' => ['item' => 'A']]],
            ['id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'rcwrite', 'arguments' => ['item' => 'A']]],
        ] as $message) {
            $messages .= json_encode(['jsonrpc' => '2.0'] + $message) . "\n";
        }
        if (!$on) {
            $verdict->check('MCP stays off', static function () use ($house, $messages): string {
                $outcome = $house->mcp($messages);

                return $outcome->exit !== 0 && $outcome->out === '' ? $outcome->excerpt(120) : throw new Regression("nobody enabled MCP, and it ended in {$outcome->exit}: " . $outcome->excerpt());
            });

            return;
        }

        $verdict->check('MCP reads and refuses', static function () use ($house, $messages): string {
            $outcome = $house->mcp($messages);
            $wrote = $house->wrote();
            $results = [];
            foreach (explode("\n", trim($outcome->out)) as $line) {
                $answer = json_decode($line, true);
                if (!\is_array($answer) || !isset($answer['id'])) {
                    throw new Regression('a line of its output is not an answer: ' . mb_strcut($line, 0, 200));
                }
                $results[$answer['id']] = $answer['result'] ?? null;
            }
            $tools = array_column($results[2]['tools'] ?? [], 'name');
            $said = static fn (int $id): mixed => json_decode($results[$id]['content'][0]['text'] ?? '', true);
            $wrong = match (true) {
                $outcome->exit !== 0 => "it ended in {$outcome->exit}",
                array_keys($results) !== [1, 2, 3, 4] => 'it answered ' . \count($results) . ' of 4 calls',
                !isset($results[1]['protocolVersion']) => 'it did not complete the handshake',
                array_diff(['rcread', 'rcwrite'], $tools) !== [] => 'it does not list both operations',
                ($said(3)['success'] ?? null) !== true || ($said(3)['data'] ?? null) !== ['seen' => 'A'] => 'the read answered ' . json_encode($said(3)),
                $wrote || ($said(4)['success'] ?? null) !== false => 'an unsigned write answered ' . json_encode($said(4)),
                default => null,
            };
            if ($wrong !== null) {
                throw new Regression("$wrong: " . $outcome->excerpt(200));
            }

            return \count($tools) . ' tools, one read answered and one unsigned write refused';
        });
    }

    /** @param list<string> $stack */
    private static function web(House $house, array $stack, Verdict $verdict): void
    {
        $verdict->check('the web', static function () use ($house, $stack, $verdict): string {
            $openapi = \in_array('milpa/openapi', $stack, true);
            if ($openapi) {
                $house->result('http:openapi', '--path=/openapi.json', '--sign');
            }

            return Server::on($house->root, static function (Server $web) use ($house, $stack, $openapi, $verdict): string {
                $verdict->check('the web reads', static fn (): string => WebProof::reads($web));
                $verdict->check('an unsigned web write is refused', static fn (): string => WebProof::refusesAnUnsignedWrite($house, $web));
                $verdict->check('a truncated body is refused', static fn (): string => WebProof::refusesATruncatedBody($web));
                $verdict->check('a failure keeps its reason', static fn (): string => WebProof::keepsTheReasonOfAFailure($web));
                $verdict->check('a missing page is legible', static fn (): string => WebProof::namesAMissingPage($web));
                $verdict->check('a HEAD is its GET without the body', static fn (): string => WebProof::answersHeadWithoutABody($web));
                if ($openapi) {
                    $verdict->check('OpenAPI describes what is exposed', static function () use ($web): string {
                        $document = $web->ask('GET', '/openapi.json')->json();
                        $paths = \is_array($document) ? array_keys($document['paths'] ?? []) : [];
                        sort($paths);

                        return $paths === ['/rcread', '/rcwrite'] ? implode(' and ', $paths) : throw new Regression('it describes ' . json_encode($paths));
                    });
                }
                if (\in_array('milpa/admin', $stack, true)) {
                    $verdict->check('the panel answers', static function () use ($web): string {
                        $panel = $web->ask('GET', '/milpa/admin', ['Accept' => 'text/html']);

                        return $panel->status === 200 && str_starts_with($panel->type, 'text/html') ? '200 ' . $panel->type : throw new Regression($panel->excerpt());
                    });
                }

                return 'served and stopped';
            });
        });
    }

    /** @return array{files: array<string, string>, texts: array<string, string>, installed: array<string, string>, commands: list<string>} */
    private static function photograph(House $house): array
    {
        $files = Files::hashes($house->root, self::RUNTIME);
        $texts = [];
        foreach (array_keys($files) as $file) {
            if (self::isDeclaration($file)) {
                $texts[$file] = (string) file_get_contents("$house->root/$file");
            }
        }

        return ['files' => $files, 'texts' => $texts, 'installed' => $house->installed(), 'commands' => $house->commands()];
    }

    /**
     * Put back the files a person versions, install from the lock, and compare the whole house.
     *
     * There is no command that disables a capability, so this is what a person does: revert the change and install.
     * It is exact only when enabling wrote nowhere else.
     *
     * @param array{files: array<string, string>, texts: array<string, string>, installed: array<string, string>, commands: list<string>} $before
     */
    private static function takeBack(House $house, array $before, bool $panel): string
    {
        foreach (array_keys(Files::hashes($house->root, self::RUNTIME)) as $file) {
            if (self::isDeclaration($file) && !isset($before['texts'][$file])) {
                unlink("$house->root/$file");
            }
        }
        foreach ($before['texts'] as $file => $text) {
            Files::write("$house->root/$file", $text);
        }
        $after = Files::hashes($house->root, self::RUNTIME);
        $left = array_keys(array_diff_assoc($after, $before['files']) + array_diff_key($before['files'], $after));
        if ($left !== []) {
            throw new Regression('enabling also changed ' . implode(', ', \array_slice($left, 0, 5)) . ', outside config/ and the Composer files.');
        }
        $install = $house->composer('install', '--no-interaction', '--no-progress');
        if ($install->exit === 100) {
            throw new Incomplete('composer install could not reach a server: ' . $install->excerpt());
        }
        if ($install->exit !== 0) {
            throw new Regression("composer install ended in {$install->exit}: " . $install->excerpt());
        }
        $packages = array_keys(array_diff_assoc($house->installed(), $before['installed']) + array_diff_key($before['installed'], $house->installed()));
        if ($packages !== []) {
            throw new Regression('vendor/ is not the one of before: ' . implode(', ', $packages));
        }
        if ($house->commands() !== $before['commands']) {
            throw new Regression('the house does not offer the commands of before.');
        }
        Server::on($house->root, static function (Server $web) use ($panel): void {
            WebProof::reads($web);
            if ($panel && $web->ask('GET', '/milpa/admin')->status !== 404) {
                throw new Regression('the panel still answers.');
            }
        });

        return \count($after) . ' files, ' . \count($before['installed']) . ' packages and ' . \count($before['commands']) . ' commands as before';
    }

    private static function isDeclaration(string $file): bool
    {
        return \in_array($file, ['composer.json', 'composer.lock'], true) || str_starts_with($file, 'config/');
    }
}
