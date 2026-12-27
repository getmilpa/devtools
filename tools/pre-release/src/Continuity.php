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
 * Houses born with an earlier template, on the packages of the candidate.
 *
 * `composer update` changes vendor/ and leaves the files of the template as they were born. Such a house has to
 * keep answering or be stopped with a reason before it takes the change (`HttpTemplates` in milpa/app-runtime);
 * going dark, or being stopped while it works, are the two ways to be wrong.
 */
final class Continuity
{
    /** One template from each side of 0.60.0, the milpa/http it was born with and the file it is told about. */
    private const TEMPLATES = [
        '0.59.3' => ['http' => '0.6.2', 'named' => 'public/index.php'],
        '0.63.0' => ['http' => '0.7.0', 'named' => 'src/Plugins/OperationsHttpPlugin/OperationsHttpPlugin.php'],
    ];

    /** Asks the runtime of a house about a template, in a process of its own. */
    private const QUESTION = <<<'PHP'
        require $argv[1] . '/vendor/autoload.php';
        $ask = Milpa\AppRuntime\Framework\HttpTemplates::class;
        if (!class_exists($ask)) { echo json_encode(['gone' => true]); exit; }
        $refused = null;
        try { $ask::refuseWhatStopsAnswering($argv[3]); } catch (Throwable $why) { $refused = $why->getMessage(); }
        echo json_encode(['warnings' => $ask::warnings($argv[2]), 'refused' => $refused]);
        PHP;

    /**
     * Take the templates as they were published, without their packages.
     *
     * @param list<string> $composer
     *
     * @return array<string, array{tree: string, http: string, named: string}>
     */
    public static function fetch(string $directory, array $composer = ['composer']): array
    {
        mkdir($directory, 0777, true);
        $templates = [];
        foreach (self::TEMPLATES as $version => $template) {
            $tree = "$directory/$version";
            $outcome = Process::run([...$composer, 'create-project', '--no-install', '--no-scripts', '--no-plugins', '--no-interaction', '--no-progress', "milpa/framework:$version", $tree], $directory);
            if ($outcome->exit !== 0) {
                throw new Incomplete("milpa/framework $version could not be fetched: " . $outcome->excerpt());
            }
            $templates[$version] = ['tree' => $tree] + $template;
        }

        return $templates;
    }

    /**
     * Ask about the house itself, which is new, and then about each template on its packages.
     *
     * @param array<string, array{tree: string, http: string, named: string}> $templates
     */
    public static function prove(House $house, array $templates, Verdict $verdict): void
    {
        $verdict->check('a new house hears nothing about old files', static function () use ($house): string {
            $bench = Files::temporary('new');
            try {
                $says = self::asked($house, $house->root, self::withPackagesOf($house, $house->root, $bench));
            } finally {
                Files::remove($bench);
            }
            if ($says['refused'] !== null || $says['warnings'] !== []) {
                throw new Regression('the template of today is called old: ' . implode(' ', [...$says['warnings'], $says['refused'] ?? '']));
            }

            return 'no warning and no refusal';
        });

        foreach ($templates as $version => $template) {
            $bench = Files::temporary('old');
            try {
                self::judge($house, (string) $version, $template, $bench, $verdict);
            } finally {
                Files::remove($bench);
            }
        }
    }

    /** @param array{tree: string, http: string, named: string} $template */
    private static function judge(House $house, string $version, array $template, string $bench, Verdict $verdict): void
    {
        $says = null;
        $verdict->check("a house born with $version is not left dark", static function () use ($house, $template, $bench, &$says): string {
            $born = "$bench/house";
            Files::copy($template['tree'], $born);
            mkdir("$born/vendor/composer", 0777, true);
            Files::write("$born/vendor/composer/installed.json", (string) json_encode(['packages' => [['name' => 'milpa/http', 'version' => 'v' . $template['http']]]]));
            $updated = self::withPackagesOf($house, $template['tree'], $born);
            $says = self::asked($house, $born, $updated);
            $dark = self::dark(new House($updated));

            return match (true) {
                $dark === null && $says['refused'] === null => 'it answers',
                $dark !== null && $says['refused'] !== null => "stopped before it goes dark ($dark): " . mb_strcut($says['refused'], 0, 160),
                $dark === null => throw new Regression('it would answer, and it is stopped: ' . $says['refused']),
                default => throw new Regression("nobody stops it, and $dark"),
            };
        });
        if (\is_array($says)) {
            $verdict->check("a house born with $version is told which file is old", static function () use ($says, $template): string {
                foreach ($says['warnings'] as $warning) {
                    if (str_contains($warning, $template['named'])) {
                        return $template['named'];
                    }
                }
                throw new Regression("no warning names {$template['named']}.");
            });
        }
    }

    /** The tree of a template with vendor/ from the house, where the runtime prepares one before it takes it. */
    private static function withPackagesOf(House $house, string $template, string $born): string
    {
        $updated = $born . '/var/boot-candidates/' . bin2hex(random_bytes(8));
        mkdir($updated, 0777, true);
        foreach (array_diff((array) scandir($template), ['.', '..', 'vendor', 'var', 'composer.json', 'composer.lock']) as $entry) {
            Files::copy("$template/$entry", "$updated/$entry");
        }
        foreach (['vendor', 'composer.json', 'composer.lock'] as $entry) {
            Files::copy("$house->root/$entry", "$updated/$entry");
        }
        mkdir("$updated/var");

        return $updated;
    }

    /** What stops this house from doing its work, or null when nothing does. */
    private static function dark(House $house): ?string
    {
        $house->sowProbe();

        return Server::on($house->root, static function (Server $web) use ($house): ?string {
            try {
                WebProof::reads($web);
            } catch (Regression $dark) {
                return $dark->getMessage();
            }
            // Answering is not enough: a house that lost its refusals is worse than a dark one.
            WebProof::refusesAnUnsignedWrite($house, $web);

            return null;
        });
    }

    /** @return array{warnings: list<string>, refused: string|null} */
    private static function asked(House $house, string $born, string $updated): array
    {
        $outcome = Process::run([\PHP_BINARY, '-r', self::QUESTION, '--', $house->root, $born, $updated], $house->root);
        $says = json_decode($outcome->out, true);
        if (\is_array($says) && ($says['gone'] ?? false) === true) {
            throw new Regression('milpa/app-runtime no longer has HttpTemplates, which is what stops an old house in time.');
        }
        if ($outcome->exit !== 0 || !\is_array($says) || !\is_array($says['warnings'] ?? null)) {
            throw new Regression('HttpTemplates did not answer: ' . $outcome->excerpt());
        }

        return ['warnings' => array_values(array_map(strval(...), $says['warnings'])), 'refused' => \is_string($says['refused'] ?? null) ? $says['refused'] : null];
    }
}
