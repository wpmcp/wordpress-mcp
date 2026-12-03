#!/usr/bin/env bash
#
# The ci.yml plugin-check job, run locally the way a push to main runs it: the
# whole directory build, every check, in one WP-CLI process, on wp-env with
# the same memory cap as CI (.github/ci/plugin-check.wp-env.override.json).
#
#   bin/plugin-check-local.sh                 build this checkout, then check it
#   bin/plugin-check-local.sh --tree=<dir>    build and check another checkout
#                                             (bin/ci-local.sh passes its tree)
#   bin/plugin-check-local.sh --no-build      check the existing build/wporg/wpmcp
#   bin/plugin-check-local.sh --prune         destroy the wp-env site and remove
#                                             its cache, run nothing
#
# Fails when Plugin Check exits non-zero (a PHP fatal such as the memory cap,
# which is what broke main 1ace1bd7), prints a critical error, or reports an
# ERROR finding (the action fails the job on those; warnings only annotate).
# Prints the peak memory of the check process against the cap, and warns
# above 75% of it, so growth shows before it breaks CI again.
#
# Needs Docker and npx. The site lives in ~/.cache/wpmcp-tests/plugin-check
# (WP_ENV_HOME there too) and is stopped on exit, also on failure and Ctrl-C;
# --prune destroys its containers and volumes. One run at a time (a lock in
# ~/.cache/wpmcp-tests/locks). Where it differs from CI: wp-env is pinned
# (WPMCP_WP_ENV_VERSION) and the site is reused between runs instead of
# started fresh; Plugin Check and WordPress are updated to the latest, as CI
# installs them.

set -euo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)
CACHE=${WPMCP_TEST_CACHE:-$HOME/.cache/wpmcp-tests}
PC_CACHE=$CACHE/plugin-check
ENV_DIR=$PC_CACHE/env
LOCK=$CACHE/locks/plugin-check
WP_ENV_VERSION=${WPMCP_WP_ENV_VERSION:-12.3.0}
PORT=${WPMCP_PLUGIN_CHECK_PORT:-8895}
export WP_ENV_HOME=$PC_CACHE/wp-env-home

say() { printf '\033[1m[plugin-check]\033[0m %s\n' "$*"; }
die() { printf '\033[31m[plugin-check]\033[0m %s\n' "$*" >&2; exit 1; }
wp_env() { (cd "$ENV_DIR" && npx -y "@wordpress/env@$WP_ENV_VERSION" "$@"); }

tree=$SRC build=true prune=false
for arg in "$@"; do
	case "$arg" in
		--tree=*) tree=${arg#--tree=} ;;
		--no-build) build=false ;;
		--prune) prune=true ;;
		-h|--help) sed -n '2,/^set -euo/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;;
		*) die "unknown option: $arg (see --help)" ;;
	esac
done
tree=$(cd "$tree" && pwd)

mkdir -p "$CACHE/locks" "$PC_CACHE"
if ! mkdir "$LOCK" 2>/dev/null; then
	holder=$(cat "$LOCK/pid" 2>/dev/null || true)
	if [ -n "$holder" ] && kill -0 "$holder" 2>/dev/null; then
		die "another plugin-check run (pid $holder) holds $LOCK"
	fi
	rm -rf "$LOCK"
	mkdir "$LOCK"
fi
echo $$ >"$LOCK/pid"
started=false
cleanup() {
	if [ "$started" = true ]; then wp_env stop >/dev/null 2>&1 || true; fi
	rm -rf "$LOCK"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

if [ "$prune" = true ]; then
	[ ! -f "$ENV_DIR/.wp-env.json" ] || wp_env destroy --force >/dev/null 2>&1 || true
	rm -rf "$PC_CACHE"
	say "Pruned $PC_CACHE."
	exit 0
fi

command -v npx >/dev/null || die "npx not found (install Node)"
docker info >/dev/null 2>&1 || die "Docker is not running"

BUILD=$tree/build/wporg/wpmcp
if [ "$build" = true ]; then
	say "Building the directory build in $tree..."
	(cd "$tree" && bash scripts/build-wporg-release.sh) >"$PC_CACHE/build.log" 2>&1 \
		|| { tail -20 "$PC_CACHE/build.log" >&2; die "scripts/build-wporg-release.sh failed (log: $PC_CACHE/build.log)"; }
fi
[ -f "$BUILD/wpmcp.php" ] || die "no build at $BUILD (run without --no-build)"

# The site: the action's .wp-env.json (latest core, the build mapped in as
# wp-content/plugins/wpmcp) plus the CI override file, and one must-use
# plugin, outside the scanned plugin, that reports the check's peak memory.
mkdir -p "$ENV_DIR/mu-plugins" "$WP_ENV_HOME"
cp "$tree/.github/ci/plugin-check.wp-env.override.json" "$ENV_DIR/.wp-env.override.json"
cap=$(sed -n 's/.*"WP_MAX_MEMORY_LIMIT": *"\([0-9]*\)M".*/\1/p' "$ENV_DIR/.wp-env.override.json")
[ -n "$cap" ] || die "no WP_MAX_MEMORY_LIMIT in .github/ci/plugin-check.wp-env.override.json"
printf '{ "core": null, "port": %d, "testsPort": %d, "mappings": { "wp-content/plugins/wpmcp": "%s", "wp-content/mu-plugins": "%s" } }\n' \
	"$PORT" "$((PORT + 1))" "$BUILD" "$ENV_DIR/mu-plugins" >"$ENV_DIR/.wp-env.json"
cat >"$ENV_DIR/mu-plugins/wpmcp-peak-memory.php" <<'PHP'
<?php
// Written by bin/plugin-check-local.sh: the peak memory of `wp plugin check`.
if ( defined( 'WP_CLI' ) && in_array( 'check', (array) ( $GLOBALS['argv'] ?? array() ), true ) ) {
	register_shutdown_function(
		static function () {
			fwrite( STDERR, 'wpmcp-peak-bytes=' . memory_get_peak_usage( true ) . PHP_EOL );
		}
	);
}
PHP

say "Starting wp-env (port $PORT; the first run downloads WordPress)..."
started=true
wp_env start --update >"$PC_CACHE/start.log" 2>&1 || { tail -20 "$PC_CACHE/start.log" >&2; die "wp-env start failed"; }
if wp_env run cli wp plugin is-installed plugin-check >/dev/null 2>&1; then
	wp_env run cli wp plugin update plugin-check >/dev/null 2>&1 || true
	wp_env run cli wp plugin activate plugin-check >/dev/null 2>&1
else
	wp_env run cli wp plugin install plugin-check --activate >/dev/null 2>&1 || die "could not install Plugin Check"
fi
wp_env run cli wp plugin activate wpmcp >/dev/null 2>&1 || die "wpmcp does not activate"
version=$(wp_env run cli wp plugin get plugin-check --field=version 2>/dev/null | tail -1)

say "Plugin Check $version on the whole build, cap ${cap}M..."
out=$PC_CACHE/results.txt err=$PC_CACHE/stderr.txt
t0=$(date +%s)
rc=0
wp_env run cli wp plugin check wpmcp --format=json --exclude-files=.wp-env.json \
	--require=./wp-content/plugins/plugin-check/cli.php >"$out" 2>"$err" || rc=$?
secs=$(($(date +%s) - t0))

peak=$(sed -n 's/^wpmcp-peak-bytes=\([0-9]*\).*/\1/p' "$err" | tail -1)
errors=$({ grep -o '"type":"ERROR"' "$out" || true; } | wc -l | tr -d ' ')
warnings=$({ grep -o '"type":"WARNING"' "$out" || true; } | wc -l | tr -d ' ')
peak_mb=$([ -n "$peak" ] && echo $((peak / 1048576)) || echo '?')
say "Done in ${secs}s: exit $rc, $errors errors, $warnings warnings, peak ${peak_mb}M of ${cap}M."

fail=false
if [ "$rc" -ne 0 ] || grep -q 'critical error' "$err"; then
	grep -v '^\(ℹ\|✔\|✖\)' "$err" | grep -v '^wpmcp-peak-bytes=' | sed '/^$/d' | head -10 >&2 || true
	fail=true
fi
if [ "$errors" -gt 0 ]; then
	grep -B2 '"type":"ERROR"' "$out" | grep '^FILE:' | sort -u >&2 || true
	fail=true
fi
if [ -n "$peak" ] && [ $((peak * 4)) -gt $((cap * 1048576 * 3)) ]; then
	say "WARNING: the peak is above 75% of the ${cap}M cap CI gives Plugin Check (.github/ci/plugin-check.wp-env.override.json)."
fi
[ "$fail" = false ] || die "Plugin Check failed (results: $out, stderr: $err)"
say "Plugin Check passed (results: $out)."
