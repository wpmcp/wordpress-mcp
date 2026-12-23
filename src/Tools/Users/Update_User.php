<?php

namespace WPMCP\Tools\Users;

use WPMCP\Safety\Safe_Mutation;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Update the profile fields of an existing, non-admin user.
 *
 * Routed through Safe_Mutation with object_type 'user', so the user's
 * editable profile (columns + usermeta) is snapshotted before the write and
 * the change can be undone via rollback-operation. The password hash is never
 * captured (see Snapshot::capture_user()).
 *
 * Guardrails:
 *  - Refuses any admin-capable target (Admin_Guard): those accounts can only
 *    be edited through WordPress core, never this tool.
 *  - Edits profile fields ONLY. role and password (in any form: 'role',
 *    'password', 'user_pass') are ignored even if supplied, so this tool can
 *    never escalate privileges or reset credentials.
 */
class Update_User
{
    /** The only fields this tool will change, mapped to their wp_update_user() keys. */
    private const EDITABLE_FIELDS = [
        'display_name' => 'display_name',
        'email'        => 'user_email',
        'url'          => 'user_url',
        'nickname'     => 'nickname',
        'first_name'   => 'first_name',
        'last_name'    => 'last_name',
        'description'  => 'description',
    ];

    public function handle(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('A user id is required.');
        }

        $user = get_userdata($id);
        if (! $user || ! Admin_Guard::is_reachable($user)) {
            throw new \RuntimeException('User not found.');
        }

        if (Admin_Guard::is_admin_user($user)) {
            throw new \RuntimeException('This user has admin-level capabilities and cannot be edited with this tool.');
        }

        $changes = $this->collect_changes($args);
        if ([] === $changes) {
            return ['id' => $id, 'updated' => []];
        }

        $out = Safe_Mutation::run(
            [
                'object_type' => 'user',
                'object_id'   => $id,
                'session_id'  => (string) ($args['session_id'] ?? 'default'),
                'tool_name'   => 'update-user',
                'args'        => $args,
                // The usermeta wp_update_user() writes; an undo removes only
                // these if they are new, never a key another plugin added
                // since (wpmcp-pro#465).
                // cleared_key: this write empties the set-password key, as core
                // does when an email changes. No undo restores it, so the
                // undo of create-user has to know (wordpress-mcp#1909).
                'extra_snapshot_data' => [
                    'written_meta' => self::written_meta($user),
                    'cleared_key'  => '' !== (string) $user->user_activation_key && isset($changes['user_email']) && $changes['user_email'] !== $user->user_email,
                ],
            ],
            function () use ($id, $changes): void {
                $result = wp_update_user(wp_slash(array_merge(['ID' => $id], $changes)));
                if (is_wp_error($result)) {
                    throw new \RuntimeException('Could not update user: ' . esc_html($result->get_error_message()));
                }
            }
        );

        return [
            'id'           => $id,
            'updated'      => array_keys($changes),
            'operation_id' => $out['operation_id'],
        ];
    }

    /**
     * The usermeta keys wp_update_user() writes for this user (core's
     * _get_additional_user_keys(): the profile keys and contact methods).
     *
     * @return list<string>
     */
    private static function written_meta(\WP_User $user): array
    {
        $keys = [ 'nickname', 'first_name', 'last_name', 'description', 'rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'admin_color', 'use_ssl', 'show_admin_bar_front', 'locale' ];
        return array_values(array_unique(array_merge($keys, array_map('strval', array_keys(wp_get_user_contact_methods($user))))));
    }

    /**
     * Build the wp_update_user() field map from allowlisted profile inputs
     * only. role/password/user_pass are never read, so they cannot be changed.
     *
     * @return array<string,string>
     */
    private function collect_changes(array $args): array
    {
        $changes = [];
        foreach (self::EDITABLE_FIELDS as $input => $column) {
            if (! array_key_exists($input, $args)) {
                continue;
            }
            $value = (string) $args[ $input ];
            if ('user_email' === $column) {
                $value = trim($value);
                // Checked before cleaning, which would make it another address (wordpress-mcp#1905).
                if ('' !== $value && false === is_email($value)) {
                    throw new \InvalidArgumentException('email is not a valid email address.');
                }
            }
            $changes[ $column ] = ('user_email' === $column) ? sanitize_email($value) : sanitize_text_field($value);
        }
        return $changes;
    }
}
