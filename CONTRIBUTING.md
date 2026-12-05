# Contributing

## This repo is public: no internal documents

Plans, specs, research, work-in-progress notes, business or pricing notes and
release-process paperwork never go into this repository. Maintainers keep them
in the private repo (`wpmcp/wpmcp-pro`, under `internal-docs/`) or a local
strategy folder. Tools that write planning files into `docs/superpowers/` or
`docs/wip/` by default must be pointed elsewhere.

`bin/check-public-tree.sh` (`composer check:public-tree`) enforces it: it runs
in the pre-push hook (even with `WPMCP_SKIP_LOCAL_TESTS=1`) and in CI, and
fails when `docs/superpowers/`, `docs/wip/`, `docs/plans/`, `docs/specs/` or
`internal-docs/` or `docs/release-checklist.md` is tracked, or when a tracked file matches the private term
denylist (read from the `pro/` submodule when it is checked out).

## Coding standard and the local merge gate

All new and changed PHP follows [docs/CODING-STANDARD.md](docs/CODING-STANDARD.md).
Nothing merges to main unless `composer standard` is green on the branch:

```
composer standard        # full run: v2 roots, gate rules, registry check, central-list guard
composer standard:diff   # new and changed lines against origin/main (the pre-push hook runs this)
```

The local merge gate is: `composer standard`, `composer lint`, `composer
check:flavors`, and the targeted tests for what changed. GitHub Actions is not
part of it.

## Running GitHub CI locally

`bin/ci-local.sh` (`composer ci`) runs what GitHub CI runs, free only (no
`pro/`, as CI checks out), on a throwaway worktree of the commit, with the
workflow's own `.github/ci` scripts, so a CI-only failure shows before the push:

```
composer ci                      # --impact on a branch, --full on main
bin/ci-local.sh --impact         # what a pull request runs: the impact-selected tests, about 3 minutes
bin/ci-local.sh --full           # what main runs: all 12 shards, coverage floor, free live legs
bin/ci-local.sh --quick          # local loop: impact tests on WP 7.1, last failures first, stop at the first
bin/ci-local.sh --dirty          # the working tree instead of the last commit
bin/ci-local.sh --with-pro       # also the private Pro suite (CI never sees it)
bin/ci-local.sh --ci-run=<id>    # the exact shard files of a CI run, to reproduce a shard-order failure
bin/ci-local.sh --plugin-check   # also Plugin Check on the whole directory build (on by default in --full)
bin/plugin-check-local.sh        # only that: the ci.yml plugin-check job as a push to main runs it
```

A pull request's Plugin Check on CI scans only the files it changes; a push to
main scans the whole build in one process, under the memory cap in
`.github/ci/plugin-check.wp-env.override.json`. `bin/plugin-check-local.sh`
(Docker and wp-env) runs that full scan with the same cap and prints the peak
memory, so a break that only main would see shows before the merge.
`bin/plugin-check-local.sh --prune` destroys its site.

Use `--impact` before pushing a branch, `--full` before merging anything that
touches the harness, `.github/` or core files (CI runs full for those too), and
`--quick` while fixing. `bin/test-local.sh` stays the full local gate with Pro
and the licensed legs. Logs are in `~/.cache/wpmcp-tests/ci-local/runs`, pruned
on exit; `bin/ci-local.sh --prune` prunes now. See the script's header for how it
differs from CI.


## Release flavors: shared code must not name integration or Pro classes

The repository builds three artifacts from one tree: the full plugin, the
wp.org directory cut (`scripts/build-wporg-release.sh`) and the WooCommerce
vertical (`scripts/build-woo-release.sh`). The two directory builds strip the
Pro tier and the out-of-flavor integrations through `scripts/flavors/*/strip.php`
and `scripts/flavors/woocommerce/manifest.php`. A guard then fails the build
(CI jobs "compliance" and "plugin-check") when a file that flavor ships still
names a class the strip removed, because that name is a fatal at runtime.

The rule:

- Shared code, meaning `src/Plugin.php`, `src/Safety/*`, `src/Tools/Meta/*` and
  anything every flavor ships, must never name an integration or Pro class
  (`use`, `new`, `Foo::bar`, `Foo::class` or a `'WPMCP\\Foo::bar'` string callable).
- Integrations register themselves through a hook or filter. The shared code
  exposes the seam; the integration file hooks into it.
- Where the codebase already handles a case with a strip rule, add the matching
  rule to `scripts/flavors/wporg/strip.php` in the same commit.

Check it before you push. It takes seconds and does no zipping or Plugin Check:

```
composer check:flavors
```

The same check runs as `tests/free/Release/FlavorClassGuardTest.php` (so
`bin/test-local.sh -- --filter FlavorClassGuard` and the full gate cover it) and
as a step of the pre-push hook, which runs even when `WPMCP_SKIP_LOCAL_TESTS=1`
is set. It calls the build scripts' own `--check-only` path, so it cannot
disagree with CI.
