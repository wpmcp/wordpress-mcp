<?php

declare(strict_types=1);

namespace WPMCP\Tools\Meta;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\MCP\Unavailable;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Safety\Serialized_Values;
use WPMCP\Tools\Builders\Builder_Meta_Keys;
use WPMCP\Tools\Content\Code_Posts;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The protected post meta keys the site owner lets get-post-meta read and
 * set-post-meta write (wpmcp-pro#1174). Many plugins keep their content in
 * hidden fields (a leading underscore), which the generic meta tools skip.
 * The owner names exact keys per post type, on the Opt-in operations screen
 * or in code through the wpmcp_protected_meta_allowlist filter. Empty by
 * default. The option is locked in Option_Guard, so no tool can change it.
 *
 * Some keys are never opened, whatever the list says (never_allowed()):
 * WordPress's own bookkeeping, page builder data, code, payment and order
 * data, and names that look like a credential.
 *
 * Only get-post-meta and set-post-meta ask this class. Every other writer
 * keeps refusing protected keys.
 */
final class Protected_Meta_Access
{
    /** Post type => [ meta key => 'read' or 'write' ]. */
    public const OPTION = 'wpmcp_protected_meta_allowlist';

    public const FILTER = 'wpmcp_protected_meta_allowlist';

    public const READ  = 'read';
    public const WRITE = 'write';

    /** The most hidden keys get-post-meta names in one answer. */
    private const MAX_NAMED = 50;

    /** Key prefixes never opened, without the leading underscores, lower case. */
    private const NEVER_PREFIXES = [
        // WordPress: file paths, trash state, locks, menus, embeds.
        'wp_', 'edit_', 'menu_item_', 'oembed_', 'customize_', 'encloseme', 'pingme',
        // WPMCP's own records.
        'wpmcp',
        // Page builders: their own tools check the layout and its code.
        'elementor', 'et_', 'fl_builder', 'fl_theme_', 'bricks', 'breakdance', 'oxygen', 'ct_', 'fusion', 'wpb_', 'vc_', 'themify_builder', 'cornerstone', 'tve_', 'tcb_', 'thrive_', 'zionbuilder', 'seedprod', 'panels_data', 'uag_', 'brizy', 'mfn', 'vcv',
        // Code: snippets and theme layouts that run it.
        'wpcode', 'generate_hook_', 'generate_element_', 'kad_element_',
        // Orders and payments: personal and money data.
        'billing_', 'shipping_', 'customer_', 'order_', 'payment_', 'transaction_', 'stripe_', 'paypal_', 'ppcp_', 'refund', 'edd_payment', 'subscription_',
    ];

    /**
     * Words that, anywhere in a key's name, say it holds code, a credential,
     * or a person's order, payment or contact data.
     */
    private const NEVER_WORDS = [
        'php', 'js', 'javascript', 'script', 'scripts', 'css', 'html', 'code', 'snippet', 'snippets', 'embed', 'customcss', 'customjs', 'customcode', 'customhtml',
        'key', 'keys', 'apikey', 'secret', 'secrets', 'token', 'tokens', 'pass', 'pwd', 'password', 'passwd', 'auth', 'bearer', 'credential', 'credentials', 'login', 'session', 'cookie', 'nonce', 'hash', 'salt',
        'billing', 'shipping', 'payment', 'payments', 'payer', 'purchaser', 'donor', 'donation', 'customer', 'order', 'orders', 'transaction', 'gateway', 'invoice', 'refund', 'card', 'iban', 'email', 'phone', 'address', 'attendee', 'subscriber', 'export',
    ];

    /** Words that, in a post type's name, say its posts are orders, people or submissions. */
    private const NEVER_TYPE_WORDS = [ 'order', 'orders', 'refund', 'payment', 'payments', 'transaction', 'subscription', 'membership', 'attendee', 'attendees', 'booking', 'bookings', 'donation', 'donor', 'customer', 'submission', 'submissions', 'entry', 'entries', 'request', 'invoice' ];

    /** Post types of the same kind whose name does not say so. */
    private const NEVER_TYPES = [ 'flamingo_inbound', 'flamingo_outbound', 'flamingo_contact', 'feedback', 'nf_sub' ];

    /** @return array<string, array<string, string>> The stored list, valid entries only. */
    public static function stored(): array
    {
        return self::normalize(get_option(self::OPTION, []));
    }

    /**
     * The list in force: what the owner stored plus what code adds.
     *
     * @return array<string, array<string, string>>
     */
    public static function allowlist(): array
    {
        $stored = self::stored();
        /**
         * Filters the protected post meta keys the AI may read ('read') or
         * read and write ('write').
         *
         * @param array<string, array<string, string>> $allowlist Post type => [ meta key => access ].
         */
        return self::normalize(apply_filters('wpmcp_protected_meta_allowlist', $stored));
    }

    public static function can_read(string $key, string $post_type): bool
    {
        return isset(self::allowlist()[ $post_type ][ $key ]);
    }

    public static function can_write(string $key, string $post_type): bool
    {
        return self::WRITE === (self::allowlist()[ $post_type ][ $key ] ?? '');
    }

    /** Whether the generic meta tools treat this key as hidden. */
    public static function is_protected(string $key): bool
    {
        return '_' === substr($key, 0, 1) || is_protected_meta($key, 'post');
    }

    /** Why this key may never be opened on this post type, or null when the owner may open it. */
    public static function never_allowed(string $key, string $post_type): ?string
    {
        if (1 !== preg_match('/^[A-Za-z0-9_.:-]{1,255}$/D', $key)) {
            return __('Field names may hold only letters, digits, underscores, dashes, dots and colons.', 'wpmcp');
        }
        if (1 !== preg_match('/^[a-z0-9_-]{1,20}$/D', $post_type)) {
            return __('This is not a valid post type name.', 'wpmcp');
        }
        $object = get_post_type_object($post_type);
        if (null === $object || ! $object->show_ui || ! Content_Guard::is_writable_post_type($post_type) || in_array($post_type, self::NEVER_TYPES, true) || [] !== array_intersect(self::words($post_type), self::NEVER_TYPE_WORDS)) {
            return __('Hidden fields of this content type cannot be opened: it holds orders, personal data, code or internal records, or it has no screen in wp-admin.', 'wpmcp');
        }
        // The database matches keys without regard to case, so judge them that way.
        $folded = strtolower($key);
        $bare   = ltrim($folded, '_');
        foreach (self::NEVER_PREFIXES as $prefix) {
            if (str_starts_with($bare, $prefix)) {
                return __('This field belongs to WordPress, WPMCP, a page builder or an order, so it cannot be opened.', 'wpmcp');
            }
        }
        $code = array_map('strtolower', array_merge([], ...array_values(Code_Posts::code_meta_keys())));
        if (in_array($folded, $code, true) || Code_Posts::is_code_meta($post_type, $key) || (new Builder_Meta_Keys())->owns($bare)) {
            return __('This field holds code or a page builder layout, so it cannot be opened.', 'wpmcp');
        }
        if ([] !== array_intersect(self::words($key), self::NEVER_WORDS) || 1 === preg_match(Secret_Options::KEY_PATTERN, $folded) || Option_Guard::is_denylisted($folded)) {
            return __('The name of this field says it may hold code, a password or key, or somebody\'s personal or order data, so it cannot be opened.', 'wpmcp');
        }

        return null;
    }

    /**
     * The words of a name, lower case: _acmeHeader_Code is acme, header, code.
     *
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $spaced = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name);

        return array_values(array_filter(explode('_', (string) preg_replace('/[^a-z0-9]+/', '_', strtolower($spaced))), static fn (string $word): bool => '' !== $word));
    }

    /** Whether the AI's account may use opened fields: an administrator's, for reads as for writes. */
    public static function caller_may_read(): bool
    {
        return current_user_can('manage_options');
    }

    public static function account_refusal(string $access): \WP_Error
    {
        $needs = self::WRITE === $access ? 'an administrator account that may post unfiltered HTML (on a network, a super admin)' : 'an administrator account';

        return new \WP_Error('capability_missing', sprintf('This hidden field is open to AI, but using it takes %s. %s', $needs, self::outcome($access)), [ 'status' => 403, 'capability' => self::WRITE === $access ? 'unfiltered_html' : 'manage_options' ]);
    }

    /**
     * Hidden keys the owner could open, by name only, for a caller who may
     * edit the post.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public static function nameable(array $keys, string $post_type): array
    {
        $names = array_filter($keys, static fn (string $key): bool => null === self::never_allowed($key, $post_type));

        return array_slice(array_values($names), 0, self::MAX_NAMED);
    }

    /**
     * The answer for a hidden key the AI may not use: how a person opens it,
     * or that nobody can. The same whether or not the post has the field.
     *
     * @param string $access What the tool needed: READ or WRITE.
     */
    public static function refusal(string $key, string $post_type, string $access, int $post_id): \WP_Error
    {
        $data  = [ 'status' => 403, 'key' => $key, 'post_type' => $post_type, 'post_id' => $post_id ];
        $never = self::never_allowed($key, $post_type);
        if (null !== $never) {
            return new \WP_Error('protected_meta_key', sprintf('"%s" is a protected meta key. %s %s', $key, $never, self::outcome($access)), $data);
        }
        $object = get_post_type_object($post_type);
        $label  = null !== $object && is_string($object->labels->name ?? null) ? $object->labels->name : $post_type;
        $level  = self::WRITE === $access ? 'Read and edit' : 'Read only';
        $url    = self::admin_url($post_type, $key, $access);
        $state  = self::WRITE === $access && self::can_read($key, $post_type) ? 'It is open for reading only.' : 'Access is off by default.';
        $how    = sprintf('A site administrator can open it in wp-admin under %s, Hidden fields, as "%s" (%s).', Opt_In_Required::SCREEN, $level, $url);

        return (new Unavailable(Opt_In_Required::CODE, '', $how, [ 'admin_url' => $url ]))->attach(new \WP_Error(
            Opt_In_Required::CODE,
            sprintf('"%s" is a protected meta key: a hidden field of %s (%s). %s %s AI cannot switch this on, so ask the person you work for, and explain what you want to do with the field. %s', $key, $label, $post_type, $state, $how, self::outcome($access)),
            $data + [ 'admin_screen' => Opt_In_Required::SCREEN, 'admin_url' => $url ]
        ));
    }

    /** The note beside the names get-post-meta left out. */
    public static function hidden_note(): string
    {
        return sprintf('These hidden fields exist but were not read: access is off by default. If the task needs one, ask the person you work for: a site administrator can open it in wp-admin under %s, Hidden fields (%s). AI cannot switch this on.', Opt_In_Required::SCREEN, self::admin_url());
    }

    private static function outcome(string $access): string
    {
        return self::WRITE === $access ? 'Nothing was written.' : 'Nothing was read.';
    }

    /** The Hidden fields form with a field filled in; a person still has to tick the box and save. */
    public static function admin_url(string $post_type = '', string $key = '', string $access = self::READ): string
    {
        $url = admin_url('admin.php?page=' . \WPMCP\Admin\Opt_In_Settings_Page::SLUG);
        if ('' !== $key) {
            $url .= '&hidden_type=' . rawurlencode($post_type) . '&hidden_key=' . rawurlencode($key) . '&hidden_access=' . rawurlencode($access);
        }

        return $url . '#wpmcp-hidden-fields';
    }

    /**
     * Check, and where the owning plugin has its own rules clean, a value for
     * a protected key before it is written.
     *
     * @return mixed The value to store.
     * @throws \InvalidArgumentException|Post_Write_Refused Nothing is written.
     */
    public static function prepare(mixed $value, string $key, \WP_Post $post): mixed
    {
        // The owning plugin expects only its own screens to write here, and may
        // print the value as it is, in ways no filter of ours can foresee.
        if (! current_user_can('manage_options') || ! current_user_can('unfiltered_html')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused(self::account_refusal(self::WRITE));
        }
        $rows = get_post_meta($post->ID, $key, false);
        $rows = is_array($rows) ? $rows : [];
        if (count($rows) > 1) {
            throw new \InvalidArgumentException('This field is stored more than once on the post, and set-post-meta would overwrite every copy, so nothing was written.');
        }
        if ([] !== $rows) {
            $value = self::same_kind($rows[0], $value);
        }
        if (self::holds_mask($value)) {
            throw new \InvalidArgumentException('The value holds masked credentials from an earlier read; writing it would replace the real ones, so nothing was written.');
        }
        if ([] !== Serialized_Values::in($value)) {
            throw new \InvalidArgumentException('Send an array as an array, not as PHP serialized text. Nothing was written.');
        }

        $value = Simple_Floating_Menu_Meta::clean($value, $key, $post->post_type);
        /**
         * Filters a value set-post-meta is about to write to a protected key
         * the owner opened. Return the cleaned value, or a WP_Error to refuse.
         *
         * @param mixed  $value     The value, or a WP_Error.
         * @param string $key       The meta key.
         * @param string $post_type The post's type.
         * @param int    $post_id   The post.
         */
        $value = apply_filters('wpmcp_protected_meta_value', $value, $key, $post->post_type, $post->ID);
        if ($value instanceof \WP_Error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($value);
        }

        return $value;
    }

    /**
     * A plugin that stored an array breaks when it reads text back, and the
     * other way round. Clients that can only send text may send the array as
     * JSON.
     */
    private static function same_kind(mixed $stored, mixed $value): mixed
    {
        if (self::holds_object($stored)) {
            throw new \InvalidArgumentException('This field holds a PHP object, which cannot be written here. Nothing was written.');
        }
        if (is_array($stored) && is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        // A plugin's "nothing yet" is often an empty string.
        if (is_array($stored) !== is_array($value) && '' !== $stored) {
            throw new \InvalidArgumentException(is_array($stored)
                ? 'This field holds an array, so send the complete array. Nothing was written.'
                : 'This field holds a single value, not an array. Nothing was written.');
        }

        return $value;
    }

    private static function holds_object(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::holds_object($item)) {
                    return true;
                }
            }
        }

        return is_object($value);
    }

    private static function holds_mask(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::holds_mask($item)) {
                    return true;
                }
            }
        }

        return is_string($value) && str_contains($value, Secret_Options::MASK);
    }

    /**
     * Store one entry, or remove it when $access is ''. Callers check the
     * person's rights and nonce first (Admin\Hidden_Fields_Section).
     */
    public static function set(string $post_type, string $key, string $access): void
    {
        $list = self::stored();
        unset($list[ $post_type ][ $key ]);
        if (self::READ === $access || self::WRITE === $access) {
            $list[ $post_type ][ $key ] = $access;
        }
        update_option(self::OPTION, self::normalize($list), false);
    }

    /** @return array<string, array<string, string>> */
    private static function normalize(mixed $list): array
    {
        $clean = [];
        foreach (is_array($list) ? $list : [] as $post_type => $keys) {
            foreach (is_array($keys) ? $keys : [] as $key => $access) {
                if (! in_array($access, [ self::READ, self::WRITE ], true) || null !== self::never_allowed((string) $key, (string) $post_type)) {
                    continue;
                }
                $clean[ (string) $post_type ][ (string) $key ] = $access;
            }
        }

        return $clean;
    }
}
