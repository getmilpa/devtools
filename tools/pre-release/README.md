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
