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

namespace Milpa\DevTools\Operations;

use Milpa\DevTools\Doctor\InstalledPackages;
use Milpa\DevTools\Support\RootResolver;

/**
 * Translates familiar Laravel and Symfony idioms into exact Milpa contracts, CLI commands, and
 * opt-in capabilities — inspecting this house's installed packages live so every missing
 * capability names the exact command that enables it (greenhouse decisions/0650).
 */
final class RosettaHandler
{
    /** @var list<string> */
    public const FRAMEWORKS = ['laravel', 'symfony'];

    /**
     * Canonical workflow table mapping Laravel and Symfony patterns to Milpa's built-in libraries
     * and published opt-in capabilities. Core packages declare `capability: null` so
     * `missing_capabilities` only emits commands that `capabilities:enable` genuinely resolves.
     *
     * @var array<string, array{
     *     title: string,
     *     laravel: string,
     *     symfony: string,
     *     milpa: string,
     *     why: string,
     *     packages: list<array{package: string, capability: ?string}>
     * }>
     */
    public const TOPICS = [
        'routing' => [
            'title' => 'Routing, Controllers & Multi-Surface Operations',
            'laravel' => 'routes/api.php + Controller::store() / invokable controllers',
            'symfony' => '#[Route("/items", methods: ["POST"])] on AbstractController',
            'milpa' => '#[Operation(name: "items:create", description: "...", path: "/items", method: "POST|PUT|PATCH|DELETE")] + #[Reads] or #[Mutates(...)] projected automatically to CLI, HTTP, MCP, and TUI, or explicit Route::get/post/put/patch/delete/group/crud + JsonResponse::of()',
            'why' => 'One declared operation replaces duplicate controllers, Artisan commands, and MCP tools while keeping routes explicit.',
            'packages' => [
                ['package' => 'milpa/command', 'capability' => null],
                ['package' => 'milpa/console', 'capability' => null],
                ['package' => 'milpa/http', 'capability' => null],
            ],
        ],
        'validation' => [
            'title' => 'Request Validation, Forms & Input Coercion',
            'laravel' => 'FormRequest::rules() / $request->validate([...])',
            'symfony' => 'symfony/validator #[Assert\\Length], #[Assert\\Email], #[Assert\\Range]',
            'milpa' => 'Typed constructor parameters + #[Length(min:, max:)], #[Range(min:, max:)], #[Pattern(...)], #[Format("email"|"uuid"|"date"|"date-time"|"uri")] enforced by SchemaCoercer (HTTP 422 + CLI/MCP) + php bin/coa make form for a page with its form (milpa/forms)',
            'why' => 'Validation compiles directly into JSON Schema so HTTP, CLI, HTML forms, OpenAPI, and AI agents enforce one exact contract.',
            'packages' => [
                ['package' => 'milpa/command', 'capability' => null],
                ['package' => 'milpa/console', 'capability' => null],
                ['package' => 'milpa/forms', 'capability' => 'forms'],
            ],
        ],
        'auth' => [
            'title' => 'Authentication, Scopes & Access Policies',
            'laravel' => 'Sanctum / Passport + Gate::define() / Policy classes / Spatie Permission',
            'symfony' => 'SecurityBundle + Voters + #[IsGranted(...)]',
            'milpa' => 'milpa/auth (Actor, AuthContext, AuthenticateMiddleware, RequireScope) + #[Needs(scopes: ["domain:action"])] + explicit application policy classes',
            'why' => 'Authorization is fail-closed per request attribute ("milpa.auth") with zero global Auth::user() state.',
            'packages' => [
                ['package' => 'milpa/auth', 'capability' => 'identity'],
            ],
        ],
        'data' => [
            'title' => 'Persistence, SQL Migrations, Entities & Queries',
            'laravel' => 'Eloquent Models + Query Builder + database/migrations',
            'symfony' => 'Doctrine ORM Entities + EntityManager + DoctrineMigrationsBundle',
            'milpa' => 'milpa/data (#[Entity], RepositoryInterface, SchemaDiff) + milpa/sql (transactional PDO, immediateTransaction, versioned migrations + db:status/db:migrate/db:rollback) + optional milpa/filtered-queries (QuerySpec) and milpa/state-machine',
            'why' => 'No ActiveRecord magic or hidden static DB connections; repositories and SQL connections are injected explicitly and swap cleanly in tests.',
            'packages' => [
                ['package' => 'milpa/data', 'capability' => 'persistence'],
                ['package' => 'milpa/sql', 'capability' => 'sql'],
                ['package' => 'milpa/filtered-queries', 'capability' => 'filtered-queries'],
                ['package' => 'milpa/state-machine', 'capability' => 'state-machine'],
            ],
        ],
        'queues' => [
            'title' => 'Background Jobs, Workers & Idempotent Retries',
            'laravel' => 'ShouldQueue Jobs + Horizon + Schedule::command()',
            'symfony' => 'Symfony Messenger + Scheduler component',
            'milpa' => 'milpa/jobs (versioned JobEnvelope, commit-before-ack idempotency ledger, retry/backoff, dead-letter queue, bounded supervisor steps via jobs:status/jobs:work --max=20/jobs:dlq:list/jobs:dlq:retry; pair with host cron/timers for recurring triggers)',
            'why' => 'Async work is opt-in and crash-safe with explicit serialization contracts instead of implicitly serializing ORM models.',
            'packages' => [
                ['package' => 'milpa/jobs', 'capability' => 'jobs'],
            ],
        ],
        'testing' => [
            'title' => 'Feature, HTTP & Contract Testing',
            'laravel' => 'TestCase / Pest + $this->actingAs($user)->postJson(...) + assertUnprocessable()',
            'symfony' => 'WebTestCase + KernelBrowser + $client->loginUser($user)',
            'milpa' => 'milpa/testing: TestApp::boot(plugins: [...])->actingAsScopes("u1", ["items:write"])->post("/items", [...])->assertCreated()->assertNoCookies() + runOperation() + milpa/phpstan-rules',
            'why' => 'Boots a fresh isolated Kernel and DIContainer per test with deterministic FixedClock and zero cross-test global leakage.',
            'packages' => [
                ['package' => 'milpa/testing', 'capability' => 'testing'],
                ['package' => 'milpa/phpstan-rules', 'capability' => 'phpstan-rules'],
            ],
        ],
        'scaffolding' => [
            'title' => 'Code Generation & Diagnostics',
            'laravel' => 'php artisan make:model -mcr / php artisan route:list',
            'symfony' => 'php bin/console make:entity / make:crud / debug:router',
            'milpa' => 'php bin/coa make resource|entity|crud|form|operation|service|controller|plugin|page|migration|job + php bin/coa recipe:list|recipe:plan|recipe:apply + php bin/coa doctor + php bin/coa discover <query>',
            'why' => 'Every scaffold runs deterministic postcondition verifiers and rolls back cleanly if generated code does not satisfy contracts.',
            'packages' => [
                ['package' => 'milpa/devtools', 'capability' => 'devtools'],
            ],
        ],
        'config' => [
            'title' => 'Configuration, Caching & Secrets Hygiene',
            'laravel' => '.env + config/*.php + env() / config() / Cache::get()',
            'symfony' => '.env + config/packages/*.yaml + secrets vault + Cache component',
            'milpa' => 'config/app.php (Milpa\\Runtime\\Config injected via DI) + .milpa/secrets.json (SecretOverlay) + automatic SecretRedaction + optional milpa/cache-config',
            'why' => 'Secrets never travel in versioned config and are automatically redacted before touching agent prompts or session ledgers.',
            'packages' => [
                ['package' => 'milpa/runtime', 'capability' => null],
                ['package' => 'milpa/app-runtime', 'capability' => null],
                ['package' => 'milpa/cache-config', 'capability' => 'cache-config'],
            ],
        ],
        'openapi' => [
            'title' => 'API Documentation & OpenAPI Spec',
            'laravel' => 'Dedoc Scramble / Knuckles Scribe / L5-Swagger annotations',
            'symfony' => 'NelmioApiDocBundle attributes',
            'milpa' => 'milpa/openapi projecting declared Operation inputSchema/outputSchema directly into OpenAPI 3.1 with DriftChecker and native openapi:export / openapi:check CLI operations',
            'why' => 'Zero docblock drift: the exact same Operation schema validated at runtime generates the OpenAPI contract.',
            'packages' => [
                ['package' => 'milpa/openapi', 'capability' => 'openapi'],
            ],
        ],
        'ui' => [
            'title' => 'Server-Driven Interactive UI & Design System',
            'laravel' => 'Blade + Livewire / Filament / Inertia',
            'symfony' => 'Twig + Symfony UX LiveComponent / Turbo',
            'milpa' => 'milpa/live + milpa/live-web + Dynamic UI v2 (screen:declare, component:define, ui:theme:set) over @milpa/design tokens + optional milpa/forms and milpa/admin',
            'why' => 'Agents and developers compose typed, WCAG-verified, XSS-free UI trees and server-signed state without arbitrary HTML/CSS injection.',
            'packages' => [
                ['package' => 'milpa/live', 'capability' => null],
                ['package' => 'milpa/live-web', 'capability' => null],
                ['package' => 'milpa/forms', 'capability' => 'forms'],
                ['package' => 'milpa/admin', 'capability' => 'admin'],
            ],
        ],
        'tenancy' => [
            'title' => 'Multi-Tenancy, Worker Isolation & Web Security',
            'laravel' => 'Global Eloquent Scopes + Route::middleware("throttle:...") + Octane',
            'symfony' => 'Doctrine SQL Filters + RateLimiter component',
            'milpa' => 'Explicit PSR-15 middleware reading milpa.auth actor claims + milpa/request-scope (per-request isolation) + milpa/web-security (CSRF, cookies, rate limiting) + optional milpa/roadrunner',
            'why' => 'Tenant isolation is passed explicitly and reset in finally blocks rather than hidden in ambient static model scopes.',
            'packages' => [
                ['package' => 'milpa/auth', 'capability' => 'identity'],
                ['package' => 'milpa/request-scope', 'capability' => 'request-scope'],
                ['package' => 'milpa/web-security', 'capability' => 'web-security'],
                ['package' => 'milpa/roadrunner', 'capability' => 'roadrunner'],
            ],
        ],
        'governance' => [
            'title' => 'Agent Governance, Sandboxed Trials & Observability',
            'laravel' => 'Ad-hoc MCP servers / custom LLM tool wrappers / Telescope',
            'symfony' => 'Custom console commands exposed via MCP / Profiler',
            'milpa' => 'milpa/agent + milpa/tool-runtime + #[Mutates] EffectProfile ceilings + disposable trials (sandbox:promote) + proposal:raise + optional milpa/mcp-server and milpa/telemetry',
            'why' => 'Authority is declared on the operation and enforced by non-persuadable gates; human judgment stays signed and auditable.',
            'packages' => [
                ['package' => 'milpa/agent', 'capability' => 'agent'],
                ['package' => 'milpa/tool-runtime', 'capability' => null],
                ['package' => 'milpa/mcp-server', 'capability' => 'mcp'],
                ['package' => 'milpa/telemetry', 'capability' => 'telemetry'],
            ],
        ],
    ];

    /**
     * Normalized Laravel and Symfony terms mapped to their Rosetta topic and Milpa discovery terms.
     *
     * @var array<string, array{from: string, topic: string, terms: list<string>}>
     */
    public const SYNONYMS = [
        // Validation
        'formrequest' => ['from' => 'laravel', 'topic' => 'validation', 'terms' => ['SchemaCoercer', 'Length', 'Range', 'Pattern', 'Format', 'milpa/forms']],
        'validator' => ['from' => 'laravel', 'topic' => 'validation', 'terms' => ['SchemaCoercer', 'Length', 'Range', 'Pattern', 'Format']],
        'validation' => ['from' => 'laravel', 'topic' => 'validation', 'terms' => ['SchemaCoercer', 'Length', 'Range', 'Pattern', 'Format']],
        'validates' => ['from' => 'laravel', 'topic' => 'validation', 'terms' => ['SchemaCoercer', 'Length', 'Range', 'Pattern', 'Format']],
        'assert' => ['from' => 'symfony', 'topic' => 'validation', 'terms' => ['SchemaCoercer', 'Length', 'Range', 'Pattern', 'Format']],
        // Data & ORM
        'eloquent' => ['from' => 'laravel', 'topic' => 'data', 'terms' => ['milpa/data', 'RepositoryInterface', 'SchemaDiff', 'milpa/filtered-queries']],
        'model' => ['from' => 'laravel', 'topic' => 'data', 'terms' => ['milpa/data', 'RepositoryInterface']],
        'migration' => ['from' => 'laravel', 'topic' => 'data', 'terms' => ['milpa/sql', 'milpa/data', 'SchemaDiff']],
        'migrations' => ['from' => 'laravel', 'topic' => 'data', 'terms' => ['milpa/sql', 'milpa/data', 'SchemaDiff']],
        'seeder' => ['from' => 'laravel', 'topic' => 'data', 'terms' => ['milpa/data', 'RepositoryInterface']],
        'factory' => ['from' => 'laravel', 'topic' => 'testing', 'terms' => ['milpa/testing', 'TestApp']],
        'querybuilder' => ['from' => 'laravel', 'topic' => 'data', 'terms' => ['milpa/filtered-queries', 'milpa/sql', 'milpa/data']],
        'doctrine' => ['from' => 'symfony', 'topic' => 'data', 'terms' => ['milpa/data', 'milpa/sql', 'RepositoryInterface', 'SchemaDiff']],
        'entitymanager' => ['from' => 'symfony', 'topic' => 'data', 'terms' => ['milpa/data', 'RepositoryInterface']],
        // Auth & Policies
        'sanctum' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'AuthContext', 'Actor']],
        'passport' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'AuthContext']],
        'breeze' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'AuthContext']],
        'jetstream' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'AuthContext']],
        'fortify' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth']],
        'gate' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'Needs']],
        'policy' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'Needs']],
        'policies' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'Needs']],
        'spatie' => ['from' => 'laravel', 'topic' => 'auth', 'terms' => ['milpa/auth', 'Needs']],
        'voter' => ['from' => 'symfony', 'topic' => 'auth', 'terms' => ['milpa/auth', 'Needs']],
        'securitybundle' => ['from' => 'symfony', 'topic' => 'auth', 'terms' => ['milpa/auth', 'AuthContext']],
        // Routing & HTTP
        'route' => ['from' => 'laravel', 'topic' => 'routing', 'terms' => ['milpa/http', 'HttpProjector', 'Operation']],
        'controller' => ['from' => 'laravel', 'topic' => 'routing', 'terms' => ['milpa/http', 'HttpProjector', 'Operation']],
        'middleware' => ['from' => 'laravel', 'topic' => 'routing', 'terms' => ['milpa/http', 'milpa/runtime', 'milpa/web-security']],
        'throttle' => ['from' => 'laravel', 'topic' => 'tenancy', 'terms' => ['milpa/web-security']],
        'ratelimiter' => ['from' => 'symfony', 'topic' => 'tenancy', 'terms' => ['milpa/web-security']],
        'csrf' => ['from' => 'laravel', 'topic' => 'tenancy', 'terms' => ['milpa/web-security', 'milpa/forms', 'milpa/live-web']],
        // Queues & Scheduling
        'queue' => ['from' => 'laravel', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        'horizon' => ['from' => 'laravel', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        'job' => ['from' => 'laravel', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        'jobs' => ['from' => 'laravel', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        'schedule' => ['from' => 'laravel', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        'cron' => ['from' => 'laravel', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        'messenger' => ['from' => 'symfony', 'topic' => 'queues', 'terms' => ['milpa/jobs']],
        // UI
        'livewire' => ['from' => 'laravel', 'topic' => 'ui', 'terms' => ['milpa/live', 'milpa/live-web']],
        'filament' => ['from' => 'laravel', 'topic' => 'ui', 'terms' => ['milpa/admin', 'milpa/live', 'milpa/live-web']],
        'blade' => ['from' => 'laravel', 'topic' => 'ui', 'terms' => ['milpa/live', 'milpa/live-web', 'milpa/forms']],
        'inertia' => ['from' => 'laravel', 'topic' => 'ui', 'terms' => ['milpa/live', 'milpa/live-web']],
        'nova' => ['from' => 'laravel', 'topic' => 'ui', 'terms' => ['milpa/admin', 'milpa/live', 'milpa/live-web']],
        'twig' => ['from' => 'symfony', 'topic' => 'ui', 'terms' => ['milpa/live', 'milpa/live-web']],
        // Testing
        'pest' => ['from' => 'laravel', 'topic' => 'testing', 'terms' => ['milpa/testing', 'TestApp', 'TestResponse']],
        'refreshdatabase' => ['from' => 'laravel', 'topic' => 'testing', 'terms' => ['milpa/testing', 'TestApp']],
        'actingas' => ['from' => 'laravel', 'topic' => 'testing', 'terms' => ['milpa/testing', 'TestApp']],
        'webtestcase' => ['from' => 'symfony', 'topic' => 'testing', 'terms' => ['milpa/testing', 'TestApp']],
        // Scaffolding & CLI
        'artisan' => ['from' => 'laravel', 'topic' => 'scaffolding', 'terms' => ['milpa/devtools', 'milpa/console']],
        'tinker' => ['from' => 'laravel', 'topic' => 'scaffolding', 'terms' => ['milpa/devtools', 'milpa/console']],
        'octane' => ['from' => 'laravel', 'topic' => 'tenancy', 'terms' => ['milpa/roadrunner', 'milpa/request-scope']],
        'maker' => ['from' => 'symfony', 'topic' => 'scaffolding', 'terms' => ['milpa/devtools']],
        'makerbundle' => ['from' => 'symfony', 'topic' => 'scaffolding', 'terms' => ['milpa/devtools']],
        // OpenAPI
        'swagger' => ['from' => 'laravel', 'topic' => 'openapi', 'terms' => ['milpa/openapi']],
        'scribe' => ['from' => 'laravel', 'topic' => 'openapi', 'terms' => ['milpa/openapi']],
        'scramble' => ['from' => 'laravel', 'topic' => 'openapi', 'terms' => ['milpa/openapi']],
        'nelmio' => ['from' => 'symfony', 'topic' => 'openapi', 'terms' => ['milpa/openapi']],
        // Config & Tenancy
        'dotenv' => ['from' => 'laravel', 'topic' => 'config', 'terms' => ['milpa/runtime', 'milpa/app-runtime', 'milpa/cache-config']],
        'cache' => ['from' => 'laravel', 'topic' => 'config', 'terms' => ['milpa/cache-config']],
        'globalscope' => ['from' => 'laravel', 'topic' => 'tenancy', 'terms' => ['milpa/auth', 'milpa/request-scope', 'milpa/data']],
        'tenancy' => ['from' => 'laravel', 'topic' => 'tenancy', 'terms' => ['milpa/auth', 'milpa/request-scope', 'milpa/web-security']],
    ];

    public function __construct(
        private readonly RootResolver $roots = new RootResolver(),
    ) {
    }

    /**
     * Looks up a Laravel or Symfony synonym by normalized query key, or null when not a known idiom.
     *
     * @return array{key: string, from: string, topic: string, terms: list<string>}|null
     */
    public static function synonymFor(string $query): ?array
    {
        $normalized = strtolower((string) preg_replace('/[\s_\-:\\\\]+/', '', trim($query)));
        if ($normalized === '' || !isset(self::SYNONYMS[$normalized])) {
            return null;
        }

        return ['key' => $normalized] + self::SYNONYMS[$normalized];
    }

    /**
     * Returns the ordered list of valid topic slugs.
     *
     * @return list<string>
     */
    public static function topicNames(): array
    {
        return array_keys(self::TOPICS);
    }

    /**
     * Answers the Laravel/Symfony -> Milpa translation guide enriched with this house's installed status.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function handle(array $input): array
    {
        $from = \is_string($input['from'] ?? null) && trim($input['from']) !== ''
            ? strtolower(trim($input['from']))
            : 'laravel';

        if (!\in_array($from, self::FRAMEWORKS, true)) {
            return [
                'ok' => false,
                'error' => "unknown framework «{$from}» — valid values for `from`: " . implode(', ', self::FRAMEWORKS),
            ];
        }

        $topic = \is_string($input['topic'] ?? null) && trim($input['topic']) !== ''
            ? strtolower(trim($input['topic']))
            : null;

        if ($topic !== null && !isset(self::TOPICS[$topic])) {
            $synonym = self::synonymFor($topic);
            if ($synonym !== null) {
                $topic = $synonym['topic'];
            } else {
                return [
                    'ok' => false,
                    'error' => "unknown topic «{$topic}» — valid topics: " . implode(', ', self::topicNames()),
                ];
            }
        }

        $root = $this->roots->resolve();
        $installedVersions = InstalledPackages::versions($root);
        $selectedTopics = $topic !== null ? [$topic => self::TOPICS[$topic]] : self::TOPICS;

        $entries = [];
        $missingCapabilities = [];
        foreach ($selectedTopics as $slug => $meta) {
            $capabilities = [];
            foreach ($meta['packages'] as $pkg) {
                $isInstalled = \array_key_exists($pkg['package'], $installedVersions);
                $capabilityId = $pkg['capability'];
                $entry = [
                    'package' => $pkg['package'],
                    'capability' => $capabilityId,
                    'kind' => $capabilityId === null ? 'core' : 'capability',
                    'installed' => $isInstalled,
                ];
                if (!$isInstalled && $capabilityId !== null) {
                    $enableCmd = 'php bin/coa capabilities:enable ' . $capabilityId . ' --sign';
                    $entry['enable'] = $enableCmd;
                    $missingCapabilities[$capabilityId] = [
                        'capability' => $capabilityId,
                        'package' => $pkg['package'],
                        'command' => $enableCmd,
                    ];
                }
                $capabilities[] = $entry;
            }

            $entries[] = [
                'topic' => $slug,
                'title' => $meta['title'],
                'from' => $meta[$from],
                'milpa' => $meta['milpa'],
                'why' => $meta['why'],
                'capabilities' => $capabilities,
            ];
        }

        return [
            'ok' => true,
            'from' => $from,
            'topic' => $topic,
            'total' => \count($entries),
            'entries' => $entries,
            'missing_capabilities' => array_values($missingCapabilities),
        ];
    }
}
