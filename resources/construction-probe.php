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
 * argv[2] — when a route of that house names the class as its controller, or when the class is a plugin
 * owning routed controllers, because `ContainerHandlerResolver` → `$container->get()` is how the house
 * builds them. Of a class that declares itself an operation it derives the contract, listed by a plugin
 * or not. One JSON object on STDOUT is the whole answer; whatever the house prints while booting is held
 * and discarded.
 *
 * Run as a child of {@see \Milpa\DevTools\Operations\ConstructionProbe}: a boot that fatals must kill this
 * process, never the operation that asked (greenhouse decisions/0541).
 */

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

try {
    require $root . '/vendor/autoload.php';

    if (!class_exists(\Milpa\Runtime\Kernel::class) || !is_file($root . '/config/boot.php')) {
        $say(['booted' => false, 'reason' => 'this app is not a milpa/runtime house (no Kernel or no config/boot.php)']);
    }

    if (class_exists(\Milpa\AppRuntime\Support\AppKernel::class)) {
        // The kernel `public/index.php` and `bin/coa` boot. It also registers the defaults a plugin counts on while its
        // routes are collected, and a house booted without them can fail where the served one does not.
        $kernel = \Milpa\AppRuntime\Support\AppKernel::boot($root);
    } else {
        // A house without that kernel: what the human wrote, then what the machine wrote, then the machine's secrets.
        // A boot() that reads config sees what the request sees.
        /** @var array<string, mixed> $config */
        $config = is_file($root . '/config/app.php') ? require $root . '/config/app.php' : [];
        if (class_exists(\Milpa\AppRuntime\Config\MachineOverlay::class)) {
            $config = \Milpa\AppRuntime\Config\MachineOverlay::sobre($config, $root);
        }
        if (class_exists(\Milpa\AppRuntime\Config\SecretOverlay::class)) {
            $config = \Milpa\AppRuntime\Config\SecretOverlay::sobre($config, $root);
        }

        /** @var array{container: \Milpa\Interfaces\Di\DIContainerInterface, plugins: list<class-string>} $boot */
        $boot = require $root . '/config/boot.php';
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
        $served = [];
        foreach ($kernel->router()->routes() as $route) {
            $served[] = [
                'method' => implode('|', array_map(static fn (\Milpa\Http\HttpMethod $m): string => $m->value, $route->methods)),
                'path' => $route->path,
                'name' => (string) ($route->name ?? ''),
            ];
        }
        $commands = [];
        foreach ($kernel->commands() as $command) {
            $commands[] = (string) $command->name;
        }
        $say([
            'booted' => true,
            'served' => $served,
            'commands' => array_values(array_unique($commands)),
            'live_plugin_available' => class_exists('Milpa\\AppRuntime\\Web\\LivePlugin'),
        ]);
    } catch (\Throwable) {
        $failed();
    }
}

// A DECLARED OPERATION NO PLUGIN LISTS YET has been derived by nobody: the first house that listed it would not boot.
$phase = 'declaration';
if ($isOperation()) {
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
    $repositories = ['Milpa\\Data\\RepositoryInterface', 'Milpa\\Data\\AtomicRepository'];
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
foreach (['Milpa\\Data\\RepositoryInterface', 'Milpa\\Data\\AtomicRepository'] as $repoInterface) {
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
/** @return array<string, string> */
$sharedRepositoryOrigins = static function () use ($container, $sharedRepositoryKeys): array {
    $origins = [];
    foreach ($sharedRepositoryKeys as $repoInterface => $keys) {
        foreach ($keys as $key) {
            try {
                // Only called immediately before process exit; an anonymous sentinel guarantees a redefinition mismatch.
                $container->registerService($key, new class {});
            } catch (\Milpa\Exceptions\ServiceRedefinitionException $e) {
                if (preg_match('/^The service "[^"]+" is already registered with .+? \(from ([^)]+)\), and /', $e->getMessage(), $match) === 1
                    && $match[1] !== '' && $match[1] !== '?') {
                    $origins[$repoInterface] = basename($match[1]);
                    break;
                }
            } catch (\Throwable) {
                // Custom container implementation without ServiceRedefinitionException origin metadata.
            }
        }
    }

    return $origins;
};
/**
 * @param list<string>                                                                                                                     $targetRoutes
 * @param list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}> $extraFailures
 * @param list<array{parameter: string, type: string}>                                                                                     $extraUnresolvable
 *
 * @return array<string, mixed>
 */
$sharedRepositoryFailure = static function (array $targetRoutes, array $extraFailures = [], array $extraUnresolvable = [], bool $takesRepository = false) use ($asked, $sharedRepositories, $sharedRepositoryOrigins): array {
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
        + $asked;
};
$controllerTakesRepository = static function (string $target): bool {
    try {
        $constructor = class_exists($target) ? (new \ReflectionClass($target))->getConstructor() : null;
    } catch (\Throwable) {
        return false;
    }
    foreach ($constructor?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        if ($type instanceof \ReflectionNamedType
            && \in_array(ltrim($type->getName(), '\\'), ['Milpa\\Data\\RepositoryInterface', 'Milpa\\Data\\AtomicRepository'], true)) {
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
    try {
        $built = $container->get($target);
        if (\is_object($built) && ((!class_exists($target) && !interface_exists($target)) || $built instanceof $target)) {
            return ['ok' => true, 'unresolvable' => []];
        }
    } catch (\Throwable) {
        // Public-reason hygiene: never expose raw exception text.
    }

    return ['ok' => false, 'unresolvable' => $unresolvableFor($target)];
};
/** @return array<string, true>|null null when $target is not an actually-booted plugin */
$bootedPluginControllers = static function (string $target) use ($kernel): ?array {
    $bootedNames = array_flip($kernel->bootedPluginNames());
    $booted = false;
    $registered = [];
    foreach ($kernel->plugins() as $plugin) {
        if (ltrim($plugin::class, '\\') !== $target) {
            continue;
        }
        $meta = class_exists(\Milpa\Attributes\PluginMetadata::class)
            ? (new \ReflectionClass($plugin))->getAttributes(\Milpa\Attributes\PluginMetadata::class)
            : [];
        if ($meta !== [] && !isset($bootedNames[$meta[0]->newInstance()->name])) {
            continue;
        }
        $booted = true;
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

    return $booted ? $registered : null;
};
/** @return array<string, list<string>>|null null when $target is not an actually-booted plugin */
$pluginRoutesByController = static function (string $target) use ($kernel, $formatRoute, $bootedPluginControllers): ?array {
    try {
        $isPlugin = $target !== ''
            && class_exists($target)
            && !(new \ReflectionClass($target))->isAbstract()
            && ((interface_exists(\Milpa\Interfaces\Plugin\PluginInterface::class)
                    && is_subclass_of($target, \Milpa\Interfaces\Plugin\PluginInterface::class))
                || (interface_exists(\Milpa\Runtime\Http\RouteProviderInterface::class)
                    && is_subclass_of($target, \Milpa\Runtime\Http\RouteProviderInterface::class)));
    } catch (\Throwable) {
        $isPlugin = false;
    }
    if (!$isPlugin) {
        return null;
    }
    $registered = $bootedPluginControllers($target);
    if ($registered === null) {
        return null;
    }
    $slash = strrpos($target, '\\');
    $prefix = $slash === false ? '' : substr($target, 0, $slash + 1);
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
/** @return array<string, mixed> */
$probePlugin = static function (string $target) use ($asked, $operation, $sharedRepositories, $sharedRepositoryFailure, $tryBuild, $pluginRoutesByController, &$fallback): array {
    $byController = $pluginRoutesByController($target);
    if ($byController === null) {
        return $operation !== null && $sharedRepositories !== []
            ? $sharedRepositoryFailure([])
            : ['booted' => true, 'routes' => []] + $asked;
    }
    $allRoutes = $byController === [] ? [] : array_merge(...array_values($byController));
    if ($byController === []) {
        return $sharedRepositories !== []
            ? $sharedRepositoryFailure([])
            : ['booted' => true, 'routes' => []] + $asked;
    }

    if ($sharedRepositories !== []) {
        // Arm shutdown fallback so a fatal link/exit/OOM error in any controller cannot open the shared-repository guard.
        $fallback = static fn (): array => $sharedRepositoryFailure($allRoutes);
    }
    $failedRoutes = [];
    $failedUnresolvable = [];
    $seenUnresolvable = [];
    $failures = [];
    foreach ($byController as $controller => $controllerRoutes) {
        $attempt = $tryBuild($controller);
        if ($attempt['ok']) {
            continue;
        }
        array_push($failedRoutes, ...$controllerRoutes);
        foreach ($attempt['unresolvable'] as $entry) {
            $key = $entry['parameter'] . "\0" . $entry['type'];
            if (!isset($seenUnresolvable[$key])) {
                $seenUnresolvable[$key] = true;
                $failedUnresolvable[] = $entry;
            }
        }
        $failures[] = [
            'controller' => $controller,
            'routes' => $controllerRoutes,
            'error' => 'controller construction failed',
            'unresolvable' => $attempt['unresolvable'],
        ];
    }
    $fallback = null;
    if ($sharedRepositories !== []) {
        return $sharedRepositoryFailure($allRoutes, $failures, $failedUnresolvable);
    }
    if ($failures === []) {
        return ['booted' => true, 'routes' => $allRoutes, 'built' => true] + $asked;
    }

    return [
        'booted' => true,
        'routes' => $failedRoutes,
        'built' => false,
        'controller' => $failures[0]['controller'],
        'error' => 'controller construction failed',
        'unresolvable' => $failedUnresolvable,
        'failures' => $failures,
    ] + $asked;
};

if ($routes === []) {
    $say($probePlugin($normalizedClass));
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
