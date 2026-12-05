#!/usr/bin/env bash
#
# Public-tree guard: fails when internal material is tracked in this public
# repo. Plans, specs, research and wip notes belong in the private repo
# wpmcp/wpmcp-pro (internal-docs/) or the local strategy folder, never here.
#
# Two checks, both on the committed tree (HEAD by default, or the ref given):
#
#  1. Paths: nothing under docs/superpowers/, docs/wip/, docs/plans/,
#     docs/specs/ or internal-docs/ (the superpowers skills write plans and
#     specs to docs/superpowers/ by default), and no docs/release-checklist.md
#     (internal release process, private since 2026-12-05).
#  2. Terms: no line matches the private denylist,
#     pro/internal-docs/public-tree-denylist.txt (or $WPMCP_PUBLIC_DENYLIST).
#     The list lives in the private submodule so this public file names no
#     one; without pro/ checked out the term check is skipped with a note.
#
# Usage: bin/check-public-tree.sh [ref]     (composer check:public-tree)
# Runs from the pre-push hook even under WPMCP_SKIP_LOCAL_TESTS=1.

set -euo pipefail

root=$(git rev-parse --show-toplevel)
cd "$root"
ref=${1:-HEAD}
fail=0

paths=$(git ls-tree -r --name-only "$ref" -- docs/superpowers docs/wip docs/plans docs/specs internal-docs docs/release-checklist.md 2>/dev/null || true)
if [ -n "$paths" ]; then
	echo "public-tree: internal paths are tracked in this public repo:" >&2
	echo "$paths" | sed 's/^/  /' >&2
	echo "public-tree: move them to wpmcp/wpmcp-pro internal-docs/ (same relative path) instead." >&2
	fail=1
fi

# The test suite and its harness live in the private wpmcp/wpmcp-tests repo,
# mounted at tests/ as a submodule; the Pro manifest lives in pro/. Here
# tests may only be that gitlink, and no harness file may be tracked
# (tests/harness/sync.sh copies them in and lists them in .git/info/exclude).
private=$(
	{
		git ls-tree "$ref" -- tests 2>/dev/null | awk '$2 != "commit" { print $4 }'
		git ls-tree -r --name-only "$ref" -- phpunit.xml.dist phpunit-fast.xml.dist pro-manifest.txt pro-manifest.seeds \
			.github/workflows/phpunit.yml .github/ci/licensed-guard.sh .github/ci/licensed-patterns.txt .github/ci/shard.php \
			bin/test-local.sh bin/ci-local.sh bin/parallel-gate.php bin/install-wp-tests.sh bin/install-test-plugins.sh \
			bin/legs.tsv bin/bench tools/bench 2>/dev/null
	} || true
)
if [ -n "$private" ]; then
	echo "public-tree: private test, harness or manifest files are tracked in this public repo:" >&2
	echo "$private" | sed 's/^/  /' >&2
	echo "public-tree: they belong in wpmcp/wpmcp-tests (tests/harness/) or pro/." >&2
	fail=1
fi

denylist=${WPMCP_PUBLIC_DENYLIST:-pro/internal-docs/public-tree-denylist.txt}
if [ -f "$denylist" ]; then
	pattern=$(grep -vE '^[[:space:]]*(#|$)' "$denylist" | paste -sd'|' - || true)
	if [ -n "$pattern" ]; then
		hits=$(git grep -nIiE "$pattern" "$ref" -- . ':!pro' 2>/dev/null || true)
		if [ -n "$hits" ]; then
			echo "public-tree: denylisted terms found in tracked files:" >&2
			echo "$hits" | cut -c1-200 | sed 's/^/  /' >&2
			fail=1
		fi
	fi
else
	echo "public-tree: $denylist not found (pro/ not checked out); term check skipped, path check ran." >&2
fi

if [ "$fail" = 0 ]; then
	echo "public-tree: OK" >&2
fi
exit "$fail"
