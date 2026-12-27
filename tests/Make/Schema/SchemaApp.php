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

namespace Milpa\DevTools\Tests\Make\Schema;

/** A disposable app over an existing SQLite database: `make` writes into it, and each visit is a new process. */
final class SchemaApp
{
    public readonly string $root;

    /** @param non-empty-string $plugin */
    public function __construct(private readonly string $plugin, string $ddl)
    {
        $this->root = sys_get_temp_dir() . '/milpa-schema-crud-' . bin2hex(random_bytes(6));
        foreach (['config', 'src', 'var', 'vendor'] as $directory) {
            mkdir($this->root . '/' . $directory, 0o777, true);
        }
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->root . '/config/plugins.php', "<?php return [App\\Plugins\\{$plugin}\\{$plugin}::class];\n");
        file_put_contents($this->root . '/config/app.php', "<?php return ['sql' => ['dsn' => 'sqlite:' . __DIR__ . '/../var/app.sqlite']];\n");
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\nrequire_once " . var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n"
            . "spl_autoload_register(static function (string \$c): void { \$f = __DIR__ . '/../src/' . str_replace('\\\\', '/', substr(\$c, 4)) . '.php'; if (str_starts_with(\$c, 'App\\\\') && is_file(\$f)) { require \$f; } });\n");
        $this->database()->exec($ddl);
    }

    public function __destruct()
    {
        if (!is_dir($this->root)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function database(): \PDO
    {
        return new \PDO('sqlite:' . $this->root . '/var/app.sqlite');
    }

    /** @return list<array<string, mixed>> */
    public function rows(string $sql): array
    {
        $statement = $this->database()->query($sql);

        return $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    public function make(string $name, string $table, array $more = []): array
    {
        return self::ask('make.php', [
            'root' => $this->root,
            'input' => ['what' => 'schema-crud', 'plugin' => $this->plugin, 'name' => $name, 'table' => $table, ...$more],
        ]);
    }

    public function path(string $file): string
    {
        return "{$this->root}/src/Plugins/{$this->plugin}/{$file}";
    }

    public function read(string $file): string
    {
        return (string) file_get_contents($this->path($file));
    }

    /** @return array<string, string> every file of the plugin with its SHA-256 */
    public function digests(): array
    {
        $digests = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->path(''), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $digests[substr($file->getPathname(), \strlen($this->path('')))] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($digests);

        return $digests;
    }

    /**
     * One request in a process of its own.
     *
     * @param array{headers?: array<string, string>, body?: string, form?: array<string, mixed>, actor?: ?string, csrf?: string, shell?: bool, host?: string, cookies?: array<string, string>} $with
     */
    public function visit(string $method, string $uri, array $with = []): Answer
    {
        $shell = $with['shell'] ?? false;
        unset($with['shell']);
        // Somebody this app recognises, unless the test says otherwise.
        $request = array_filter(['method' => $method, 'uri' => $uri, 'actor' => 'ana', ...$with], static fn (mixed $value): bool => $value !== null);

        return new Answer(...self::ask('visit.php', [
            'root' => $this->root,
            'plugin' => "App\\Plugins\\{$this->plugin}\\{$this->plugin}",
            'shell' => $shell,
            'requests' => [$request],
        ])[0]);
    }

    /**
     * The operation of that name, called as the terminal calls it: with no request.
     *
     * @param array<string, mixed> $input
     *
     * @return array{operation: array<string, mixed>, effects: array<string, mixed>, result: array<string, mixed>}
     */
    public function call(string $operation, array $input): array
    {
        return self::ask('visit.php', [
            'root' => $this->root,
            'plugin' => "App\\Plugins\\{$this->plugin}\\{$this->plugin}",
            'requests' => [],
            'call' => [$operation, $input],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<array-key, mixed>
     */
    private static function ask(string $script, array $input): array
    {
        $process = proc_open([\PHP_BINARY, __DIR__ . '/' . $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));
        // Not JSON: a test may send bytes that are not text.
        fwrite($pipes[0], serialize($input));
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException("{$script} died: {$err}{$out}");
        }

        return json_decode($out, true, flags: \JSON_THROW_ON_ERROR);
    }
}
