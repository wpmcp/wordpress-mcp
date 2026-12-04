# shellcheck shell=bash
#
# Issue #1358: Pro and free must show different names on Plugins > Installed
# Plugins and in list-plugins, and the free name must not change.
#
# The premium zip (scripts/build-release.sh --premium) is the upload to
# Freemius; paying sites install the packages Freemius makes from it. Every
# package logged so far (1.2.2, the 0.0.x throwaway tags, 2.0.0 to 2.0.5)
# follows one rule:
#
#   premium package: the upload's Plugin Name with " Pro" added (the
#                    premium_suffix in src/Freemius/Bootstrap.php)
#   free package:    the upload's Plugin Name unchanged
#
# So the upload must carry the free name exactly. Then paying sites see
# "<free name> Pro", Pro once, and the free package keeps the free name. A
# Pro name in the upload would give paying sites Pro twice and the free
# package the Pro name. The licensing SDK strips the suffix from its own
# title and identifies the product by id and slug, so the name changes
# neither updates nor the licence.
#
# Sourced; defines functions. Return codes: 0 clean, 1 a finding.

# assert_premium_upload_name <main-file> <source-main-file>: 0 when the
# Plugin Name of <main-file> (the premium zip's wpmcp.php) equals the one in
# <source-main-file> (the free source) and says no "Pro", 1 otherwise.
assert_premium_upload_name() {
	local main=$1 source=$2 name want
	name=$(sed -n 's/^[[:space:]]*\*[[:space:]]*Plugin Name:[[:space:]]*//p' "$main" | head -n 1)
	want=$(sed -n 's/^[[:space:]]*\*[[:space:]]*Plugin Name:[[:space:]]*//p' "$source" | head -n 1)
	if [ -z "$name" ] || [ "$name" != "$want" ]; then
		echo "premium name: the upload's Plugin Name '$name' is not the free name '$want'; Freemius adds ' Pro' itself and copies the upload's name into its free package" >&2
		return 1
	fi
	if grep -qwF 'Pro' <<<"$name"; then
		echo "premium name: '$name' already says Pro; Freemius would add a second one" >&2
		return 1
	fi
	return 0
}
