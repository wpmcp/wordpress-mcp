<?php

namespace WPMCP\Admin;

use WPMCP\Plugin;
use WPMCP\Tools\List_Operations;

if (! defined('ABSPATH')) {
    exit;
}

class History_Page
{
    /**
     * DOM id for one operation's row, so another screen can deep-link
     * straight to its undo point (the Requests tab on Audit_Log_Page does
     * this for rows that took a snapshot, issue #134). Sanitized because it
     * lands in an id attribute and a URL fragment.
     */
    public static function row_anchor(string $operation_id): string
    {
        return 'wpmcp-op-' . preg_replace('/[^A-Za-z0-9_-]/', '', $operation_id);
    }

    /**
     * What an undone row shows in place of its Restore button (issue #593).
     * The stored UTC time is shown in the site time zone, named, the same
     * way as the When column and the Audit Log.
     */
    public static function undone_label(string $rolled_back_at): string
    {
        /* translators: %s: date, time and time zone the change was undone. */
        return sprintf(__('Undone %s', 'wpmcp'), Audit_Log_Page::site_time($rolled_back_at));
    }

    public function render(): void
    {
        $ops = (new List_Operations())->handle(['limit' => 50])['operations'];
        echo '<div class="wrap"><h1>' . esc_html(Plugin::page_title(__('Agent History', 'wpmcp'))) . '</h1><table class="widefat"><thead><tr><th>Tool</th><th>Object</th><th>When</th><th></th></tr></thead><tbody>';
        $nonce = wp_create_nonce('wpmcp_restore');
        foreach ($ops as $op) {
            $created = is_array($op) && is_string($op['created_at'] ?? null) ? $op['created_at'] : '';
            printf(
                '<tr id="%s"><td>%s</td><td>%s</td><td>%s</td><td>',
                esc_attr(self::row_anchor((string) $op['operation_id'])),
                esc_html($op['tool_name']),
                esc_html(List_Operations::object_label($op)),
                esc_html('' === $created ? '' : Audit_Log_Page::site_time($created))
            );
            if (! empty($op['rollback_available'])) {
                printf(
                    '<button class="button wpmcp-restore" data-op="%s" data-nonce="%s">%s</button>',
                    esc_attr($op['operation_id']),
                    esc_attr($nonce),
                    esc_html__('Restore', 'wpmcp')
                );
            } elseif (! empty($op['rolled_back_at'])) {
                // Already undone (issue #593): restoring it again would
                // overwrite every change made since.
                echo esc_html(self::undone_label((string) $op['rolled_back_at']));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        // The Restore buttons are wired by src/Admin/assets/history.js, which
        // Screen_Assets loads on this screen only.
    }
}
