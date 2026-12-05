#!/usr/bin/env bash
# The WooCommerce mirror, wpmcp/wordpress-mcp-for-woocommerce: what goes into
# it besides the zip's own files.
#
#   scripts/woo-mirror.sh readme <mirror-checkout>
#       Copies scripts/flavors/woocommerce/README.md over the mirror's
#       README.md. Run it after the unzipped release replaces the plugin
#       files, so the mirror's README always comes from this tree.
#   scripts/woo-mirror.sh notes [<version>]
#       Prints the mirror release notes from
#       scripts/flavors/woocommerce/release-notes.md: the "What is new" list
#       is the {{VERSION}} changelog entry of scripts/flavors/woocommerce/
#       readme.txt (its bullets, issue numbers dropped, since they point at
#       this repo's tracker), and the SHA-256 is that of
#       dist/safe-mcp-for-woocommerce-<version>.zip. <version> defaults to
#       WPMCP_VERSION in wpmcp.php.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
FLAVOR="$ROOT/scripts/flavors/woocommerce"

die() { echo "woo-mirror: $*" >&2; exit 1; }

current_version() {
	sed -n "s/^define( 'WPMCP_VERSION', '\([0-9.]*\)' );/\1/p" "$ROOT/wpmcp.php"
}

whats_new() {
	# Bullets of the first changelog entry ({{VERSION}}), up to the next "= x =".
	awk '
		/^== Changelog ==/ { in_log = 1; next }
		in_log && /^= \{\{VERSION\}\} =/ { in_entry = 1; next }
		in_entry && (/^= / || /^== /) { exit }
		in_entry && /^\* / { sub(/^\* /, "- "); print }
	' "$FLAVOR/readme.txt" | sed -E 's/ \(#[0-9]+(, #[0-9]+)*\)//g'
}

notes() {
	local v=$1 zip sha list
	zip="$ROOT/dist/safe-mcp-for-woocommerce-$v.zip"
	[ -s "$zip" ] || die "missing $zip; run scripts/build-woo-release.sh first"
	sha=$(shasum -a 256 "$zip" | cut -d' ' -f1)
	list=$(whats_new)
	[ -n "$list" ] || die "no bullets under = {{VERSION}} = in $FLAVOR/readme.txt"
	# The list goes through the environment: BSD awk refuses a newline in -v.
	WOO_V="$v" WOO_SHA="$sha" WOO_LIST="$list" awk '
		{ gsub(/\{\{VERSION\}\}/, ENVIRON["WOO_V"]); gsub(/\{\{SHA256\}\}/, ENVIRON["WOO_SHA"]) }
		/^\{\{WHATS_NEW\}\}$/ { print ENVIRON["WOO_LIST"]; next }
		{ print }
	' "$FLAVOR/release-notes.md"
}

readme() {
	local dir=$1
	[ -f "$dir/safe-mcp-for-woocommerce.php" ] || die "$dir is not a checkout of the WooCommerce mirror"
	cp "$FLAVOR/README.md" "$dir/README.md"
	echo "woo-mirror: README.md copied into $dir"
}

case "${1:-}" in
	readme) [ -n "${2:-}" ] || die "usage: woo-mirror.sh readme <mirror-checkout>"; readme "$2" ;;
	notes) v=${2:-$(current_version)}; [ -n "$v" ] || die "no version"; notes "$v" ;;
	*) sed -n '2,/^set -euo/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 2 ;;
esac
