#!/usr/bin/env bash
#
# GitHub CI, run locally: the PHPUnit and CI workflows (.github/workflows/
# phpunit.yml and ci.yml) on this machine, in minutes, before a push.
#
#   bin/ci-local.sh              --impact on a branch, --full on main
#   bin/ci-local.sh --impact     what CI runs on a pull request: the tests the
#                                impact map selects for the files changed
#                                against origin/main, on WP 7.1 and on PHP 8.1
#                                with WP 6.9, plus the free live legs the
#                                change touches (or the full run, when
#                                .github/ci/impact.php decides so, as on CI)
#   bin/ci-local.sh --full       what CI runs on main: every shard (WP 7.1 with
#                                coverage x4, WP 6.9 x3, WP 7.1 multisite x3,
#                                PHP 8.1 WP 6.9 x2), the coverage floor and
#                                every free live leg
#   bin/ci-local.sh --quick      the local loop: the impact selection on WP 7.1
#                                only, split over 8 shards, no live legs, no
#                                coverage, no static checks, the tests that
#                                failed last time first and a stop at the first
#                                failure (PHPUnit's result cache). Not a CI
#                                mirror: run --impact before pushing.
#
# Options:
#   --dirty          test the working tree (uncommitted and untracked files
#                    too) instead of the last commit
#   --ref=<rev>      test that commit instead of HEAD (to reproduce an old CI run)
#   --with-pro       also check out pro/ (copied from this checkout) and run the
#                    private Pro suite; CI never sees it, the local gate does
#   --ci-run=<id>    use the exact shard files of that GitHub PHPUnit run (its
#                    "shards" artifact), to reproduce a shard-order failure
#   --jobs=N         workers (default: the cores less two, at most 10; half
#                    the cores while a test gate holds a run slot)
#   --no-static      skip the static checks
#   --no-live        skip the live legs
#   --no-coverage    skip coverage and the floor in --full
#   --plugin-check   also run ci.yml's plugin-check job the way a push to main
#                    runs it (bin/plugin-check-local.sh: the directory build,
#                    the whole scan, wp-env, the CI memory cap); on by default
#                    in a full run when Docker is up, about 5 minutes
#   --no-plugin-check  skip it in a full run too
#   --keep-going     run the tests even when a static check failed
#   --plan           print what would run, run nothing
#   --prune [--all]  apply the cache budget now (--all: remove every run log
#                    and the CI data, and destroy the Plugin Check site), run
#                    nothing
#
# Why it matches CI: the plan is made by the very scripts the workflow runs,
# in a throwaway worktree of the commit with no pro/ checked out (as CI checks
# out without submodules): .github/ci/impact.php picks the mode and the tests,
# .github/ci/shard.php writes the shard files, .github/ci/unit-matrix.php the
# matrix rows, .github/ci/live-legs.sh the live legs, .github/ci/baseline-gate.php
# judges each shard, bin/check-coverage.php the merged coverage against the
# floor the workflow reads, and the static checks are the same commands as the
# static job of ci.yml. Each shard runs its shard file in one PHPUnit process,
# as a CI job does, so tests that depend on what ran before them in a shard
# fail here too. The CI data the plan needs (the newest impact map and the
# per-file timings that balance the shards) come from main's latest PHPUnit
# run through gh, cached per run; offline, the committed impact map and the
# file sizes are used, as CI does without its caches.
#
# Where it differs from CI, and why:
#   - PHP: CI runs 8.3 and 8.1. 8.1 is used here when installed (php@8.1);
#     8.3 too when installed, otherwise the default php, and the summary says so.
#     Set WPMCP_CI_PHP83 / WPMCP_CI_PHP81 to binaries to choose.
#   - The database is MariaDB as on CI (10.11 service there), one server for
#     the whole run on a RAM disk instead of one per job (bin/parallel-gate.php).
#   - Lint runs phpcs with --parallel and a cache: the same rules and result,
#     only faster.
#   - The compliance builds (ci.yml job compliance) are not run, and Plugin
#     Check (job plugin-check) runs only in a full run or with --plugin-check,
#     as a static check: bin/plugin-check-local.sh builds the directory build
#     and scans all of it on wp-env (Docker), as a push to main does; a pull
#     request on CI scans only the files it changes. The summary names what
#     was skipped.
#   - The coding standard on changed lines (bin/standard.sh --diff) is a
#     local gate, not CI; it runs in this checkout, as the pre-push hook does.
#
# Engine: bin/parallel-gate.php in CI mode (WPMCP_PARALLEL_CI_JOBS) runs the
# jobs: its own MariaDB on a RAM disk with durability off, one database per
# job copied from a template the WordPress installer filled once
# (WP_TESTS_SKIP_INSTALL=1), a core copy per job from the cached installs in
# ~/.cache/wpmcp-tests, pcov only in the coverage jobs.
#
# Lock and load: one ci-local at a time ($CACHE/locks/ci-local, a dead
# holder's lock is taken over). It takes no gate run slot, so it never waits
# an hour behind a full gate, but uses half the cores while one runs.
#
# Logs and cleanup: each run writes $CACHE/ci-local/runs/<timestamp>/
# (summary.txt, one log per job and static check, the JUnit reports). On exit
# (success, failure, Ctrl-C, TERM) the worktree is removed, coverage files
# dropped, and runs are pruned to the newest WPMCP_CI_LOCAL_KEEP_RUNS
# (default 5) and WPMCP_CI_LOCAL_MAX_MB (default 300) in all; CI data keeps
# the newest run. `bin/ci-local.sh --prune` does the same now.

set -euo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)
CACHE=${WPMCP_TEST_CACHE:-$HOME/.cache/wpmcp-tests}
CI_CACHE=$CACHE/ci-local
TREE=$CI_CACHE/tree
LOCK=$CACHE/locks/ci-local
KEEP_RUNS=${WPMCP_CI_LOCAL_KEEP_RUNS:-5}
MAX_MB=${WPMCP_CI_LOCAL_MAX_MB:-300}
REPO_SLUG=${WPMCP_CI_REPO:-wpmcp/wordpress-mcp}

say() { printf '\033[1m[ci-local]\033[0m %s\n' "$*"; }
die() { printf '\033[31m[ci-local]\033[0m %s\n' "$*" >&2; exit 1; }
now() { perl -MTime::HiRes=time -e 'printf "%.1f", time'; }
pid_alive() { [ -n "${1:-}" ] && kill -0 "$1" 2>/dev/null; }

mode="" dirty=false ref="" with_pro=false ci_run="" jobs="" static=true live=true coverage=true
keep_going=false plan_only=false prune=false prune_all=false quick=false plugin_check=""
for arg in "$@"; do
	case "$arg" in
		--impact) mode=impact ;;
		--full) mode=full ;;
		--quick) mode=impact quick=true ;;
		--dirty) dirty=true ;;
		--ref=*) ref=${arg#--ref=} ;;
		--with-pro) with_pro=true ;;
		--ci-run=*) ci_run=${arg#--ci-run=} ;;
		--jobs=*) jobs=${arg#--jobs=} ;;
		--no-static) static=false ;;
		--no-live) live=false ;;
		--no-coverage) coverage=false ;;
		--keep-going) keep_going=true ;;
		--plugin-check) plugin_check=true ;;
		--no-plugin-check) plugin_check=false ;;
		--plan) plan_only=true ;;
		--prune) prune=true ;;
		--all) prune_all=true ;;
		-h|--help) sed -n '2,/^set -euo/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;;
		*) die "unknown option: $arg (see --help)" ;;
	esac
done
[ -z "$jobs" ] || [[ "$jobs" =~ ^[1-9][0-9]*$ ]] || die "--jobs=N needs a whole number"
[ -z "$ref" ] || [ "$dirty" = false ] || die "--dirty and --ref do not mix"

# ---------------------------------------------------------------- cache budget

# Removes the worktree when no ci-local is using it.
remove_tree() {
	[ -e "$TREE" ] || { git -C "$SRC" worktree prune 2>/dev/null || true; return 0; }
	# Our own detached throwaway copy of a commit: nothing in it is anyone's work.
	git -C "$SRC" worktree remove --force "$TREE" 2>/dev/null || rm -rf "$TREE"
	git -C "$SRC" worktree prune 2>/dev/null || true
}

# Keeps the newest KEEP_RUNS run folders within MAX_MB, never the one of a
# live run; CI data keeps only the newest run's.
prune_cache() {
	local all=${1:-false} d n=0 kb total=0 owner
	mkdir -p "$CI_CACHE/runs"
	# shellcheck disable=SC2012 # names are timestamps we write.
	for d in $(ls -1d "$CI_CACHE"/runs/*/ 2>/dev/null | sort -r); do
		owner=$(cat "$d/.pid" 2>/dev/null || true)
		if pid_alive "$owner" && [ "$owner" != $$ ]; then continue; fi
		[ "$owner" = $$ ] && { kb=$(du -sk "$d" | cut -f1); total=$((total + kb)); n=$((n + 1)); continue; }
		kb=$(du -sk "$d" | cut -f1)
		n=$((n + 1))
		if [ "$all" = true ] || [ "$n" -gt "$KEEP_RUNS" ] || [ $((total + kb)) -gt $((MAX_MB * 1024)) ]; then
			rm -rf "$d"
		else
			total=$((total + kb))
		fi
	done
	# shellcheck disable=SC2012
	for d in $(ls -1td "$CI_CACHE"/ci-data/*/ 2>/dev/null | tail -n +2); do rm -rf "$d"; done
	[ "$all" = false ] || rm -rf "$CI_CACHE/ci-data" "$CI_CACHE/result-cache"
	rm -f "$CI_CACHE"/phpcs-*.cache.old 2>/dev/null || true
}

lock_holder() { cat "$LOCK/pid" 2>/dev/null || true; }

if [ "$prune" = true ]; then
	if pid_alive "$(lock_holder)"; then
		say "A ci-local run (pid $(lock_holder)) is going: its worktree and logs stay."
	else
		remove_tree
	fi
	prune_cache "$prune_all"
	# --all also destroys the Plugin Check site (wp-env containers, volumes and
	# its WordPress download in $CACHE/plugin-check).
	if [ "$prune_all" = true ] && [ -x "$SRC/bin/plugin-check-local.sh" ]; then
		"$SRC/bin/plugin-check-local.sh" --prune || true
	fi
	say "Pruned: $(du -sh "$CI_CACHE" 2>/dev/null | cut -f1 || echo 0) left in $CI_CACHE."
	exit 0
fi

# ---------------------------------------------------------------- lock

mkdir -p "$CACHE/locks" "$CI_CACHE/runs"
acquire_lock() {
	local waited=0 said=false holder
	while ! mkdir "$LOCK" 2>/dev/null; do
		holder=$(lock_holder)
		if [ -n "$holder" ] && ! pid_alive "$holder"; then
			rm -rf "$LOCK"
			continue
		fi
		[ "$waited" -lt "${WPMCP_CI_LOCAL_TIMEOUT:-3600}" ] || die "timed out waiting for the ci-local lock (pid $holder)"
		[ "$said" = true ] || { say "Waiting for another ci-local run (pid ${holder:-?}) to finish."; said=true; }
		sleep 2
		waited=$((waited + 2))
	done
	echo $$ >"$LOCK/pid"
}

RUN="" gate_status=0 plugin_check_pid=""
static_pids=()
cleanup() {
	local rc=$?
	trap - EXIT INT TERM
	for p in "${static_pids[@]+"${static_pids[@]}"}" ${plugin_check_pid:-}; do
		pkill -TERM -P "$p" 2>/dev/null || true
		kill -TERM "$p" 2>/dev/null || true
	done
	if [ "$(lock_holder)" = $$ ]; then
		remove_tree
		[ -z "$RUN" ] || rm -rf "$RUN/logs/coverage" "$RUN/logs/clover-merged.xml" "$RUN/tree-shards"
		rm -f "$RUN/.pid" 2>/dev/null || true
		prune_cache false
		rm -rf "$LOCK"
	fi
	exit "$rc"
}

if [ "$plan_only" = false ]; then
	acquire_lock
	trap cleanup EXIT
	trap 'exit 130' INT
	trap 'exit 143' TERM
fi

# ---------------------------------------------------------------- disk

free_gb=$(df -k "$CACHE" | awk 'NR==2 {print int($4 / 1048576)}')
if [ "$plan_only" = false ]; then
	if [ "$free_gb" -lt 20 ]; then
		say "Only $free_gb GB free: pruning the test cache first."
		(cd "$SRC" && bash bin/test-local.sh --prune >/dev/null 2>&1) || true
		prune_cache false
		free_gb=$(df -k "$CACHE" | awk 'NR==2 {print int($4 / 1048576)}')
	fi
	[ "$free_gb" -ge 10 ] || die "Only $free_gb GB free on the volume holding $CACHE: free some space first."
fi

# ---------------------------------------------------------------- the tree

t_start=$(now)
stamp=$(date +%Y%m%d-%H%M%S)
if [ "$plan_only" = true ]; then
	RUN=$(mktemp -d "${TMPDIR:-/tmp}/ci-local-plan.XXXXXX")
	TREE=$RUN/tree
else
	RUN=$CI_CACHE/runs/$stamp
	mkdir -p "$RUN"
	echo $$ >"$RUN/.pid"
fi
[ "$plan_only" = false ] || trap 'git -C "$SRC" worktree remove --force "$TREE" >/dev/null 2>&1 || true; rm -rf "$RUN"' EXIT

git -C "$SRC" rev-parse --verify -q origin/main >/dev/null || die "origin/main is not fetched (git fetch origin)"
rev=$(git -C "$SRC" rev-parse --verify "${ref:-HEAD}^{commit}") || die "no such commit: ${ref:-HEAD}"
remove_tree
git -C "$SRC" worktree add --detach --quiet "$TREE" "$rev"
touch "$TREE/.metadata_never_index"
if [ "$dirty" = true ]; then
	# The working tree as it is: tracked changes, then untracked files, as one
	# throwaway commit so .github/ci/impact.php sees them in its git diff.
	git -C "$SRC" diff HEAD --binary --ignore-submodules=all >"$RUN/dirty.patch"
	[ ! -s "$RUN/dirty.patch" ] || git -C "$TREE" apply --whitespace=nowarn "$RUN/dirty.patch"
	git -C "$SRC" ls-files --others --exclude-standard -z | rsync -a --from0 --files-from=- "$SRC/" "$TREE/"
	if [ -n "$(git -C "$TREE" status --porcelain --ignore-submodules=all)" ]; then
		git -C "$TREE" add -A
		git -C "$TREE" -c user.name=ci-local -c user.email=ci-local@localhost -c commit.gpgsign=false \
			commit -q --no-verify -m "ci-local: working tree of $(git -C "$SRC" rev-parse --short HEAD)"
	fi
	rm -f "$RUN/dirty.patch"
fi
head_line="$(git -C "$TREE" log -1 --format='%h %s' | cut -c1-60)"
if [ "$with_pro" = true ]; then
	[ -f "$SRC/pro/wpmcp-pro.php" ] || [ -d "$SRC/pro/src" ] || die "--with-pro: pro/ is not checked out in $SRC (git submodule update --init pro)"
	# The checkout's pro/ as it is (a clone on APFS, so instant), without its git file.
	cp -c -R "$SRC/pro/." "$TREE/pro/" 2>/dev/null || rsync -a "$SRC/pro/" "$TREE/pro/"
	rm -f "$TREE/pro/.git"
fi

t_tree=$(now)
# vendor/: cloned from this checkout when composer.lock is the same (APFS
# clone, about a second), then `composer install` as CI runs it, which is a
# no-op on a matching vendor/ and regenerates the autoloader and registry.
if [ -d "$SRC/vendor" ] && cmp -s "$SRC/composer.lock" "$TREE/composer.lock"; then
	cp -c -R "$SRC/vendor" "$TREE/vendor" 2>/dev/null || cp -R "$SRC/vendor" "$TREE/vendor"
fi
(cd "$TREE" && composer install --no-interaction --prefer-dist --no-progress --quiet) >"$RUN/composer.log" 2>&1 \
	|| { cat "$RUN/composer.log" >&2; die "composer install failed in the worktree"; }
t_vendor=$(now)

cd "$TREE"

# ---------------------------------------------------------------- PHP

find_php() {
	local want=$1 var=$2 c
	if [ -n "${!var:-}" ]; then echo "${!var}"; return; fi
	for c in "/opt/homebrew/opt/php@$want/bin/php" "/usr/local/opt/php@$want/bin/php" "$(command -v "php$want" 2>/dev/null || true)"; do
		[ -n "$c" ] && [ -x "$c" ] && { echo "$c"; return; }
	done
	command -v php
}
PHP83=$(find_php 8.3 WPMCP_CI_PHP83)
PHP81=$(find_php 8.1 WPMCP_CI_PHP81)
php_ver() { "$1" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;'; }
php_note=""
[ "$(php_ver "$PHP83")" = 8.3 ] || php_note+="PHP $(php_ver "$PHP83") stands in for CI's 8.3. "
[ "$(php_ver "$PHP81")" = 8.1 ] || php_note+="PHP $(php_ver "$PHP81") stands in for CI's 8.1. "

# ---------------------------------------------------------------- CI data

# The newest impact map and shard timings CI would restore from its caches,
# taken from main's latest PHPUnit run that built a map: its impact-map
# artifact, and timings.php over its small JUnit artifacts (the WP 6.9, PHP
# 8.1 and multisite shards; the coverage shards' artifacts hold hundreds of
# MB of coverage, so their times are left out of the mean). Cached per run,
# asked for at most once every 30 minutes.
ci_map="" ci_timings=""
fetch_ci_data() {
	local stamp_file=$CI_CACHE/ci-data/.checked run dir names
	mkdir -p "$CI_CACHE/ci-data"
	if [ -f "$stamp_file" ] && [ -n "$(find "$stamp_file" -mmin -30 2>/dev/null)" ]; then
		run=$(cat "$stamp_file")
	elif command -v gh >/dev/null 2>&1; then
		run=$(gh api "repos/$REPO_SLUG/actions/artifacts?name=impact-map&per_page=20" \
			--jq '[.artifacts[] | select(.workflow_run.head_branch == "main" and (.expired | not))][0].workflow_run.id // empty' 2>/dev/null || true)
		[ -z "$run" ] || echo "$run" >"$stamp_file"
	fi
	if [ -n "${run:-}" ] && [ ! -f "$CI_CACHE/ci-data/$run/impact-map.json" ]; then
		dir=$CI_CACHE/ci-data/$run
		rm -rf "$dir.tmp" && mkdir -p "$dir.tmp"
		names=$(gh api "repos/$REPO_SLUG/actions/runs/$run/artifacts?per_page=100" \
			--jq '.artifacts[] | select(.name | test("^unit-(phpunit-floor|multisite)-")) | .name' 2>/dev/null || true)
		local nargs=(-n impact-map) n
		for n in $names; do nargs+=(-n "$n"); done
		if gh run download "$run" -R "$REPO_SLUG" -D "$dir.tmp" "${nargs[@]}" >/dev/null 2>&1; then
			find "$dir.tmp" -name junit.xml -print0 | xargs -0 "$PHP83" .github/ci/timings.php "$dir.tmp/timings.json" >/dev/null 2>&1 || true
			mkdir -p "$dir"
			mv "$dir.tmp/impact-map/impact-map.json" "$dir/" 2>/dev/null || find "$dir.tmp" -name impact-map.json -exec mv {} "$dir/" \;
			[ ! -f "$dir.tmp/timings.json" ] || mv "$dir.tmp/timings.json" "$dir/"
		fi
		rm -rf "$dir.tmp"
	fi
	# The newest data we have, even if the network is down now.
	dir=$(ls -1td "$CI_CACHE"/ci-data/*/ 2>/dev/null | head -1 || true)
	[ -z "$dir" ] || { [ ! -f "$dir/impact-map.json" ] || ci_map="${dir}impact-map.json"; [ ! -f "$dir/timings.json" ] || ci_timings="${dir}timings.json"; }
}
fetch_ci_data
timings=${ci_timings:--}

# ---------------------------------------------------------------- plan

if [ -z "$mode" ]; then
	# A commit main already has: what main's push runs (full). A branch: what
	# its pull request runs (impact).
	if git merge-base --is-ancestor "$rev" origin/main && [ "$dirty" = false ]; then mode=full; else mode=impact; fi
fi
base=$(git merge-base origin/main HEAD)
reason="--full"
impact_n=1 impact_legs=""
mkdir -p "$RUN/impact"
if [ "$mode" = impact ]; then
	# The plan job's "Select tests" step: a selector crash runs the full suite.
	if "$PHP83" .github/ci/impact.php --base "$base" --head HEAD --labels "" \
		--map "$ci_map" --map tests/impact-map.json --timings "$timings" \
		--out "$RUN/impact" >"$RUN/impact/outputs.txt" 2>"$RUN/impact/stderr.txt" \
		&& grep -qE '^mode=(full|impact)$' "$RUN/impact/outputs.txt"; then
		mode=$(sed -n 's/^mode=//p' "$RUN/impact/outputs.txt")
		reason=$(sed -n 's/^reason=//p' "$RUN/impact/outputs.txt")
		impact_n=$(sed -n 's/^shards=//p' "$RUN/impact/outputs.txt")
		impact_legs=$(sed -n 's/^legs=//p' "$RUN/impact/outputs.txt")
	else
		reason="the impact selector failed ($(head -1 "$RUN/impact/stderr.txt")); running the full suite"
		mode=full
	fi
	[ "$mode" = impact ] || [ "$quick" = false ] || say "--quick: the selector chose a full run; quick mode runs it on WP 7.1 only."
fi

# The plan job's "Shard the suite" step.
rm -rf shards
if [ -n "$ci_run" ]; then
	gh run download "$ci_run" -R "$REPO_SLUG" -n shards -D shards >/dev/null || die "could not download the shards artifact of run $ci_run"
	if [ -f shards/shard-4-1.xml ]; then mode=full; else mode=impact; impact_n=$(ls shards | sed -n 's/^shard-\([0-9]*\)-.*/\1/p' | sort -u | head -1); fi
	reason="the shard files of CI run $ci_run ($mode)"
fi
if [ "$mode" = impact ]; then
	[ -n "$ci_run" ] || SHARD_ONLY=$RUN/impact/tests.txt "$PHP83" .github/ci/shard.php shards "$timings" "$impact_n" >"$RUN/shard.txt"
	"$PHP83" .github/ci/unit-matrix.php impact "$impact_n" "$impact_legs" >"$RUN/matrix.txt"
else
	[ -n "$ci_run" ] || "$PHP83" .github/ci/shard.php shards "$timings" 4 3 2 >"$RUN/shard.txt"
	"$PHP83" .github/ci/unit-matrix.php full >"$RUN/matrix.txt"
fi
sed -n 's/^unit-matrix=//p' "$RUN/matrix.txt" >"$RUN/unit-matrix.json"
live_legs=""
if [ "$live" = true ] && [ "$quick" = false ]; then
	if [ "$mode" = full ]; then
		live_legs=$(LIVE_GROUPS=3 bash .github/ci/live-legs.sh --list | tr '\n' ' ')
	else
		live_legs=$impact_legs
	fi
fi
if [ "$quick" = true ]; then
	# Not a CI mirror: the same selection split by shard.php over more shards
	# (WPMCP_CI_LOCAL_QUICK_SHARDS, default 8), on WP 7.1 only, so the wall
	# clock is about the slowest test class instead of the whole selection.
	q=${WPMCP_CI_LOCAL_QUICK_SHARDS:-8}
	rm -rf shards
	if [ "$mode" = impact ]; then
		nsel=$(grep -c . "$RUN/impact/tests.txt")
		[ "$q" -le "$nsel" ] || q=$nsel
		SHARD_ONLY=$RUN/impact/tests.txt "$PHP83" .github/ci/shard.php shards "$timings" "$q" >"$RUN/shard.txt"
	else
		"$PHP83" .github/ci/shard.php shards "$timings" "$q" >"$RUN/shard.txt"
	fi
	# shellcheck disable=SC2016 # PHP code.
	"$PHP83" -r '$n = (int) $argv[1]; $first = json_decode(file_get_contents($argv[2]), true)[0]; echo json_encode(array_map(fn($i) => ["label" => "quick WP " . $first["wp"], "leg" => "phpunit-default", "wp" => $first["wp"], "php" => $first["php"], "multisite" => false, "coverage" => false, "of" => $n, "shard" => $i], range(1, $n)));' "$q" "$RUN/unit-matrix.json" >"$RUN/unit-matrix.json.tmp"
	mv "$RUN/unit-matrix.json.tmp" "$RUN/unit-matrix.json"
fi

read -r -a wp_versions <<<"$(sed -n 's/^WP_VERSIONS="\(.*\)"/\1/p' bin/test-local.sh)"
default_wp=${wp_versions[0]}
floor_wp=$(sed -n 's/^Requires at least:[[:space:]]*//p' readme.txt | head -1 | tr -d '[:space:]')
# The floor the workflow's coverage step reads: the variable its sed names.
floor_var=$(sed -n "s/.*sed -n 's\/^\([A-Z_]*FLOOR\)=\/\/p' bin\/test-local.sh.*/\1/p" .github/workflows/phpunit.yml | head -1)
[ "$with_pro" = false ] || floor_var=COVERAGE_FLOOR # with Pro, the local gate's floor
cov_floor=$(sed -n "s/^${floor_var:-COVERAGE_FLOOR}=//p" bin/test-local.sh | head -1)
want_cov=false
if [ "$mode" = full ] && [ "$coverage" = true ] && [ "$quick" = false ]; then
	# Captured first: grep -q would exit early and, under pipefail, the SIGPIPE
	# it leaves php with would read as "not loaded".
	php_modules=$("$PHP83" -m)
	if grep -qi '^pcov$' <<<"$php_modules"; then want_cov=true; else say "pcov is not loaded in $PHP83: no coverage floor."; fi
fi

CI_LOCAL_PHP83=$PHP83 CI_LOCAL_PHP81=$PHP81 CI_LOCAL_COVERAGE=$([ "$want_cov" = true ] && echo 1 || echo 0) \
	CI_LOCAL_DEFAULT_WP=$default_wp CI_LOCAL_TIMINGS=$([ "$timings" = - ] || echo "$timings") \
	CI_LOCAL_PRO=$([ "$with_pro" = true ] && echo 1 || echo 0) CI_LOCAL_QUICK=$([ "$quick" = true ] && echo 1 || echo 0) \
	CI_LOCAL_CACHE=$CACHE \
	"$PHP83" "$SRC/bin/ci-local.php" jobs "$TREE" "$RUN/unit-matrix.json" "$live_legs" "$RUN/jobs.json" >"$RUN/jobs.txt"

# Workers: the cores less two, at most 10; half the cores while a test gate
# (bin/test-local.sh, which holds a run slot) is going, so both stay usable.
ncpu=$(sysctl -n hw.ncpu 2>/dev/null || nproc 2>/dev/null || echo 4)
busy=""
for l in "$CACHE"/locks/run-*/; do
	p=$(cat "${l}pid" 2>/dev/null || true)
	if pid_alive "$p"; then busy=$p; fi
done
if [ -z "$jobs" ]; then
	jobs=$((ncpu - 2)); [ "$jobs" -le 10 ] || jobs=10
	[ -z "$busy" ] || jobs=$((ncpu / 2))
	[ "$jobs" -ge 2 ] || jobs=2
fi

say "$(git log -1 --format='%h' HEAD) ($([ "$dirty" = true ] && echo 'working tree' || echo 'commit')$([ "$with_pro" = true ] && echo ', with Pro' || echo ', free only'))  mode $mode: $reason"
say "Plan: $(cat "$RUN/jobs.txt"); $jobs workers${busy:+ (a gate, pid $busy, is running: half the cores)}; coverage $want_cov${want_cov:+ (floor $cov_floor)}."
[ -z "$php_note" ] || say "$php_note"
[ -n "$ci_map" ] || say "No CI impact map fetched (gh offline?): using the committed tests/impact-map.json."
[ "$timings" != - ] || say "No CI timings: shards balanced by file size, as CI does without its timings cache."
if [ "$plan_only" = true ]; then
	cat "$RUN/shard.txt" 2>/dev/null || true
	"$PHP83" -r 'foreach (json_decode(file_get_contents($argv[1]), true)["jobs"] as $j) printf("  %-40s %-26s %s\n", $j["label"], $j["spec"], $j["config"] ? basename($j["config"]) : "whole leg");' "$RUN/jobs.json"
	exit 0
fi
t_plan=$(now)

# ---------------------------------------------------------------- static

# ci.yml's static job, all at once: the licensed guard, composer lint, composer
# drift:check and the PHP 8.1 syntax check; plus the coding standard on
# changed lines, the local gate the pre-push hook runs, in this checkout.
: >"$RUN/static.tsv"
run_static() {
	local name=$1 dir=$2
	shift 2
	(
		t0=$(now)
		rc=0
		(cd "$dir" && "$@") >"$RUN/static-$name.log" 2>&1 </dev/null || rc=$?
		printf '%s\t%s\t%s\t%s\n' "$name" "$rc" "$(echo "$(now) - $t0" | bc)" "$RUN/static-$name.log" >>"$RUN/static.tsv"
	) &
	static_pids+=($!)
}
static_failed=false
if [ "$static" = true ] && [ "$quick" = false ]; then
	say "Static checks..."
	run_static licensed-guard "$TREE" bash .github/ci/licensed-guard.sh
	run_static lint-psr12 "$TREE" "$PHP83" vendor/bin/phpcs -q --parallel=4 "--cache=$CI_CACHE/phpcs-psr12.cache"
	run_static lint-wpcs "$TREE" env WPMCP_PHPCS_EXTRA_ARGS="--parallel=4
--cache=$CI_CACHE/phpcs-wpcs.cache" "$PHP83" bin/check-phpcs-baseline.php
	run_static drift "$TREE" "$PHP83" bin/check-ability-drift.php --strict
	run_static php81-syntax "$TREE" env PATH="$(dirname "$PHP81"):$PATH" bash .github/ci/php-syntax.sh
	if [ -z "$ref" ] && [ -x "$SRC/bin/standard.sh" ]; then
		run_static standard-diff "$SRC" bash bin/standard.sh --diff=origin/main
	fi
	for p in "${static_pids[@]}"; do wait "$p" || true; done
	static_pids=()
	# Plugin Check, the push way: the whole build in one process under the CI
	# memory cap (main 1ace1bd7 broke on that cap while every PR scan passed).
	# It takes minutes, so it runs beside the tests and is judged after them.
	if [ -z "$plugin_check" ]; then
		plugin_check=false
		if [ "$mode" = full ] && [ -f "$TREE/bin/plugin-check-local.sh" ] && docker info >/dev/null 2>&1; then plugin_check=true; fi
	fi
	if [ "$plugin_check" = true ]; then
		[ -f "$TREE/bin/plugin-check-local.sh" ] || die "--plugin-check: this commit has no bin/plugin-check-local.sh"
		say "Plugin Check (whole build, wp-env) runs beside the tests..."
		run_static plugin-check "$TREE" bash bin/plugin-check-local.sh "--tree=$TREE"
		plugin_check_pid=${static_pids[0]}
		static_pids=()
	fi
	if [ "$plugin_check" = true ]; then
		printf 'compliance\tskip\t0\tci.yml job not run here (release builds)\n' >>"$RUN/static.tsv"
	else
		printf 'compliance + plugin-check\tskip\t0\tci.yml jobs not run here (release builds; Plugin Check runs in a full run with Docker up, or with --plugin-check)\n' >>"$RUN/static.tsv"
	fi
	if awk -F '\t' '$2 != "0" && $2 != "skip" {bad=1} END {exit !bad}' "$RUN/static.tsv"; then
		static_failed=true
	fi
fi
t_static=$(now)

# ---------------------------------------------------------------- tests

mariadb_dir() {
	local f prefix
	if [ -n "${WPMCP_MARIADB_BIN:-}" ]; then echo "$WPMCP_MARIADB_BIN"; return; fi
	for f in mariadb@10.11 mariadb@11.4 mariadb@10.6 mariadb; do
		prefix=$(brew --prefix "$f" 2>/dev/null) || continue
		[ -x "$prefix/bin/mariadbd" ] && { echo "$prefix/bin"; return; }
	done
	command -v mariadbd >/dev/null && { dirname "$(command -v mariadbd)"; return; }
	die "MariaDB not found (brew install mariadb@10.11)"
}

if [ "$static_failed" = true ] && [ "$keep_going" = false ]; then
	say "A static check failed: not running the tests (--keep-going runs them anyway)."
else
	say "Tests: $jobs workers, logs in $RUN/logs"
	set +e
	WPMCP_PARALLEL_ROOT=$TREE WPMCP_PARALLEL_CI_JOBS=$RUN/jobs.json WPMCP_PARALLEL_LOG_DIR=$RUN/logs \
		WPMCP_PARALLEL_WORKERS=$jobs WPMCP_PARALLEL_COVERAGE=$want_cov WPMCP_COVERAGE_FLOOR=${cov_floor:-0} \
		WPMCP_DEFAULT_WP=$default_wp WPMCP_FLOOR_WP=$floor_wp WPMCP_TEST_CACHE=$CACHE \
		WPMCP_MARIADB_BIN=$(mariadb_dir) WPMCP_PARALLEL_PHP=$PHP83 \
		WPMCP_TEST_KEEP_INSTALLS=${WPMCP_TEST_KEEP_INSTALLS:-30} WPMCP_TEST_MAX_GB=${WPMCP_TEST_MAX_GB:-40} \
		WPMCP_PRUNE_COUNT_RECENT_ONLY=1 \
		"$PHP83" "$SRC/bin/parallel-gate.php" 2>&1 | tee "$RUN/gate.log" | grep --line-buffered -E '\[parallel\].* (done|FAIL) ' | sed -u 's/^.*\[parallel\][^ ]* /  /'
	gate_status=${PIPESTATUS[0]}
	set -e
	[ "$gate_status" -eq 0 ] || say "The engine exited $gate_status (its own verdict uses the local baselines for live legs too; the CI verdict below is the one that counts)."
	# The engine's per-leg table (tests, failures, skips, wall and CPU time).
	sed -n '/Summary:/,/slowest test classes/p' "$RUN/gate.log" | sed '1d;$d' || true
fi
if [ -n "${plugin_check_pid:-}" ]; then
	wait "$plugin_check_pid" || true
	if awk -F '\t' '$1 == "plugin-check" && $2 != "0" {bad=1} END {exit !bad}' "$RUN/static.tsv"; then
		say "Plugin Check failed: $RUN/static-plugin-check.log"
		static_failed=true
	fi
fi
t_end=$(now)

{
	printf 'times: tree %.1fs, vendor %.1fs, plan %.1fs, static %.1fs, tests %.1fs\n' \
		"$(echo "$t_tree - $t_start" | bc)" "$(echo "$t_vendor - $t_tree" | bc)" "$(echo "$t_plan - $t_vendor" | bc)" \
		"$(echo "$t_static - $t_plan" | bc)" "$(echo "$t_end - $t_static" | bc)"
} >"$RUN/times.txt"
set +e
"$PHP83" "$SRC/bin/ci-local.php" report "$TREE" "$RUN/logs" "$RUN/static.tsv" \
	"$([ "$want_cov" = true ] && echo "$cov_floor" || echo -)" "$(echo "$t_end - $t_start" | bc)" \
	"$head_line; $mode ($([ "$with_pro" = true ] && echo with Pro || echo free only)); $(cat "$RUN/times.txt")" | tee "$RUN/summary.txt"
status=${PIPESTATUS[0]}
set -e
[ "$static_failed" = false ] || status=1
exit "$status"
