# Pre-release RC gate

A tag cannot be taken back: Packagist reads it and the version stays. This gate uses the commit **before** it is
tagged. It takes the `git archive` of the release pull request, at the version release-please wrote in its manifest,
serves it to Composer as a local `path` repository with `symlink: false`, builds a new `milpa/framework` house with
it, and uses that house. Nothing is published, and no secret is read.

| Script | Job | What it proves |
|---|---|---|
| `dist-hygiene.php` | Dist and house | The archive has no file under `tests/`, and `composer validate --strict` accepts it |
| `fresh-house.php` | all | A new house takes the candidate; with `--suites`, `composer test` and `composer phpstan` pass in it |
| `compose-stack.php` | Compose and flows | Seven or more packages in one `composer.lock`: they boot, answer through the terminal, HTTP, MCP and a worker, refuse what is not signed, and leave exactly the house that was there. With `milpa/devtools` among them, `coa doctor --ci` has to find the service healthy; a runtime that came before that flag is asked with plain `coa doctor` |
| `surface-cli-proof.php` | Surface and e2e (core) | Rehearsals that write nothing, refusals that end in 1, a short `--help`, a 404 with a body that does not repeat the path, a `HEAD` that is its `GET` without the body, a 403 before the operation runs |
| `footprint-budget.php` | Footprint and continuity (core) | `budgets.json`: PHP files loaded by one declared operation and bytes of a production `vendor/`. Counted, never timed |
| `continuity.php` | Footprint and continuity (core) | A house born with 0.59.3 or 0.63.0 answers on the new packages, or is stopped with a reason before it goes dark |
| `release-smoke.php` | Pre-release smoke (core & recipe capabilities) | Full `milpa/framework` pre-release smoke (`scripts/ci/release-smoke.sh`) with the candidate overlaid from disk: base house, Strict CSP/HTTP, MCP stdio, all 5 recipes with generated house suites + `doctor --ci`, and headless Chromium CDP on `/` and `/contacts` |

## Exit codes

- `0`: something was proven and nothing failed.
- `1`: the candidate broke something, and it was seen broken.
- `2`: it could not be known. A missing input, a registry that is down, a machine that cannot confine a trial, a
  probe that no longer fits, or a failure that also happens **without** the candidate.

Both 1 and 2 are red. A run that checked nothing ends in 2.

## Run it here

Commit first: what is judged is the archive of `HEAD`. It needs `git`, `composer`, `gpg`, `tar` and `bwrap`.

```bash
php tools/pre-release/dist-hygiene.php --package=milpa/forms --checkout=../forms
php tools/pre-release/compose-stack.php --package=milpa/forms --profile=capability \
    --checkout=../forms --framework=../framework

php tools/pre-release/fresh-house.php --package=milpa/app-runtime --profile=core \
    --checkout=../app-runtime --framework=../framework --house=/new/directory
php tools/pre-release/surface-cli-proof.php --package=milpa/app-runtime --house=/new/directory
```

`profile` is `core` for a package the template already requires and `capability` for one a house adds. The gate
checks it against the template and ends in 2 when it is the other one, because half of the proofs would be skipped.

## Try sibling commits together

The old package, checkout and profile options still select one candidate. For several repositories, repeat
`--candidate milpa/name=checkout`. Use a clean commit with a release-please version in each checkout.
The workbench checks each version, archive path, copy in `vendor/` and the template's `bin/`, `public/`,
`config/` and `src/`. The only probe exception is the exact operation and both of its configuration edits.
The stack proof checks the template before enabling capabilities and again after removing them.
When testing `milpa/auth`, the stack adds and withdraws `milpa/admin` with it, since admin would
otherwise install auth before the reference snapshot. A repeated activation without boot evidence
cannot pass. Its reply may include an invitation and stays out of the failure log.

```bash
php tools/pre-release/fresh-house.php --house=trial --suites \
    --candidate milpa/framework=../framework \
    --candidate milpa/runtime=../runtime --candidate milpa/http=../http

php tools/pre-release/fresh-house.php --house=minimum --prefer-lowest --suites \
    --framework=../framework --candidate milpa/runtime=../runtime --candidate milpa/http=../http
```

A template supplied with `--framework` stays in the control. One supplied with `--candidate` is withdrawn
with the other candidates. Any missing capabilities are required together. Keep the adjacent `<house>-dist`
directory for the life of the house. Use a different, absent house directory on every run.

Run the regular and minimum commands with the same candidates on PHP 8.3 and 8.4. Use `--prefer-lowest`
to resolve a fresh lock with `composer update --prefer-lowest --prefer-stable`, including after adding
capabilities. Both preferences must appear in the lock. The suites also reject deprecations at the minimum.
If a suite fails, the control must reach and pass that suite to attribute the failure to the candidate set.
Use `--no-dev` separately for a deployment proof.

## Plan the train

Run `composer install` in devtools for the planner's development dependency `composer/semver`.
Each direct sibling directory is identified by its `composer.json` name. Supply the changed names
as a comma-separated list or repeat `--changed`. A short name such as `http` means `milpa/http`.

```bash
php tools/pre-release/plan-train.php --siblings=.. --changed=milpa/http,milpa/runtime \
    --published=milpa/http=0.8.1 --published=milpa/runtime=0.20.0 --json
```

The example puts runtime first. HTTP 0.8.2 excludes runtimes below 0.20.1 and the runtime bridge
accepts HTTP 0.8.1. Give exact `--published` witnesses from the starting installation. Without them
the planner keeps dependency edges and treats conflicts with older versions as prerequisites.
A reverse requirement that could use an older provider can leave a **conditional** prefix.
Confirm that provider before using the prefix. A reciprocal block such as admin and app-runtime
may disappear with an actual compatible published version. Otherwise make a compatibility release
in the named cycle first.

The default graph includes `require`, `require-dev` and `conflict` between **changed** packages.
`--production-only` omits development requirements. Candidate versions come from the release-please
manifest or the Composer version. Independent packages share a level in lexical order.
The JSON lists the prerequisite edges, levels, cumulative test prefixes, cycles, incompatible pairs
and blocked packages. Each prefix's `installable` is true for satisfied links in this graph and null
when a version still needs confirmation. Only a new house checks the full application, including
unchanged dependencies, the previous consumers and the PHP platform.

Exit 0 means an order exists, 1 indicates a blocked train, and 2 indicates unusable input.
Before releasing, run `fresh-house.php --suites` for every prefix, keeping the other packages at
their published versions. Repeat with `--prefer-lowest`. A graph result alone cannot authorize a tag.

## Check the exact commit before signing

A green release pull request verifies its own head. After merge, the maintainer must also verify
the commit on `main`. For devtools, use this sequence in a clean checkout of that commit.

1. Capture the full SHA, verify the branch and dispatch the pinned candidate workflow.

   ```bash
   set -euo pipefail
   repo=getmilpa/devtools
   sha=$(git rev-parse HEAD)
   test "$sha" = "$(gh api "repos/$repo/commits/refs/heads/main" --jq .sha)"
   gh workflow run release-candidate.yml --repo "$repo" --ref main
   ```

2. Wait for CI, Family Gates and Release candidate to finish on that SHA. Then dispatch the
   read-only preflight and check the run's result and SHA.

   ```bash
   gh workflow run release-guard.yml --repo "$repo" --ref main -f candidate_sha="$sha"
   ```

3. Immediately before signing, repeat the read locally with the authenticated GitHub CLI.

   ```bash
   php tools/release-readiness.php --repository="$repo" --sha="$sha"
   ```

Sign an annotated GPG tag **at the verified SHA** only after both checks pass. If `main` changes,
start again. The verifier cannot intercept a maintainer running a local signing command directly.
It never creates tags or publishes packages. Adopting the guard in other repositories is separate
from calling the shared pre-release workflow.

| Required run on main | Required successful jobs |
|---|---|
| `ci.yml` on push | `PHP 8.3` and `PHP 8.4`, or the corresponding `Boot proof (PHP …)` jobs for framework |
| `gates.yml` on push | `gates` |
| `release-candidate.yml` on dispatch | `release-candidate` and `rc / Dist and house` |
| Capability profile | `rc / Compose and flows (auto)` |
| Core profile | Both `rc / Compose and flows` stacks (operate and serve), `rc / Surface and e2e` and `rc / Footprint and continuity` |

The caller at that SHA determines the package, profile and pinned reusable workflow. The check
must belong to the GitHub Actions app and the latest matching run and suite. The guard refuses
skipped required jobs, partial API pages, duplicate or missing evidence, and unfinished runs.
It resolves the target again at the end. A post-publication failure can draft the release and
open an issue. The tag remains visible to Packagist.

## Call it from a repository

```yaml
name: Release candidate

on:
  pull_request:
  workflow_dispatch:

permissions:
  contents: read

jobs:
  rc:
    if: github.event_name == 'workflow_dispatch' || startsWith(github.head_ref, 'release-please--')
    uses: getmilpa/devtools/.github/workflows/pre-release-rc.yml@<commit>
    with:
      package: milpa/forms
      profile: capability

  release-candidate:
    needs: rc
    if: always()
    runs-on: ubuntu-latest
    steps:
      - env:
          RESULT: ${{ needs.rc.result }}
          RELEASE: ${{ github.event_name == 'workflow_dispatch' || startsWith(github.head_ref, 'release-please--') }}
        run: test "$RESULT" = success || { test "$RESULT" = skipped && test "$RELEASE" = false; }
```

Require `release-candidate` in the branch protection, and not the jobs of `rc`: those have no name in the pull
requests where they do not run, and a required check that never reports keeps a pull request waiting for ever.
