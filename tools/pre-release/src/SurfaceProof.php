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

/** The command line and the web of a house, each run as a process of its own. */
final class SurfaceProof
{
    /** A help longer than a screen stops being one. The longest measured has 12 lines. */
    private const HELP_LINES = 24;

    /** Prove every answer; none depends on another. */
    public static function prove(House $house, Verdict $verdict): void
    {
        $before = Files::hashes($house->root, ['vendor']);

        $verdict->check('list --json is one document', static fn (): string => \count($house->commands()) . ' commands');
        $verdict->check('serve rehearses on the port it was given', static function () use ($house): string {
            foreach ([['--port', '8770'], ['--port=8770']] as $port) {
                $command = $house->result('serve', '--dry-run', ...$port)['command'] ?? null;
                if (!\is_string($command) || !str_contains($command, '127.0.0.1:8770 ')) {
                    throw new Regression('`serve --dry-run ' . implode(' ', $port) . '` would run ' . json_encode($command));
                }
            }

            return 'with a space and with «=»';
        });
        $verdict->check('foundation:found rehearses with both values', static function () use ($house): string {
            $written = $house->result('foundation:found', '--dry-run', '--domain=demo', '--objective', 'other')['would_write'] ?? null;
            $foundation = \is_array($written) ? $written['foundation'] ?? null : null;
            if (!\is_array($foundation) || ($foundation['domain'] ?? null) !== 'demo' || ($foundation['objective'] ?? null) !== 'other') {
                throw new Regression('it would write ' . json_encode($written));
            }

            return 'domain demo, objective other';
        });
        $verdict->check('http:expose rehearses in a confined house', static function () use ($house): string {
            $trial = $house->result('http:expose', '--operation=capabilities', '--dry-run');
            if (($trial['would_expose'] ?? null) !== ['capabilities'] || ($trial['would_boot'] ?? null) !== true) {
                throw new Regression('it answered ' . json_encode($trial));
            }
            $room = \is_string($trial['boot_room'] ?? null) ? $trial['boot_room'] : '';
            if (preg_match('/\bconfined\b/', $room) !== 1) {
                throw new Incomplete("this machine cannot confine a trial (install bubblewrap and allow user namespaces): $room");
            }

            return $room;
        });
        $verdict->check('an unknown flag is refused', static function () use ($house): string {
            foreach ([['serve'], ['capabilities'], ['http:expose', '--operation=capabilities', '--dry-run']] as $command) {
                self::refused($house, ...[...$command, '--frobnicate']);
            }

            return 'in three commands';
        });
        $verdict->check('--sign takes no value', static fn (): string => self::refused($house, 'capabilities', '--sign=false'));
        $verdict->check('--help is short', static function () use ($house): string {
            $longest = 0;
            foreach (['serve', 'capabilities', 'http:expose', 'foundation:found'] as $command) {
                $help = $house->coa($command, '--help');
                $lines = substr_count(trim($help->out), "\n") + 1;
                if ($help->exit !== 0 || !str_starts_with(trim($help->out), "Usage: php bin/coa $command") || $lines > self::HELP_LINES) {
                    throw new Regression("`$command --help` ended in {$help->exit} with $lines lines: " . mb_strcut(trim($help->out), 0, 120));
                }
                $longest = max($longest, $lines);
            }

            return "$longest lines at most";
        });
        $verdict->check('no rehearsal writes', static function () use ($house, $before): string {
            $changed = array_keys(array_diff_assoc(Files::hashes($house->root, ['vendor']), $before) + array_diff_key($before, Files::hashes($house->root, ['vendor'])));
            if ($changed !== []) {
                throw new Regression('after the rehearsals and refusals these files are not the same: ' . implode(', ', \array_slice($changed, 0, 5)));
            }

            return \count($before) . ' files as they were';
        });

        $verdict->check('the web', static function () use ($house, $verdict): string {
            $house->sowProbe();

            return Server::on($house->root, static function (Server $web) use ($house, $verdict): string {
                $verdict->check('the web reads', static fn (): string => WebProof::reads($web));
                $verdict->check('a missing page is legible', static fn (): string => WebProof::namesAMissingPage($web));
                $verdict->check('a HEAD is its GET without the body', static fn (): string => WebProof::answersHeadWithoutABody($web));
                $verdict->check('an unsigned web write is refused', static fn (): string => WebProof::refusesAnUnsignedWrite($house, $web));

                return 'served and stopped';
            });
        });
    }

    /** It ends in 1, with a reason. 0 would say it ran and 255 that it crashed. */
    private static function refused(House $house, string ...$arguments): string
    {
        $outcome = $house->coa(...$arguments);
        if ($outcome->exit !== 1 || trim($outcome->out . $outcome->err) === '') {
            throw new Regression('`coa ' . implode(' ', $arguments) . "` ended in {$outcome->exit}: " . $outcome->excerpt());
        }

        return $outcome->excerpt(160);
    }
}
