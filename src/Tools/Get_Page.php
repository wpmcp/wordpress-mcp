<?php

namespace WPMCP\Tools;

if (! defined('ABSPATH')) {
    exit;
}

class Get_Page
{
    public function handle(array $args): array
    {
        $post = get_post((int) ($args['id'] ?? 0));
        if (! $post) {
            throw new \InvalidArgumentException('Page not found');
        }
        // A theme layout's code is withheld with a note, as get-post
        // withholds it (wpmcp-pro#565).
        $code_note = \WPMCP\Tools\Content\Code_Posts::content_note($post);
        $out       = [
            'id'           => $post->ID,
            'title'        => $post->post_title,
            'content'      => null === $code_note ? $post->post_content : '',
            'is_elementor' => (bool) get_post_meta($post->ID, '_elementor_edit_mode', true),
        ];
        if (null === $code_note) {
            $out['content_hash'] = \WPMCP\Safety\Content_Freshness::hash($post);
        }
        if (null !== $code_note) {
            $out['code_withheld'] = true;
            $out['note']          = $code_note;
        }
        return $out;
    }
}
