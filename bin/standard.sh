#!/usr/bin/env bash
#
# The coding standard gate (docs/CODING-STANDARD.md), local only:
#
#   composer standard                          # full run
#   composer standard -- --diff=origin/main    # new and changed code only
#   bash bin/standard.sh --install             # fetch the toolchain, then exit
#   bash bin/standard.sh --diff=<ref> --plan   # print the gates a run would run, run none
#
# Full run: PHPStan (phpstan.neon.dist: level max, strict rules, bleedingEdge,
# the WPMCP module rules) and phpcs (phpcs-standard.xml.dist) on the v2 roots
# and tools/phpstan, the gate rule tests, the central-list guard, the
# registry check and the WordPressCS ratchet (composer lint:wpcs).
#
# --diff=<ref>: the same tools on the PHP files under src/ and tools/ that
# changed against the merge base with <ref> (working tree and untracked files
# included), plus phpcs on the changed bin/*.php scripts, keeping only
# findings on added or modified lines
# (tools/standard/diff-filter.php). That line filter is the legacy baseline.
# When the change touches what the golden capture reads (any file under src/,
# the pro gitlink, build/registry, or a tests gitlink move that edits
# tests/golden or tests/support/golden), it also runs the golden group
# (tests/golden, a targeted bin/test-local.sh run on the cached install) and
# fails when the capture differs from tests/support/golden/baseline (rule 13,
# ENG-053). When it touches what the WordPressCS ratchet reads (src, the
# plugin bootstraps, phpcs-wporg.xml.dist, .phpcs-baseline.json, the ratchet
# itself or composer.lock), it also runs composer lint:wpcs (wpmcp-pro#732).
#
# Toolchain: vendor/bin/phpstan when the root vendor has it, else the pinned
# phar cached in ${WPMCP_STANDARD_CACHE:-~/.cache/wpmcp-standard} (sha256
# checked; prune with `bash bin/standard.sh --prune`), plus
# tools/standard/vendor (PHPStan extensions, slevomat), installed on first
# use. Exit 0 when every gate passes, 1 when any fails, 2 on bad usage.

set -uo pipefail
cd "$(dirname "$0")/.." || exit 2

PHPSTAN_VERSION=2.3.7
PHPSTAN_SHA256=87fa9aa451bb9b61d7c65d40ec7d14d5bab67e3ad74ce75a09b3140d6f22631a
CACHE="${WPMCP_STANDARD_CACHE:-$HOME/.cache/wpmcp-standard}"

diff_ref=""
install_only=false
plan_only=false
for arg in "$@"; do
	case "$arg" in
		--diff=*) diff_ref="${arg#--diff=}" ;;
		--diff) diff_ref="origin/main" ;;
		--install) install_only=true ;;
		--plan) plan_only=true ;;
		--prune)
			# Keep only the pinned phar; drop older versions and partial downloads.
			find "$CACHE" -maxdepth 1 -type f ! -name "phpstan-${PHPSTAN_VERSION}.phar" -delete 2>/dev/null
			echo "standard: pruned $CACHE"
			exit 0
			;;
		*) echo "standard: unknown argument $arg" >&2; exit 2 ;;
	esac
done

say() { printf '[standard] %s\n' "$*" >&2; }

# --- toolchain --------------------------------------------------------------
if $plan_only; then
	# --plan names the gates the same decisions would run and runs none of them.
	PHPSTAN=(true)
	PHPCS=(true)
elif [ ! -f tools/standard/vendor/autoload.php ]; then
	say "installing tools/standard (PHPStan extensions, slevomat)..."
	composer install --working-dir=tools/standard --no-interaction --no-progress --prefer-dist -q || exit 2
fi
if $plan_only; then
	:
elif [ -x vendor/bin/phpstan ]; then
	PHPSTAN=(vendor/bin/phpstan)
	unset WPMCP_PHPSTAN_PHAR
else
	phar="${WPMCP_PHPSTAN_PHAR:-$CACHE/phpstan-${PHPSTAN_VERSION}.phar}"
	if [ ! -f "$phar" ]; then
		mkdir -p "$CACHE"
		say "downloading PHPStan ${PHPSTAN_VERSION} phar..."
		tmp="$CACHE/.phpstan-${PHPSTAN_VERSION}.part.$$"
		trap 'rm -f "$tmp"' EXIT INT TERM
		curl -fsSL --retry 3 -o "$tmp" "https://github.com/phpstan/phpstan/releases/download/${PHPSTAN_VERSION}/phpstan.phar" || exit 2
		mv "$tmp" "$phar"
	fi
	if [ -z "${WPMCP_PHPSTAN_PHAR:-}" ] && [ "$(shasum -a 256 "$phar" | cut -d' ' -f1)" != "$PHPSTAN_SHA256" ]; then
		say "checksum mismatch for $phar; delete it and rerun"
		exit 2
	fi
	export WPMCP_PHPSTAN_PHAR="$phar"
	PHPSTAN=(php "$phar")
fi
$plan_only || PHPCS=(php -d memory_limit=1G tools/standard/vendor/bin/phpcs --standard=phpcs-standard.xml.dist --runtime-set installed_paths "$PWD/tools/standard/vendor/slevomat/coding-standard")
$install_only && { say "toolchain ready"; exit 0; }

failed=0

# Whether anything under the given paths differs from $base or is untracked.
# The output is taken whole: under pipefail, `... | grep -q .` reads as false
# when grep exits before a writer is done (SIGPIPE, 141), which skipped gates
# in a worktree with both changed and untracked files.
touched() {
	local found
	found="$({ git diff --name-only "$base" -- "$@"; git ls-files --others --exclude-standard -- "$@"; } 2>/dev/null)"
	[ -n "$found" ]
}

gate() { # name, then the command
	local name="$1"; shift
	if $plan_only; then printf 'gate: %s\n' "$name"; return 0; fi
	if "$@"; then say "ok    $name"; else say "FAIL  $name"; failed=1; fi
}

# The WordPressCS ratchet (bin/check-phpcs-baseline.php): per sniff code
# counts over the whole tree against .phpcs-baseline.json. phpcs runs in
# parallel (about 8 s instead of 35 s); WPMCP_PHPCS_EXTRA_ARGS overrides it.
wpcs_ratchet() {
	WPMCP_PHPCS_EXTRA_ARGS="${WPMCP_PHPCS_EXTRA_ARGS:---parallel=8}" php bin/check-phpcs-baseline.php
}

guard_ref="${diff_ref:-origin/main}"
if [ -z "$diff_ref" ]; then
	full_paths=()
	for dir in src/Kernel src/Api src/Modules pro/modules tools/phpstan tools/standard; do
		[ -d "$dir" ] && full_paths+=("$dir")
	done
	gate "phpstan (level max)" "${PHPSTAN[@]}" analyse -c phpstan.neon.dist -a tools/phpstan/autoload.php --no-progress --memory-limit=1G
	gate "phpcs (phpcs-standard.xml.dist)" "${PHPCS[@]}" -q "${full_paths[@]}"
	gate "gate rule tests" vendor/bin/phpunit --no-configuration --bootstrap tools/phpstan/test-bootstrap.php tests/kernel/PHPStan
	gate "registry check (every flavor)" php bin/build-registry.php --check --all-flavors --quiet
	gate "wpcs ratchet (composer lint:wpcs)" wpcs_ratchet
else
	base="$(git merge-base "$diff_ref" HEAD)" || { say "no merge base with $diff_ref"; exit 2; }
	changed=()
	while IFS= read -r file; do
		[ -f "$file" ] && changed+=("$file")
	done < <({ git diff --name-only --diff-filter=AMR "$base" -- 'src/*.php' 'tools/*.php'; git ls-files --others --exclude-standard -- 'src/*.php' 'tools/*.php'; } | sort -u)
	# The repo's own scripts (bin/*.php, such as bin/wpmcp-proxy.php) get
	# phpcs on their changed lines too (wpmcp-pro#741). They are not in
	# phpstan.neon.dist's paths, so phpstan stays on src/ and tools/. The
	# harness copies tests/harness/sync.sh writes into bin/ are excluded in
	# .git/info/exclude and never listed here.
	bin_changed=()
	while IFS= read -r file; do
		[ -f "$file" ] && bin_changed+=("$file")
	done < <({ git diff --name-only --diff-filter=AMR "$base" -- 'bin/*.php'; git ls-files --others --exclude-standard -- 'bin/*.php'; } | sort -u)
	say "${#changed[@]} changed PHP file(s) under src/ and tools/, ${#bin_changed[@]} under bin/, against $diff_ref ($base)"
	# The tools exit non-zero for any finding, legacy lines included, so
	# their exit status is not the verdict (with pipefail it would fail
	# every touched legacy file): diff-filter.php decides, and it exits 2
	# when a tool crashed and printed no JSON report.
	if [ "${#changed[@]}" -gt 0 ]; then
		phpstan_diff() {
			{ "${PHPSTAN[@]}" analyse -c phpstan.neon.dist -a tools/phpstan/autoload.php --no-progress --memory-limit=1G --error-format=json "${changed[@]}" 2>/dev/null || true; } \
				| php tools/standard/diff-filter.php phpstan "$base"
		}
		gate "phpstan (level max, changed lines)" phpstan_diff
	fi
	if [ $(( ${#changed[@]} + ${#bin_changed[@]} )) -gt 0 ]; then
		phpcs_diff() {
			{ "${PHPCS[@]}" -q --report=json ${changed[@]+"${changed[@]}"} ${bin_changed[@]+"${bin_changed[@]}"} || true; } | php tools/standard/diff-filter.php phpcs "$base"
		}
		gate "phpcs (changed lines)" phpcs_diff
	fi
	# Pro PHP the change touched (wpmcp-pro#552): the pro/ files that differ
	# from the pro gitlink at the merge base, filtered to their changed lines
	# in the pro repo's own diff (diff-filter.php --repo=pro).
	if [ -e pro/.git ]; then
		# git exports GIT_DIR (and friends) to hooks run in a worktree; with
		# them `git -C pro` reads the plugin repo and lists every pro file as
		# new, so the pro repo is always read without them.
		pro_git() { env -u GIT_DIR -u GIT_WORK_TREE -u GIT_INDEX_FILE git -C pro "$@"; }
		pro_base="$(git rev-parse "$base:pro" 2>/dev/null || true)"
		pro_changed=()
		if [ -n "$pro_base" ]; then
			while IFS= read -r file; do
				[ -f "pro/$file" ] && pro_changed+=("pro/$file")
			done < <({ pro_git diff --name-only --diff-filter=AMR "$pro_base" -- 'src/*.php' 'modules/*.php'; pro_git ls-files --others --exclude-standard -- 'src/*.php' 'modules/*.php'; } | sort -u)
		fi
		say "${#pro_changed[@]} changed PHP file(s) under pro/src and pro/modules against pro ${pro_base:-(no pro gitlink at the merge base)}"
		if [ "${#pro_changed[@]}" -gt 0 ]; then
			pro_phpstan_diff() {
				{ "${PHPSTAN[@]}" analyse -c phpstan.neon.dist -a tools/phpstan/autoload.php --no-progress --memory-limit=1G --error-format=json "${pro_changed[@]}" 2>/dev/null || true; } \
					| php tools/standard/diff-filter.php phpstan "$pro_base" --repo=pro
			}
			pro_phpcs_diff() {
				{ "${PHPCS[@]}" -q --report=json "${pro_changed[@]}" || true; } | php tools/standard/diff-filter.php phpcs "$pro_base" --repo=pro
			}
			gate "phpstan (level max, changed pro lines)" pro_phpstan_diff
			gate "phpcs (changed pro lines)" pro_phpcs_diff
		fi
	else
		say "pro/ is not checked out: changed pro lines are not analysed"
	fi
	if touched tools/phpstan tests/kernel/PHPStan; then
		gate "gate rule tests" vendor/bin/phpunit --no-configuration --bootstrap tools/phpstan/test-bootstrap.php tests/kernel/PHPStan
	fi
	if touched src/Modules pro/modules src/Api tools/registry; then
		gate "registry check (every flavor)" php bin/build-registry.php --check --all-flavors --quiet
	fi
	# The ratchet counts the whole tree, so any change to what it reads runs
	# it (wpmcp-pro#732: sweep merges added 19 findings across 5 sniff codes
	# while nothing on the push path ran it).
	if touched src wpmcp.php scripts/flavors/wporg/wpmcp.php phpcs-wporg.xml.dist .phpcs-baseline.json bin/check-phpcs-baseline.php tools/lint composer.lock; then
		gate "wpcs ratchet (composer lint:wpcs)" wpcs_ratchet
	fi
	# Rule 13: a change to the code the tool surface comes from must leave the
	# golden capture equal to tests/support/golden/baseline, so a surface
	# change carries its regenerated baseline. The capture records the hooks
	# every file under src registers and everything pro adds, so the surface
	# is all of src plus the pro gitlink (ENG-053: a src/Freemius-only change
	# and pro pointer moves skipped the gate and left main red). build/registry
	# is generated (and ignored), so src/Modules stands for it.
	surface=(src pro build/registry)
	# The golden test and baseline live in the tests submodule, so a change
	# to them shows in the outer repo only as a tests gitlink move: read the
	# tests repo's own diff from the gitlink at the merge base (paths are
	# relative to tests/). Without GIT_DIR and friends, as for pro above.
	tests_touched() {
		[ -e tests/.git ] || return 1
		local tests_base found
		tests_base="$(git rev-parse "$base:tests" 2>/dev/null)" || return 1
		found="$( {
			env -u GIT_DIR -u GIT_WORK_TREE -u GIT_INDEX_FILE git -C tests diff --name-only "$tests_base" -- "$@"
			env -u GIT_DIR -u GIT_WORK_TREE -u GIT_INDEX_FILE git -C tests ls-files --others --exclude-standard -- "$@"
		} 2>/dev/null)"
		[ -n "$found" ]
	}
	if touched "${surface[@]}" || tests_touched golden support/golden; then
		golden_check() {
			golden_log="$(mktemp "${TMPDIR:-/tmp}/wpmcp-standard-golden.XXXXXX")" || return 1
			# The log goes on any exit, Ctrl-C included.
			trap 'rm -f "${tmp:-}" "${golden_log:-}"' EXIT INT TERM
			local rc=0
			bash bin/test-local.sh -- --group golden tests/golden </dev/null >"$golden_log" 2>&1 || rc=1
			[ "$rc" = 0 ] || grep -E -A20 '^[0-9]+\) ' "$golden_log" | head -60 >&2
			rm -f "$golden_log"
			[ "$rc" = 0 ] && return 0
			if tests_touched support/golden/baseline; then
				say "golden: the capture still differs from the baseline this change updates; regenerate it again"
			else
				say "golden: this change alters the tool surface and does not update tests/support/golden/baseline"
			fi
			say "golden: WPMCP_GOLDEN_REGENERATE=1 bash bin/test-local.sh -- --group golden tests/golden, review the diff and commit it"
			return 1
		}
		gate "golden baseline (rule 13)" golden_check
	fi
fi
gate "central-list guard" php tools/standard/central-list-guard.php "$guard_ref"

$plan_only && exit 0
[ "$failed" = 0 ] && say "standard: all gates passed" || say "standard: FAILED (docs/CODING-STANDARD.md)"
exit "$failed"
