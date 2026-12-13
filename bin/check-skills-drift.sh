#!/usr/bin/env bash
# Skills drift check: do the agent skills still name real free abilities?
#
# Each skill in wpmcp/wordpress-safety-skills has a "With WPMCP" section that
# names abilities such as `wpmcp/rollback-operation` and calls them part of
# the free plugin. This script reads every backticked `wpmcp/<name>` from
# skills/*/SKILL.md in a local clone of that repo and checks each one against
# the ability manifest (tools/registry/ability-manifest.php):
#
#   - missing: the ability is not in the manifest (renamed or removed);
#   - not free: the ability exists but is Pro, while the skill says "free".
#
# Local only, by design: it is not wired into CI or the pre-push hook. Run it
# before a release that renames or re-tiers abilities, and after editing the
# skills repo.
#
# Usage:
#   bash bin/check-skills-drift.sh <path to a wordpress-safety-skills clone>
#   WPMCP_MANIFEST=<file> bash bin/check-skills-drift.sh <clone>
#
# Exit status: 0 when every named ability exists and is free, 1 when any is
# missing or Pro (each is printed with the skill that names it), 2 on bad
# usage (no clone, no SKILL.md files, no manifest, no php).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MANIFEST="${WPMCP_MANIFEST:-$ROOT/tools/registry/ability-manifest.php}"

if [ "$#" -ne 1 ]; then
	echo "usage: bash bin/check-skills-drift.sh <path to a wordpress-safety-skills clone>" >&2
	exit 2
fi
SKILLS="$1"
if ! ls "$SKILLS"/skills/*/SKILL.md > /dev/null 2>&1; then
	echo "skills drift: no skills/*/SKILL.md under $SKILLS" >&2
	exit 2
fi
if [ ! -f "$MANIFEST" ]; then
	echo "skills drift: manifest not found: $MANIFEST" >&2
	exit 2
fi
command -v php > /dev/null || { echo "skills drift: php is needed to read the manifest" >&2; exit 2; }

# "name tier" per line, from the manifest's abilities array.
# shellcheck disable=SC2016 # PHP code: the $ signs are PHP's, not the shell's.
tiers="$(php -r '$m = require $argv[1]; foreach ($m["abilities"] as $n => $t) { echo $n, " ", $t, "\n"; }' "$MANIFEST")"

status=0
checked=0
skills=0
for file in "$SKILLS"/skills/*/SKILL.md; do
	skills=$((skills + 1))
	skill="$(basename "$(dirname "$file")")"
	# Backticked names only, so links such as github.com/wpmcp/wordpress-mcp are not read as abilities.
	# shellcheck disable=SC2016 # literal backticks in the pattern.
	names="$(grep -oE '`wpmcp/[a-z0-9-]+`' "$file" | tr -d '`' | sort -u || true)"
	for name in $names; do
		checked=$((checked + 1))
		tier="$(printf '%s\n' "$tiers" | awk -v n="$name" '$1 == n { print $2 }')"
		if [ -z "$tier" ]; then
			echo "missing: $name (named in skills/$skill/SKILL.md) is not in $(basename "$MANIFEST")"
			status=1
		elif [ "$tier" != "free" ]; then
			echo "not free: $name (named in skills/$skill/SKILL.md) is $tier, but the skill calls it free"
			status=1
		fi
	done
done

if [ "$status" -eq 0 ]; then
	echo "skills drift: ok, $checked ability reference(s) across $skills skill(s), all free abilities in the manifest"
fi
exit "$status"
