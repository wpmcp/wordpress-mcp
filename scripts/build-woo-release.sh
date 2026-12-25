#!/usr/bin/env bash
# Build the wp.org vertical zip: dist/safe-mcp-for-woocommerce-<version>.zip
#
# Same tree as the directory cut, flavor-gated at runtime (WPMCP_FLAVOR in the
# main file, see Plugin::FLAVOR_GROUPS) and pruned at build time. Guideline 5
# applies to this zip exactly as it does to the directory cut, so the paid
# tier is removed by the same strip (scripts/flavors/wporg/strip.php and its
# shared policy.php, issue #257); scripts/flavors/woocommerce/manifest.php
# then prunes the groups this flavor never registers. That manifest MUST stay
# in sync with the 'woocommerce' whitelist in Plugin.php, and the two
# remote-execution call sites (eval in Php_Snippet_Runner, proc_open in
# Wp_Cli_Executor) must never ship in this build at all.
#
# Read that whitelist narrowly: it gates ONLY the deferred group callbacks in
# the $groups map at the end of Plugin::register_abilities(). Everything
# registered before that map (media, packages, security, performance,
# filesystem, ...) is unconditional and ships in every flavor whether or not
# its group is named. When auditing what a flavor build actually exposes, and
# in particular what it can reach over the network for readme.txt's External
# services section, that unconditional prologue is the authoritative list;
# the whitelist below is not.
set -euo pipefail

# --check-only: run just the strip and the class-reference gates in a
# throwaway stage and exit, with no composer install, zip or Plugin Check.
# `composer check:flavors` calls this.
CHECK_ONLY=0
# --edition=store-agent: the store-agent edition, named in
# scripts/flavors/store-agent/edition.sh. Same runtime flavor and the same
# strip as the default edition, plus scripts/flavors/store-agent/manifest.php,
# which removes every remote administrative ability (plugins and themes,
# users, site settings and options, cron, backups, diagnostics, security
# scans, the gateway credential) and its code. The default edition is the
# GitHub WooCommerce download and keeps its full tool set.
EDITION="woocommerce"
for arg in "$@"; do
  case "$arg" in
    --check-only) CHECK_ONLY=1 ;;
    --edition=woocommerce) EDITION="woocommerce" ;;
    --edition=store-agent) EDITION="store-agent" ;;
    *) echo "usage: build-woo-release.sh [--check-only] [--edition=woocommerce|store-agent]" >&2; exit 2 ;;
  esac
done

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
# The updater gate reads its patterns through the autoloader (issue #1894).
[ "$CHECK_ONLY" = 1 ] || [ -f "$ROOT/vendor/autoload.php" ] || { echo 'vendor/ is missing: run "composer install" first, then build again.' >&2; exit 1; }
VERSION="$(sed -n "s/^define( 'WPMCP_VERSION', '\([0-9.]*\)' );/\1/p" "$ROOT/wpmcp.php")"
[ -n "$VERSION" ] || { echo "could not read WPMCP_VERSION from wpmcp.php" >&2; exit 1; }

# The wp.org slug, and so the zip's directory, the main file and the i18n
# text domain (issue #1140, owner decision 20 Nov 2026: "Safe MCP for
# WooCommerce"; "mcp-for-woocommerce" belongs to another author, and a "wp"
# prefix draws Plugin Check's trademarked_term warning). The compliance engine
# derives the slug from the main file's name, as wp.org's text-domain check
# expects them to agree. src/flavor-guard.php reads only main files named
# wpmcp*.php, so a full or directory build never reads this one; that is
# harmless, because a higher-ranked build never defers to this flavor.
SLUG="safe-mcp-for-woocommerce"
EDITION_DIR="$ROOT/scripts/flavors/woocommerce"
STRIP_MANIFEST="$EDITION_DIR/manifest.php"
NARROWED_LIST="$EDITION_DIR/narrowed.php"
MAIN_SOURCE=""
EDITION_NAME=""
if [ "$EDITION" = "store-agent" ]; then
  EDITION_DIR="$ROOT/scripts/flavors/store-agent"
  STRIP_MANIFEST="$EDITION_DIR/manifest.php"
  NARROWED_LIST="$EDITION_DIR/narrowed.php"
  # The edition's name and slug live only in edition.sh; plugin.php and
  # readme.txt carry {{EDITION_NAME}} and {{EDITION_SLUG}} in their place.
  # shellcheck source=/dev/null
  . "$EDITION_DIR/edition.sh"
  [ -n "$EDITION_NAME" ] && [ -n "$EDITION_SLUG" ] || { echo "ERROR: edition.sh must set EDITION_NAME and EDITION_SLUG" >&2; exit 1; }
  case "$EDITION_SLUG" in
    *[!a-z0-9-]*) echo "ERROR: EDITION_SLUG must be lowercase letters, digits and hyphens" >&2; exit 1 ;;
  esac
  case "$EDITION_NAME" in
    *[\/\&\|]*) echo "ERROR: EDITION_NAME must not contain / \\ & or |" >&2; exit 1 ;;
  esac
  SLUG="$EDITION_SLUG"
  MAIN_SOURCE="$EDITION_DIR/plugin.php"
fi
MAIN="$SLUG.php"
[ -n "$MAIN_SOURCE" ] || MAIN_SOURCE="$EDITION_DIR/$MAIN"
# Fills the version and, for an edition with edition.sh, its name and slug.
fill() {
  sed -e "s|{{VERSION}}|$VERSION|g" -e "s|{{EDITION_NAME}}|$EDITION_NAME|g" -e "s|{{EDITION_SLUG}}|$SLUG|g" "$1"
}
CLASS_REF_ALLOW="$EDITION_DIR/class-ref-allow.php"
[ -f "$CLASS_REF_ALLOW" ] || CLASS_REF_ALLOW="$ROOT/scripts/flavors/woocommerce/class-ref-allow.php"
STAGE_PARENT="$(mktemp -d)"
STAGE="$STAGE_PARENT/$SLUG"
trap 'rm -rf "$STAGE_PARENT"' EXIT
mkdir -p "$STAGE"

cp "$ROOT/LICENSE" "$ROOT/composer.json" "$ROOT/composer.lock" "$STAGE/"
# Clears the plugin's cron events on uninstall (issue #468). The self-hosted
# build (build-release.sh) leaves it out: there the licensing SDK owns the
# uninstall hook, and uninstall.php would replace it.
cp "$ROOT/uninstall.php" "$STAGE/"
cp -R "$ROOT/src" "$STAGE/src"

# Ship the translation directory the Domain Path header points at (issue #184).
mkdir -p "$STAGE/languages"
find "$ROOT/languages" -maxdepth 1 \( -name '*.po' -o -name '*.mo' -o -name '*.l10n.php' \) -exec cp {} "$STAGE/languages/" \;
fill "$MAIN_SOURCE" > "$STAGE/$MAIN"
fill "$EDITION_DIR/readme.txt" > "$STAGE/readme.txt"

# Name gate. This build stages its own header/readme pair out of
# scripts/flavors/woocommerce/, so neither the source-tree compliance run
# (which reads the root main file) nor build-wporg-release.sh's engine run can
# see it. The whole engine runs over the extracted zip at the end; this runs
# the two rules that cover the name first, against the staged tree, so a
# naming mistake fails before the composer steps: the header/readme parse
# comes from the engine and Trademark_Rule is the rule WPORG-17-TRADEMARK
# enforces, with nothing re-implemented in shell. A header/title mismatch
# ships as Plugin Check's mismatched_plugin_name; a restricted term in the
# name or slug is its Trademarks_Check. Tag findings are left to the engine
# run at the end and to ReleaseHeadersTest.
# Skipped by --check-only: it needs the dev autoloader and is a naming check,
# not a class-reference check.
if [ "$CHECK_ONLY" != 1 ]; then
php -r '
require $argv[2] . "/vendor/autoload.php";
$context = WPMCP\Compliance\Rule_Context::for_path($argv[1], WPMCP\Compliance\Profile::wporg_free());
$header = $context->header();
$readme = $context->readme();
$errors = [];
if ("" === trim($header->name())) {
    $errors[] = "no Plugin Name header in the staged main file";
}
if (! $readme->exists()) {
    $errors[] = "no readme.txt in the staged tree";
} elseif ($header->name() !== $readme->title()) {
    $errors[] = sprintf("Plugin Name \"%s\" differs from the readme title \"%s\"", $header->name(), $readme->title());
}
foreach ((new WPMCP\Compliance\Rules\Trademark_Rule())->check($context) as $finding) {
    if (str_starts_with($finding->message(), "tag ")) {
        continue;
    }
    if (WPMCP\Compliance\Severity::BEST_PRACTICE === $finding->severity_override()) {
        continue;
    }
    $errors[] = $finding->location() . "  " . $finding->message();
}
if ($errors) { fwrite(STDERR, implode("\n", $errors) . "\n"); exit(1); }
' "$STAGE" "$ROOT" || { echo "ERROR: the staged $SLUG name fails the WPORG-17-TRADEMARK / mismatched_plugin_name gate" >&2; exit 1; }
fi

# The shared wp.org strip, then this flavor's manifest. The strip removes the
# paid tier (src/Pro, src/Freemius, every paid predicate and pro-tier
# registration, the pay-to-unlock copy) and the execution call sites with
# count-validated exact-string edits that fail the build when upstream code
# moves; the manifest removes the ability groups this flavor never registers.
#
# NOTE: src/Memory and src/Admin/Memory_Page.php deliberately STAY. The three
# agent-facing memory tools leave with the shared strip, but published
# guardrails are enforced in Registrar::is_permitted() on every build, and the
# handshake reads the approved entries; those call sites are unconditional, so
# the store must ship. With the group off the post type is never registered
# and Memory_Store::block_rules() short-circuits to an empty rule set.
#
# Unlike the directory cut, this flavor drops src/Cloud and
# Admin\Announcements (issue #1140, decision D4): the announcements feed was
# the cloud client's only caller here, so both leave together.
# The Pro leak gate (scripts/lib/pro-leak-gate.sh), before the strip and
# again on the zip: nothing listed in pro/pro-manifest.txt at its public
# location, no pro/, no premium marker.
# shellcheck source=scripts/lib/pro-leak-gate.sh
. "$ROOT/scripts/lib/pro-leak-gate.sh"
MANIFEST="$(pro_manifest_file "$ROOT")"
if [ "$CHECK_ONLY" = 1 ]; then LEAK_STRICT=0; else LEAK_STRICT=1; fi
set +e
pro_manifest_ready "$MANIFEST" "$LEAK_STRICT"
manifest_status=$?
set -e
case "$manifest_status" in
  0) assert_stage_no_pro_paths "$STAGE" "$MANIFEST" || { echo "ERROR: the $SLUG stage carries Pro-only paths" >&2; exit 1; } ;;
  1) ;;
  *) exit 1 ;;
esac

php "$ROOT/scripts/flavors/wporg/strip.php" "$STAGE" "$STRIP_MANIFEST"
# Every name and slug placeholder is filled by now (fill() above).
if grep -rlF '{{EDITION_' "$STAGE" >/dev/null 2>&1; then
  echo "ERROR: unfilled {{EDITION_...}} placeholders in the $SLUG stage:" >&2
  grep -rlF '{{EDITION_' "$STAGE" >&2
  exit 1
fi

# The compiled module registry for this flavor, shipped as build/registry
# (D11); modules the flavor does not ship leave with their own folder.
# shellcheck source=scripts/lib/stage-registry.sh
. "$ROOT/scripts/lib/stage-registry.sh"
stage_registry "$STAGE" woocommerce || { echo "ERROR: the woocommerce module registry did not build" >&2; exit 1; }

# A textual transform that produces an unparsable file must never reach a zip,
# so the stage is linted after every transform (the strip here, the
# text-domain rewrite below), the way build-wporg-release.sh does.
lint_stage() {
  local file
  while IFS= read -r file; do
    php -l "$file" > /dev/null || { echo "ERROR: syntax error in $file $1" >&2; exit 1; }
  done < <(find "$STAGE/src" "$STAGE/$MAIN" "$STAGE/uninstall.php" -name '*.php')
}
lint_stage "after the strip"

# The narrowing guard (issue #1140): store tools plus the safety core only.
# File writes, raw SQL and DB writes, the PHP snippet store, code snippet
# creation, site migration, rotate-salts and the cloud client must not ship,
# re-derived from the stage against scripts/flavors/woocommerce/narrowed.php
# rather than trusted to the manifest. It runs again over the extracted zip.
php "$ROOT/scripts/flavors/woocommerce/assert-narrowed.php" "$STAGE" "$NARROWED_LIST" \
  || { echo "ERROR: the $SLUG build ships something the wp.org narrowing strips" >&2; exit 1; }

# The class-reference gates, defined once so the full build and --check-only
# run the same commands. See the long comments at the original call sites in
# git history for why each scope is what it is: inheritance edges, the
# always-loaded src/Safety core, and hook callbacks across all of src.
class_ref_gates() {
  php "$ROOT/scripts/lib/check-dangling-inheritance.php" "$STAGE/src" \
    || { echo "ERROR: dangling inheritance edge to a pruned domain in the $SLUG build" >&2; exit 1; }
  # src/Safety loads on every request and nothing flavor-gates it, so it must
  # never name a class this zip prunes (Php_Snippet_Store was the case).
  php "$ROOT/scripts/lib/class-ref-gate.php" "$STAGE" src/Safety \
    || { echo "ERROR: the $SLUG safety core names a class the build does not ship" >&2; exit 1; }
  # Every other shipped file too (issue #935): a plain `use` of a pruned
  # class in shared code (src/MCP, src/Governance, ...) passed the two scans
  # here and fataled only where the class was first used. Plugin.php is left
  # to the hook scan below, whose references sit in branches gated on ability
  # groups this flavor never enables; the allowlist names the few files that
  # reach a pruned class only behind a runtime check.
  php "$ROOT/scripts/lib/class-ref-gate.php" "$STAGE" src --exclude=src/Plugin.php --allow="$CLASS_REF_ALLOW" \
    || { echo "ERROR: a file in the $SLUG build names a class the build does not ship" >&2; exit 1; }
  # Every hook callback in the whole tree, Plugin.php included, and every bare
  # static call or `new` in Plugin.php (#1144) must name a shipped class
  # unless the branch or ability method it sits in cannot run in this flavor.
  php "$ROOT/scripts/lib/class-ref-gate.php" "$STAGE" src --hooks --flavor=woocommerce \
    || { echo "ERROR: a hook or a bare call in Plugin.php names a class the $SLUG build does not ship" >&2; exit 1; }
}

if [ "$CHECK_ONLY" = 1 ]; then
  # shellcheck source=scripts/lib/stage-classmap.sh
  . "$ROOT/scripts/lib/stage-classmap.sh"
  stage_classmap "$STAGE"
  class_ref_gates
  echo "ok: the $SLUG build names no class it does not ship"
  exit 0
fi

# The free-tier invariants the directory cut is held to, re-derived from this
# stage by the same script build-wporg-release.sh runs (registrar names no
# tier, every Ability literally 'free', no licence-gating prose, no withheld
# registration method referenced, no orphaned register_* method). No ability
# manifest is passed: tools/registry/ability-manifest.php pins the full
# surface, and this flavor drops whole groups by design, so its "no free
# ability went missing" half does not apply here.
php "$ROOT/scripts/flavors/wporg/assert-free-tier.php" "$STAGE" \
  || { echo "ERROR: the $SLUG build fails the free-tier invariants" >&2; exit 1; }

# The licensing SDK leaves composer.json too, not just vendor/. Plugin Check's
# File_Type_Check errors on a vendor/ directory with no composer.json beside
# it, so the pruned manifest ships, as it does in the directory cut; the lock
# file does not (it is a development artifact).
composer install --working-dir="$STAGE" --no-dev --optimize-autoloader --quiet --no-interaction
# The store-agent edition does not bundle the MCP Adapter library: it
# requires the canonical MCP Adapter plugin from WordPress.org instead
# (Requires Plugins header), which is how the adapter asks to be used since
# 0.7.0 (a bundled 0.7 copy raises a deprecation notice on every request).
# WPMCP already runs on the canonical plugin whenever it is active
# (src/adapter-guard.php), and bin/test-local.sh has a leg for exactly that.
# Requiring the plugin instead of bundling the library means the site always
# runs the current adapter release from WordPress.org.
if [ "$EDITION" = "store-agent" ]; then
  composer remove wordpress/mcp-adapter --working-dir="$STAGE" --update-no-dev --quiet --no-interaction
  if [ -d "$STAGE/vendor/wordpress/mcp-adapter" ] || [ -d "$STAGE/vendor/wordpress/php-mcp-schema" ]; then
    echo "ERROR: the $SLUG build still bundles the MCP Adapter library" >&2; exit 1
  fi
  grep -q "^ \* Requires Plugins: .*mcp-adapter" "$STAGE/$MAIN" \
    || { echo "ERROR: $MAIN does not require the MCP Adapter plugin" >&2; exit 1; }
fi
composer remove freemius/wordpress-sdk --working-dir="$STAGE" --update-no-dev --quiet --no-interaction
composer dump-autoload --working-dir="$STAGE" --optimize --quiet --no-interaction
rm -f "$STAGE/composer.lock"
if [ -d "$STAGE/vendor/freemius" ]; then
  echo "ERROR: the licensing SDK is still vendored in the $SLUG build" >&2; exit 1
fi
if grep -q 'freemius' "$STAGE/composer.json"; then
  echo "ERROR: the $SLUG build's composer.json still requires the licensing SDK" >&2; exit 1
fi

# wp.org's text-domain sniff wants the i18n domain to match the slug. The
# rewrite, its two matched forms, why the admin menu slug and
# src/flavor-guard.php are left alone, and the leftover check that fails the
# build are all in scripts/flavors/woocommerce/text-domain.php, which
# FlavorBuildBlockersTest runs too so the pinned tree is the built one.
php "$ROOT/scripts/flavors/woocommerce/text-domain.php" "$STAGE" "$SLUG" \
  || { echo "ERROR: the text-domain rewrite failed in the $SLUG build" >&2; exit 1; }

# Lint again: the rewrite is the second textual transform over src/, and an
# unparsable file must not reach the zip whichever transform produced it.
lint_stage "after the text-domain rewrite"

# Coexistence with the full plugin is handled at bootstrap, not by rewriting
# identifiers. src/flavor-guard.php ranks the active WPMCP builds by the
# WPMCP Flavor header in each main file and makes this build stand down
# whenever a higher-ranked one is active, so the two never share a request
# whichever directory the other lives in or loads from. A build-time
# rename of the 'wpmcp_' prefix was tried and reverted: it splits identifiers
# whose two halves are written differently (the caller's 'wpmcp_restore' vs
# the registration's 'wp_ajax_wpmcp_restore'), it renames WP_Error codes that
# are part of the MCP response contract, it leaves the filter names quoted in
# user-facing exception text pointing at filters that no longer exist, and it
# orphans the custom tables and options of any install that updates into it.
grep -q 'flavor-guard.php' "$STAGE/$MAIN" || {
  echo "ERROR: $MAIN does not load the flavor coexistence guard" >&2
  exit 1
}
[ -f "$STAGE/src/flavor-guard.php" ] || {
  echo "ERROR: src/flavor-guard.php missing from the $SLUG build" >&2
  exit 1
}
# The guard is the one file every build must ship unchanged: it is the code
# that decides which build boots, and the text-domain rewrite above once
# inverted that decision. Content, not presence.
# The store-agent edition drops exactly one block, the premium zip's
# wpmcp_pro_deactivate_free_copies(), which can never run without the
# premium marker; the expected copy is the source minus that block.
EXPECTED_GUARD="$ROOT/src/flavor-guard.php"
if [ "$EDITION" = "store-agent" ]; then
  EXPECTED_GUARD="$STAGE_PARENT/flavor-guard.expected.php"
  php -r '$s = (string) file_get_contents($argv[1]); $a = strpos($s, "if (! function_exists(\x27wpmcp_pro_deactivate_free_copies\x27)) {"); $b = strpos($s, "if (! function_exists(\x27wpmcp_other_build_installed\x27)) {"); if (false === $a || false === $b || $b < $a) { exit(1); } file_put_contents($argv[2], substr($s, 0, $a) . substr($s, $b));' "$ROOT/src/flavor-guard.php" "$EXPECTED_GUARD" \
    || { echo "ERROR: could not derive the expected flavor guard for $SLUG" >&2; exit 1; }
  if grep -q "deactivate_plugins" "$STAGE/src/flavor-guard.php"; then
    echo "ERROR: the $SLUG flavor guard can still deactivate plugins" >&2; exit 1
  fi
fi
cmp -s "$EXPECTED_GUARD" "$STAGE/src/flavor-guard.php" || {
  echo "ERROR: src/flavor-guard.php in the $SLUG build differs from the source tree:" >&2
  diff "$EXPECTED_GUARD" "$STAGE/src/flavor-guard.php" >&2 || true
  exit 1
}
# Excluding the guard from the rewrite is only sound while it has no i18n
# call of its own; a string added there would ship with the wrong domain.
GUARD_I18N="$(grep -nE \
  "(^|[^A-Za-z0-9_])(__|_e|_x|_ex|_n|_nx|_n_noop|_nx_noop|esc_html__|esc_html_e|esc_html_x|esc_attr__|esc_attr_e|esc_attr_x|translate)\(" \
  "$STAGE/src/flavor-guard.php" || true)"
[ -z "$GUARD_I18N" ] || {
  echo "ERROR: src/flavor-guard.php contains an i18n call; it is excluded from the text-domain rewrite, so move the string to the main file:" >&2
  echo "$GUARD_I18N" >&2
  exit 1
}
# The MCP adapter guard (issue #386): global functions the main file calls
# right after the autoloader, so a prune that dropped them would fatal.
[ -f "$STAGE/src/adapter-guard.php" ] && grep -q "wpmcp_prefer_shared_mcp_adapter" "$STAGE/$MAIN" || {
  echo "ERROR: the $SLUG build does not ship or apply src/adapter-guard.php" >&2
  exit 1
}
grep -q "^ \* WPMCP Flavor: woocommerce$" "$STAGE/$MAIN" || {
  echo "ERROR: $MAIN does not declare the woocommerce flavor header" >&2
  exit 1
}

# Belt and braces: fail the build if any real eval/exec call site survived.
# Shared token-level gate (scripts/lib/exec-gate.php), so strings and
# comments (e.g. Malware_Audit's pattern descriptions) do not false-positive.
# Same widened list and coverage as the wp.org build: src, vendor and the
# flavor main file (#167).
# Exit 1 is a surviving construct, exit 2 is the gate not being able to do its
# job at all. Reporting a path that was never staged as "a construct survived"
# would send the next reader looking for a call site that is not there.
set +e
php "$ROOT/scripts/lib/exec-gate.php" "$STAGE/src" "$STAGE/vendor" "$STAGE/$MAIN"
gate_status=$?
set -e
case "$gate_status" in
  0) ;;
  1) echo "ERROR: a banned execution or obfuscation construct found in the $SLUG build" >&2; exit 1 ;;
  2) echo "ERROR: the exec gate was pointed at a path that was never staged or cannot be read" >&2; exit 1 ;;
  *) echo "ERROR: the exec gate failed unexpectedly (exit $gate_status)" >&2; exit 1 ;;
esac

# Belt and braces: fail the build if the prune list left a dangling
# inheritance edge, the always-loaded safety core names a pruned class, or a
# hook callback does (class_ref_gates, defined after the strip above).
class_ref_gates

# wp.org rejects a non-wordpress.org Update URI; only the full build carries one.
# shellcheck source=scripts/lib/release-flavors.sh
. "$ROOT/scripts/lib/release-flavors.sh"
assert_no_update_uri "$STAGE/$SLUG.php" || exit 1

mkdir -p "$ROOT/dist"
ZIP="$ROOT/dist/$SLUG-$VERSION.zip"
rm -f "$ZIP"
(cd "$STAGE_PARENT" && zip -rq "$ZIP" "$SLUG" -x "*.DS_Store")

# The compliance engine, in the profile that models the directory, run against
# the extracted zip rather than the checkout. build-wporg-release.sh has had
# this gate since it was written; this build is a wp.org submission too, and
# without it nothing ever checked the woocommerce artifact. It is what catches
# a missing or unrecognised ABSPATH guard (issue #170) in the shipped bytes.
# Every pack runs, the same as for the directory cut (issue #257).
BUILD_DIR="$ROOT/build/$EDITION"
rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR"
unzip -q "$ZIP" -d "$BUILD_DIR"
php "$ROOT/tools/compliance/bin/compliance.php" \
  --profile=wporg-free --artifact --path="$BUILD_DIR/$SLUG" \
  || { echo "ERROR: the compliance engine found blockers in $ZIP" >&2; exit 1; }
# The narrowing guard again, over the shipped bytes rather than the stage.
php "$ROOT/scripts/flavors/woocommerce/assert-narrowed.php" "$BUILD_DIR/$SLUG" "$NARROWED_LIST" \
  || { echo "ERROR: $ZIP ships something the wp.org narrowing strips" >&2; exit 1; }
# The execution files themselves are absent from the artifact, checked on the
# zip listing rather than on the staging directory: the rm list, the staging
# copy and the zip step are three chances to reintroduce them (#167). Shared
# with the wp.org build (scripts/lib/zip-gate.sh) so the two cannot drift,
# and read from a captured listing rather than a pipeline, see the note there.
# shellcheck source=scripts/lib/zip-gate.sh
. "$ROOT/scripts/lib/zip-gate.sh"

# Gate: the compiled module registry ships (D11); without it the plugin boots
# with no modules, their integrations and opt-in switches gone.
zip_includes "$ZIP" "$SLUG/build/registry/boot.php" || { echo "gate: $ZIP has no build/registry" >&2; exit 1; }
set +e
zip_excludes "$ZIP" Php_Snippet_Runner.php Wp_Cli_Executor.php Run_Php_Snippet.php Run_Wp_Cli.php
zip_status=$?
set -e
case "$zip_status" in
  0) ;;
  1) echo "ERROR: an execution file is inside $ZIP" >&2; exit 1 ;;
  *) echo "ERROR: could not list $ZIP to check it for execution files" >&2; exit 1 ;;
esac

# The Pro leak gate over the zip listing.
if [ "$manifest_status" = 0 ]; then
  assert_no_pro_paths "$ZIP" "$SLUG" "$MANIFEST" || { echo "ERROR: $ZIP carries Pro-only paths" >&2; exit 1; }
fi

echo "built $ZIP"
unzip -l "$ZIP" | tail -2
