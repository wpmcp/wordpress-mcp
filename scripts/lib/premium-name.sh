# shellcheck shell=bash
#
# The premium zip is staged from the same wpmcp.php and readme.txt as the
# free zip. Without a rename, a site with both installed lists two plugins
# under one name on Plugins > Installed Plugins and in list-plugins
# (issue #1358). scripts/build-release.sh --premium calls
# add_premium_plugin_name on its stage so the premium copy reads
# "WPMCP Pro - ..."; the free zip, the wordpress.org cut and the source keep
# the free name, which wordpress.org, GitHub updates and installed sites
# depend on.
#
# Only the Plugin Name header and the readme title change. The licensing SDK
# identifies the product by id and slug, and the builds find each other by
# the WPMCP Flavor header and the .wpmcp-pro marker, so nothing reads the
# name. Sourced; defines variables and functions.
#
# Return codes: 0 done or clean, 1 a finding, 2 the input cannot be used.

# The free name starts with WPMCP_FREE_NAME_PREFIX; the premium one swaps it
# for WPMCP_PREMIUM_NAME_PREFIX and keeps the rest. A plain hyphen, never an
# em or en dash, as in the free name.
WPMCP_FREE_NAME_PREFIX='WPMCP - '
WPMCP_PREMIUM_NAME_PREFIX='WPMCP Pro - '

# add_premium_plugin_name <main-file> <readme>: renames the Plugin Name
# header of <main-file> and the === title === line of <readme> from the free
# prefix to the premium one. Idempotent: a file that already carries the
# premium name is left as it is. Returns 2, changing nothing, when either
# file is unreadable or carries neither name, so a later rename of the free
# plugin fails the premium build instead of shipping it unrenamed.
add_premium_plugin_name() {
	local main=$1 readme=$2
	[ -r "$main" ] || { echo "premium name: cannot read $main" >&2; return 2; }
	[ -r "$readme" ] || { echo "premium name: cannot read $readme" >&2; return 2; }

	grep -qE "^ \* Plugin Name: (WPMCP|WPMCP Pro) - " "$main" \
		|| { echo "premium name: $main has no 'Plugin Name: $WPMCP_FREE_NAME_PREFIX...' header" >&2; return 2; }
	head -n 1 "$readme" | grep -qE "^=== (WPMCP|WPMCP Pro) - .* ===$" \
		|| { echo "premium name: $readme has no '=== $WPMCP_FREE_NAME_PREFIX... ===' title" >&2; return 2; }

	WPMCP_PN_FREE="$WPMCP_FREE_NAME_PREFIX" WPMCP_PN_PRO="$WPMCP_PREMIUM_NAME_PREFIX" \
		perl -pi -e 's{^( \* Plugin Name: )\Q$ENV{WPMCP_PN_FREE}\E}{$1$ENV{WPMCP_PN_PRO}}' "$main" \
		|| { echo "premium name: could not edit $main" >&2; return 2; }
	WPMCP_PN_FREE="$WPMCP_FREE_NAME_PREFIX" WPMCP_PN_PRO="$WPMCP_PREMIUM_NAME_PREFIX" \
		perl -pi -e 's{^(=== )\Q$ENV{WPMCP_PN_FREE}\E}{$1$ENV{WPMCP_PN_PRO}} if 1 == $.' "$readme" \
		|| { echo "premium name: could not edit $readme" >&2; return 2; }

	assert_premium_plugin_name "$main"
}

# assert_premium_plugin_name <main-file>: 0 when the Plugin Name header
# starts with the premium prefix, 1 otherwise.
assert_premium_plugin_name() {
	local main=$1
	if grep -qF " * Plugin Name: $WPMCP_PREMIUM_NAME_PREFIX" "$main"; then
		return 0
	fi
	echo "premium name: $main does not carry 'Plugin Name: $WPMCP_PREMIUM_NAME_PREFIX...'" >&2
	return 1
}
