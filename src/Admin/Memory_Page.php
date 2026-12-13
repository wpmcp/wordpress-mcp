<?php

namespace WPMCP\Admin;

use WPMCP\Memory\Memory_Entry;
use WPMCP\Memory\Memory_Store;
use WPMCP\Safety\Save_Filters;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The admin side of agent project memory (issue #131).
 *
 * There is deliberately no bespoke approval screen. The wpmcp_memory CPT is
 * registered with show_ui on, so approving a proposal is WordPress's own
 * pending -> publish flow with its own list table, nonces, capability checks
 * and revisions. This class supplies only the three things that flow does not
 * give for free:
 *
 *  - the submenu entry that hooks the CPT list table under the wpmcp menu,
 *  - a metabox for the fields that are not title/content (kind, severity,
 *    targets), saved through Memory_Store so admin edits are validated by
 *    exactly the same rules as agent proposals,
 *  - the pending-proposal count badge, rendered in the WordPress bubble style
 *    on both the wpmcp top-level menu and the memory submenu, so a waiting
 *    proposal is visible from any wpmcp screen.
 *
 * A save the validator refuses (issue #1275) is never silent: the entry is
 * moved to draft when it was live, so it is not enforced as a rule other than
 * the one entered, and the next load of the edit screen shows the validation
 * message as an admin notice with the entered fields kept in the box.
 */
class Memory_Page
{
    public const NONCE = 'wpmcp_memory_meta';

    /** Transient prefix (plus user id and post id) carrying a refused save to the next load. */
    public const SAVE_ERROR_TRANSIENT = 'wpmcp_memory_save_error_';

    /** Statuses under which a memory entry is live, and which a refused save leaves. */
    private const LIVE_STATUSES = ['publish', 'future', 'private'];

    /** Set while a refused save moves its entry to draft, whose save_post must not run the box again. */
    private static bool $demoting = false;

    /** @var array<string, mixed>|null The refused save shown on this load: message, demoted, fields, post_id. */
    private ?array $save_error = null;

    /** admin_menu slug for the CPT list table. */
    public static function submenu_slug(): string
    {
        return 'edit.php?post_type=' . Memory_Store::POST_TYPE;
    }

    /**
     * Appends the WordPress count bubble to a menu title when proposals are
     * waiting. Returns the escaped $label alone when the count is zero, so a
     * quiet site sees no decoration at all.
     *
     * The return value is markup (the bubble is a span), and $label is the
     * one piece of it that is not authored here, so it is escaped on both
     * paths to keep the output well-formed whatever the label contains. This
     * is hygiene, not a security boundary: WordPress trusts translations, and
     * the other menu titles in Plugin::register_admin_menu() are passed to
     * add_submenu_page() unescaped like core does.
     */
    public static function badged(string $label, ?int $count = null): string
    {
        $count = null === $count ? self::pending_count() : $count;
        if ($count < 1) {
            return esc_html($label);
        }

        return sprintf(
            '%s <span class="awaiting-mod update-plugins count-%d"><span class="pending-count">%s</span></span>',
            esc_html($label),
            $count,
            number_format_i18n($count)
        );
    }

    /** Pending proposals awaiting a human decision; 0 if the CPT is absent. */
    public static function pending_count(): int
    {
        if (! post_type_exists(Memory_Store::POST_TYPE)) {
            return 0;
        }
        return Memory_Store::pending_count();
    }

    /** Hook wiring, called from Plugin::boot() when the memory group is on. */
    public function register_hooks(): void
    {
        add_action('add_meta_boxes', [$this, 'add_meta_box']);
        add_action('save_post_' . Memory_Store::POST_TYPE, [$this, 'save_meta_box'], 10, 1);
    }

    public function add_meta_box(): void
    {
        add_meta_box(
            'wpmcp-memory-fields',
            __('Memory entry', 'wpmcp'),
            [$this, 'render_meta_box'],
            Memory_Store::POST_TYPE,
            'side'
        );

        // The edit screen registers its boxes before admin-header.php prints
        // the notices, so a refused save is picked up here, once.
        $post = get_post();
        if (null === $post || ! Memory_Store::is_entry($post->ID)) {
            return;
        }
        $key   = self::save_error_key($post->ID);
        $error = get_transient($key);
        if (! is_array($error)) {
            return;
        }
        delete_transient($key);
        $this->save_error = ['post_id' => $post->ID] + $error;
        add_action('admin_notices', [$this, 'render_save_error']);
    }

    /** admin_notices: why the last save of this entry was refused. */
    public function render_save_error(): void
    {
        if (null === $this->save_error) {
            return;
        }

        $message = is_string($this->save_error['message'] ?? null) ? $this->save_error['message'] : '';
        $text    = true === ($this->save_error['demoted'] ?? false)
            /* translators: %s: the validation message, e.g. "A memory entry needs non-empty text." */
            ? __('The memory entry was not saved as entered and was moved to draft, so it is not enforced: %s Fix the entry and publish it again.', 'wpmcp')
            /* translators: %s: the validation message, e.g. "A memory entry needs non-empty text." */
            : __('The memory entry was not saved as entered: %s Fix the entry and save it again.', 'wpmcp');

        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html(sprintf($text, $message)));
    }

    /**
     * redirect_post_location, added only for a refused save: drop core's
     * "Post published." / "Post updated." message, which the notice
     * contradicts.
     */
    public function drop_saved_message(string $location, int $post_id = 0): string
    {
        if (! Memory_Store::is_entry($post_id)) {
            return $location;
        }
        return remove_query_arg('message', $location);
    }

    private static function save_error_key(int $post_id): string
    {
        return self::SAVE_ERROR_TRANSIENT . get_current_user_id() . '_' . $post_id;
    }

    /** @param \WP_Post $post */
    public function render_meta_box($post): void
    {
        $entry = Memory_Store::get((int) $post->ID) ?? ['kind' => 'fact', 'severity' => 'note', 'targets' => []];
        if (null !== $this->save_error && $post->ID === $this->save_error['post_id']) {
            // Show what was entered in the refused save, not the stored fields.
            $entry = array_merge($entry, (array) ($this->save_error['fields'] ?? []));
        }

        wp_nonce_field(self::NONCE, self::NONCE);

        echo '<p><label for="wpmcp-memory-kind"><strong>' . esc_html__('Kind', 'wpmcp') . '</strong></label><br />';
        echo '<select id="wpmcp-memory-kind" name="wpmcp_memory_kind">';
        foreach (Memory_Entry::KINDS as $kind) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($kind),
                selected($entry['kind'], $kind, false),
                esc_html($kind)
            );
        }
        echo '</select></p>';

        echo '<p><label for="wpmcp-memory-severity"><strong>' . esc_html__('Severity', 'wpmcp') . '</strong></label><br />';
        echo '<select id="wpmcp-memory-severity" name="wpmcp_memory_severity">';
        foreach (Memory_Entry::SEVERITIES as $severity) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($severity),
                selected($entry['severity'], $severity, false),
                esc_html($severity)
            );
        }
        echo '</select></p>';

        echo '<p><label for="wpmcp-memory-targets"><strong>' . esc_html__('Targets (one per line)', 'wpmcp') . '</strong></label><br />';
        printf(
            '<textarea id="wpmcp-memory-targets" name="wpmcp_memory_targets" rows="4" class="widefat">%s</textarea>',
            esc_textarea(implode("\n", (array) $entry['targets']))
        );
        echo '</p>';

        echo '<p class="description">' . esc_html__(
            'Published severity=block entries are enforced by the server: every matching call is refused before it runs. tool: targets are exact; post_id:/post_type: targets match only calls whose arguments name that post or type.',
            'wpmcp'
        ) . '</p>';
    }

    /**
     * Persist the metabox fields. Refuses autosaves, bad/absent nonces, and
     * users without the management capability. Validation is Memory_Store::update_fields
     * (i.e. Memory_Entry), the same path agent proposals take, so an admin
     * cannot store a malformed target or an untargeted block rule either.
     * A refused save is reported and, when the entry is live, moved to draft
     * (refuse_save()).
     */
    public function save_meta_box(int $post_id): void
    {
        if (self::$demoting || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }
        $nonce = isset($_POST[ self::NONCE ]) && is_string($_POST[ self::NONCE ]) ? sanitize_text_field(wp_unslash($_POST[ self::NONCE ])) : '';
        if ('' === $nonce || false === wp_verify_nonce($nonce, self::NONCE)) {
            return;
        }
        if (! current_user_can(Management_Access::CAPABILITY)) {
            return;
        }
        if (! Memory_Store::is_entry($post_id)) {
            return;
        }

        $post   = get_post($post_id);
        $fields = [
            'kind'     => isset($_POST['wpmcp_memory_kind']) && is_string($_POST['wpmcp_memory_kind']) ? sanitize_text_field(wp_unslash($_POST['wpmcp_memory_kind'])) : 'fact',
            'severity' => isset($_POST['wpmcp_memory_severity']) && is_string($_POST['wpmcp_memory_severity']) ? sanitize_text_field(wp_unslash($_POST['wpmcp_memory_severity'])) : 'note',
            'targets'  => self::parse_targets(isset($_POST['wpmcp_memory_targets']) && is_string($_POST['wpmcp_memory_targets']) ? sanitize_textarea_field(wp_unslash($_POST['wpmcp_memory_targets'])) : ''),
        ];

        $saved = Memory_Store::update_fields($post_id, [
            'title' => null === $post ? '' : $post->post_title,
            'text'  => null === $post ? '' : $post->post_content,
        ] + $fields);

        if (is_wp_error($saved)) {
            $this->refuse_save($post_id, $saved, $fields);
        }
    }

    /**
     * A save the validator refused (issue #1275). The stored fields are not
     * what the admin entered, so a live entry is moved to draft: enforcing
     * the previous rule, or a fact/note in place of the block rule just
     * entered, would be a different rule than the one on screen. A pending
     * or draft entry is not enforced and keeps its status. The message and
     * the entered fields wait in a transient for the next load of the edit
     * screen (add_meta_box()), and core's "published" message is dropped
     * from the redirect.
     *
     * @param array{kind: string, severity: string, targets: string[]} $fields
     */
    private function refuse_save(int $post_id, \WP_Error $error, array $fields): void
    {
        $demoted = false;
        if (in_array(get_post_status($post_id), self::LIVE_STATUSES, true)) {
            self::$demoting = true;
            try {
                $moved = Save_Filters::set_post_status($post_id, 'draft', true);
            } finally {
                self::$demoting = false;
            }
            $demoted = ! is_wp_error($moved) && $moved > 0;
            Memory_Store::flush_rules_cache();
        }

        \WPMCP\Transients::set(self::SAVE_ERROR_TRANSIENT . get_current_user_id() . '_' . $post_id, [
            'message' => $error->get_error_message(),
            'demoted' => $demoted,
            'fields'  => $fields,
        ], 10 * MINUTE_IN_SECONDS);

        add_filter('redirect_post_location', [$this, 'drop_saved_message'], 10, 2);
    }

    /** @return string[] one target per non-empty line. */
    public static function parse_targets(string $raw): array
    {
        $lines = preg_split('/[\r\n]+/', $raw) ?: [];
        $out   = [];
        foreach ($lines as $line) {
            $line = trim(sanitize_text_field($line));
            if ('' !== $line) {
                $out[] = $line;
            }
        }
        return $out;
    }
}
