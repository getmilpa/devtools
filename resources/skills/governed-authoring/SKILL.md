---
name: governed-authoring
description: Use the moment a task needs you to WRITE or CHANGE code whose form still has to be decided — an operation an agent works with, a service, an entity, a business rule, a plugin — and your current tools only read, declare screens, or wire capabilities. (If the whole form already exists as a known composition, that is recipe:apply's job, not this skill's.) Scaffold with make, promote the trial, declare the test before the body, and judge behavior against it.
requires: make, implement
---

# governed-authoring

> The tool can prove the file is real. Only a test you declared can prove it is right.

The authoring front of the D³ loop for code. `governed-discovery` framed the question; this is how you
answer it *in code* without smuggling in the oldest lie — "it exists, therefore it works."

**Announce:** "Running governed-authoring — I need to write code, so I'll compose inside one trial, lead with the test, and promote once."

## When this fires

Any moment the next honest step is to **write or change code** — an operation, a service, an entity, a
business rule, a whole plugin — and the tools you hold only *read*, *declare screens*, or *wire
capabilities*. The urge to say "I can't build that, my tools don't reach it" is exactly when this
earns its minute: the surface **grows**, it is not fixed.

## The rules

**1. Declare the test before you implement the body.** The authoring tools verify that a file is
syntactically real, correctly named, and namespaced — and they say just as plainly that *behavior is
unjudged when no test declares what the class must do*. A body with no test is structure, not evidence.

**2. Compose a coherent slice inside ONE open trial, then promote it once.** Every authoring call — `make`,
`implement`, `edit`, `plugins.register`, `test` — runs in a **trial**: a confined copy of the house. Its
result says `ran_in_trial` and names a `workspace`. The house does not have that work until `sandbox:promote`
lands that workspace. Instead of promoting one micro-file at a time:

- **Open one composable trial with `workspace="new"`** on your first `make` call, then pass that returned
  `workspace` id to every follow-up `plugins.register`, `make`, `implement`, `edit`, and `test` call for
  the same plugin. Everything builds and runs PHPUnit together inside that single copy — zero intermediate
  promotion pauses.
- **Promote ONCE with `sandbox:promote`** when the whole requested set of operations and its behavioral test
  are green inside the trial, so the human reviews one cohesive diff instead of a dozen fragments.
- **If a call ran without `workspace`** (a standalone trial), promote it before building on it or discarding
  it (`sandbox:discard`). Never leave broken trials pending.

**3. One canonical identifier key across every operation of an entity.** `RepositoryInterface::find($id)`
indexes strictly by `EntityInterface::id()` (`$this->id`). If the domain identifies items by a caller-supplied
key (a code or number), store that caller-supplied key as `$id` (not `null`) when saving so every sibling
operation finds the row with `RepositoryInterface::find($id)` — never save with auto-generated `$id` while a
sibling verb searches by a different field or expects the caller's number as `$id`. Check the
`Entity contract:` and `Sibling operations:` lines in each generated operation scaffold before calling
`implement`. Entities are `readonly`, so `save()` **returns** the id it stored and never changes the one you hold:
take it with `$id = $repository->save($entity)` — after saving one built with `id: null`, `$entity->id()` is still `null`.

**4. Refused actions MUST return `ok: false`, entry operations must work on an empty store, and filtered listings must return only matching rows.**
When a precondition, invalid state transition, or domain invariant rejects an action, leave persisted state
unchanged and return `['ok' => false, 'error' => '...']` — NEVER return `['ok' => true, 'changed' => false]`.
Make sure the entry/creation mutating operation creates a new record on an empty store rather than assuming
rows were pre-seeded. When a read operation lists records matching a state or filter, return ONLY the
matching rows in a single list key — never include non-matching rows with a status flag and never add a
second unfiltered list key. Your behavioral test for any filtered listing MUST explicitly verify BOTH sides:
that a matching row appears AND that after transitioning it out of the matching state it is NO LONGER returned
in that filtered listing. Never declare a partial slice "done" when requested operations are still missing:
keep building inside the open trial until every requested verb is implemented and verified together by a
behavioral test.

**5. Craft clean, SOLID, PHPStan Level 6-clean code (entities own state transitions).**
Put state predicates and transitions on the Entity itself (or use its generated immutable `with*()` methods
and PHP named arguments) instead of positional `new Entity($a, $b, ...)` clones inside operations — positional
clones break every sibling operation when a new field is added later. Keep `@var RepositoryInterface<Entity>`
typed in tests (use `make what=test plugin=<Plugin> name=<Plugin>` to get typed in-memory repositories
scaffolded automatically). When `milpa/testing` is installed, prefer `TestApp::boot(...)` for full-stack
integration tests across HTTP, CLI, and operations. Never write redundant `instanceof` checks after
`RepositoryInterface<Entity>::find()` or `all()`, because both already return typed entity instances.

**6. Extending an existing plugin safely (Open/Closed Principle).**
When asked to extend a plugin that already exists in the house, inspect its current Entity, Operations, and
tests first, then open ONE composable `workspace="new"` trial. Add new verbs with `make what=operation` (which
auto-wires `operations()`), preserve existing operation names, domain language, and contracts untouched whenever
possible, give any new Entity fields safe defaults in `fromArray()` (`$row['field'] ?? <default>`) so previously
persisted rows load cleanly, extend the behavioral test to verify BOTH existing and new behavior, run `test`,
and promote ONCE.

## The loop

0. **Choose the shape by WHO WILL USE IT — then let `make` build that shape whole.**
   > **Authoring creates a form that still needs criterion. A recipe applies a form whose criterion
   > was already paid.**

   If the whole form already exists as a known composition, you are on the WRONG skill: that is
   `recipe:apply`'s job. This skill is for a form whose shape *still has to be decided* — which
   entities, what fields, which invariants, which operations. Decide it, then pick the scaffold by its
   consumer:

   | who will use it | scaffold | what the house gains |
   |---|---|---|
   | **an agent, the terminal, MCP — something to WORK with** | `make what=operation` | an operation in the catalogue, with its contract |
   | a visitor reading a page | `make what=page` | a screen, declared with `screen:declare` |
   | a visitor filling in a form | `make what=form` with `fields` | the page with its CSRF protection, the entity it keeps, and one operation the terminal and MCP run too; nothing is left to write |
   | an HTTP client | `make what=controller` with `returns=data` (and `method=POST` when it is not read with GET), `crud` or `resource` | routes |
   | a person editing the rows of an SQL table that already exists | `make what=schema-crud` with `table` | a list, a form and JSON routes read from the table; run it again after an `ALTER TABLE`, and write the rules in `Rules/`, which it never overwrites |
   | other code in this plugin | `make what=service`, `entity`, `migration`, `job` | a class, a SQL migration its plugin lists for `db:migrate`, or a background job handler |

   **What a request asks the house to be able to DO is a verb, and each verb is an operation**, one
   `make` each. A controller serves a route; it does not give an agent anything to call. An operation
   over stored rows receives their entity's repository in its `run()` — that is the ONLY way it reaches
   them: a plugin's only entity is handed without being named; with several, name it (`entity=<Entity>`),
   or each one it works over (`entity=<Entity>,<Entity>`): `run()` receives a repository per entity, told
   apart by the name of its parameter.
   Write `run()` against what the scaffold gave it: `implement` refuses a `run()` that asks for something
   its plugin cannot hand it, and says the edit that fixes it. Its `operation=domain:verb` names it and
   fixes the scope it spends (`domain:write`, or `domain:read` with `reads=true`); `fields` are its input.

   **An operation never sees the HTTP request.** It is one command or query of the domain, projected to the
   terminal, MCP and HTTP alike: over HTTP, `HttpProjector` hands the decoded JSON or query fields to its
   constructor and answers `422` when they do not fit. So when a route itself must read the raw bytes of the
   body or a header of its own (an HMAC signature, a timestamp), or answer a status of its own (`202`, `401`,
   `403`, `429`), write a PSR-15 controller — `make what=controller returns=data method=POST` — or use
   `milpa/webhooks` for signed webhooks, and let it call the domain once the request is accepted.

   **A middleware runs only where it is attached.** Attach a PSR-15 middleware to one route with
   `new Route(..., middleware: [<Middleware>::class])`, to several with
   `Route::behind([<Middleware>::class], ...$routes)`, or to every request with
   `'middleware' => [<Middleware>::class]` in `config/http.php`.
   `$container->registerService(<Middleware>::class, ...)` alone only makes it resolvable: it never runs.

   **Having decided WHAT, do not hand-type what a governed op builds whole.** Hand-author (`implement`,
   below) ONLY the criterion no op can know: the **business rule**, the validation, the **domain
   invariant** — never the skeleton a scaffold already lands.

1. **Look for the authoring tools first — then grow the surface only if they are missing.**
   The loop is `make` / `implement` / `edit` (from **`milpa/devtools`**). If they are already in your
   tools, skip to step 3. Only if they are absent: run `capabilities`, and enable `milpa/devtools`.
   **The tools load on your NEXT turn, not this one** — enabling installs a package the running process
   cannot autoload mid-turn. That is not a failure: enable it, stop, and continue.

2. **Let the gate govern the growth — do not fight it.**
   Enabling a capability, and writing in a plugin you were not granted, pause for a person. That pause
   is the safety, not an obstacle. Ask for it in one clear line; when it lands, continue.

3. **Scaffold the structure inside ONE composable trial — `make` with `workspace="new"`, then reuse `workspace`.**
   `make what=plugin|page|controller|entity|crud|schema-crud|resource|service|operation|tool|migration|job|form|test` writes real,
   conformant, auto-wired structure: an operation is registered in its plugin, a route in its plugin's
   routes. For a domain plugin with stored rows, start directly with `make what=entity ... workspace="new"`
   (which creates both the Entity and a lean `AbstractPlugin` wired to its repository with zero unused route
   or legacy tool stubs), capture the returned `workspace` id, and pass that same `workspace` id to every
   `make what=operation` and `make what=test`. (Use `make what=plugin` only when a plugin needs no entity
   or needs custom HTTP routes.) Each scaffold is auto-wired into the plugin inside the trial copy,
   and every operation scaffold shows the exact `Entity contract` and `Sibling operations` already present
   in the plugin. A scaffolded operation's body answers `ok: false` until you write it — it never claims
   a result it did not produce.

4. **Declare the evidence (`implement` the test) and fill every body (`implement` each operation) in that same `workspace`.**
   `implement` verifies syntax, `strict_types`, class/namespace, PHPStan level 6, and runs the class's test
   inside the trial. Write a behavioral test that exercises the FULL multi-operation cycle (create → read →
   state transition → filtered listing excludes transitioned row → guard refusal → reverse transition → row
   reappears) on the shared in-memory repository.

5. **Register the plugin (`plugins.register`), run `test`, and promote ONCE (`sandbox:promote`).**
   Once all operations are implemented inside the trial, call `plugins.register` with that same `workspace`,
   run `test` with that same `workspace` (the runtime scopes it to `tests/Plugins/<Plugin>` automatically)
   until green, and call `sandbox:promote` ONCE so the human reviews one cohesive diff and approves it once.
   Do not call `plugins.lock` after promoting, and do not call `test` without `path` or `plugin` once the
   trial workspace is promoted and closed — `plugins.register`, `test`, and `sandbox:promote` are sufficient.
   Only after promotion lands and the capability boots cleanly may you report what the house now does.

## The presence check (this is the whole test)

Read what you are about to call "done." If the only thing that changed is that files now *exist* —
a scaffolded class, a filled body, a green build — and no test you declared says what they must do,
**you have structure, not evidence.** And if a trial is still pending, **the house does not have it.**

If this skill made you write the test before the body, keep a multi-step slice inside one trial before
promoting it, or shrink "it works" to "it lands, behavior unjudged" — it worked. If it changed nothing, say
so plainly.

## What this refuses

- It never fills a scaffold outside its trial without promoting it first, and never calls work done while a
  trial is pending.
- It never reaches for a controller when what was asked for is something to work with — that is an
  operation — nor for an operation when the route must read the raw request or choose its own status.
- It never hand-types the whole shape a governed op builds; it hand-authors only the domain criterion.
- It never treats a scaffolded skeleton or a landed body as proof the code is correct.
- It never writes the implementation before the test that would judge it exists.
- It never routes around a gate — the surface grows *through* authorization, not around it.
- It never claims behavior the declared test does not cover.

## Pairs with

`governed-discovery` — frames the question before any of this. `governed-close` — at the end, settles
what the landed code actually proved against the test, and names what it did not.

---

> **Status: hypothesis, not settled doctrine.** It claims that a disciplined authoring loop — scaffold,
> promote, declare the test before the body, judge behavior against it — prevents the "I wrote it,
> therefore it works" that scaffolding invites. Its success test is the presence check. Corrected after
> a measured run (greenhouse evidence/1127): three residents out of three stopped at a scaffold they had
> not promoted or at an operation no scaffold made.
>
> Apache-2.0 · © Rodrigo Vicente — TeamX Agency
