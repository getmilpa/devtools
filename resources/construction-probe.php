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

/*
 * Boots the house at argv[1] the way its front controller does and asks its container for the class in
 * argv[2] — when a route of that house names the class as its controller, or when the class is a booted
 * plugin owning routed controllers — because `ContainerHandlerResolver` → `$container->get()` is how the
 * house builds them. For bare class-string service registrations on Symfony `ContainerBuilder`
 * (`registerService($id, Service::class)`), it verifies instantiability and zero-argument constructibility
 * via pure `ReflectionClass` without executing service constructors or lazy factories. Of a class that
 * declares itself an operation it derives the contract, listed by a plugin or not. One JSON object on
 * STDOUT is the whole answer; whatever the house prints while booting is held and discarded.
 *
 * Run as a child of {@see \Milpa\DevTools\Operations\ConstructionProbe}: a boot that fatals must kill this
 * process, never the operation that asked (greenhouse decisions/0541).
 */

$requireIsolated = static fn (string $file): mixed => require $file;
$loadAppConfig = static function (string $appRoot) use ($requireIsolated): array {
    /** @var mixed $loaded */
    $loaded = is_file($appRoot . '/config/app.php') ? $requireIsolated($appRoot . '/config/app.php') : [];
    $loadedConfig = \is_array($loaded) ? $loaded : [];
    if (class_exists(\Milpa\AppRuntime\Config\MachineOverlay::class)) {
        $loadedConfig = \Milpa\AppRuntime\Config\MachineOverlay::sobre($loadedConfig, $appRoot);
    }
    if (class_exists(\Milpa\AppRuntime\Config\SecretOverlay::class)) {
        $loadedConfig = \Milpa\AppRuntime\Config\SecretOverlay::sobre($loadedConfig, $appRoot);
    }

    return $loadedConfig;
};

// Isolated child worker mode for plugin boot-order independence checks: boots one plugin order in a
// fresh process so helper-file `require`s, `exit()`, or blocking locks never corrupt the parent probe.
if (($argv[1] ?? '') === '--boot-order-worker') {
    ini_set('display_errors', 'stderr');
    ob_start();
    $workerFinished = false;
    register_shutdown_function(static function () use (&$workerFinished): void {
        if (!$workerFinished) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }
    });
    $emitWorker = static function (array $payload) use (&$workerFinished): never {
        $workerFinished = true;
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        fwrite(\STDOUT, (string) json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        exit(0);
    };
    $workerRoot = rtrim((string) ($argv[2] ?? ''), '/');
    $request = json_decode((string) stream_get_contents(\STDIN), true);
    if ($workerRoot === '' || !\is_array($request) || !\is_array($request['plugins'] ?? null) || !\is_string($request['target'] ?? null)) {
        $emitWorker(['status' => 'other', 'service' => '']);
    }
    /** @var list<class-string> $workerPlugins */
    $workerPlugins = array_values(array_filter($request['plugins'], 'is_string'));
    $targetClass = ltrim($request['target'], '\\');
    $targetFile = \is_string($request['target_file'] ?? null) ? $request['target_file'] : '';
    try {
        require $workerRoot . '/vendor/autoload.php';
        $trustedContainerFiles = [];
        foreach ([
            \Milpa\Container\DIContainer::class,
            \Symfony\Component\DependencyInjection\Container::class,
            \Symfony\Component\DependencyInjection\ContainerBuilder::class,
        ] as $trustedClass) {
            if (class_exists($trustedClass) && \is_string($tf = (new \ReflectionClass($trustedClass))->getFileName())) {
                $trustedContainerFiles[$tf] = true;
            }
        }
        $serviceNotFoundFile = class_exists(\Milpa\Exceptions\ServiceNotFoundException::class)
            && \is_string($snf = (new \ReflectionClass(\Milpa\Exceptions\ServiceNotFoundException::class))->getFileName())
            ? $snf
            : null;
        $isTrustedContainerException = static function (\Throwable $e) use ($trustedContainerFiles, $serviceNotFoundFile): bool {
            $file = $e->getFile();
            if (isset($trustedContainerFiles[$file])) {
                return true;
            }
            if ($serviceNotFoundFile !== null && $file === $serviceNotFoundFile) {
                $first = $e->getTrace()[0] ?? null;

                return \is_array($first) && \is_string($first['file'] ?? null) && isset($trustedContainerFiles[$first['file']]);
            }

            return false;
        };
        $extractServiceId = static function (\Throwable $e) use ($isTrustedContainerException): string {
            $sanitize = static function (string $raw): string {
                $candidate = ltrim(rtrim($raw, ':.,;'), '\\');

                return $candidate !== '' && \strlen($candidate) <= 255 && preg_match('/^[A-Za-z0-9_\\\\.:-]+$/', $candidate) === 1 ? $candidate : '';
            };
            if ($isTrustedContainerException($e)) {
                foreach ([
                    '/^Service "([^"]+)" is not registered in the container\.$/',
                    '/You have requested a non-existent service "([^"]+)"/',
                    '/^Cannot auto-resolve abstract class or interface: (\S+)$/',
                    '/^Class (\S+) does not exist$/',
                    '/^Cannot resolve parameter \$[^ ]+ for class (\S+)/',
                ] as $pattern) {
                    if (preg_match($pattern, $e->getMessage(), $match) === 1 && ($id = $sanitize($match[1])) !== '') {
                        return $id;
                    }
                }
            }
            foreach ($e->getTrace() as $frame) {
                $frameClass = $frame['class'] ?? null;
                if (($frame['function'] ?? null) === 'get'
                    && \is_string($frameClass)
                    && is_a($frameClass, \Psr\Container\ContainerInterface::class, true)
                    && isset($frame['args'][0])
                    && \is_string($frame['args'][0])
                    && ($id = $sanitize($frame['args'][0])) !== '') {
                    return $id;
                }
            }

            return '';
        };
        $originatesInTargetBoot = static function (\Throwable $e) use ($targetClass, $targetFile): bool {
            $sawTarget = $targetFile !== '' && $e->getFile() === $targetFile;
            $sawTargetBoot = false;
            foreach ($e->getTrace() as $frame) {
                $frameClass = \is_string($frame['class'] ?? null) ? ltrim($frame['class'], '\\') : '';
                $frameFn = \is_string($frame['function'] ?? null) ? $frame['function'] : '';
                if ($frameClass === $targetClass) {
                    $sawTarget = true;
                    $sawTargetBoot = $sawTargetBoot || $frameFn === 'boot';
                } elseif ($frameFn === 'boot' && $frameClass !== '' && is_subclass_of($frameClass, \Milpa\Interfaces\Plugin\PluginInterface::class)) {
                    if (!is_subclass_of($targetClass, $frameClass)) {
                        return false;
                    }
                    $sawTargetBoot = true;
                }
            }

            return $sawTargetBoot || ($sawTarget && $e->getFile() === $targetFile);
        };
        $freshBoot = $requireIsolated($workerRoot . '/config/boot.php');
        if (!\is_array($freshBoot) || !($freshBoot['container'] ?? null) instanceof \Milpa\Interfaces\Di\DIContainerInterface) {
            $emitWorker(['status' => 'other', 'service' => '']);
        }
        $bootContainer = $freshBoot['container'];
        if (class_exists(\Milpa\AppRuntime\Support\CapabilityDefaults::class)
            && method_exists(\Milpa\AppRuntime\Support\CapabilityDefaults::class, 'beforePlugins')) {
            \Milpa\AppRuntime\Support\CapabilityDefaults::beforePlugins($bootContainer);
        }
        if (class_exists(\Milpa\ToolRuntime\ToolRegistry::class)) {
            $toolRegistry = new \Milpa\ToolRuntime\ToolRegistry(new \Psr\Log\NullLogger());
            if (!$bootContainer->has(\Milpa\ToolRuntime\ToolRegistry::class)) {
                $bootContainer->registerService(\Milpa\ToolRuntime\ToolRegistry::class, $toolRegistry);
            }
            if (interface_exists(\Milpa\Interfaces\Tooling\ToolRegistryInterface::class)
                && !$bootContainer->has(\Milpa\Interfaces\Tooling\ToolRegistryInterface::class)) {
                $bootContainer->registerService(\Milpa\Interfaces\Tooling\ToolRegistryInterface::class, $toolRegistry);
            }
        }
        $workerConfig = \is_array($request['config'] ?? null) ? $request['config'] : $loadAppConfig($workerRoot);
        \Milpa\Runtime\Kernel::boot([
            'root' => $workerRoot,
            'plugins' => $workerPlugins,
            'config' => $workerConfig,
            'container' => $bootContainer,
        ]);
        $emitWorker(['status' => 'ok', 'service' => '']);
    } catch (\Throwable $e) {
        if (($e instanceof \Psr\Container\NotFoundExceptionInterface || $e instanceof \Milpa\Exceptions\ContainerResolutionException)
            && isset($originatesInTargetBoot, $extractServiceId)
            && $originatesInTargetBoot($e)) {
            $emitWorker(['status' => 'missing', 'service' => $extractServiceId($e)]);
        }
        $emitWorker(['status' => 'other', 'service' => '']);
    }
}

$root = rtrim((string) ($argv[1] ?? ''), '/');
$class = (string) ($argv[2] ?? '');

// Reserve emergency headroom so even an OOM fatal during controller construction can emit the fallback JSON.
$oomReserve = str_repeat(' ', 65536);
/** @var (\Closure(): array<string, mixed>)|null $fallback */
$fallback = null;

/** @param array<string, mixed> $answer */
$say = static function (array $answer) use (&$fallback): never {
    $fallback = null;
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    fwrite(\STDOUT, (string) json_encode($answer, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    exit(0);
};

// A throwable or fatal can include application data even on its first line. Public reasons
// identify only the stage. Use the same vocabulary on normal and shutdown paths.
$phase = 'boot';
$failed = static function () use ($say, &$phase): never {
    $reason = match ($phase) {
        'surface' => 'route and command inspection failed',
        'declaration' => 'operation declaration inspection failed',
        'collaborators' => 'operation collaborator inspection failed',
        'construction' => 'controller construction failed',
        default => 'house boot failed',
    };
    $say(['booted' => false, 'reason' => $reason]);
};
register_shutdown_function(static function () use ($say, $failed, &$fallback, &$oomReserve): void {
    if ($fallback !== null) {
        $oomReserve = '';
        $emit = $fallback;
        $fallback = null;
        $say($emit());
    }
    $error = error_get_last();
    if ($error !== null && \in_array($error['type'], [\E_ERROR, \E_PARSE, \E_CORE_ERROR, \E_COMPILE_ERROR, \E_USER_ERROR], true)) {
        $failed();
    }
});

// ONE MESSAGE IS PUBLIC: the one the contract of a declared operation writes, out of class, parameter and type names.
// The class of the exception is not enough to know it by — an app can throw the same one with anything inside — so it
// is known by the file that threw it.
$contractSays = static fn (\Throwable $error): ?string => $error instanceof \Milpa\Command\Declaration\DeclarationException
    && $error->getFile() === (new \ReflectionClass(\Milpa\Command\Declaration\DeclaredOperation::class))->getFileName()
        ? $error->getMessage() : null;
$isOperation = static function () use ($class): bool {
    try {
        return $class !== '' && class_exists($class) && class_exists(\Milpa\Command\Declaration\DeclaredOperation::class)
            && (new \ReflectionClass($class))->getAttributes(\Milpa\Command\Declaration\Operation::class) !== [];
    } catch (\Throwable) {
        return false;
    }
};
// Deriving asks for no collaborator: that there is a way to ask is all the contract wants to know here. This one could
// be told the name of a parameter, as the entry of an operation over several entities is: what the entry that lists the
// operation can tell apart is judged where that entry is read, and not here.
$derive = static function () use ($class, &$kernel): void {
    \Milpa\Command\Declaration\DeclaredOperation::from($class, static fn (string $type, string $parameter = ''): object => $kernel->container()->get($type));
};

ini_set('display_errors', 'stderr');
ob_start();

$usedAppKernel = false;
try {
    require $root . '/vendor/autoload.php';

    if (!class_exists(\Milpa\Runtime\Kernel::class) || !is_file($root . '/config/boot.php')) {
        $say(['booted' => false, 'reason' => 'this app is not a milpa/runtime house (no Kernel or no config/boot.php)']);
    }

    if (class_exists(\Milpa\AppRuntime\Support\AppKernel::class)) {
        // The kernel `public/index.php` and `bin/coa` boot. It also registers the defaults a plugin counts on while its
        // routes are collected, and a house booted without them can fail where the served one does not.
        $usedAppKernel = true;
        $kernel = \Milpa\AppRuntime\Support\AppKernel::boot($root);
    } else {
        // A house without that kernel: what the human wrote, then what the machine wrote, then the machine's secrets.
        // A boot() that reads config sees what the request sees.
        $config = $loadAppConfig($root);

        /** @var array{container: \Milpa\Interfaces\Di\DIContainerInterface, plugins: list<class-string>} $boot */
        $boot = $requireIsolated($root . '/config/boot.php');
        $kernel = \Milpa\Runtime\Kernel::boot([
            'root' => $root,
            'plugins' => $boot['plugins'],
            'config' => $config,
            'container' => $boot['container'],
        ]);
        $boot['container']->registerService(\Milpa\Runtime\Kernel::class, $kernel);
    }
} catch (\Throwable $error) {
    $said = $contractSays($error);
    if ($said === null) {
        $failed();
    }
    // A house stops at its first broken declaration, which need not be that of the class asked about. When that class
    // is an operation whose own contract holds, and what stopped the house does not name it, the defect is elsewhere.
    $elsewhere = false;
    if ($isOperation()) {
        try {
            $derive();
            $elsewhere = preg_match('/(?<![\w\\\\])' . preg_quote($class, '/') . '(?![\w\\\\])/', $said) !== 1;
        } catch (\Throwable $own) {
            $said = $contractSays($own) ?? $said;
        }
    }
    $say(['booted' => false, 'reason' => $said, 'declaration_error' => true, 'elsewhere' => $elsewhere]);
}

// WITH NO CLASS TO BUILD, THE HOUSE IS ASKED FOR ITS WHOLE ROUTE TABLE (greenhouse decisions/0567, slice BV-2):
// what `make` needs to know before scaffolding a route — whether something already answers there.
if ($class === '') {
    $phase = 'surface';
    try {
        $served = array_map(
            static fn (\Milpa\Http\Routing\Route $route): array => [
                'method' => implode('|', array_map(static fn (\Milpa\Http\HttpMethod $m): string => $m->value, $route->methods)),
                'path' => $route->path,
                'name' => (string) ($route->name ?? ''),
            ],
            $kernel->router()->routes(),
        );
        $commands = array_values(array_unique(array_map(
            static fn (object $command): string => (string) $command->name,
            $kernel->commands(),
        )));
        $say([
            'booted' => true,
            'served' => $served,
            'commands' => $commands,
            'live_plugin_available' => class_exists('Milpa\\AppRuntime\\Web\\LivePlugin'),
        ]);
    } catch (\Throwable) {
        $failed();
    }
}

$repositories = ['Milpa\\Data\\RepositoryInterface', 'Milpa\\Data\\AtomicRepository'];
$formatRoute = static fn (\Milpa\Http\Routing\Route $route): string => implode('|', array_map(static fn (\Milpa\Http\HttpMethod $m): string => $m->value, $route->methods)) . ' ' . $route->path;
$normalizedClass = ltrim($class, '\\');
$routes = [];
foreach ($kernel->router()->routes() as $route) {
    if ($route->handler !== null && ltrim($route->handler->controller, '\\') === $normalizedClass) {
        $routes[] = $formatRoute($route);
    }
}

$container = $kernel->container();
// A repository belongs to one entity under Entity::class . 'Repository', never to the shared interface.
// Record matched keys here and probe registration origins only right before exit so container inspection
// never mutates state observed by controller construction.
$sharedRepositoryKeys = [];
foreach ($repositories as $repoInterface) {
    foreach ([$repoInterface, '\\' . $repoInterface] as $candidateKey) {
        try {
            if ($container->has($candidateKey)) {
                $sharedRepositoryKeys[$repoInterface][] = $candidateKey;
            }
        } catch (\Throwable) {
            // Container inspection errors surface through controller construction below.
        }
    }
}
$sharedRepositories = array_keys($sharedRepositoryKeys);
/** @return string|null raw `(from ...)` origin metadata when the container reports it */
$registrationOriginOf = static function (string $key) use ($container): ?string {
    try {
        // Only called after controller construction, right before process exit; an anonymous sentinel guarantees a redefinition mismatch.
        $container->registerService($key, new class {});
    } catch (\Milpa\Exceptions\ServiceRedefinitionException $e) {
        if (preg_match('/^The service "[^"]+" is already registered with .+? \(from ([^)]+)\), and /', $e->getMessage(), $match) === 1
            && $match[1] !== '' && $match[1] !== '?') {
            return $match[1];
        }
    } catch (\Throwable) {
        // Custom container implementation without ServiceRedefinitionException origin metadata.
    }

    return null;
};
/** @return array<string, string> */
$sharedRepositoryOrigins = static function () use ($sharedRepositoryKeys, $registrationOriginOf): array {
    $origins = [];
    foreach ($sharedRepositoryKeys as $repoInterface => $keys) {
        foreach ($keys as $key) {
            $origin = $registrationOriginOf($key);
            if ($origin !== null) {
                $origins[$repoInterface] = basename($origin);
                break;
            }
        }
    }

    return $origins;
};
$originMatchesPlugin = static function (string $origin, string|false $pluginFile): bool {
    if (!\is_string($pluginFile) || $pluginFile === '') {
        return false;
    }
    $filePart = (string) preg_replace('/:\d+$/', '', $origin);
    if ($filePart === '') {
        return false;
    }
    $pluginDir = \dirname($pluginFile);
    if (str_contains($filePart, '/') || str_contains($filePart, '\\')) {
        $normOrigin = str_replace('\\', '/', $filePart);
        $normPluginFile = str_replace('\\', '/', $pluginFile);
        $normPluginDir = rtrim(str_replace('\\', '/', $pluginDir), '/') . '/';

        return $normOrigin === $normPluginFile
            || str_ends_with($normPluginFile, '/' . ltrim($normOrigin, '/'))
            || str_starts_with($normOrigin, $normPluginDir);
    }

    return $filePart === basename($pluginFile) || is_file($pluginDir . '/' . $filePart);
};
// Bare class-string definitions registered on Symfony `ContainerBuilder` (`registerService($id, Foo::class)`).
// Stored as a list of records (never keyed by `$serviceId`) so numeric ids like `'42'` stay strings.
// Instances (`set()`) and lazy factories (`DIContainer::$factories`) are excluded, so inspection never invokes
// service constructors or factories.
/** @var list<array{id: string, target: string}> $allBareDefs */
$allBareDefs = [];
try {
    $rawContainer = $container->getContainer();
    if ($rawContainer instanceof \Symfony\Component\DependencyInjection\ContainerBuilder) {
        foreach ($rawContainer->getDefinitions() as $id => $def) {
            $serviceId = (string) $id;
            $normId = ltrim($serviceId, '\\');
            if ($serviceId === '' || $serviceId === 'service_container' || \in_array($normId, $repositories, true)
                || $def->isSynthetic() || $def->isAutowired() || $def->getArguments() !== [] || $def->getFactory() !== null) {
                continue;
            }
            $rawClass = $def->getClass();
            $targetClass = ltrim(\is_string($rawClass) && $rawClass !== '' ? $rawClass : $serviceId, '\\');
            if ($targetClass !== '') {
                $allBareDefs[] = ['id' => $serviceId, 'target' => $targetClass];
            }
        }
    }
} catch (\Throwable) {
    // Custom container without Symfony ContainerBuilder definitions.
}
$asked = [];
/**
 * @param list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}> $serviceFailures
 *
 * @return array<string, mixed>
 */
$serviceMetaOf = static fn (array $serviceFailures): array => $serviceFailures === []
    ? []
    : (['service' => $serviceFailures[0]['service'], 'service_failures' => $serviceFailures]
        + (isset($serviceFailures[0]['target_class']) ? ['target_class' => $serviceFailures[0]['target_class']] : []));
/**
 * @param list<string>                                                                                                                                         $targetRoutes
 * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>                     $extraFailures
 * @param list<array{parameter: string, type: string}>                                                                                                         $extraUnresolvable
 * @param list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}> $extraServiceFailures
 * @param array{plugin: string, service: string, error: string}|null                                                                                           $bootOrderFailure
 *
 * @return array<string, mixed>
 */
$sharedRepositoryFailure = static function (array $targetRoutes, array $extraFailures = [], array $extraUnresolvable = [], bool $takesRepository = false, array $extraServiceFailures = [], ?array $bootOrderFailure = null) use (&$asked, $sharedRepositories, $sharedRepositoryOrigins, $serviceMetaOf): array {
    $origins = $sharedRepositoryOrigins();

    return [
        'booted' => true,
        'routes' => $targetRoutes,
        'built' => false,
        'error' => 'shared repository interface registered in container',
        'unresolvable' => $extraUnresolvable,
        'shared_repositories' => $sharedRepositories,
    ]
        + ($origins !== [] ? ['shared_repository_origins' => $origins] : [])
        + ($takesRepository ? ['controller_takes_repository' => true] : [])
        + ($extraFailures !== [] ? ['controller' => $extraFailures[0]['controller'], 'failures' => $extraFailures] : [])
        + $serviceMetaOf($extraServiceFailures)
        + ($bootOrderFailure !== null ? ['boot_order_failure' => $bootOrderFailure] : [])
        + $asked;
};
/**
 * @param list<string>                                                                                                                                         $allRoutes
 * @param list<string>                                                                                                                                         $failedRoutes
 * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>                     $failures
 * @param list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}> $serviceFailures
 * @param list<array{parameter: string, type: string}>                                                                                                         $failedUnresolvable
 * @param array{plugin: string, service: string, error: string}|null                                                                                           $bootOrderFailure
 *
 * @return array<string, mixed>
 */
$buildFailurePayload = static function (array $allRoutes, array $failedRoutes, array $failures, array $serviceFailures, array $failedUnresolvable, ?array $bootOrderFailure = null) use (&$asked, $sharedRepositories, $sharedRepositoryFailure, $serviceMetaOf): array {
    if ($sharedRepositories !== []) {
        return $sharedRepositoryFailure($allRoutes, $failures, $failedUnresolvable, false, $serviceFailures, $bootOrderFailure);
    }
    $reportedRoutes = ($failures === [] && $serviceFailures === [] && $bootOrderFailure !== null) ? $allRoutes : $failedRoutes;

    return [
        'booted' => true,
        'routes' => $reportedRoutes,
        'built' => false,
        'error' => match (true) {
            $failures !== [] => 'controller construction failed',
            $serviceFailures !== [] => 'registered service construction failed',
            default => 'plugin boot failed when booted before earlier sibling plugins',
        },
        'unresolvable' => $failedUnresolvable,
    ]
        + ($failures !== [] ? ['controller' => $failures[0]['controller'], 'failures' => $failures] : [])
        + $serviceMetaOf($serviceFailures)
        + ($bootOrderFailure !== null ? ['boot_order_failure' => $bootOrderFailure] : [])
        + $asked;
};

// Arm shutdown fallback before `$isOperation()` autoloads `$class`, so a compile-time fatal (such as an
// incompatible interface signature) in a bare-registered service or shared-repo controller fails closed.
$knownPlugins = [];
foreach ($kernel->plugins() as $plugin) {
    $knownPlugins[ltrim($plugin::class, '\\')] = true;
}
/** @var list<array{id: string, target: string}> $targetBareDefs */
$targetBareDefs = [];
if ($routes === [] && $normalizedClass !== '' && !\in_array($normalizedClass, $repositories, true) && !isset($knownPlugins[$normalizedClass])) {
    foreach ($allBareDefs as $entry) {
        if (ltrim($entry['id'], '\\') === $normalizedClass || $entry['target'] === $normalizedClass) {
            $targetBareDefs[] = $entry;
        }
    }
}
if ($targetBareDefs !== []) {
    $firstService = ltrim($targetBareDefs[0]['id'], '\\');
    $firstTarget = $targetBareDefs[0]['target'];
    $fallback = static fn (): array => $buildFailurePayload([], [], [], [['service' => $firstService, 'target_class' => $firstTarget, 'error' => 'registered service construction failed', 'unresolvable' => []]], []);
} elseif ($routes !== [] && $sharedRepositories !== []) {
    $fallback = static fn (): array => $sharedRepositoryFailure($routes);
}

// A DECLARED OPERATION NO PLUGIN LISTS YET has been derived by nobody: the first house that listed it would not boot.
$phase = 'declaration';
$targetIsOperation = $isOperation();
$fallback = null;
if ($targetIsOperation) {
    try {
        $derive();
    } catch (\Throwable $error) {
        $said = $contractSays($error);
        if ($said === null) {
            $failed();
        }
        $say(['booted' => true, 'reason' => $said, 'declaration_error' => true, 'elsewhere' => false]);
    }
}

// WHAT AN OPERATION'S run() WORKS THROUGH IS HANDED BY THE ENTRY THAT LISTS IT (greenhouse evidence/1154). The house
// resolves each collaborator of `run()` with the resolver `DeclaredOperation::from()` was given in the plugin's
// `operations()` — at the call, and nowhere before it: an operation written against something that entry cannot
// hand landed green and failed at its first call. So the same act is done here, without running `run()`: the
// resolver is asked for each type it would be asked for, and as it would be. It is closed over by the handler of the operation, and
// that is where it is read.
$phase = 'collaborators';
$operation = null;
foreach ($kernel->commands() as $command) {
    $handler = $command->handler ?? null;
    if (!$handler instanceof \Closure) {
        continue;
    }
    $closed = (new \ReflectionFunction($handler))->getStaticVariables();
    if (!\is_string($closed['class'] ?? null) || ltrim($closed['class'], '\\') !== ltrim($class, '\\') || !\is_array($closed['collaborators'] ?? null)) {
        continue;
    }
    $resolve = $closed['resolve'] ?? null;
    // A resolver that takes it is told the name of each parameter too (milpa/command 0.32.3): the handler closes over
    // the names it tells, and over none when the type is all it says. It is asked here with what it is asked there.
    $names = \is_array($closed['names'] ?? null) ? $closed['names'] : [];
    $seenRepos = 0;
    $runParams = class_exists($class) && method_exists($class, 'run') ? (new \ReflectionMethod($class, 'run'))->getParameters() : [];
    $unhanded = [];
    foreach ($closed['collaborators'] as $position => $type) {
        // Who is running it is handed by the surface: no entry is asked for it.
        if (!\is_string($type) || $type === \Milpa\Command\InvocationContext::class) {
            continue;
        }
        $normType = ltrim($type, '\\');
        $told = \is_string($names[$position] ?? null) ? ['parameter' => $names[$position]] : [];
        if (\in_array($normType, $repositories, true) && ++$seenRepos > 1 && $names === []) {
            $param = isset($runParams[$position]) ? ['parameter' => $runParams[$position]->getName()] : [];
            $unhanded[] = [
                'type' => $type,
                'error' => 'the entry only takes the type and cannot distinguish multiple repository parameters — use fn (string $type, string $name): object',
            ] + $param;
            continue;
        }
        if (!class_exists($normType) && !interface_exists($normType)) {
            $unhanded[] = ['type' => $type, 'error' => 'the collaborator type does not exist in this app'] + $told;
            continue;
        }
        try {
            $resolved = $resolve instanceof \Closure ? $resolve($type, ...array_values($told)) : null;
            if (!\is_object($resolved)) {
                $unhanded[] = ['type' => $type, 'error' => 'the entry that lists it gave nothing back'] + $told;
            } elseif (!$resolved instanceof $normType) {
                $unhanded[] = ['type' => $type, 'error' => 'the entry returned ' . $resolved::class . ', which does not implement ' . $normType] + $told;
            }
        } catch (\Milpa\Exceptions\ServiceNotFoundException) {
            $unhanded[] = ['type' => $type, 'error' => 'the collaborator is not registered in the container'] + $told;
        } catch (\Throwable) {
            $unhanded[] = ['type' => $type, 'error' => 'operation collaborator resolution failed'] + $told;
        }
    }
    $operation = ['name' => (string) $command->name, 'handed' => $unhanded === [], 'unhanded' => $unhanded];
    break;
}
$asked = $operation === null ? [] : ['operation' => $operation];

$phase = 'construction';
$controllerTakesRepository = static function (string $target) use ($repositories): bool {
    try {
        $constructor = class_exists($target) ? (new \ReflectionClass($target))->getConstructor() : null;
    } catch (\Throwable) {
        return false;
    }
    foreach ($constructor?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        if ($type instanceof \ReflectionNamedType
            && \in_array(ltrim($type->getName(), '\\'), $repositories, true)) {
            return true;
        }
    }

    return false;
};

// What the container could not fill, named from the constructor: a parameter whose class-typed hint
// nothing registered, registered incompatibly, or failed to build, with no default and no null fallback.
$unresolvableFor = static function (string $target) use ($container): array {
    $unresolvable = [];
    try {
        $constructor = class_exists($target) ? (new \ReflectionClass($target))->getConstructor() : null;
    } catch (\Throwable) {
        return [];
    }
    foreach ($constructor?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()
            || $parameter->isDefaultValueAvailable() || $parameter->allowsNull()) {
            continue;
        }
        $name = $type->getName();
        try {
            $buildable = class_exists($name) && (new \ReflectionClass($name))->isInstantiable();
            if (($container->has($name) || $buildable) && $container->get($name) instanceof $name) {
                continue;
            }
        } catch (\Throwable) {
            // Fall through: the parameter type failed to autoload, reflect, or build.
        }
        $unresolvable[] = ['parameter' => '$' . $parameter->getName(), 'type' => $name];
    }

    return $unresolvable;
};
$tryBuild = static function (string $target) use ($container, $unresolvableFor): array {
    $expectedType = ltrim($target, '\\');
    try {
        $built = $container->get($target);
        if (\is_object($built) && ((!class_exists($expectedType) && !interface_exists($expectedType)) || $built instanceof $expectedType)) {
            return ['ok' => true, 'unresolvable' => []];
        }
    } catch (\Throwable) {
        // Public-reason hygiene: never expose raw exception text.
    }

    return ['ok' => false, 'unresolvable' => $unresolvableFor($expectedType)];
};
/** Pure reflection check of a bare class-string `ContainerBuilder` definition (zero execution). */
$inspectBareService = static function (string $serviceId, string $targetClass): array {
    $expectedType = ltrim($serviceId, '\\');
    $idIsType = false;
    if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/', $expectedType) === 1
        && strcasecmp($expectedType, \Closure::class) !== 0) {
        try {
            $idIsType = class_exists($expectedType) || interface_exists($expectedType);
        } catch (\Throwable) {
            $idIsType = false;
        }
    }
    try {
        if (!class_exists($targetClass)) {
            return ['ok' => false, 'unresolvable' => [], 'id_is_type' => $idIsType];
        }
        $ref = new \ReflectionClass($targetClass);
        $ctor = $ref->getConstructor();
        if ($ref->isAbstract() || $ref->isInterface() || !$ref->isInstantiable() || ($ctor !== null && !$ctor->isPublic())) {
            return ['ok' => false, 'unresolvable' => [], 'id_is_type' => $idIsType];
        }
        if ($expectedType !== $targetClass && $idIsType && !is_a($targetClass, $expectedType, true)) {
            return ['ok' => false, 'unresolvable' => [], 'id_is_type' => $idIsType];
        }
        $required = $ctor?->getNumberOfRequiredParameters() ?? 0;
        if ($ctor === null || $required === 0) {
            return ['ok' => true, 'unresolvable' => [], 'id_is_type' => $idIsType];
        }
        $params = [];
        foreach (array_slice($ctor->getParameters(), 0, $required) as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType) {
                $name = ltrim($type->getName(), '\\');
                $typeName = ($type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? '?' : '') . $name;
            } else {
                $typeName = $type !== null ? (string) $type : 'mixed';
            }
            $params[] = ['parameter' => '$' . $parameter->getName(), 'type' => $typeName];
        }

        return ['ok' => false, 'unresolvable' => $params, 'id_is_type' => $idIsType];
    } catch (\Throwable) {
        // Public-reason hygiene: ParseError or autoload throwable fails closed without leaking exception text.
        return ['ok' => false, 'unresolvable' => [], 'id_is_type' => $idIsType];
    }
};
/**
 * Index all actually-booted plugins once: class, source file, namespace prefix, and instances.
 *
 * @return array<string, array{class: string, file: string, prefix: string, instances: list<object>}>
 */
$collectBootedPlugins = static function () use ($kernel): array {
    $bootedNames = array_flip($kernel->bootedPluginNames());
    $info = [];
    foreach ($kernel->plugins() as $plugin) {
        $pluginClass = ltrim($plugin::class, '\\');
        $ref = new \ReflectionClass($plugin);
        $meta = class_exists(\Milpa\Attributes\PluginMetadata::class)
            ? $ref->getAttributes(\Milpa\Attributes\PluginMetadata::class)
            : [];
        if ($meta !== [] && !isset($bootedNames[$meta[0]->newInstance()->name])) {
            continue;
        }
        $info[$pluginClass] ??= [
            'class' => $pluginClass,
            'file' => \is_string($file = $ref->getFileName()) ? $file : '',
            'prefix' => ($at = strrpos($pluginClass, '\\')) === false ? '' : substr($pluginClass, 0, $at + 1),
            'instances' => [],
        ];
        $info[$pluginClass]['instances'][] = $plugin;
    }

    return $info;
};
/**
 * @param array{class: string, file: string, prefix: string, instances: list<object>} $targetInfo
 *
 * @return array<string, list<string>>
 */
$pluginRoutesByController = static function (array $targetInfo) use ($kernel, $formatRoute): array {
    $registered = [];
    foreach ($targetInfo['instances'] as $plugin) {
        if (interface_exists(\Milpa\Runtime\Http\RouteProviderInterface::class)
            && $plugin instanceof \Milpa\Runtime\Http\RouteProviderInterface) {
            try {
                foreach ($plugin->routes() as $pluginRoute) {
                    if ($pluginRoute->handler !== null) {
                        $registered[ltrim($pluginRoute->handler->controller, '\\')] = true;
                    }
                }
            } catch (\Throwable) {
                // Non-idempotent routes() on a second call must not abort to unjudged; keep partial/prefix scan.
            }
        }
    }
    $prefix = $targetInfo['prefix'];
    $byController = [];
    foreach ($kernel->router()->routes() as $route) {
        if ($route->handler === null) {
            continue;
        }
        $controller = ltrim($route->handler->controller, '\\');
        if (($prefix !== '' && str_starts_with($controller, $prefix)) || isset($registered[$controller])) {
            $byController[$controller][] = $formatRoute($route);
        }
    }

    return $byController;
};
$mergeUnresolvable = static function (array &$targetList, array &$seen, array $incoming): void {
    foreach ($incoming as $entry) {
        $key = $entry['parameter'] . "\0" . $entry['type'];
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $targetList[] = $entry;
        }
    }
};
// Inspects bare class-string service definitions under a fail-closed shutdown fallback so autoload compile fatals
// cannot bypass controller, shared-repository, or service guards.
$probeServices = static function (array $serviceDefs, array $allRoutes, array $failedRoutes, array $failures, array &$failedUnresolvable, array &$seenUnresolvable) use ($inspectBareService, $mergeUnresolvable, $buildFailurePayload, &$fallback): array {
    $serviceFailures = [];
    foreach ($serviceDefs as $entry) {
        $serviceId = $entry['id'];
        $targetClass = $entry['target'];
        $originMeta = isset($entry['origin']) && \is_string($entry['origin']) && $entry['origin'] !== '' ? ['origin' => $entry['origin']] : [];
        $normService = ltrim($serviceId, '\\');
        $fallback = static fn (): array => $buildFailurePayload(
            $allRoutes,
            $failedRoutes,
            $failures,
            [...$serviceFailures, ['service' => $normService, 'target_class' => $targetClass, 'error' => 'registered service construction failed', 'unresolvable' => []] + $originMeta],
            $failedUnresolvable,
        );
        $attempt = $inspectBareService($serviceId, $targetClass);
        if ($attempt['ok']) {
            continue;
        }
        $mergeUnresolvable($failedUnresolvable, $seenUnresolvable, $attempt['unresolvable']);
        $serviceFailures[] = [
            'service' => $normService,
            'target_class' => $targetClass,
            'id_is_type' => $attempt['id_is_type'],
            'error' => 'registered service construction failed',
            'unresolvable' => $attempt['unresolvable'],
        ] + $originMeta;
    }
    $fallback = null;

    return $serviceFailures;
};

// Run a single boot-order trial in a short-bounded isolated child PHP worker so `require` of helper
// files, `exit()`, or blocking file locks can never crash or corrupt the parent probe.
$attemptBootWithOrder = static function (array $pluginOrder, ?array $freshConfig, string $targetClass, string $targetFile) use ($root): array {
    $payload = json_encode(
        ['plugins' => $pluginOrder, 'config' => $freshConfig, 'target' => $targetClass, 'target_file' => $targetFile],
        \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
    );
    if (!\is_string($payload)) {
        $payload = json_encode(
            ['plugins' => $pluginOrder, 'config' => null, 'target' => $targetClass, 'target_file' => $targetFile],
            \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
        );
    }
    if (!\is_string($payload)) {
        return ['status' => 'other', 'service' => ''];
    }
    $cmd = 'timeout 10 ' . escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' --boot-order-worker ' . escapeshellarg($root);
    $proc = @proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!\is_resource($proc)) {
        return ['status' => 'other', 'service' => ''];
    }
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($proc);
    $decoded = $exit === 0 ? json_decode($out, true) : null;
    if (!\is_array($decoded) || !\is_string($decoded['status'] ?? null) || !\in_array($decoded['status'], ['ok', 'missing', 'other'], true)) {
        return ['status' => 'other', 'service' => ''];
    }

    return ['status' => $decoded['status'], 'service' => \is_string($decoded['service'] ?? null) ? $decoded['service'] : ''];
};
$confirmAppKernelSiblingOrigin = static function (string $service, array $movedAfter, array $bootedPluginInfo) use ($registrationOriginOf, $originMatchesPlugin): bool {
    if ($service === '') {
        return false;
    }
    $origin = null;
    foreach ([$service, '\\' . $service] as $candidateKey) {
        $origin = $registrationOriginOf($candidateKey);
        if ($origin !== null) {
            break;
        }
    }
    foreach ($movedAfter as $siblingClass) {
        if ($origin !== null && isset($bootedPluginInfo[$siblingClass]) && $originMatchesPlugin($origin, $bootedPluginInfo[$siblingClass]['file'])) {
            return true;
        }
    }

    return false;
};
$probeBootOrder = static function (string $targetClass, array $bootedPluginInfo) use ($kernel, $container, $usedAppKernel, $attemptBootWithOrder, $confirmAppKernelSiblingOrigin): ?array {
    $isCoreOrStarter = static fn (string $cls): bool => str_starts_with($cls, 'Milpa\\') || $cls === 'App\\Plugins\\HelloPlugin\\HelloPlugin';
    $configured = array_map(static fn (object $p): string => ltrim($p::class, '\\'), $kernel->plugins());
    $targetIndex = array_search($targetClass, $configured, true);
    if ($targetIndex === false || $isCoreOrStarter($targetClass)) {
        return null;
    }
    $leadingCore = $movedAfter = [];
    $hasBootedSibling = false;
    foreach (\array_slice($configured, 0, $targetIndex) as $before) {
        if ($isCoreOrStarter($before)) {
            $leadingCore[] = $before;
        } else {
            $movedAfter[] = $before;
            $hasBootedSibling = $hasBootedSibling || isset($bootedPluginInfo[$before]);
        }
    }
    if (!$hasBootedSibling) {
        return null;
    }
    $freshConfig = null;
    try {
        if (class_exists(\Milpa\Runtime\Config::class) && $container->has(\Milpa\Runtime\Config::class)
            && ($cfg = $container->get(\Milpa\Runtime\Config::class)) instanceof \Milpa\Runtime\Config) {
            $freshConfig = $cfg->all();
        }
    } catch (\Throwable) {
        $freshConfig = null;
    }
    $targetFile = $bootedPluginInfo[$targetClass]['file'] ?? '';
    $reordered = [...$leadingCore, $targetClass, ...$movedAfter, ...\array_slice($configured, $targetIndex + 1)];
    $attempt = $attemptBootWithOrder($reordered, $freshConfig, $targetClass, $targetFile);
    if ($attempt['status'] !== 'missing') {
        return null;
    }
    if ($usedAppKernel) {
        $control = $attemptBootWithOrder($configured, $freshConfig, $targetClass, $targetFile);
        if ($control['status'] === 'missing' && $control['service'] === $attempt['service']) {
            return null;
        }
        if ($control['status'] !== 'ok' && $control['status'] !== 'missing'
            && !$confirmAppKernelSiblingOrigin($attempt['service'], $movedAfter, $bootedPluginInfo)) {
            return null;
        }
    }

    return [
        'plugin' => $targetClass,
        'service' => $attempt['service'],
        'error' => 'plugin boot failed when booted before earlier sibling plugins',
    ];
};

if ($routes === []) {
    $failedRoutes = $failedUnresolvable = $seenUnresolvable = $failures = [];
    try {
        $isPlugin = $normalizedClass !== ''
            && class_exists($normalizedClass)
            && !(new \ReflectionClass($normalizedClass))->isAbstract()
            && ((interface_exists(\Milpa\Interfaces\Plugin\PluginInterface::class)
                    && is_subclass_of($normalizedClass, \Milpa\Interfaces\Plugin\PluginInterface::class))
                || (interface_exists(\Milpa\Runtime\Http\RouteProviderInterface::class)
                    && is_subclass_of($normalizedClass, \Milpa\Runtime\Http\RouteProviderInterface::class)));
    } catch (\Throwable) {
        $isPlugin = false;
    }

    if ($isPlugin) {
        $bootedPluginInfo = $collectBootedPlugins();
        if (!isset($bootedPluginInfo[$normalizedClass])) {
            $say(['booted' => true, 'routes' => []] + $asked);
        }
        $byController = $pluginRoutesByController($bootedPluginInfo[$normalizedClass]);
        $allRoutes = $byController === [] ? [] : array_merge(...array_values($byController));
        if ($byController !== []) {
            if ($sharedRepositories !== []) {
                // Arm shutdown fallback so a fatal link/exit/OOM error in any controller cannot open the shared-repository guard.
                $fallback = static fn (): array => $sharedRepositoryFailure($allRoutes);
            }
            foreach ($byController as $controller => $controllerRoutes) {
                $attempt = $tryBuild($controller);
                if ($attempt['ok']) {
                    continue;
                }
                array_push($failedRoutes, ...$controllerRoutes);
                $mergeUnresolvable($failedUnresolvable, $seenUnresolvable, $attempt['unresolvable']);
                $failures[] = [
                    'controller' => $controller,
                    'routes' => $controllerRoutes,
                    'error' => 'controller construction failed',
                    'unresolvable' => $attempt['unresolvable'],
                ];
            }
            $fallback = null;
        }
        // Attribute bare definitions AFTER controller construction (exit-only origin check) across booted plugins:
        // unique plugin class file decides first, then unique id namespace prefix, then unique sibling file.
        $ownerOf = static function (string $normId, ?string $origin) use ($bootedPluginInfo, $originMatchesPlugin): ?string {
            $own = $named = $sibling = [];
            $originBase = $origin !== null ? basename((string) preg_replace('/:\d+$/', '', $origin)) : null;
            foreach ($bootedPluginInfo as $info) {
                if ($originBase !== null && $originBase !== '' && $info['file'] !== '' && $originBase === basename($info['file'])) {
                    $own[] = $info['class'];
                }
                if ($info['prefix'] !== '' && str_starts_with($normId, $info['prefix'])) {
                    $named[] = $info['class'];
                }
                if ($origin !== null && $originMatchesPlugin($origin, $info['file'])) {
                    $sibling[] = $info['class'];
                }
            }
            foreach ([$own, $named, $sibling] as $candidates) {
                if (\count($candidates) === 1) {
                    return $candidates[0];
                }
            }

            return null;
        };
        /** @var list<array{id: string, target: string, origin?: string}> $pluginServices */
        $pluginServices = [];
        foreach ($allBareDefs as $entry) {
            $normId = ltrim($entry['id'], '\\');
            if ($normId === $normalizedClass || $entry['target'] === $normalizedClass || isset($byController[$normId])) {
                continue;
            }
            $origin = $registrationOriginOf($entry['id']);
            if ($ownerOf($normId, $origin) === $normalizedClass) {
                $pluginServices[] = $entry + ($origin !== null ? ['origin' => basename($origin)] : []);
            }
        }
        $serviceFailures = $probeServices($pluginServices, $allRoutes, $failedRoutes, $failures, $failedUnresolvable, $seenUnresolvable);
        $fallback = static fn (): array => ($sharedRepositories !== [] || $failures !== [] || $serviceFailures !== [])
            ? $buildFailurePayload($allRoutes, $failedRoutes, $failures, $serviceFailures, $failedUnresolvable)
            : ($byController === [] && $pluginServices === []
                ? ['booted' => true, 'routes' => []] + $asked
                : ['booted' => true, 'routes' => $allRoutes, 'built' => true] + $asked);
        $bootOrderFailure = $probeBootOrder($normalizedClass, $bootedPluginInfo);
        $fallback = null;
        if ($sharedRepositories !== [] || $failures !== [] || $serviceFailures !== [] || $bootOrderFailure !== null) {
            $say($buildFailurePayload($allRoutes, $failedRoutes, $failures, $serviceFailures, $failedUnresolvable, $bootOrderFailure));
        }
        if ($byController === [] && $pluginServices === []) {
            $say(['booted' => true, 'routes' => []] + $asked);
        }
        $say(['booted' => true, 'routes' => $allRoutes, 'built' => true] + $asked);
    }

    if ($targetBareDefs === []) {
        $say($operation !== null && $sharedRepositories !== []
            ? $sharedRepositoryFailure([])
            : ['booted' => true, 'routes' => []] + $asked);
    }
    $targetWithOrigins = [];
    foreach ($targetBareDefs as $entry) {
        $origin = $registrationOriginOf($entry['id']);
        $targetWithOrigins[] = $entry + ($origin !== null ? ['origin' => basename($origin)] : []);
    }
    $serviceFailures = $probeServices($targetWithOrigins, [], [], [], $failedUnresolvable, $seenUnresolvable);
    if ($serviceFailures !== []) {
        $say($buildFailurePayload([], [], [], $serviceFailures, $failedUnresolvable));
    }
    $say($operation !== null && $sharedRepositories !== []
        ? $sharedRepositoryFailure([])
        : ['booted' => true, 'routes' => [], 'built' => true, 'service' => $normalizedClass] + $asked);
}

if ($sharedRepositories !== []) {
    // Arm shutdown fallback before invoking the controller constructor or autoloading its class.
    $fallback = static fn (): array => $sharedRepositoryFailure($routes);
}
$attempt = $tryBuild($normalizedClass);
$fallback = null;
if ($sharedRepositories !== []) {
    $say($sharedRepositoryFailure($routes, [], $attempt['ok'] ? [] : $attempt['unresolvable'], $controllerTakesRepository($normalizedClass)));
}
if ($attempt['ok']) {
    $say(['booted' => true, 'routes' => $routes, 'built' => true] + $asked);
}
$say([
    'booted' => true,
    'routes' => $routes,
    'built' => false,
    'error' => 'controller construction failed',
    'unresolvable' => $attempt['unresolvable'],
] + $asked);
