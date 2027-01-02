#!/usr/bin/env bash
# The PHP one-liners are single-quoted on purpose.
# shellcheck disable=SC2016
#
# Release check: lists every known place that still carries the old version
# or lacks the new one. The list of places is the release checklist (private,
# pro/internal-docs/docs/release-checklist.md),
# section "Every release at a glance"; keep the two in step.
#
#   bin/release-check.sh <new-version> [--old=<version>] [--zips=<dir>] [--published]
#
# <new-version>   the version being released, X.Y.Z
# --old=<v>       the version it replaces; default: the highest v* tag below
#                 <new-version>
# --zips=<dir>    also read the built *-<new-version>.zip files in <dir> and
#                 fail when the change list in one names a tool or operation
#                 that zip does not have (bin/check-edition-changelog.php);
#                 run it on the built zips, before the gate
# --published     also check what only exists after publishing: the GitHub
#                 releases (plugin and WooCommerce mirror), the MCP
#                 registry, and that wordpress-mcp main is not below
#                 <new-version> (a hotfix cut from a release/x.y branch
#                 leaves main behind until it is bumped), over the network
#                 with gh and curl
#
# Plugin repository (always checked, failures exit 1):
#   wpmcp.php Version header and WPMCP_VERSION, readme.txt Stable tag and the
#   Changelog and Upgrade Notice entries, no em or en dash in readme.txt, the
#   flavor templates still on {{VERSION}}, the hand-written ability counts in
#   readme.txt and docs/reference against tools/registry/ability-manifest.php,
#   the bug report template's "Plugin version" placeholder, and pro/ (no
#   version literal, gitlink equal to the checked-out commit, on pro main or,
#   for a hotfix tree, on a pro release/* branch).
#
# Bundled libraries (over the network with gh and composer): no runtime
#   library in composer.lock has a published advisory or a newer release
#   whose notes mention security (bin/check-bundled-security.php).
#
# Optional checkouts (checked when present, skipped with a note otherwise):
#   WPMCP_REGISTRY_JSON   MCP registry server.json
#                         (default ../outreach/2026-11-11/registry/server.json
#                         next to the plugin checkout's parent folder)
#   WPMCP_MAIN_REF        the wordpress-mcp ref --published reads as main
#                         (default main; set a SHA to check an older state)
#   WPMCP_MARKETING_DIR   wpmcp-marketing checkout to read (default
#                         ../wpmcp-marketing beside the plugin checkout; point
#                         it at the release worktree of the site)
#
# Read only: it changes no file and pushes nothing. Exit 0 when nothing
# failed, 1 when something did, 2 on a usage error.
set -euo pipefail

START=$PWD
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

NEW=""
OLD=""
ZIPS=""
PUBLISHED=0
for arg in "$@"; do
	case "$arg" in
		--old=*) OLD=${arg#--old=} ;;
		--zips=*) ZIPS=${arg#--zips=} ;;
		--published) PUBLISHED=1 ;;
		-h | --help) sed -n '/^# Release check/,/^set -euo/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;;
		-*) echo "release-check: unknown flag $arg" >&2; exit 2 ;;
		*)
			if [ -n "$NEW" ]; then echo "release-check: one version only" >&2; exit 2; fi
			NEW=$arg
			;;
	esac
done
case "$ZIPS" in "" | /*) ;; *) ZIPS=$START/$ZIPS ;; esac
semver='^[0-9]+\.[0-9]+\.[0-9]+$'
[[ "$NEW" =~ $semver ]] || { echo "usage: bin/release-check.sh <new-version X.Y.Z> [--old=X.Y.Z] [--zips=DIR] [--published]" >&2; exit 2; }
[ -z "$ZIPS" ] || [ -d "$ZIPS" ] || { echo "release-check: no folder $ZIPS" >&2; exit 2; }

if [ -z "$OLD" ]; then
	OLD=$(git tag --list 'v[0-9]*' | sed 's/^v//' | grep -E "$semver" | { cat; echo "$NEW"; } | sort -V -u \
		| awk -v n="$NEW" '$0 == n { print prev; exit } { prev = $0 }')
fi
[[ "$OLD" =~ $semver ]] || { echo "release-check: no older v* tag found; pass --old=X.Y.Z" >&2; exit 2; }
[ "$OLD" != "$NEW" ] || { echo "release-check: --old equals the new version" >&2; exit 2; }

FAILS=0
WARNS=0
fail() { FAILS=$((FAILS + 1)); printf 'FAIL  %s\n' "$*"; }
warn() { WARNS=$((WARNS + 1)); printf 'WARN  %s\n' "$*"; }
ok() { printf 'ok    %s\n' "$*"; }
skip() { printf 'skip  %s\n' "$*"; }
section() { printf '\n== %s\n' "$*"; }

re_escape() { sed 's/[.[\*^$/]/\\&/g' <<<"$1"; }
NEW_RE=$(re_escape "$NEW")
OLD_RE=$(re_escape "$OLD")

# has <file> <extended regex> <label>: the line must be there.
has() {
	if [ ! -f "$1" ]; then
		fail "$1: file missing ($3)"
	elif grep -Eq -- "$2" "$1"; then
		ok "$1: $3"
	else
		local now
		now=$(grep -En -- "$4" "$1" 2>/dev/null | head -1 | cut -c1-120 || true)
		fail "$1: $3${now:+ (now: $now)}"
	fi
}

# Lines of readme.txt between "== <section> ==" and the next "== ".
readme_section() { awk -v s="== $1 ==" '$0 == s { on = 1; next } /^== / { on = 0 } on' readme.txt; }

echo "release-check: $OLD -> $NEW in $ROOT"

section "Plugin repository (free)"
has wpmcp.php "^ \\* Version: $NEW_RE\$" "Version header is $NEW" '^ \* Version:'
has wpmcp.php "^define\\( 'WPMCP_VERSION', '$NEW_RE' \\);" "WPMCP_VERSION is $NEW" "^define\\( 'WPMCP_VERSION'"
has readme.txt "^Stable tag: $NEW_RE\$" "Stable tag is $NEW" '^Stable tag:'
has .github/ISSUE_TEMPLATE/bug_report.yml "^[[:space:]]+placeholder: \"$NEW_RE\"\$" "Plugin version placeholder is $NEW" 'placeholder: "[0-9]+\.[0-9]+\.[0-9]+"'
# Captured first: with pipefail, grep -q closing the pipe early kills awk with
# SIGPIPE and the check fails on a readme that has the entry.
changelog=$(readme_section Changelog)
notice=$(readme_section 'Upgrade Notice')
if grep -q "^= $NEW_RE =\$" <<<"$changelog"; then ok "readme.txt: == Changelog == has = $NEW ="; else fail "readme.txt: == Changelog == has no = $NEW = entry"; fi
if grep -q "^= $NEW_RE =\$" <<<"$notice"; then ok "readme.txt: == Upgrade Notice == has = $NEW ="; else fail "readme.txt: == Upgrade Notice == has no = $NEW = entry"; fi
first=$(sed -n 's/^= \([0-9.]*\) =$/\1/p' <<<"$changelog" | head -1)
[ "$first" = "$NEW" ] || fail "readme.txt: the first changelog entry is ${first:-none}, not $NEW (newest goes first)"
if grep -n $'\xe2\x80\x94\|\xe2\x80\x93' readme.txt >/dev/null; then
	fail "readme.txt: em or en dash on line(s) $(grep -n $'\xe2\x80\x94\|\xe2\x80\x93' readme.txt | cut -d: -f1 | tr '\n' ' ')"
else
	ok "readme.txt: no em or en dash"
fi

# The flavor loaders and readmes take the version from the build; a literal
# version there would ship stale on the next release.
for f in scripts/flavors/wporg/wpmcp.php scripts/flavors/woocommerce/safe-mcp-for-woocommerce.php; do
	has "$f" "^ \\* Version: \\{\\{VERSION\\}\\}\$" "Version header stays {{VERSION}}" '^ \* Version:'
	has "$f" "^define\\( 'WPMCP_VERSION', '\\{\\{VERSION\\}\\}' \\);" "WPMCP_VERSION stays {{VERSION}}" "^define\\( 'WPMCP_VERSION'"
done
# The text of one entry under == Changelog == (heading line given exactly),
# read from stdin, up to the next = x = heading or == section.
changelog_entry() {
	awk -v h="$1" '/^== Changelog ==/ { c = 1; next } c && /^== / { exit } c && $0 == h { on = 1; next } on && /^= .* =$/ { exit } on { print }'
}
# stdin as one line: every run of whitespace (newlines included) becomes one
# space, none at the ends.
squash_space() { tr -s '[:space:]' ' ' | sed 's/^ //; s/ $//'; }
for f in scripts/flavors/wporg/readme.txt scripts/flavors/woocommerce/readme.txt; do
	has "$f" '^Stable tag: \{\{VERSION\}\}$' "Stable tag stays {{VERSION}}" '^Stable tag:'
	# The changelog entry is a template too, so every build calls itself the
	# first release (the WooCommerce mirror's 2.0.1 readme says "First release").
	if awk '/^= \{\{VERSION\}\} =$/ { getline; print; exit }' "$f" | grep -qi 'first .*release'; then
		warn "$f: the {{VERSION}} changelog entry says this is the first release; write a real entry for a listed edition"
	fi
	# The 2.2.0 edition zips shipped the 2.1.0 text under {{VERSION}}
	# (wpmcp-pro#586): the entry must be new for this release.
	# Compared with whitespace collapsed: re-indenting or trailing spaces do not
	# make an old entry new (wpmcp-pro#1002).
	cur=$(changelog_entry '= {{VERSION}} =' <"$f" | squash_space)
	prev=$(changelog_entry "= $OLD =" <"$f" | squash_space)
	at_old=$(git show "v$OLD:$f" 2>/dev/null | changelog_entry '= {{VERSION}} =' | squash_space || true)
	if [ -z "$cur" ]; then
		fail "$f: no = {{VERSION}} = entry under == Changelog =="
	elif [ "$cur" = "$prev" ] || [ "$cur" = "$at_old" ]; then
		fail "$f: the {{VERSION}} entry is unchanged from $OLD; write the $NEW entry"
	else
		ok "$f: the {{VERSION}} changelog entry is new since $OLD"
	fi
done

# Anything else in shipped code, build scripts or current docs that names the
# old version in a version-like context. Changelog history, tests and dated
# plans are left out on purpose, and so are the fields checked above.
# "before WPMCP x.y.z" says since when something works and stays true in every
# later version (wpmcp-pro#1151); any other mention on that line still counts.
section "Old version $OLD elsewhere in the plugin repository"
stale_re="(ersion[\"']?[[:space:]]*[:=,]?[[:space:]]*[\"']?|Stable tag:[[:space:]]*|WPMCP[[:space:]]+|[^0-9A-Za-z.]v)$OLD_RE([^0-9]|\$)"
stale=$(git grep -n -E "$stale_re" -- \
	':!readme.txt' ':!wpmcp.php' ':!tests' ':!docs/superpowers' ':!docs/wip' ':!*composer.lock' ':!*package-lock.json' ':!pro' 2>/dev/null |
	while IFS= read -r l; do
		grep -qE "$stale_re" <<<"$(sed -E "s/before WPMCP $OLD_RE([^0-9]|\$)/\1/g" <<<"$l")" && printf '%s\n' "$l"
	done || true)
stale_readme=$(awk -v re="(Version|Stable tag|WPMCP)[: ]+$OLD_RE([^0-9]|\$)" '/^Stable tag:/ { next } /^== Changelog ==/ { hist = 1 } /^== / && !/^== (Changelog|Upgrade Notice) ==/ { hist = 0 } !hist && $0 ~ re { print "readme.txt:" NR ":" $0 }' readme.txt)
if [ -n "$stale$stale_readme" ]; then
	while IFS= read -r l; do [ -n "$l" ] && fail "still $OLD: $(cut -c1-160 <<<"$l")"; done <<<"$stale
$stale_readme"
else
	ok "no $OLD outside the changelog history"
fi

# Ability counts are copied by hand into the readme and docs; the manifest is
# the truth. They move only when abilities are added, removed or re-tiered.
section "Ability counts (tools/registry/ability-manifest.php)"
if command -v php >/dev/null 2>&1 && [ -f tools/registry/ability-manifest.php ]; then
	read -r m_total m_free m_pro < <(php -r '$m = include "tools/registry/ability-manifest.php"; echo $m["total"], " ", $m["free"], " ", $m["pro"], "\n";')
	count_check() { # <file> <perl regex with one capture> <expected> <label>
		local got
		got=$(perl -ne "if (/$2/) { print \$1; exit }" "$1" 2>/dev/null || true)
		if [ -z "$got" ]; then
			warn "$1: wording for $4 not found; check the count by hand ($3)"
		elif [ "$got" = "$3" ]; then
			ok "$1: $4 $got"
		else
			fail "$1: $4 says $got, the manifest says $3"
		fi
	}
	count_check readme.txt '^(\d+) abilities in the free plugin' "$m_free" "free count"
	count_check readme.txt '^\d+ abilities in the free plugin \((\d+) more with Pro' "$m_pro" "Pro count"
	count_check docs/reference/overview.md '(\d+) abilities \(MCP tools\)' "$m_total" "total"
	count_check docs/reference/overview.md ': (\d+) in the free plugin' "$m_free" "free count"
	count_check docs/reference/overview.md 'in the free plugin and (\d+) Pro' "$m_pro" "Pro count"
	count_check docs/reference/free-vs-pro.md 'Pro adds (\d+) tools' "$m_pro" "Pro count"
	count_check docs/reference/governance.md 'registers up to (\d+) tools' "$m_total" "total"
else
	skip "no php or no ability manifest; check the counts by hand"
fi

section "Pro (pro/ submodule)"
if [ -e pro/.git ]; then
	want=$(git ls-tree HEAD pro | awk '{ print $3 }')
	have=$(git -C pro rev-parse HEAD)
	if [ "$want" = "$have" ]; then ok "pro/ is at the gitlink ${want:0:8}"; else fail "pro/ is at ${have:0:8}, the gitlink pins ${want:0:8} (git submodule update pro)"; fi
	if git -C pro rev-parse -q --verify origin/main >/dev/null; then
		if git -C pro merge-base --is-ancestor "$want" origin/main; then
			ok "the gitlink ${want:0:8} is on pro origin/main (as last fetched)"
		elif rel=$(git -C pro branch -r --contains "$want" --list 'origin/release/*' 2>/dev/null | head -1 | tr -d ' ') && [ -n "$rel" ]; then
			ok "the gitlink ${want:0:8} is on pro $rel (a hotfix tree; the fix must also be on pro main)"
		else
			fail "the gitlink ${want:0:8} is not on pro origin/main: push and merge pro first (git -C pro fetch to refresh)"
		fi
	fi
	pro_stale=$(git -C pro grep -n -E "(ersion[\"']?[[:space:]]*[:=,]?[[:space:]]*[\"']?|WPMCP[[:space:]]+)($OLD_RE|$NEW_RE)([^0-9]|\$)" -- src 2>/dev/null || true)
	if [ -n "$pro_stale" ]; then
		while IFS= read -r l; do fail "pro/ names a plugin version (Pro takes WPMCP_VERSION): $(cut -c1-160 <<<"$l")"; done <<<"$pro_stale"
	else
		ok "pro/src carries no plugin version of its own"
	fi
else
	skip "pro/ not initialised (git submodule update --init pro)"
fi

# In 2.10.0 the WooCommerce zip shipped the change list of the full plugin
# (wpmcp-pro#1189).
section "Change lists of the built zips"
if [ -z "$ZIPS" ]; then
	skip "no --zips=<dir>; run this again on the built zips before the gate"
else
	zips=()
	for z in "$ZIPS"/*-"$NEW".zip; do [ -f "$z" ] && zips+=("$z"); done
	if [ "${#zips[@]}" = 0 ]; then
		fail "$ZIPS has no *-$NEW.zip"
	else
		names=$(php bin/check-edition-changelog.php "$NEW" "${zips[@]}" 2>&1) && names_rc=0 || names_rc=$?
		while IFS= read -r l; do
			case "$l" in
				"FAIL  "*) fail "${l#FAIL  }" ;;
				"WARN  "*) warn "${l#WARN  }" ;;
				*) printf '%s\n' "$l" ;;
			esac
		done <<<"$names"
		[ "$names_rc" -le 1 ] || fail "bin/check-edition-changelog.php stopped with exit $names_rc"
	fi
fi

section "Bundled libraries (network)"
if [ -f bin/check-bundled-security.php ] && [ -f composer.lock ]; then
	bundled=$(php bin/check-bundled-security.php 2>&1) && bundled_rc=0 || bundled_rc=$?
	while IFS= read -r l; do
		case "$l" in
			"FAIL  "*) fail "${l#FAIL  }" ;;
			*) printf '%s\n' "$l" ;;
		esac
	done <<<"$bundled"
	[ "$bundled_rc" -le 1 ] || fail "bin/check-bundled-security.php stopped with exit $bundled_rc"
	if audit=$(composer audit --locked --no-dev --abandoned=ignore --format=plain 2>&1); then
		ok "composer audit: no advisory for a bundled library"
	else
		fail "composer audit: $(tr '\n' ' ' <<<"$audit" | cut -c1-300)"
	fi
else
	skip "no composer.lock or bin/check-bundled-security.php"
fi

PARENT="$(cd "$ROOT/.." && pwd)"
# A worktree sits beside the main checkout, so both resolve to the same parent.
REGISTRY_JSON=${WPMCP_REGISTRY_JSON:-$PARENT/outreach/2026-11-11/registry/server.json}
MARKETING_DIR=${WPMCP_MARKETING_DIR:-$PARENT/wpmcp-marketing}

# The site files a release changes. changelog.json comes from
# scripts/sync-changelog.mjs (after the GitHub release exists) and the llms
# files from scripts/generate-llms.mjs (first step of npm run build), so a
# stale value here means a step was skipped, not a file to edit by hand.
marketing_checks() {
	local d=$1 v minor
	echo "      reading $d (branch $(git -C "$d" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?'))"
	if [ -f "$d/src/data/changelog.json" ]; then
		v=$(php -r '$d = json_decode(file_get_contents($argv[1]), true); echo $d["releases"][0]["version"] ?? "";' "$d/src/data/changelog.json" 2>/dev/null || true)
		if [ "$v" = "$NEW" ]; then ok "src/data/changelog.json: newest release $NEW"; else fail "src/data/changelog.json: newest release is ${v:-missing}, not $NEW (node scripts/sync-changelog.mjs)"; fi
	else
		fail "src/data/changelog.json missing in $d"
	fi
	for f in public/llms.txt public/llms-full.txt; do
		if [ ! -f "$d/$f" ]; then
			fail "$f missing in $d"
		# Two formats: "- Latest release: vX.Y.Z ..." and, since the site
		# links it, "- [Latest release vX.Y.Z](https://...)".
		elif grep -Eq "^- \[?Latest release:? v${NEW_RE}[] ]" "$d/$f" && ! grep -Eq "Latest release:? v$OLD_RE([^0-9]|\$)" "$d/$f"; then
			ok "$f: Latest release v$NEW"
		else
			fail "$f: $(grep -m1 -Eo 'Latest release:? v[0-9.]*' "$d/$f" || echo 'no Latest release line'), not v$NEW (npm run build regenerates it)"
		fi
	done
	# A minor or major release also gets a post and the header ticker.
	if [ "${NEW##*.}" = 0 ]; then
		minor=${NEW%.*}
		if ls "$d"/blog/wp-mcp-"${minor//./-}"*.md >/dev/null 2>&1; then ok "blog/wp-mcp-${minor//./-}*.md: release post exists"; else warn "no release post blog/wp-mcp-${minor//./-}.md for $minor"; fi
		# The header ticker follows src/data/changelog.json (checked above),
		# and the site build fails when they drift (wpmcp-pro#567).
		if [ -f "$d/scripts/check-ticker-release.mjs" ]; then ok "header ticker: follows src/data/changelog.json (scripts/check-ticker-release.mjs)"; else warn "scripts/check-ticker-release.mjs missing in $d: nothing checks the header ticker"; fi
	fi
	return 0
}

section "MCP registry server.json (optional)"
if [ -f "$REGISTRY_JSON" ]; then
	reg=$(php -r '$d = json_decode(file_get_contents($argv[1]), true); echo $d["version"] ?? "";' "$REGISTRY_JSON" 2>/dev/null || true)
	if [ "$reg" = "$NEW" ]; then ok "$REGISTRY_JSON: version $NEW"; else fail "$REGISTRY_JSON: version is ${reg:-missing}, not $NEW"; fi
else
	skip "$REGISTRY_JSON not found (set WPMCP_REGISTRY_JSON)"
fi

section "Marketing site (optional)"
if [ -d "$MARKETING_DIR" ]; then
	marketing_checks "$MARKETING_DIR"
else
	skip "$MARKETING_DIR not found (set WPMCP_MARKETING_DIR)"
fi

if [ "$PUBLISHED" = 1 ]; then
	section "Published (network)"
	for repo in wpmcp/wordpress-mcp wpmcp/wordpress-mcp-for-woocommerce; do
		latest=$(gh release view --repo "$repo" --json tagName --jq .tagName 2>/dev/null || true)
		if [ "$latest" = "v$NEW" ]; then ok "$repo: latest release is v$NEW"; else fail "$repo: latest release is ${latest:-unknown}, not v$NEW"; fi
	done
	assets=$(gh release view "v$NEW" --repo wpmcp/wordpress-mcp --json assets --jq '.assets[].name' 2>/dev/null || true)
	for a in "wpmcp-$NEW.zip" wpmcp.zip "safe-mcp-for-woocommerce-$NEW.zip" safe-mcp-for-woocommerce.zip "wpmcp-directory-$NEW.zip"; do
		grep -qx -- "$a" <<<"$assets" || fail "wpmcp/wordpress-mcp v$NEW has no asset $a"
	done
	grep -q '^wpmcp-pro' <<<"$assets" && fail "wpmcp/wordpress-mcp v$NEW carries a wpmcp-pro asset (premium zip is never public)"
	reg_latest=$(curl -fsS "https://registry.modelcontextprotocol.io/v0/servers?search=com.wpmcp-pro/wpmcp&version=latest" 2>/dev/null \
		| php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach ($d["servers"] ?? [] as $s) { echo ($s["server"]["version"] ?? $s["version"] ?? ""), "\n"; }' 2>/dev/null | sort -V | tail -1 || true)
	if [ "$reg_latest" = "$NEW" ]; then ok "MCP registry: com.wpmcp-pro/wpmcp latest is $NEW"; else fail "MCP registry: latest is ${reg_latest:-unknown}, not $NEW"; fi
	# Main must never sit below the newest release: a build from it reports
	# the older number and Freemius offers the release over it. A hotfix from
	# a release/x.y branch leaves main behind until a PR bumps it (checklist
	# step 11, ENG-043).
	main_php=$(gh api -H 'Accept: application/vnd.github.raw' "repos/wpmcp/wordpress-mcp/contents/wpmcp.php?ref=${WPMCP_MAIN_REF:-main}" 2>/dev/null || true)
	main_readme=$(gh api -H 'Accept: application/vnd.github.raw' "repos/wpmcp/wordpress-mcp/contents/readme.txt?ref=${WPMCP_MAIN_REF:-main}" 2>/dev/null || true)
	main_ver=$(sed -n "s/^define( 'WPMCP_VERSION', '\([^']*\)' );/\1/p" <<<"$main_php" | head -1)
	main_hdr=$(sed -n 's/^ \* Version: //p' <<<"$main_php" | head -1)
	main_tag=$(sed -n 's/^Stable tag: //p' <<<"$main_readme" | head -1)
	for pair in "wpmcp.php WPMCP_VERSION:$main_ver" "wpmcp.php Version header:$main_hdr" "readme.txt Stable tag:$main_tag"; do
		label=${pair%%:*} v=${pair##*:}
		if [ -z "$v" ]; then
			fail "wordpress-mcp main: $label not readable (gh api)"
		elif [ "$(printf '%s\n%s\n' "$v" "$NEW" | sort -V | head -1)" = "$NEW" ]; then
			ok "wordpress-mcp main: $label is $v (not below $NEW)"
		else
			fail "wordpress-mcp main: $label is $v, below the released $NEW (bump main, checklist step 11)"
		fi
	done
fi

printf '\nrelease-check: %d failed, %d warning(s)\n' "$FAILS" "$WARNS"
[ "$FAILS" -eq 0 ]
