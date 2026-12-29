<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Support;

/**
 * A source file of the house as one open trial holds it: what `workspace` beside `path` means to a reader.
 *
 * It opens nothing {@see SourcePath} and {@see SecretFiles} would not: `var/trials/<workspace>/copy/<path>` is readable
 * without it. It spells that name, and asks both of them twice — of the copy, which is a house with secrets and state of
 * its own, and of the house that holds it (greenhouse decisions/0618).
 */
final class TrialSource
{
    /** The id milpa/app-runtime gives a trial, whole: nothing else may become a segment of a path. */
    private const ID = '/^w[a-f0-9]{12,32}$/D';

    /**
     * The file `$path` names in the copy of the trial `$workspace`, or the reason it is not read.
     *
     * @return array{file: string}|array{error: string}
     */
    public static function find(string $root, mixed $workspace, string $path): array
    {
        if (!\is_string($workspace) || preg_match(self::ID, $workspace) !== 1) {
            return ['error' => 'workspace has to be the id of an open trial, as sandbox:list gives it (w and 12 to 32 hex digits); omit it to read the house'];
        }
        $trial = 'var/trials/' . $workspace . '/copy';
        // What another process replaced can still be in PHP's path cache: what is there is asked of the disk.
        clearstatcache(true);
        $house = realpath($root);
        $copy = $house . '/' . $trial;
        // A LINK ANYWHERE IN THAT NAME makes it another place under a trial's name, so the name has to be its own answer.
        if ($house === false || !is_dir($copy) || realpath($copy) !== $copy) {
            return ['error' => "trial {$workspace} has no copy in this house: it was promoted or discarded, or it is another house's; see sandbox:list, or omit workspace to read the house"];
        }

        $inside = str_starts_with($path, $trial . '/') ? substr($path, \strlen($trial) + 1) : $path;
        $refused = ['error' => "with workspace, path names a file of that trial's copy as the house spells it (src/Plugins/…): not from /, and without .."];
        if (str_starts_with($inside, '/') || \in_array('..', explode('/', str_replace('\\', '/', $inside)), true)) {
            return $refused;
        }
        $file = SourcePath::inside($copy, $inside);
        if ($file === null) {
            return SourcePath::missing($copy, $inside) === null || SourcePath::missing($root, $trial . '/' . $inside) === null
                ? $refused
                : ['error' => "file not found in trial {$workspace}: {$inside} (the trial holds the house as it was when it opened, and what was done in it; omit workspace to read the house)"];
        }

        return match (true) {
            SecretFiles::holds($file, $copy), SecretFiles::holds($file, $root) => ['error' => 'that file of the trial is where its house keeps a secret: it is not read'],
            SourcePath::isHouseState($file, $copy), SourcePath::isHouseState($file, $root) => ['error' => "that path of the trial is the running house's state, not its source: it is not read"],
            default => ['file' => $file],
        };
    }

    /** What to do about a path that names a trial from the top of the disk, or nothing: it is not one of those. */
    public static function way(string $path): string
    {
        return str_starts_with($path, '/var/trials/')
            ? '. The copy of a trial is read without the leading / (var/trials/<workspace>/copy/…), or with its id as workspace and the path inside it (src/Plugins/…)'
            : '';
    }
}
