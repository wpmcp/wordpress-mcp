<?php

namespace WPMCP\Tools\Meta;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Shared guardrail for the generic option tools: which option names are
 * refused, on both the read and write side.
 *
 * The denylist is intentionally conservative rather than exhaustive: it
 * covers credential/secret-shaped names by pattern (auth/secret/password/
 * salt/token/api key material) plus a short exact-match list of core
 * options that would brick or seriously destabilize a site if read out
 * (exposing hashed/plaintext secrets) or overwritten blind (siteurl/home
 * pointing the whole install at the wrong URL, active_plugins swapping the
 * plugin set, wp_user_roles corrupting the capability system). Sites can
 * extend it via the wpmcp_option_denylist filter; there is deliberately no
 * way to shrink it from outside, since that would defeat the guard.
 * @api pro
 */
class Option_Guard
{
    /** Exact option names refused regardless of pattern match. */
    private const DENYLISTED_NAMES = [
        'siteurl',
        'home',
        'active_plugins',
        'stylesheet',
        'template',
        'wp_user_roles',
        'db_version',
        'secret',
        'auth_key',
        'auth_salt',
        'logged_in_key',
        'logged_in_salt',
        'nonce_key',
        'nonce_salt',
        'secure_auth_key',
        'secure_auth_salt',
        // The stored PHP snippet corpus (issue #85). Its 'status' and
        // 'validation' fields are the bookkeeping the activation flow
        // writes, and update-option / get-option are not the right door to
        // either: rewriting them would let a caller blank a validation
        // report or flip a snippet to active outside Php_Snippet_Guard, and
        // reading them back through the generic option reader dumps PHP
        // source into a tool response that never expected it. The snippet
        // tools are the only supported way in.
        'wpmcp_php_snippets',
    ];

    /** Denylisted names whose value is no secret: writing them blind would break the site. */
    private const SITE_NAMES = [ 'siteurl', 'home', 'active_plugins', 'stylesheet', 'template', 'wp_user_roles', 'db_version' ];

    /** Substrings (case-insensitive) that mark an option name as sensitive. */
    private const DENYLISTED_PATTERNS = [
        'secret',
        'password',
        'passwd',
        'auth_key',
        'auth_salt',
        'api_key',
        'apikey',
        'private_key',
        'access_token',
        'refresh_token',
        'credential',
        // Every WPMCP Cloud option (issue #141): the sealed vault, the phase
        // A plaintext key until it is migrated, a legacy URL whose import
        // would replace the vault, and the refresh health marker, whose write
        // would pin the connection in a rejection backoff. A pattern rather
        // than exact names, because it is matched case-insensitively and the
        // options table collation is too.
        'wpmcp_cloud_',
    ];

    /**
     * Option-name prefixes refused unconditionally, before (and regardless
     * of) the filterable lists. The custom code store (issue #63) holds page
     * CSS printed raw into <style> and the site JS snippet; its own tools
     * require edit_css / unfiltered_html and a default-off gate, so the
     * generic option tools must not be a manage_options-only side door
     * around them, and a site trimming the denylist must not reopen one.
     */
    private const LOCKED_PREFIXES = [
        'wpmcp_custom_code',
        // The database and filesystem write audit logs (issue #550,
        // Database_Guard::AUDIT_OPTION and Filesystem_Guard::AUDIT_OPTION).
        // The database log keeps the raw before-image of every row a write
        // replaced, payment gateway credentials included, as the manual
        // recovery trail; reading it back through get-option would undo the
        // masking every other read path applies, and writing it would let a
        // caller rewrite the trail. Locked, so no filter can reopen them.
        'wpmcp_db_write_audit_log',
        'wpmcp_fs_write_audit_log',
        // The MCP request log (Request_Log::OPTION) and its argument capture
        // switch. With capture on, a row keeps the first characters of every
        // tool argument whose key does not look secret, such as an
        // update-rows option_value that carries a gateway credential.
        'wpmcp_request_log',
        // The opt-in operation toggles (issue #823, Opt_In_Settings::OPTION
        // and NETWORK_OPTION). Each one switches on a group of operations
        // that is off by default, so writing it through update-option would
        // let an agent grant itself those operations. Only the admin screen
        // writes them.
        'wpmcp_opt_in_groups',
        // The hidden fields a person opened to AI (wpmcp-pro#1174,
        // Protected_Meta_Access::OPTION): only the admin screen writes it.
        'wpmcp_protected_meta_allowlist',
        // Forced-rollback approvals (wpmcp-pro#225, Rollback_Approval):
        // writing one would let an agent approve its own forced rollback.
        'wpmcp_rollback_approval',
        // Person approvals for money and closing actions (wpmcp-pro#369,
        // Person_Confirmation): writing one would let an agent approve its
        // own order completion or refund.
        'wpmcp_person_approval',
        // Which plugins and themes WPMCP installed (wpmcp-pro#370,
        // Package_Origin): deleting a record would let an agent activate
        // what it installed without the install-activation opt-in.
        'wpmcp_pkg_origin',
        // The hourly count of logged emails sent again (wordpress-mcp#1485,
        // Email_Resend_Limit::OPTION_PREFIX): deleting or rewriting a row
        // would let an agent send past the limit.
        'wpmcp_emaillog_resend_',
        // The Pro chat approval signing secret (wpmcp-pro#292,
        // Approval_Gate::SECRET_OPTION). The 'secret' pattern already covers
        // it, but a site trimming the filterable patterns must not make it
        // readable or writable through the option tools.
        'wpmcp_chat_approval_secret',
        // The legacy undo point floor (Snapshot_Store::LEGACY_FLOOR_OPTION).
        // It only labels undo points without a fingerprint (legacy or
        // missing_fingerprint) and never decides whether one is restored,
        // but the option tools may not rewrite it either.
        'wpmcp_snapshot_legacy_floor',
        // What the older-undo-points notice reads (wpmcp-pro#1134): an AI may
        // not hide it from the site's manager.
        'wpmcp_snapshot_checked_since',
        'wpmcp_unchecked_undo_dismissed',
    ];

    /**
     * Option-name prefixes the generic option tools never write, even on a
     * site that switched option writes on (wpmcp-pro#229). They hold the
     * governance posture and its trail: the ability, domain and operation
     * toggles, the site-wide mode, the new-tools policy, the governance audit
     * log (every prefix wpmcp_governance covers) and the identity scope
     * records. A caller allowed update-option could otherwise re-enable a tool
     * governance switched off, widen its own identity's scope, or blank the
     * record of what it did. Each has its own screen or tool, which validates
     * what it stores. Reading stays open: they hold no secrets, and cloud
     * settings sync relies on is_denylisted() leaving them readable.
     */
    private const WRITE_LOCKED_PREFIXES = [
        'wpmcp_governance',
        'wpmcp_identities',
    ];

    /**
     * Whether the generic option tools must refuse to write $name, whatever
     * the filterable denylist says: every denylisted name, plus the
     * governance state in WRITE_LOCKED_PREFIXES.
     * @api pro
     */
    public static function is_write_locked(string $name): bool
    {
        if (! self::is_plain_name($name)) {
            return true;
        }
        $folded = self::fold($name);
        foreach (self::WRITE_LOCKED_PREFIXES as $prefix) {
            if (0 === strpos($folded, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @api pro */
    public static function is_denylisted(string $name): bool
    {
        // Folded like every other comparison below, so a padded or
        // upper-cased spelling of a locked name cannot slip past the prefix.
        $folded = self::fold($name);
        foreach (self::LOCKED_PREFIXES as $prefix) {
            if (0 === strpos($folded, $prefix)) {
                return true;
            }
        }

        $denylisted_names    = (array) apply_filters('wpmcp_option_denylist', self::DENYLISTED_NAMES);
        $denylisted_patterns = (array) apply_filters('wpmcp_option_denylist_patterns', self::DENYLISTED_PATTERNS);

        // Fold the name the way the database will match it. WordPress trims
        // option names, and option_name is compared under a case- and
        // accent-insensitive collation by default, so 'SITEURL' or a padded
        // or accented variant reaches the very same row a strict in_array()
        // would wave through.
        //
        // Folding cannot see collation-IGNORABLE code points: a zero-width
        // space or a soft hyphen survives remove_accents() but is skipped by
        // utf8mb4_unicode_ci, so 'wpmcp_php_snippets' plus U+200B lands on
        // the real row. Option names are printable ASCII in practice, so any
        // name that is not is treated as denied outright rather than folded.
        if (! self::is_plain_name($name)) {
            return true;
        }

        foreach ($denylisted_names as $denylisted) {
            if ($folded === self::fold((string) $denylisted)) {
                return true;
            }
        }

        // Patterns are folded like the name, including the ones a filter
        // supplies, so '  MyVendor_Token ' matches as 'myvendor_token'.
        foreach ($denylisted_patterns as $pattern) {
            $pattern = self::fold((string) $pattern);
            if ('' !== $pattern && false !== strpos($folded, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $name, a name as it is stored, is denylisted because its value
     * is a secret: every denylisted name but SITE_NAMES. The built-in names
     * count whatever the denylist filters return.
     */
    public static function is_secret_name(string $name): bool
    {
        $plain  = (string) preg_replace('/[^\x20-\x7E]/', '', remove_accents($name));
        $folded = self::fold($plain);

        return ! in_array($folded, self::SITE_NAMES, true) && (in_array($folded, self::DENYLISTED_NAMES, true) || self::is_denylisted($plain));
    }

    /**
     * Whether an option name is printable ASCII only (0x20 to 0x7E). Anything
     * else, a control character, a non-ASCII letter or an invisible format
     * character, can match a different row than it appears to under the
     * database collation, so the generic option tools refuse it.
     * @api pro
     */
    public static function is_plain_name(string $name): bool
    {
        return 1 === preg_match('/\A[\x20-\x7E]*\z/', $name);
    }

    /** Trimmed, accent-stripped, lower-cased form of an option name. */
    private static function fold(string $name): string
    {
        $name = trim($name);
        if (function_exists('remove_accents')) {
            $name = remove_accents($name);
        }

        return strtolower($name);
    }
}
