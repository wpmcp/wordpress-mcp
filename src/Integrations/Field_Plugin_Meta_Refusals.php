<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The wpmcp_post_meta_write_refusal callback for field plugins that keep
 * their values as plain post meta (issues wpmcp-pro#330 and #363):
 * JetEngine, Pods (meta storage) and Meta Box. Each pack decides for its own
 * fields and opt-in; this class only asks them in turn, so one small file
 * is loaded on every request instead of the three packs, which load only
 * when a generic meta writer asks.
 */
final class Field_Plugin_Meta_Refusals
{
    /**
     * @param mixed $refusal A WP_Error from an earlier callback, or null.
     */
    public static function refusal(mixed $refusal, string $key, string $post_type, int $post_id = 0): mixed
    {
        $refusal = JetEngine_Pack::meta_write_refusal($refusal, $key, $post_type, $post_id);
        $refusal = Pods_Pack::meta_write_refusal($refusal, $key, $post_type, $post_id);

        return Meta_Box_Integration::meta_write_refusal($refusal, $key, $post_type, $post_id);
    }
}
