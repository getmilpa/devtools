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

/**
 * One life of a generated app: boots its kernel, answers the requests given on stdin and ends.
 *
 * A process per visit is what PHP does in production, and here it is also what lets a test read a class again after
 * it was regenerated.
 */

use Composer\InstalledVersions;
use Milpa\Command\CommandProvider;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';
error_reporting(\E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new \ErrorException($message, 0, $level, $file, $line);
});
// PHP's own report of an uncaught exception goes wherever the ini says, and in a log it ends at the NUL that the name of
// an anonymous class carries, before the message. The test reads the message, so it is written here.
set_exception_handler(static function (\Throwable $e): never {
    fwrite(\STDERR, get_debug_type($e) . ": {$e->getMessage()} in {$e->getFile()}:{$e->getLine()}\n");
    exit(1);
});

/** @var array{root: string, plugin: class-string, shell?: bool, requests: list<array{method: string, uri: string, headers?: array<string, string>, body?: string, form?: array<string, mixed>, actor?: string, csrf?: string, host?: string, cookies?: array<string, string>}>, call?: array{string, array<string, mixed>}} $visit */
$visit = unserialize((string) stream_get_contents(\STDIN), ['allowed_classes' => false]);
chdir($visit['root']);
// Composer tells an app where its root is. This autoloader is the package's, so it has to be told of the app's.
$installed = ['root' => ['install_path' => $visit['root']] + InstalledVersions::getRootPackage(), 'versions' => InstalledVersions::getAllRawData()[0]['versions']];
(new ReflectionProperty(InstalledVersions::class, 'canGetVendors'))->setValue(null, false);
InstalledVersions::reload($installed);
spl_autoload_register(static function (string $class) use ($visit): void {
    $file = $visit['root'] . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'App\\') && is_file($file)) {
        require $file;
    }
});
if ($visit['shell'] ?? false) {
    require __DIR__ . '/FormDocumentStandIn.php';
}

$kernel = Kernel::boot(['root' => $visit['root'], 'plugins' => [$visit['plugin']], 'config' => require $visit['root'] . '/config/app.php']);
if (isset($visit['call'])) {
    // The same house as the terminal sees it: what its plugins list, called by name.
    foreach ($kernel->plugins() as $plugin) {
        foreach ($plugin instanceof CommandProvider ? $plugin->operations() : [] as $operation) {
            if ($operation->name === $visit['call'][0]) {
                $said = ['operation' => array_diff_key(get_object_vars($operation), ['handler' => 0, 'effects' => 0]), 'effects' => $operation->effects?->toArray(), 'result' => ($operation->handler)($visit['call'][1])];
            }
        }
    }
    exit(json_encode($said ?? null, \JSON_THROW_ON_ERROR));
}
$app = new RequestHandler($kernel, new Psr17Factory());
$answers = [];
foreach ($visit['requests'] as $given) {
    $request = new ServerRequest($given['method'], ($given['host'] ?? 'http://shop.test') . $given['uri'], $given['headers'] ?? [], $given['body'] ?? '');
    parse_str($request->getUri()->getQuery(), $query);
    $request = $request->withQueryParams($query)->withCookieParams($given['cookies'] ?? []);
    if (isset($given['form'])) {
        // What PHP hands over: a POST arrives parsed, any other method does not.
        $request = $request->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        $request = $given['method'] === 'POST'
            ? $request->withParsedBody($given['form'])
            : $request->withBody((new Psr17Factory())->createStream(http_build_query($given['form'])));
    }
    if (isset($given['actor'])) {
        $request = $request->withAttribute('milpa.auth', (object) ['actor' => (object) ['id' => $given['actor']]]);
    }
    if (isset($given['csrf'])) {
        $request = $request->withAttribute('milpa.csrf_token', $given['csrf']);
    }
    $response = $app->handle($request);
    $answers[] = [
        'status' => $response->getStatusCode(),
        'type' => $response->getHeaderLine('Content-Type'),
        'location' => $response->getHeaderLine('Location'),
        'headers' => array_map(static fn (array $lines): string => implode(', ', $lines), $response->getHeaders()),
        'body' => (string) $response->getBody(),
    ];
}
echo json_encode($answers, \JSON_THROW_ON_ERROR);
