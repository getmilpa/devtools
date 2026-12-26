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

namespace Milpa\DevTools\Make\Sql;

/**
 * Finds and opens the database an existing table is read from: the DSN it is given, or else the one the app itself is
 * configured with, in the order the generated screens look for it.
 */
final class AppDatabase
{
    /**
     * Opens it for reading a schema. A SQLite file that is not there is refused, because PDO would create it empty.
     *
     * @param string|null $dsn a PDO DSN with no password in it; a relative SQLite path starts at `$root`
     *
     * @throws \InvalidArgumentException when the DSN carries a password, or the app is configured with no SQL database
     * @throws \RuntimeException         when it cannot be opened
     */
    public static function open(string $root, ?string $dsn): \PDO
    {
        if (!class_exists(\PDO::class)) {
            throw new \RuntimeException('Reading a table needs the PDO extension, and this PHP does not have it');
        }
        if ($dsn !== null && preg_match('/[;:\s](password|pwd)\s*=/i', $dsn) === 1) {
            throw new \InvalidArgumentException("A password does not belong in «dsn»: an argument ends up in logs and in the agent's transcript. Leave dsn out, and the table is read with the `sql` block of config/app.php");
        }
        [$name, $user, $password] = $dsn !== null ? [$dsn, null, null] : self::configured($root);
        $path = str_starts_with($name, 'sqlite:') ? substr($name, 7) : null;
        if ($path !== null) {
            $file = str_starts_with($path, '/') || preg_match('/\A[A-Za-z]:[\/\\\\]/', $path) === 1 ? $path : $root . '/' . $path;
            if (!is_file($file)) {
                throw new \RuntimeException("There is no SQLite database at {$file}");
            }
            $name = 'sqlite:' . $file;
        }

        try {
            return new \PDO($name, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            // The driver's own message may repeat the user and the host, so only what is safe to say travels.
            $driver = explode(':', $name, 2)[0];

            throw new \RuntimeException(\in_array($driver, \PDO::getAvailableDrivers(), true)
                ? "The {$driver} database could not be opened (code {$e->getCode()})"
                : 'This PHP has no PDO driver for that database: enable pdo_sqlite, pdo_mysql or pdo_pgsql');
        }
    }

    /** @return array{string, ?string, ?string} */
    private static function configured(string $root): array
    {
        $file = $root . '/config/app.php';
        $config = is_file($file) ? (static fn (): mixed => require $file)() : [];
        $block = static fn (string $name): array => \is_array($config) && \is_array($config[$name] ?? null) ? $config[$name] : [];
        $text = static fn (array $from, string $key): ?string => \is_string($from[$key] ?? null) ? $from[$key] : null;
        $sql = $block('sql');
        $storage = $block('storage');

        return match (true) {
            $text($sql, 'dsn') !== null => [$text($sql, 'dsn'), $text($sql, 'username'), $text($sql, 'password')],
            ($storage['driver'] ?? null) === 'sqlite' => ['sqlite:' . $text($storage, 'path'), null, null],
            ($storage['driver'] ?? null) === 'mysql' => [(string) $text($storage, 'dsn'), $text($storage, 'user'), $text($storage, 'password')],
            default => ['sqlite:' . $root . '/var/app.sqlite', null, null],
        };
    }
}
