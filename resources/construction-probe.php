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
 * argv[2] — but only when a route of that house names the class as its controller, because that is the
 * only way the house ever builds it (`ContainerHandlerResolver` → `$container->get()`). Of a class that declares
 * itself an operation it derives the contract, listed by a plugin or not. One JSON object on STDOUT is the whole
 * answer; whatever the house prints while booting is held and discarded.
 *
 * Run as a child of {@see \Milpa\DevTools\Operations\ConstructionProbe}: a boot that fatals must kill this
 * process, never the operation that asked (greenhouse decisions/0541).
 */

$root = rtrim((string) ($argv[1] ?? ''), '/');
$class = (string) ($argv[2] ?? '');

/** @param array<string, mixed> $answer */
$say = static function (array $answer): never {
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
register_shutdown_function(static function () use ($failed): void {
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
    $unhanded = [];
    foreach ($closed['collaborators'] as $position => $type) {
        // Who is running it is handed by the surface: no entry is asked for it.
        if (!\is_string($type) || $type === \Milpa\Command\InvocationContext::class) {
            continue;
        }
        $told = \is_string($names[$position] ?? null) ? ['parameter' => $names[$position]] : [];
        try {
            if (!$resolve instanceof \Closure || !\is_object($resolve($type, ...array_values($told)))) {
                $unhanded[] = ['type' => $type, 'error' => 'the entry that lists it gave nothing back'] + $told;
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
$routes = [];
foreach ($kernel->router()->routes() as $route) {
    if ($route->handler !== null && ltrim($route->handler->controller, '\\') === ltrim($class, '\\')) {
        $routes[] = implode('|', array_map(static fn (\Milpa\Http\HttpMethod $m): string => $m->value, $route->methods)) . ' ' . $route->path;
    }
}
if ($routes === []) {
    $say(['booted' => true, 'routes' => []] + $asked);
}

$container = $kernel->container();
try {
    $built = $container->get($class);
    $say(['booted' => true, 'routes' => $routes, 'built' => \is_object($built)] + $asked);
} catch (\Throwable) {
    // What the container could not fill, named from the constructor: a parameter whose class-typed hint
    // nothing registered and PHP cannot `new`, with no default and no null to fall back on.
    $unresolvable = [];
    $constructor = class_exists($class) ? (new \ReflectionClass($class))->getConstructor() : null;
    foreach ($constructor?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()
            || $parameter->isDefaultValueAvailable() || $parameter->allowsNull()) {
            continue;
        }
        $name = $type->getName();
        $buildable = class_exists($name) && (new \ReflectionClass($name))->isInstantiable();
        if (!$container->has($name) && !$buildable) {
            $unresolvable[] = ['parameter' => '$' . $parameter->getName(), 'type' => $name];
        }
    }
    $say([
        'booted' => true,
        'routes' => $routes,
        'built' => false,
        'error' => 'controller construction failed',
        'unresolvable' => $unresolvable,
    ] + $asked);
}
