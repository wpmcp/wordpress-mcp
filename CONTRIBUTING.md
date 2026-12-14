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

## Tests

The test suite and its harness live in a private repository, mounted at
`tests/` as a submodule (like `pro/`). Maintainers run them locally; the
pre-push hook runs the full local gate before every push, and the private
repo's CI runs the suite on its pull requests, on push and nightly, always
against this repo's `main`. Public CI runs the static gates only: the
public-tree guard, lint, the drift check, compliance and Plugin Check.

A change that needs both a plugin change and a test change lands in this
order: the plugin pull request first (with its `tests` pointer at the test
branch, so the local gate tests the pair), then the test pull request once its
CI run against the new `main` is green. A test change merged ahead of its
plugin change fails the suite on `main`.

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

The same check runs in the private test suite and as a step of the pre-push hook, which runs even when `WPMCP_SKIP_LOCAL_TESTS=1`
is set. It calls the build scripts' own `--check-only` path, so it cannot
disagree with CI.

## The free API Pro uses: `@api pro`

Every class, interface, method and constant listed in
`tools/pro-api/pro-api.json` carries an `@api pro` line in its docblock: the
Pro add-on calls it, so it is public API even when nothing in this repository
does. Such a symbol changes only behind a deprecation wrapper that keeps the
old name and signature working for at least one release: add the new symbol,
make the old one delegate to it and mark it `@deprecated` with the version,
and remove it only in a later release, after Pro has moved off it.
`composer check:pro-api` fails when a listed symbol disappears or its
signature breaks; `php bin/pro-api-tag.php` adds the tag to newly listed
symbols (`--check` lists any that lack it), and running it twice changes
nothing.
