# CI fast path

A required job that would only repeat a proof GitHub already holds can skip its heavy steps. The job
still runs, still reports under its own name, and still reads the commit messages.

| `mode` | When | `full` |
| --- | --- | --- |
| `release_only` | The change is exactly a release, on top of a commit of `main` this same job verified. | `false` |
| `reused_pr_tree` | A push to `main` whose tree this same job verified in its pull request. | `false` |
| `full` | Anything else: any doubt, any error, any re-run. | `true` |

`reason` says what proved it, or what could not be proven. The job prints it as a notice.

**To force a complete run, re-run the job.** Only a first attempt can take a shortcut.

## What a job needs

- `permissions`: `actions`, `checks`, `contents`, `issues` and `pull-requests`, all `read`. The events of a
  pull request are read as the events of an issue.
- `fetch-depth: 2` on the checkout. A release is compared with its parent, and with one commit there is no
  parent to read. A push whose tree a pull request verified needs only its own commit.
- `edited` among the pull request types, so that changing the base of a pull request runs it again.
- This action called once in the job, with an `id` of its own, without a condition, pinned by its full
  commit.
- Every heavy step guarded with exactly `if: steps.<id>.outputs.full != 'false'`. An output that never
  arrived is not `'false'`, so the step runs.
- Every heavy step that verifies something listed in `proof-steps`, by its exact name.
- No `continue-on-error`, in the job or in those steps.

The tool reads this job in the workflow before anything else. A decision that is conditional, repeated or
not pinned runs complete, and so does a listed step without its guard. A heavy step missing from the list
is the one thing it cannot see. It reads the YAML a workflow is normally written in, and refuses what could
be read in two ways: anchors, escapes, `>` blocks, and values that continue on the next line outside a `|`
block. The names of the steps fit on one line.

A branch that has had a hundred pull requests can no longer prove a tree, because their list does not fit
in one page. Release branches get there; their releases still take `release_only`.

Keep unguarded what does not need `vendor/`: the message gate, `composer validate --strict` and the
attribution gate cost seconds and run in every mode.

## A package

```yaml
on:
  push:
    branches: [main]
  pull_request:
    types: [opened, synchronize, reopened, edited]

permissions:
  actions: read
  checks: read
  contents: read
  issues: read
  pull-requests: read

jobs:
  verify:
    name: PHP ${{ matrix.php }}
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        php: ['8.3', '8.4']
    steps:
      - uses: actions/checkout@11d5960a326750d5838078e36cf38b85af677262 # v4
        with:
          fetch-depth: 2

      - name: Setup PHP
        uses: shivammathur/setup-php@c91f2a269170e088f7ac26baf75b2ed61772ce8a # v2
        with:
          php-version: ${{ matrix.php }}

      - name: Message gate (a commit speaks for its author alone)
        uses: getmilpa/devtools/.github/actions/message-gate@<commit> # main

      - name: CI fast path
        id: path
        uses: getmilpa/devtools/.github/actions/ci-fast-path@<commit> # main
        with:
          proof-steps: |
            Code style and PHPStan
            PHPUnit + coverage floor
            DocBlock coverage gate

      - name: Validate composer.json
        run: composer validate --strict

      - name: Install dependencies
        if: steps.path.outputs.full != 'false'
        run: composer install --no-interaction --no-progress --prefer-dist

      - name: Code style and PHPStan
        if: steps.path.outputs.full != 'false'
        run: vendor/bin/php-cs-fixer fix --dry-run --diff && vendor/bin/phpstan analyse --no-progress

      - name: PHPUnit + coverage floor
        if: steps.path.outputs.full != 'false'
        run: vendor/bin/phpunit --coverage-clover=build/clover.xml && php tools/coverage-floor.php build/clover.xml 95

      - name: DocBlock coverage gate
        if: steps.path.outputs.full != 'false'
        run: php tools/validate-docblocks.php

      - name: Attribution invariant gate
        run: php tools/verify-attribution.php
```

## A package that saves a cache on `main`

A cache saved by a pull request is not readable from `main` or from other pull requests, so the push to
`main` has to keep building it. Its steps run on every push; they are not proof steps, because they run
in a shortcut too.

A step that needs what a guarded step left has to carry the guard in its own condition. Restoring that
cache in a pull request is one: its key comes from a step that a shortcut skips, and an empty key fails.

```yaml
      - name: CI fast path
        id: path
        uses: getmilpa/devtools/.github/actions/ci-fast-path@<commit> # main
        with:
          proof-steps: |
            PHPStan
            PHPUnit (parallel) + coverage floor

      - name: Install dependencies
        if: steps.path.outputs.full != 'false' || github.event_name == 'push'
        run: composer install --prefer-dist --no-interaction --no-progress

      - name: Identify the code style cache
        if: steps.path.outputs.full != 'false' || github.event_name == 'push'
        id: style_key
        run: echo "key=style-$GITHUB_SHA" >> "$GITHUB_OUTPUT"

      - name: Restore the code style cache from main
        if: github.event_name == 'pull_request' && github.base_ref == 'main' && steps.path.outputs.full != 'false'
        uses: actions/cache/restore@55cc8345863c7cc4c66a329aec7e433d2d1c52a9 # v6.1.0
        with:
          path: ${{ runner.temp }}/php-cs-fixer.cache
          key: ${{ steps.style_key.outputs.key }}

      - name: Code style (family standard, php-cs-fixer dry-run)
        if: steps.path.outputs.full != 'false' || github.event_name == 'push'
        run: vendor/bin/php-cs-fixer fix --dry-run --diff --cache-file="$RUNNER_TEMP/php-cs-fixer.cache"

      - name: PHPStan
        if: steps.path.outputs.full != 'false'
        run: vendor/bin/phpstan analyse src --no-progress

      - name: PHPUnit (parallel) + coverage floor
        if: steps.path.outputs.full != 'false'
        run: vendor/bin/paratest --processes=4 --coverage-clover=build/clover.xml
```

## A repository whose release also writes its version in a JSON file

Every file named here has to go from the previous version to the new one, in its own `"version"` and in
nothing else, byte for byte. A release that leaves one behind runs complete. `composer.json` and anything
under `.github/` are never version files.

```yaml
      - name: CI fast path
        id: path
        uses: getmilpa/devtools/.github/actions/ci-fast-path@<commit> # main
        with:
          version-files: .milpa/framework.json
          proof-steps: |
            Tiny by default — boots, and offers only what it can do
            PHPUnit + coverage floor

      - name: Tiny by default — boots, and offers only what it can do
        if: steps.path.outputs.full != 'false'
        run: tools/boot-proof.sh

      - name: PHPUnit + coverage floor
        if: steps.path.outputs.full != 'false'
        run: vendor/bin/phpunit --coverage-clover=build/clover.xml
```

A step with a condition of its own that reads a guarded step (`steps.enabled.outcome == 'success'`) needs
no change: a skipped step has no such outcome.
