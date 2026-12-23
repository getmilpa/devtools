<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Validators;

use PHPUnit\Framework\TestCase;

/** A separate PSR-4 root and autoloader per validation. */
abstract class ValidationHouseTestCase extends TestCase
{
    private \Closure $loader;

    protected string $root;

    protected string $namespace;

    /** @var list<string> */
    protected array $outsidePaths = [];

    protected function setUp(): void
    {
        $id = bin2hex(random_bytes(4));
        $this->namespace = 'LabParity' . $id;
        $this->root = sys_get_temp_dir() . '/milpa-devtools-parity-' . $id;
        mkdir($this->root . '/src/Plugins', 0o775, true);
        file_put_contents($this->root . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => [$this->namespace . '\\' => 'src/']]]));
        $this->root = (string) realpath($this->root);

        $root = $this->root;
        $namespace = $this->namespace;
        $this->loader = static function (string $class) use ($root, $namespace): void {
            $file = $root . '/src/' . str_replace('\\', '/', substr($class, \strlen($namespace) + 1)) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require $file;
            }
        };
        spl_autoload_register($this->loader);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->loader);
        foreach ($this->outsidePaths as $path) {
            exec('rm -rf ' . escapeshellarg($path));
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param array<string, mixed> $paths
     */
    protected function writeOpenApi(string $name, array $paths): void
    {
        file_put_contents($this->root . '/' . $name, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'paths' => $paths,
        ], JSON_THROW_ON_ERROR));
    }
}
