<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Governance\Governance_Audit_Log;
use WPMCP\Tools\Meta\Protected_Meta_Access;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The Hidden fields part of the Opt-in operations screen (wpmcp-pro#1174): a
 * person opens one protected meta key of one post type to AI, for reading or
 * for reading and editing, and closes it again. Opening takes a tick that
 * says what it means. Every change is recorded in the governance audit log.
 *
 * Changing the list takes manage_options, the management capability and
 * unfiltered_html, so on a network only a super admin does it.
 */
final class Hidden_Fields_Section
{
    public const NONCE_ACTION = 'wpmcp_hidden_fields';

    /**
     * Act on a posted form. Null when nothing was posted for this section.
     *
     * @param array<string, string> $post Unslashed fields.
     * @return array{error?: string, done?: string}|null
     */
    public function handle_request(array $post): ?array
    {
        $action = $post['wpmcp_hidden_field_action'] ?? '';
        if (! in_array($action, [ 'open', 'close' ], true)) {
            return null;
        }
        if (! self::may_change()) {
            return [ 'error' => __('You are not allowed to change which hidden fields AI may use.', 'wpmcp') ];
        }
        if (false === wp_verify_nonce($post['_wpnonce'] ?? '', self::NONCE_ACTION)) {
            return [ 'error' => __('Security check failed. Reload the page and try again.', 'wpmcp') ];
        }

        $type = $post['hidden_type'] ?? '';
        $key  = $post['hidden_key'] ?? '';
        if ('close' === $action) {
            Protected_Meta_Access::set($type, $key, '');
            self::record($type, $key, 'close', false);
            /* translators: %s: field name. */
            return [ 'done' => sprintf(__('%s is closed to AI again.', 'wpmcp'), $key) ];
        }

        $access = $post['hidden_access'] ?? '';
        if (! in_array($access, [ Protected_Meta_Access::READ, Protected_Meta_Access::WRITE ], true)) {
            return [ 'error' => __('Choose whether AI may only read the field or also edit it.', 'wpmcp') ];
        }
        if (! post_type_exists($type)) {
            return [ 'error' => __('Choose a content type that exists on this site.', 'wpmcp') ];
        }
        if (! Protected_Meta_Access::is_protected($key)) {
            return [ 'error' => __('This is not a hidden field (hidden fields start with an underscore), so it needs no opening here.', 'wpmcp') ];
        }
        $never = Protected_Meta_Access::never_allowed($key, $type);
        if (null !== $never) {
            return [ 'error' => $never ];
        }
        if ('1' !== ($post['hidden_understood'] ?? '')) {
            return [ 'error' => __('Nothing was changed. Tick the box to confirm you understand what opening a hidden field means.', 'wpmcp') ];
        }

        Protected_Meta_Access::set($type, $key, $access);
        self::record($type, $key, $access, true);

        /* translators: 1: field name, 2: post type name. */
        return [ 'done' => sprintf(__('%1$s is now open to AI on %2$s.', 'wpmcp'), $key, $type) ];
    }

    public static function may_change(): bool
    {
        return current_user_can('manage_options') && current_user_can(Management_Access::CAPABILITY) && current_user_can('unfiltered_html');
    }

    private static function record(string $type, string $key, string $access, bool $enabled): void
    {
        $user = wp_get_current_user();
        try {
            Governance_Audit_Log::record('hidden-field:' . $type . ':' . $key . ':' . $access, 'user:' . ($user->exists() ? $user->user_login : 'unknown'), $enabled, 'site');
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    public function render(): void
    {
        $result = $this->handle_request(self::fields($_POST)); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_request() before anything is acted on.
        $asked  = self::fields($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only fills in the form; saving takes the nonce and the tick.
        $stored = Protected_Meta_Access::stored();
        ?>
        <h2 id="wpmcp-hidden-fields"><?php echo esc_html__('Hidden fields', 'wpmcp'); ?></h2>
        <p>
            <?php echo esc_html__('Some plugins keep their content in hidden fields. AI cannot use them through the post meta tools until you open a field here, one field on one content type at a time. Open only what a task needs, and close it when you are done. Only an AI connected with an administrator account can use an opened field.', 'wpmcp'); ?>
        </p>
        <p>
            <?php echo esc_html__('Fields that by their name hold passwords or keys, personal or order data, page builder layouts, code or WordPress\'s own records can never be opened. The database query tool, where your site has it, does not read hidden fields, opened or not, unless you switch on its own group in the list above.', 'wpmcp'); ?>
        </p>
        <?php if (isset($result['error'])) : ?>
            <div class="notice notice-error inline"><p><?php echo esc_html($result['error']); ?></p></div>
        <?php elseif (isset($result['done'])) : ?>
            <div class="notice notice-success inline"><p><?php echo esc_html($result['done']); ?></p></div>
        <?php endif; ?>
        <table class="widefat striped">
            <thead><tr>
                <th><?php echo esc_html__('Content type', 'wpmcp'); ?></th>
                <th><?php echo esc_html__('Field', 'wpmcp'); ?></th>
                <th><?php echo esc_html__('AI may', 'wpmcp'); ?></th>
                <th></th>
            </tr></thead>
            <tbody>
            <?php
            $open = Protected_Meta_Access::allowlist();
            if ([] === $open) :
                ?>
                <tr><td colspan="4"><?php echo esc_html__('No hidden field is open to AI.', 'wpmcp'); ?></td></tr>
                <?php
            endif;
            foreach ($open as $type => $keys) :
                foreach ($keys as $key => $access) :
                    ?>
                <tr>
                    <td><?php echo esc_html(self::type_label($type)); ?></td>
                    <td><code><?php echo esc_html($key); ?></code></td>
                    <td><?php echo esc_html(self::access_label($access)); ?></td>
                    <td>
                        <?php if ($access !== ($stored[ $type ][ $key ] ?? '')) : ?>
                            <?php echo esc_html__('set in code', 'wpmcp'); ?>
                        <?php elseif (self::may_change()) : ?>
                            <form method="post" action="<?php echo esc_url(Protected_Meta_Access::admin_url()); ?>">
                                <?php wp_nonce_field(self::NONCE_ACTION, '_wpnonce', false); ?>
                                <input type="hidden" name="wpmcp_hidden_field_action" value="close">
                                <input type="hidden" name="hidden_type" value="<?php echo esc_attr($type); ?>">
                                <input type="hidden" name="hidden_key" value="<?php echo esc_attr($key); ?>">
                                <button type="submit" class="button button-small"><?php echo esc_html__('Close', 'wpmcp'); ?></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
                    <?php
                endforeach;
            endforeach;
            ?>
            </tbody>
        </table>
        <?php
        if (! self::may_change()) {
            echo '<p>' . esc_html__('Your account cannot change this list. It takes an administrator who may post unfiltered HTML (on a network, a super admin).', 'wpmcp') . '</p>';
            return;
        }
        $this->form($asked);
    }

    /** @param array<string, string> $asked */
    private function form(array $asked): void
    {
        $type   = $asked['hidden_type'] ?? '';
        $types  = array_filter(get_post_types([ 'show_ui' => true ]), static fn (string $name): bool => null === Protected_Meta_Access::never_allowed('_x', $name));
        $access = $asked['hidden_access'] ?? Protected_Meta_Access::READ;
        ?>
        <h3><?php echo esc_html__('Open a hidden field', 'wpmcp'); ?></h3>
        <form method="post" action="<?php echo esc_url(Protected_Meta_Access::admin_url()); ?>">
            <?php wp_nonce_field(self::NONCE_ACTION, '_wpnonce', false); ?>
            <input type="hidden" name="wpmcp_hidden_field_action" value="open">
            <p>
                <label for="wpmcp-hidden-type"><?php echo esc_html__('Content type', 'wpmcp'); ?></label><br>
                <select name="hidden_type" id="wpmcp-hidden-type" required>
                    <option value=""><?php echo esc_html__('Choose', 'wpmcp'); ?></option>
                    <?php foreach ($types as $name) : ?>
                        <option value="<?php echo esc_attr($name); ?>" <?php selected($type, $name); ?>><?php echo esc_html(self::type_label($name)); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p>
                <label for="wpmcp-hidden-key"><?php echo esc_html__('Field name, exactly as the AI gave it', 'wpmcp'); ?></label><br>
                <input type="text" class="regular-text code" name="hidden_key" id="wpmcp-hidden-key" required value="<?php echo esc_attr($asked['hidden_key'] ?? ''); ?>">
            </p>
            <fieldset>
                <legend><?php echo esc_html__('AI may', 'wpmcp'); ?></legend>
                <?php foreach ([ Protected_Meta_Access::READ, Protected_Meta_Access::WRITE ] as $level) : ?>
                    <label><input type="radio" name="hidden_access" value="<?php echo esc_attr($level); ?>" <?php checked($access, $level); ?>> <?php echo esc_html(self::access_label($level)); ?></label><br>
                <?php endforeach; ?>
            </fieldset>
            <p>
                <label><input type="checkbox" name="hidden_understood" value="1" required>
                    <?php echo esc_html__('I understand that AI will be able to see, or with editing also change, this plugin\'s internal data, and that a wrong value can break it. Each edit can be undone.', 'wpmcp'); ?>
                </label>
            </p>
            <p><button type="submit" class="button button-primary"><?php echo esc_html__('Open this field to AI', 'wpmcp'); ?></button></p>
        </form>
        <?php
    }

    private static function type_label(string $type): string
    {
        $object = get_post_type_object($type);

        return null !== $object && is_string($object->labels->name ?? null) ? $object->labels->name . ' (' . $type . ')' : $type;
    }

    private static function access_label(string $access): string
    {
        return Protected_Meta_Access::WRITE === $access ? __('Read and edit', 'wpmcp') : __('Read only', 'wpmcp');
    }

    /**
     * This section's fields of a request, plain strings only.
     *
     * @param array<mixed> $request
     * @return array<string, string>
     */
    private static function fields(array $request): array
    {
        $fields = [];
        foreach ([ 'wpmcp_hidden_field_action', '_wpnonce', 'hidden_type', 'hidden_key', 'hidden_access', 'hidden_understood' ] as $name) {
            if (is_string($request[ $name ] ?? null)) {
                $fields[ $name ] = sanitize_text_field(wp_unslash($request[ $name ]));
            }
        }

        return $fields;
    }
}
